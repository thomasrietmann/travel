<?php

namespace App\Services;

use App\Models\Booking;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

class TripPlanningConstraints
{
    /** Earlier drafts included a date checklist for every booking, even for a single restaurant search. */
    public function draftQuestions(array $context, array $draft): array
    {
        $questions = $draft['questions'];
        if (! $questions || array_key_exists('refinements', $draft) || $draft['focus'] === 'overview') {
            return $questions;
        }
        $categories = match ($draft['focus']) {
            'drive' => ['drive', 'car', 'camper'], 'activity' => ['activity', 'ticket'], default => [$draft['focus']],
        };
        foreach ($this->facts($context) as $fact) {
            if (! in_array($fact['category'], $categories, true) && ($other = $this->dateQuestion($fact))) {
                $questions = array_diff($questions, [$other]);
            }
        }
        return array_values($questions);
    }

    public function review(array $context, array $result, ?string $day = null, bool $askBookingDates = true): array
    {
        $questions = $result['questions'];
        $facts = $this->facts($context);
        if ($askBookingDates) {
            foreach ($facts as $fact) {
                if ((! $day || $this->relevant($fact, $day)) && ($question = $this->dateQuestion($fact))) {
                    $questions[] = $question;
                }
            }
        }

        $trip = $context['trip'];
        $start = $trip['start_date'];
        $end = $trip['end_date'];
        if ($askBookingDates && ! $day && $trip['type'] === 'daytrip' && $start !== $end) {
            $questions[] = 'Du hast einen Tagestrip mit mehreren Reisetagen erfasst. Für welchen Tag möchtest du planen?';
        }
        $suggestions = [];
        foreach ($result['suggestions'] as $idea) {
            $date = $idea['date'];
            if ($date && (($start && $date < $start) || ($end && $date > $end))) {
                $questions[] = "«{$idea['title']}» liegt ausserhalb der Reisedaten. Welcher Reisetag kommt dafür in Frage?";

                continue;
            }
            $anchors = [];
            foreach ($facts as $fact) {
                if (! $this->relevant($fact, $date)) {
                    continue;
                }
                $anchors[] = $this->label($fact);
                if ($this->conflicts($fact, $idea)) {
                    $questions[] = "«{$idea['title']}» könnte sich mit «{$fact['label']}» überschneiden. Welche Ergänzung brauchst du hier?";

                    continue 2;
                }
            }
            foreach ($suggestions as $previous) {
                if ($previous['date'] === $date && ($this->sameTitle($idea['title'], $previous['title'])
                    || ($idea['category'] === 'drive' && $previous['category'] === 'drive'
                        && $this->sameRoute($idea, $previous['from_location'], $previous['to_location'])))) {
                    continue 2;
                }
            }
            $suggestions[] = [...$idea, 'anchors' => array_values(array_unique($anchors))];
        }

        return ['suggestions' => $suggestions, 'questions' => array_values(array_unique($questions))];
    }

    /** Latest departure without a buffer between two dated visits at these exact places. */
    public function transferWindow(array $stops, array $idea, int $minutes): ?array
    {
        $visits = collect($stops)->where('kind', 'activity')->where('start_date', $idea['date']);
        $origin = $visits->filter(fn ($s) => $this->sameTitle((string) $s['start_location'], $idea['from_location']));
        $target = $visits->filter(fn ($s) => $this->sameTitle((string) $s['start_location'], $idea['to_location']));
        if ($origin->count() !== 1 || $target->count() !== 1) {
            return null;
        }
        $from = $origin->first();
        $to = $target->first();
        if (! $from['end_time'] || ! $to['start_time'] || ! $from['start_timezone'] || ! $to['start_timezone']) {
            return null;
        }
        $zone = new DateTimeZone($from['start_timezone']);
        $available = new DateTimeImmutable(($from['end_date'] ?? $idea['date']).' '.$from['end_time'], $zone);
        $arrival = new DateTimeImmutable($idea['date'].' '.$to['start_time'], new DateTimeZone($to['start_timezone']));
        if ($from['start_time'] && $arrival < new DateTimeImmutable($idea['date'].' '.$from['start_time'], $zone)) {
            // The dated target is an earlier visit, not a deadline for this direction.
            return null;
        }
        $latest = $arrival->sub(new DateInterval('PT'.$minutes.'M'))->setTimezone($zone);

        return ['fits' => $available <= $latest, 'latest' => $latest->format('H:i'), 'timezone' => $zone->getName()];
    }

    private function facts(array $context): array
    {
        $stops = collect($context['stops'])->groupBy('booking_id');
        $facts = [];
        foreach ($context['bookings'] as $booking) {
            $legDates = [];
            foreach ($stops->get($booking['id'], [null]) as $stop) {
                $facts[] = $this->fact($booking, $stop);
                if ($stop && $booking['category'] === 'flight') {
                    $legDates[] = $stop['start_date'];
                    $legDates[] = $stop['end_date'];
                }
            }
            // A traveller may have entered only the outbound leg of a return booking.
            if ($legDates) {
                $boundaries = array_unique(array_filter([$booking['start_date'], $booking['end_date']]));
                foreach (array_diff($boundaries, $legDates) as $date) {
                    $facts[] = $this->fact([...$booking, 'start_date' => $date, 'end_date' => null], null);
                }
            }
        }
        foreach ($stops->get('', []) as $manual) {
            $facts[] = $this->fact(null, $manual);
        }

        return $facts;
    }

    private function fact(?array $booking, ?array $stop): array
    {
        $category = $booking['category'] ?? $stop['planning_category'] ?? $stop['kind'];
        $rangeBooking = in_array($category, ['hotel', 'car', 'camper'], true);
        $start = $stop['start_date'] ?? $booking['start_date'];
        // A return flight or a ticket validity period can span multiple individually planned visits.
        $end = $stop['end_date'] ?? ((! $stop || $rangeBooking) ? ($booking['end_date'] ?? null) : null);
        $endTime = $stop['end_time'] ?? null;
        $endZone = $stop['end_timezone'] ?? (($stop['kind'] ?? null) === 'activity' ? $stop['start_timezone'] : null);
        if ($category === 'drive' && $stop['start_time'] && $stop['duration_minutes'] !== null) {
            $departure = new DateTimeImmutable($start.' '.$stop['start_time'], new DateTimeZone($stop['start_timezone'] ?? 'UTC'));
            $arrival = $departure->add(new DateInterval('PT'.$stop['duration_minutes'].'M'));
            $end = $arrival->format('Y-m-d');
            $endTime = $arrival->format('H:i');
            $endZone = $stop['start_timezone'];
        }
        $titles = array_values(array_unique(array_filter(
            [$booking['title'] ?? null, $stop['title'] ?? null], fn ($title) => $title !== null && $title !== '',
        )));

        return [
            'category' => $category, 'has_stop' => $stop !== null, 'is_booking' => $booking !== null,
            'titles' => $titles, 'label' => implode(' · ', $titles),
            'status' => Booking::BOOKING_STATUS_LABELS[$booking['booking_status'] ?? ''] ?? null,
            'start' => $start, 'end' => $end, 'start_time' => $stop['start_time'] ?? null, 'end_time' => $endTime,
            'start_zone' => $stop['start_timezone'] ?? null, 'end_zone' => $endZone,
            'from' => $stop['start_location'] ?? null, 'to' => $stop['end_location'] ?? null,
        ];
    }

    private function dateQuestion(array $fact): ?string
    {
        $name = $fact['label'];
        $start = $fact['start'];
        $end = $fact['end'];
        $category = $fact['category'];

        return match (true) {
            ! $start => "Wann ist «{$name}» eingeplant?",
            $fact['is_booking'] && ! $end && in_array($category, ['hotel', 'camper', 'car'], true) => "Bis wann planst du mit «{$name}»?",
            $category === 'flight' && (! $fact['start_time'] || ! $fact['end_time'] || ! $fact['start_zone'] || ! $fact['end_zone']) => "Welche lokalen Abflug- und Ankunftszeiten mit Zeitzonen gehören zu «{$name}»?",
            ! $fact['has_stop'] && in_array($category, ['ticket', 'activity'], true) && $end && $end !== $start => "An welchem Tag des Gültigkeitszeitraums möchtest du «{$name}» einplanen?",
            $category === 'drive' && ! $fact['start_time'] => "Um welche Uhrzeit möchtest du für «{$name}» losfahren?",
            default => null,
        };
    }

    private function relevant(array $fact, ?string $date): bool
    {
        if (! $date || (! $fact['start'] && ! $fact['end'])) {
            return true;
        }
        if (! $fact['start']) {
            return $date <= $fact['end'];
        }
        if (! $fact['end']) {
            return $date === $fact['start'] || ($fact['is_booking'] && $date > $fact['start']
                && in_array($fact['category'], ['hotel', 'car', 'camper'], true));
        }

        return $date >= min($fact['start'], $fact['end']) && $date <= max($fact['start'], $fact['end']);
    }

    private function conflicts(array $fact, array $idea): bool
    {
        $date = $idea['date'];
        $category = $fact['category'];
        $wholeDay = $date && $fact['has_stop'] && $fact['start'] && $fact['end']
            && ($fact['start'] < $date || ($fact['start'] === $date && $fact['start_time'] === '00:00'))
            && ($fact['end'] > $date || ($fact['end'] === $date && $fact['end_time'] === '23:59'));
        if ($wholeDay) {
            if (in_array($category, ['drive', 'flight', 'transport'], true)) {
                return true;
            }
            if (in_array($category, ['activity', 'ticket', 'stop'], true)
                && in_array($idea['category'], ['activity', 'flight', 'drive'], true)) {
                return true;
            }
        }
        if ($idea['category'] === 'hotel' && in_array($category, ['hotel', 'camper'], true)) {
            // Checkout / camper return frees the following night, including a same-day return.
            return ! $date || ! $fact['end'] || $date < $fact['end'] || (! $fact['is_booking'] && $date === $fact['start']);
        }
        if ($idea['category'] === 'flight' && $category === 'flight') {
            return true;
        }
        if ($idea['category'] === 'activity' && in_array($category, ['ticket', 'activity'], true) && ! $fact['has_stop']
            && (! $fact['start'] || ($fact['end'] && $fact['start'] !== $fact['end']))) {
            return true;
        }
        foreach ($fact['titles'] as $title) {
            if ($this->sameTitle($idea['title'], $title)) {
                return true;
            }
        }

        return $idea['category'] === 'drive' && in_array($category, ['drive', 'transport'], true)
            && $this->sameRoute($idea, $fact['from'], $fact['to']);
    }

    private function sameTitle(string $left, string $right): bool
    {
        return TripPlaces::placeKey($left) === TripPlaces::placeKey($right);
    }

    private function sameRoute(array $idea, ?string $from, ?string $to): bool
    {
        return filled($from) && filled($to) && $this->sameTitle($from, (string) $idea['from_location'])
            && $this->sameTitle($to, (string) $idea['to_location']);
    }

    private function label(array $fact): string
    {
        $points = [];
        foreach (['start' => 'from', 'end' => 'to'] as $side => $location) {
            $date = $fact[$side] ? (new DateTimeImmutable($fact[$side]))->format('d.m.Y') : null;
            $point = implode(' ', array_filter([$date, $fact[$side.'_time'], $fact[$side.'_zone'], $fact[$location]]));
            if ($point !== '') {
                $points[] = $point;
            }
        }

        return implode(' · ', array_filter([$fact['label'], $fact['status'], $points ? implode(' → ', array_unique($points)) : 'Datum offen']));
    }
}

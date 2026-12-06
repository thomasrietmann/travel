<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\ItineraryStop;
use App\Models\Trip;
use Illuminate\Support\Str;

class TripPlaces
{
    public function forTrip(Trip $trip): array
    {
        $places = [];
        $stops = $trip->stops->sortBy('id')->groupBy('booking_id');
        foreach ($trip->active_bookings->sortBy('id') as $booking) {
            foreach ($stops->get($booking->id, [null]) as $stop) {
                $this->addBookingPlaces($places, $booking, $stop);
            }
        }
        foreach ($trip->stops->whereNull('booking_id')->sortBy('id') as $stop) {
            $type = match ($stop->kind) {
                'activity' => 'Aktivität',
                'drive' => 'Autofahrt',
                default => 'Stopp',
            };
            $label = $stop->kind === 'activity' ? $stop->title : null;
            $this->add($places, $stop->start_location, $label, $type, $stop->start_date?->toDateString());
            $this->add($places, $stop->end_location, null, $type, ($stop->end_date ?? $stop->start_date)?->toDateString());
        }

        usort($places, fn ($a, $b) => strnatcasecmp($a['label'], $b['label']) ?: strcmp($a['value'], $b['value']));

        return $places;
    }

    private function addBookingPlaces(array &$places, Booking $booking, ?ItineraryStop $stop): void
    {
        $source = $stop ?? $booking;
        $start = $source->start_date?->toDateString();
        $end = $source->end_date?->toDateString();
        if ($booking->category === 'hotel') {
            $location = self::hotelLocation($booking, $stop);
            $this->add($places, $location, $booking->title, 'Hotel', $start);
            $this->add($places, $stop?->end_location ?: $location, $booking->title, 'Hotel', $end);
            if ($start && $end && $end > $start && isset($places[self::placeKey($location)])) {
                $places[self::placeKey($location)]['stays'][] = ['from' => $start, 'until' => $end];
            }

            return;
        }
        if ($booking->category === 'flight') {
            $pair = self::flightRoute($source->title);
            $this->add($places, $stop?->start_location ?: ($pair[0] ?? null), null, 'Flughafen', $start);
            $this->add($places, $stop?->end_location ?: ($pair[1] ?? null), null, 'Flughafen', $end ?? $start);

            return;
        }
        if ($stop) {
            $this->add($places, $stop->start_location, $booking->category === 'activity' ? $stop->title : null, $booking->category_label, $start);
            $this->add($places, $stop->end_location, null, $booking->category_label, $end ?? $start);
        }
    }

    private function add(array &$places, ?string $value, ?string $label, string $type, ?string $date): void
    {
        $value = trim($value ?? '');
        $key = self::placeKey($value);
        if ($key === '') {
            return;
        }
        $label = trim($label ?? '') ?: $value;
        $place = $places[$key] ?? ['value' => $value, 'label' => $label, 'type' => $type, 'dates' => [], 'stays' => []];
        if ($place['label'] === $place['value'] && $label !== $value) {
            $place['label'] = $label;
            $place['type'] = $type;
        }
        if ($date && ! in_array($date, $place['dates'], true)) {
            $place['dates'][] = $date;
        }
        $places[$key] = $place;
    }

    public static function hotelLocation(Booking $booking, ?ItineraryStop $stop = null): string
    {
        return trim($stop?->start_location ?? '') ?: trim($booking->title);
    }

    public static function flightRoute(string $title): ?array
    {
        if (preg_match('/^([A-Z]{3})\s*(?:->|→|–|—|-)\s*([A-Z]{3})$/uD', trim($title), $match)) {
            return [$match[1], $match[2]];
        }

        return null;
    }

    public static function placeKey(string $value): string
    {
        return Str::lower(Str::squish($value));
    }
}

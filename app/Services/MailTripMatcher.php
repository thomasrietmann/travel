<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MailTripMatcher
{
    public function candidateTrips(User $user, array $data): Collection
    {
        $editable = Trip::query()->editableBy($user);
        $period = $this->period($data, automatic: false);
        if (! $period) {
            // Older drafts may contain a suggested trip ID. Only show it for manual selection.
            return $editable->whereKey((int) ($data['trip_id'] ?? 0))->get();
        }

        return $this->overlapping($editable, ...$period)->orderBy('start_date')->get();
    }

    public function automaticChoice(User $user, array $data, bool $lock = false): ?array
    {
        $period = $this->period($data, automatic: true);
        if (! $period) {
            return null;
        }
        [$start, $end] = $period;
        // A read-only trip in the same period also rules out creating a new trip unambiguously.
        $query = $this->overlapping(Trip::query()->visibleTo($user), $start, $end)->limit(2);
        if ($lock) {
            $query->lockForUpdate();
        }
        $matches = $query->get();
        if ($matches->isNotEmpty()) {
            $trip = $matches->first();
            $tripStart = ($trip->start_date ?? $trip->end_date)->toDateString();
            $tripEnd = ($trip->end_date ?? $trip->start_date)->toDateString();

            return $matches->count() === 1 && $tripStart <= $start && $tripEnd >= $end && $trip->isEditableBy($user)
                ? ['trip_choice' => (string) $trip->id] : null;
        }

        $destination = BookingData::clean($data['trip_destination'] ?? null);
        $title = BookingData::clean($data['trip_title'] ?? null) ?: $destination ?: BookingData::clean($data['title'] ?? null);

        return [
            'trip_choice' => 'new',
            'new_trip_title' => Str::limit($title ?: 'Reise '.$start, 255, ''),
            'new_trip_type' => in_array($data['trip_type'] ?? null, Trip::TYPES, true) ? $data['trip_type'] : 'other',
            'new_trip_destination' => $destination === '' ? null : Str::limit($destination, 255, ''),
            'new_trip_start' => $start,
            'new_trip_end' => $end,
        ];
    }

    private function overlapping(Builder $query, string $start, string $end): Builder
    {
        return $query->whereDate(DB::raw('COALESCE(start_date, end_date)'), '<=', $end)
            ->whereDate(DB::raw('COALESCE(end_date, start_date)'), '>=', $start);
    }

    /** @return array{string, string}|null */
    private function period(array $data, bool $automatic): ?array
    {
        $dates = [];
        foreach (['start_date', 'end_date', 'trip_start_date', 'trip_end_date'] as $field) {
            $value = $data[$field] ?? '';
            $dates[$field] = BookingData::date($value);
            if ($automatic && filled($value) && $dates[$field] === null) {
                return null;
            }
        }

        $hasBookingPeriod = $dates['start_date'] || $dates['end_date'];
        $start = $hasBookingPeriod ? $dates['start_date'] : $dates['trip_start_date'];
        $end = $hasBookingPeriod ? $dates['end_date'] : $dates['trip_end_date'];
        if (! $start && ! $end) {
            return null;
        }

        if ($automatic) {
            $first = $dates['trip_start_date'];
            $last = $dates['trip_end_date'];
            if (($start && $end && $start > $end) || ($first && $last && $first > $last)
                || ($first && ($start ?? $end) < $first) || ($last && ($end ?? $start) > $last)) {
                return null;
            }
            // A departure or event can supply just one service date. An undated hotel checkout cannot.
            $singleDay = $hasBookingPeriod
                ? in_array($data['category'] ?? null, ['activity', 'flight', 'ticket', 'transport'], true)
                : ($data['trip_type'] ?? null) === 'daytrip';
            if ((! $start || ! $end) && ! $singleDay) {
                return null;
            }
        }

        $start ??= $end;
        $end ??= $start;

        return [min($start, $end), max($start, $end)];
    }
}

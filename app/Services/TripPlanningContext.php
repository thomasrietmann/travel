<?php

namespace App\Services;

use App\Models\Trip;
use Illuminate\Database\Eloquent\Model;

class TripPlanningContext
{
    public function forTrip(Trip $trip, bool $lock = false): array
    {
        $trip = Trip::query()->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($trip->id, [
            'id', 'title', 'type', 'destination', 'status', 'start_date', 'end_date', 'notes',
        ]);
        $bookings = $trip->bookings()->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->get([
            'id', 'title', 'category', 'booking_status', 'start_date', 'end_date', 'notes',
        ])->where('booking_status', '!=', 'cancelled')->keyBy('id');
        $stops = $trip->stops()->when($lock, fn ($query) => $query->lockForUpdate())->orderBy('id')->get([
            'id', 'booking_id', 'kind', 'planning_category', 'title', 'start_date', 'start_time', 'start_timezone', 'start_location',
            'end_date', 'end_time', 'end_timezone', 'end_location', 'distance_km', 'duration_minutes', 'notes',
        ])->filter(fn ($stop) => $stop->booking_id === null || $bookings->has($stop->booking_id));

        $tripFields = $this->localFields($trip);
        if ($tripFields['type'] === 'daytrip') {
            $tripFields['start_date'] ??= $tripFields['end_date'];
            $tripFields['end_date'] ??= $tripFields['start_date'];
        }

        return [
            'trip' => $tripFields,
            'bookings' => $bookings->values()->map($this->localFields(...))->all(),
            'stops' => $stops->values()->map($this->localFields(...))->all(),
        ];
    }

    private function localFields(Model $record): array
    {
        $fields = $record->attributesToArray();
        $fields['start_date'] = $record->start_date?->toDateString();
        $fields['end_date'] = $record->end_date?->toDateString();
        foreach (['start_time', 'end_time'] as $key) {
            if (isset($fields[$key])) {
                $fields[$key] = substr($fields[$key], 0, 5);
            }
        }

        return $fields;
    }
}

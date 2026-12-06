<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ItineraryStop extends Model
{
    public const KINDS = ['stop', 'drive', 'activity'];

    public const PLANNING_CATEGORIES = [
        'flight' => 'Flug', 'drive' => 'Fahrt', 'hotel' => 'Unterkunft',
        'activity' => 'Aktivität', 'meal' => 'Verpflegung',
    ];

    protected $attributes = ['kind' => 'stop'];

    protected $fillable = [
        'booking_id', 'title', 'kind', 'distance_km', 'duration_minutes', 'notes',
        'start_date', 'start_time', 'start_location', 'start_timezone',
        'end_date', 'end_time', 'end_location', 'end_timezone',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date', 'end_date' => 'date', 'distance_km' => 'decimal:2',
            'duration_minutes' => 'integer', 'planning_sources' => 'array',
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function driveRouteVersion(): string
    {
        return hash('sha256', json_encode([$this->start_location, $this->end_location], JSON_THROW_ON_ERROR));
    }

    public function dayPlanUrl(): string
    {
        $anchor = $this->exists && $this->kind === 'drive' ? 'fahrt-'.$this->id : 'tagesplan';

        return route('trips.show', [$this->trip_id, 'tag' => $this->start_date->toDateString()]).'#'.$anchor;
    }
}

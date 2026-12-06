<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class TripPlanningDraft extends Model
{
    protected $fillable = ['trip_id', 'user_id', 'fingerprint', 'content'];

    protected function casts(): array
    {
        return ['content' => 'array'];
    }

    public function scopeForPlanner(Builder $query, Trip $trip, int $userId): Builder
    {
        return $query->where('trip_id', $trip->id)->where('user_id', $userId);
    }

    public static function fingerprint(array $context): string
    {
        return hash('sha256', json_encode($context, JSON_THROW_ON_ERROR));
    }
}

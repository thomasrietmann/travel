<?php

namespace App\Models;

use Database\Factories\TripFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class Trip extends Model
{
    /** @use HasFactory<TripFactory> */
    use HasFactory;

    public const TYPES = ['family_camper', 'coastertrip', 'roadtrip', 'citytrip', 'daytrip', 'other'];

    public const STATUSES = ['idea', 'planned', 'booked', 'ready', 'completed'];

    public const TYPE_LABELS = [
        'family_camper' => 'Familienferien',
        'coastertrip' => 'Achterbahnreise',
        'roadtrip' => 'Rundreise',
        'citytrip' => 'Städtereise',
        'daytrip' => 'Tagestrip',
        'other' => 'Sonstiges',
    ];

    public const STATUS_LABELS = [
        'idea' => 'Idee',
        'planned' => 'Geplant',
        'booked' => 'Gebucht',
        'ready' => 'Bereit',
        'completed' => 'Abgeschlossen',
    ];

    protected $fillable = [
        'user_id',
        'title',
        'type',
        'destination',
        'start_date',
        'end_date',
        'status',
        'notes',
        'summary',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $visible) => $visible
            ->where('user_id', $user->id)
            ->orWhereHas('sharedUsers', fn (Builder $shared) => $shared->whereKey($user->id)));
    }

    public function scopeUpcomingFor(Builder $query, User $user): Builder
    {
        return $query->visibleTo($user)->whereDate('start_date', '>', today())->orderBy('start_date');
    }

    public function scopeEditableBy(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $visible) => $visible->where('user_id', $user->id)
            ->orWhereHas('sharedUsers', fn (Builder $shared) => $shared->whereKey($user->id)->where('trip_user.role', 'editor')));
    }

    public function isEditableBy(User $user): bool
    {
        if ($this->isOwnedBy($user)) {
            return true;
        }
        if ($this->relationLoaded('sharedUsers')) {
            return $this->sharedUsers->find($user->id)?->pivot->role === 'editor';
        }

        return $this->sharedUsers()->whereKey($user->id)->wherePivot('role', 'editor')->exists();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sharedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps();
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->user_id === $user->id;
    }

    public function isSharedWith(User $user): bool
    {
        if ($this->relationLoaded('sharedUsers')) {
            return $this->sharedUsers->contains('id', $user->id);
        }

        return $this->sharedUsers()->whereKey($user->id)->exists();
    }

    public function isAccessibleBy(User $user): bool
    {
        return $this->isOwnedBy($user) || $this->isSharedWith($user);
    }

    public function planningDates(): array
    {
        $start = $this->start_date?->toDateString();
        $end = $this->end_date?->toDateString();
        if ($this->type === 'daytrip') {
            $start ??= $end;
            $end ??= $start;
        }

        return ['start_date' => $start, 'end_date' => $end];
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function stops(): HasMany
    {
        return $this->hasMany(ItineraryStop::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function getActiveBookingsAttribute(): Collection
    {
        return $this->bookings->where('booking_status', '!=', 'cancelled');
    }

    public function getUnclearBalancesAttribute(): Collection
    {
        return $this->active_bookings->filter(fn (Booking $booking) => $booking->open_amount === null);
    }

    public function getTotalAmountAttribute(): float
    {
        return (float) $this->active_bookings->sum('amount');
    }

    public function getPaidAmountAttribute(): float
    {
        return round($this->active_bookings->sum(fn (Booking $b) => $b->open_amount === null ? 0 : $b->amount - $b->open_amount), 2);
    }

    public function getOpenAmountAttribute(): float
    {
        return round($this->active_bookings->sum('open_amount'), 2);
    }

    public function getTotalAmountChfAttribute(): float
    {
        return round($this->active_bookings->sum('amount_chf'), 2);
    }

    public function getPaidAmountChfAttribute(): float
    {
        return round($this->active_bookings->sum(fn (Booking $b) => $b->open_amount_chf === null ? 0 : $b->amount_chf - $b->open_amount_chf), 2);
    }

    public function getOpenAmountChfAttribute(): float
    {
        return round($this->active_bookings->sum('open_amount_chf'), 2);
    }

    public function getBookingCompletionPercentageAttribute(): int
    {
        $active = $this->active_bookings;

        return $active->isEmpty() ? 0 : (int) round(100 * $active->where('booking_status', 'confirmed')->count() / $active->count());
    }

    public function getPaymentCompletionPercentageAttribute(): int
    {
        $active = $this->active_bookings;

        return $active->isEmpty() ? 0 : (int) round(100 * $active->where('payment_status', 'paid')->count() / $active->count());
    }

    public function getOpenTasksCountAttribute(): int
    {
        return $this->tasks->where('status', 'open')->count();
    }

    public function getDeadlinesAttribute(): Collection
    {
        $items = collect();
        $today = today();
        $add = function (Carbon $date, string $title, string $anchor) use ($items, $today): void {
            $group = $date->lt($today) ? 'Überfällig' : ($date->isSameDay($today) ? 'Heute' : 'Demnächst');
            $items->push(compact('date', 'title', 'anchor', 'group'));
        };

        foreach ($this->active_bookings as $booking) {
            $anchor = 'booking-'.$booking->id;
            if ($booking->due_date && $booking->payment_status !== 'paid' && $booking->open_amount !== 0.0) {
                $add($booking->due_date, $booking->title.($booking->open_amount === null ? ' · Restbetrag klären' : ' · bezahlen'), $anchor);
            }
            if ($booking->cancellation_deadline && $booking->cancellation_deadline->gte($today)) {
                $add($booking->cancellation_deadline, $booking->title.' · Stornooption prüfen', $anchor);
            }
        }
        foreach ($this->tasks->where('status', 'open') as $task) {
            if ($task->due_date) {
                $add($task->due_date, $task->title.' · Aufgabe erledigen', 'task-'.$task->id);
            }
        }

        return $items->sortBy('date')->values();
    }

    public function getNextDueDateAttribute(): ?Carbon
    {
        return $this->deadlines->first()['date'] ?? null;
    }

    public function getHasOverdueItemsAttribute(): bool
    {
        return $this->next_due_date?->lt(today()) ?? false;
    }

    public function getTrafficLightLabelAttribute(): string
    {
        $next = $this->deadlines->first();
        if ($next && $next['group'] !== 'Demnächst') {
            return $next['group'] === 'Heute' ? 'Heute fällig' : 'Überfällig';
        }

        return $this->open_tasks_count || $this->booking_completion_percentage < 100 || $this->unclear_balances->isNotEmpty()
            ? 'Planung offen' : 'Im Plan';
    }

    public function getTrafficLightAttribute(): string
    {
        return match ($this->traffic_light_label) {
            'Überfällig' => 'red',
            'Im Plan' => 'green',
            default => 'yellow',
        };
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPE_LABELS[$this->type] ?? $this->type;
    }

    public function getStatusLabelAttribute(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    public function getIsPastAttribute(): bool
    {
        return $this->end_date?->isBefore(today())
            ?? $this->start_date?->isBefore(today())
            ?? false;
    }

    public function getIsActiveAttribute(): bool
    {
        if (! $this->start_date) {
            return false;
        }

        $endDate = $this->end_date ?? $this->start_date;

        return today()->betweenIncluded($this->start_date, $endDate);
    }

    public function getActiveTripLabelAttribute(): string
    {
        if (! $this->is_active) {
            return '';
        }

        $endDate = $this->end_date ?? $this->start_date;
        $totalDays = (int) $this->start_date->diffInDays($endDate) + 1;
        $currentDay = (int) $this->start_date->diffInDays(today()) + 1;

        return "Aktiv: Tag {$currentDay} von {$totalDays}";
    }

    public function getStartsInLabelAttribute(): string
    {
        if (! $this->start_date) {
            return 'Kein Startdatum';
        }

        if ($this->is_active) {
            return $this->active_trip_label;
        }

        if ($this->is_past) {
            return 'Bereits durchgeführt';
        }

        $days = (int) today()->diffInDays($this->start_date, false);

        return match (true) {
            $days === 0 => 'Startet heute',
            $days === 1 => 'Startet morgen',
            default => "Noch {$days} Tage",
        };
    }
}

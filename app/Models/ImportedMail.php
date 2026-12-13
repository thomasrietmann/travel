<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ImportedMail extends Model
{
    public const RETRYABLE_STATUSES = ['blocked', 'failed', 'processing'];

    protected $fillable = [
        'attempts',
        'user_id',
        'trip_id',
        'message_id',
        'sender_email',
        'subject',
        'status',
        'notes',
        'processed_at',
    ];

    protected function casts(): array
    {
        return [
            'processed_at' => 'datetime',
        ];
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'review' => 'Zur Prüfung bereit', 'imported' => 'Importiert', 'discarded' => 'Verworfen', 'duplicate' => 'Doppelte Zustellung',
            'budget_wait' => 'Wartet auf freies KI-Tageskontingent',
            'failed' => 'Fehlgeschlagen', 'blocked' => 'Zurückgehalten', 'pending' => 'Vorgemerkt', default => 'In Prüfung',
        };
    }

    public function draft(): HasOne
    {
        return $this->hasOne(BookingImport::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}

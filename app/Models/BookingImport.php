<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BookingImport extends Model
{
    protected $fillable = ['user_id', 'trip_id', 'booking_id', 'imported_mail_id', 'source', 'status', 'title', 'source_text', 'extracted', 'upload_key'];

    protected function casts(): array
    {
        return ['extracted' => 'array'];
    }

    public function files(): HasMany
    {
        return $this->hasMany(BookingImportFile::class);
    }

    public function canUseMailTextFor(BookingImportFile $file): bool
    {
        // Older drafts used this name for a rendered message, but an attachment can share it.
        return $this->source === 'mail' && $this->status === 'review' && filled($this->source_text)
            && $file->booking_import_id === $this->id && $file->mime_type === 'application/pdf'
            && $file->name === 'Weitergeleitete E-Mail.pdf'
            && $this->files->where('mime_type', 'application/pdf')->count() === 1;
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function mail(): BelongsTo
    {
        return $this->belongsTo(ImportedMail::class, 'imported_mail_id');
    }

    public function scopeForUser(Builder $query, User $user): Builder
    {
        return $query->where('user_id', $user->id)->where(fn (Builder $q) => $q
            ->where('source', 'mail')->orWhereHas('trip', fn (Builder $trip) => $trip->editableBy($user)));
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'processing' => 'Wird gelesen',
            'review' => $this->source === 'mail' && ! $this->trip_id ? 'Reise auswählen' : 'Zur Prüfung',
            'failed' => 'Auswertung fehlgeschlagen',
            'confirmed' => 'Übernommen',
            'discarded' => 'Verworfen',
            default => 'In Prüfung',
        };
    }
}

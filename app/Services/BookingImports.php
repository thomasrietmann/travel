<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\BookingImport;
use App\Models\BookingImportFile;
use App\Models\Document;
use App\Models\ImportedMail;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class BookingImports
{
    public function __construct(
        private readonly DocumentStorage $storage,
        private readonly ProcessLock $lock,
        private readonly MailTripMatcher $trips,
    ) {}

    public function stageUpload(User $user, Trip $trip, UploadedFile $file): BookingImport
    {
        $key = hash('sha256', $user->id.'|'.$trip->id.'|'.$this->storage->checksum($file->getRealPath()));

        return $this->lock->run('booking-upload-'.$key, function () use ($key, $user, $trip, $file) {
            $existing = BookingImport::where('upload_key', $key)->first();
            if ($existing) {
                return $existing;
            }

            return $this->storage->transaction(function () use ($key, $user, $trip, $file) {
                $draft = BookingImport::create([
                    'user_id' => $user->id, 'trip_id' => $trip->id, 'source' => 'web', 'status' => 'processing',
                    'title' => Str::limit($file->getClientOriginalName(), 230, ''), 'upload_key' => $key,
                ]);
                $this->addFile($draft, $draft->title, $file->getMimeType(), $file->get());

                return $draft;
            });
        });
    }

    public function readWeb(BookingImport $draft): void
    {
        $this->lock->run('booking-read-'.$draft->id, function () use ($draft) {
            $draft->refresh();
            if ($draft->source !== 'web' || ! in_array($draft->status, ['processing', 'failed'], true)) {
                return;
            }
            $draft->update(['status' => 'processing']);
            try {
                $source = $draft->files()->firstOrFail();
                $path = $this->storage->locateVerified($source->file_path, $source->content_hash);
                if (! $path) {
                    throw new RuntimeException('Beleg fehlt.');
                }
                $file = new UploadedFile($path, $source->name, $source->mime_type, null, true);
                $data = app(BookingAiExtractor::class)->extract($draft->trip, $file);
                BookingImport::whereKey($draft->id)->where('status', 'processing')->update(['extracted' => json_encode($data, JSON_THROW_ON_ERROR), 'status' => 'review']);
            } catch (Throwable $error) {
                BookingImport::whereKey($draft->id)->where('status', 'processing')->update(['status' => 'failed']);
                report_if(! $error instanceof RuntimeException, $error);
            }
            $draft->refresh();
        });
    }

    public function mail(User $user, ImportedMail $mail, array $message, array $data, ?string $deliveryKey = null): BookingImport
    {
        return $this->storage->transaction(function () use ($user, $mail, $message, $data, $deliveryKey) {
            $draft = BookingImport::create([
                'user_id' => $user->id,
                'imported_mail_id' => $mail->id, 'source' => 'mail', 'status' => 'review',
                'upload_key' => $deliveryKey,
                'title' => $mail->subject ?: 'Weitergeleitete E-Mail', 'source_text' => Str::limit($message['body'], 12000, ''), 'extracted' => $data,
            ]);
            foreach ($message['attachments'] as $attachment) {
                $this->addFile($draft, $attachment['filename'], $attachment['mime_type'], $attachment['contents']);
            }
            if (! collect($message['attachments'])->contains('mime_type', 'application/pdf')) {
                $this->addFile($draft, 'Weitergeleitete E-Mail.pdf', 'application/pdf', app(MailPdfRenderer::class)->render($mail->subject ?? '', $message['body']));
            }
            $confirmed = $this->autoConfirmMail($user, $draft, $data);
            if ($confirmed !== null) {
                return $confirmed;
            }

            $candidates = $this->trips->candidateTrips($user, $data);
            if ($candidates->count() === 1) {
                $draft->update(['trip_id' => $candidates->first()->id]);
            }
            $mail->update(['status' => 'review', 'trip_id' => $draft->trip_id, 'notes' => null, 'processed_at' => now()]);

            return $draft;
        });
    }

    private function autoConfirmMail(User $user, BookingImport $draft, array $data): ?BookingImport
    {
        $fields = BookingData::forReview($data);
        if (($data['create_booking'] ?? null) !== true
            || ($fields['deposit_amount'] !== null && $fields['payment_status'] !== 'partially_paid')
            || Validator::make($fields, BookingData::rules())->fails()) {
            return null;
        }
        $choice = $this->trips->automaticChoice($user, $data, lock: true);
        if ($choice === null) {
            return null;
        }

        try {
            return $this->storeConfirmation($user, $draft, $choice + $fields + ['mode' => 'new'], automatic: true);
        } catch (ValidationException $error) {
            // A duplicate or a trip that is no longer editable needs the traveller's decision.
            if (array_intersect(['trip_choice', 'separate_booking'], array_keys($error->errors()))) {
                return null;
            }

            throw $error;
        }
    }

    public function verifiedFilePaths(BookingImport $draft): Collection
    {
        return $draft->files->whereNotNull('file_path')->mapWithKeys(fn (BookingImportFile $file) => [
            $file->id => $this->storage->locateVerified($file->file_path, $file->content_hash),
        ])->filter();
    }

    public function matchingBookings(Trip $trip, BookingImport $draft, ?Collection $verifiedPaths = null): Collection
    {
        $data = BookingData::forReview($draft->extracted ?? []);
        $hashes = $draft->files->pluck('content_hash');
        $previous = BookingImport::where('trip_id', $trip->id)->where('status', 'confirmed')->whereNotNull('booking_id')
            ->whereHas('files', fn ($q) => $q->whereIn('content_hash', $hashes))->pluck('booking_id');
        // Older manually uploaded documents have no stored hash. Only read their bytes when the sizes match.
        $sizes = [];
        foreach ($verifiedPaths ?? $this->verifiedFilePaths($draft) as $path) {
            $sizes[filesize($path)] = true;
        }
        foreach ($trip->documents()->whereNotNull('booking_id')->whereNotIn('booking_id', $previous)->get(['booking_id', 'file_path']) as $document) {
            $path = $this->storage->locate($document->file_path);
            if ($path && isset($sizes[filesize($path)]) && $hashes->containsStrict($this->storage->checksum($path))) {
                $previous->push($document->booking_id);
            }
        }

        return $trip->bookings->sortBy('title')->filter(function (Booking $booking) use ($data, $previous) {
            return $previous->contains($booking->id)
                || ($data['booking_reference'] && strcasecmp($data['booking_reference'], (string) $booking->booking_reference) === 0)
                || ($data['provider'] && strcasecmp($data['provider'], (string) $booking->provider) === 0
                    && $data['start_date'] && $data['start_date'] === $booking->start_date?->toDateString());
        })->values();
    }

    public function confirm(User $user, BookingImport $draft, array $values): BookingImport
    {
        $result = $this->storeConfirmation($user, $draft, $values);
        if ($result->wasChanged('status') && in_array($values['mode'], ['new', 'update'], true)) {
            try {
                app(TripSummaryGenerator::class)->regenerate($result->trip);
            } catch (Throwable) {
                // The confirmed import is already committed.
            }
        }

        return $result;
    }

    private function storeConfirmation(User $user, BookingImport $draft, array $values, bool $automatic = false): BookingImport
    {
        return $this->storage->transaction(function () use ($user, $draft, $values, $automatic) {
            $draft = BookingImport::forUser($user)->lockForUpdate()->findOrFail($draft->id);
            if ($draft->status === 'confirmed') {
                return $draft;
            }
            abort_unless(in_array($draft->status, ['review', 'failed'], true), 409);
            $data = $draft->extracted ?? [];
            if ($draft->source === 'mail' && $values['trip_choice'] === 'new') {
                $trip = $user->trips()->create([
                    'title' => $values['new_trip_title'], 'type' => $values['new_trip_type'], 'status' => 'planned',
                    'destination' => $values['new_trip_destination'] ?? null,
                    'start_date' => $values['new_trip_start'] ?? null, 'end_date' => $values['new_trip_end'] ?? null,
                ]);
            } else {
                $id = $draft->source === 'web' ? $draft->trip_id : $values['trip_choice'];
                $trip = Trip::query()->editableBy($user)->lockForUpdate()->find($id);
                if (! $trip) {
                    throw ValidationException::withMessages(['trip_choice' => 'Diese Reise steht für die Übernahme nicht mehr zur Verfügung. Bitte wähle eine Reise.']);
                }
            }
            $booking = null;
            $mode = $values['mode'];
            if (in_array($mode, ['attach', 'update'], true)) {
                $booking = $trip->bookings()->lockForUpdate()->find($values['target_id']);
                if (! $booking) {
                    throw ValidationException::withMessages(['target_id' => 'Diese Buchung steht in der gewählten Reise nicht mehr zur Verfügung. Bitte prüfe die Auswahl.']);
                }
                if (! hash_equals($booking->reviewFingerprint(), (string) $values['target_version'])) {
                    throw ValidationException::withMessages(['target_id' => 'Die Buchung wurde inzwischen geändert. Lade die Vorschau neu und vergleiche die Angaben.']);
                }
            }
            $this->restoreUploadedOriginals($draft, $values['original_files'] ?? []);
            if ($mode === 'new' && empty($values['separate_booking']) && $this->matchingBookings($trip, $draft)->isNotEmpty()) {
                throw ValidationException::withMessages(['separate_booking' => 'Es gibt eine passende Buchung. Bitte vergleiche sie oder bestätige ausdrücklich eine weitere Buchung.']);
            }
            $fields = Arr::only($values, array_keys(BookingData::rules()));
            if ($mode === 'new') {
                $booking = $trip->bookings()->create($fields);
            } elseif ($mode === 'update') {
                $booking->updateWithItinerary($fields);
            }
            $attached = $this->confirmFiles($draft, $trip, $booking, (int) ($values['mail_text_for_file'] ?? 0));
            if ($booking && ($automatic || ! empty($values['apply_segments'])) && in_array($mode, ['new', 'update'], true)) {
                app(BookingFlightImporter::class)->remember($booking, $data, $attached, apply: ! $automatic);
            }
            $draft->update(['trip_id' => $trip->id, 'booking_id' => $booking?->id, 'status' => 'confirmed', 'source_text' => null, 'extracted' => null]);
            $draft->mail?->update(['trip_id' => $trip->id, 'status' => 'imported', 'notes' => null, 'processed_at' => now()]);

            return $draft;
        });
    }

    public function discard(BookingImport $draft): void
    {
        $this->storage->transaction(function () use ($draft) {
            $draft = BookingImport::lockForUpdate()->findOrFail($draft->id);
            abort_if($draft->status === 'confirmed', 409);
            foreach ($draft->files()->whereNotNull('file_path')->get() as $file) {
                $this->storage->scheduleDeletion($file->file_path);
                $file->update(['file_path' => null]);
            }
            $draft->update(['status' => 'discarded', 'source_text' => null, 'extracted' => null,
                'upload_key' => $draft->source === 'mail' ? $draft->upload_key : null]);
            $draft->mail?->update(['status' => 'discarded']);
        });
    }

    private function restoreUploadedOriginals(BookingImport $draft, array $uploads): void
    {
        foreach (array_filter($uploads) as $id => $upload) {
            $file = $draft->files->find($id);
            $contents = $upload->get();
            if (! $file || ! is_string($contents) || ! hash_equals($file->content_hash, hash('sha256', $contents))) {
                throw ValidationException::withMessages(['original_files' => 'Die ausgewählte Datei stimmt nicht mit dem gespeicherten Original überein. Bitte wähle die ursprüngliche Datei.']);
            }
            if (! $file->file_path || ! $this->storage->locateVerified($file->file_path, $file->content_hash)) {
                $file->update(['file_path' => $this->storeImportFile($draft, $file->mime_type, $contents)]);
            }
        }
    }

    private function addFile(BookingImport $draft, string $name, string $mime, string $contents): BookingImportFile
    {
        return $draft->files()->create(['name' => Str::limit(basename($name), 235, ''),
            'file_path' => $this->storeImportFile($draft, $mime, $contents),
            'mime_type' => $mime, 'content_hash' => hash('sha256', $contents)]);
    }

    private function storeImportFile(BookingImport $draft, string $mime, string $contents): string
    {
        $extension = match ($mime) {
            'application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp',
            default => throw new RuntimeException('Nicht unterstützter Belegtyp.'),
        };
        $path = 'documents/imports/'.$draft->id.'/'.Str::random(40).'.'.$extension;
        $this->storage->writePrivate($path, $contents);

        return $path;
    }

    private function confirmFiles(BookingImport $draft, Trip $trip, ?Booking $booking, int $mailTextForFile): Collection
    {
        $known = [];
        foreach ($booking?->documents ?? [] as $document) {
            $path = $this->storage->locate($document->file_path);
            if ($path) {
                $known[$this->storage->checksum($path)] = true;
            }
        }
        $attached = collect();
        $data = $draft->extracted ?? [];
        foreach ($draft->files as $file) {
            $location = $file->file_path ? $this->storage->locateVerified($file->file_path, $file->content_hash) : null;
            $title = $draft->files->count() === 1 ? (Str::limit(BookingData::clean($data['document_title'] ?? ''), 250, '') ?: $file->name) : $file->name;
            $type = in_array($data['document_type'] ?? '', Document::TYPES, true) ? $data['document_type'] : 'confirmation';
            if (! $location && $mailTextForFile === $file->id && $draft->canUseMailTextFor($file)) {
                // Keep the original name and digest. The traveller explicitly chose a different document.
                $file->update(['file_path' => null]);
                $title = 'Kopie des weitergeleiteten Mailtexts.pdf';
                $type = 'other';
                $file = $this->addFile($draft, $title, 'application/pdf', app(MailPdfRenderer::class)->render($draft->title, $draft->source_text));
                $location = $this->storage->locateVerified($file->file_path, $file->content_hash);
            }
            if (! $location) {
                throw ValidationException::withMessages(['files' => 'Für «'.$file->name.'» fehlt eine Datei mit der gespeicherten Prüfsumme. Bitte prüfe die Auswahl beim Originalbeleg.']);
            }
            if (isset($known[$file->content_hash])) {
                $this->storage->scheduleVerifiedDeletion($file->file_path, $file->content_hash);
            } else {
                $documentPath = $this->storage->retainVerified($file->file_path, $location, $file->content_hash);
                $attached->push($trip->documents()->create(['booking_id' => $booking?->id, 'file_path' => $documentPath,
                    'title' => $title, 'document_type' => $type]));
                $known[$file->content_hash] = true;
            }
            $file->update(['file_path' => null]);
        }

        return $attached;
    }
}

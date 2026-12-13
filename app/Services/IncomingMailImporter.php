<?php

namespace App\Services;

use App\Exceptions\AiBudgetExceeded;
use App\Exceptions\MailImportNotConfigured;
use App\Models\BookingImport;
use App\Models\ImportedMail;
use App\Models\User;
use Generator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class IncomingMailImporter
{
    private const FINAL_STATUSES = ['imported', 'review', 'discarded', 'duplicate'];

    public function __construct(
        private readonly MailAiExtractor $extractor,
        private readonly BookingImports $drafts,
        private readonly MailImportLogger $logger,
        private readonly ImapMailbox $mailbox,
        private readonly MailContentReader $reader,
        private readonly TrustedMailSender $senders,
        private readonly EmailIdentity $identities,
        private readonly ProcessLock $lock,
    ) {}

    public static function activationProblem(): ?string
    {
        $problems = [];
        if (! config('mail_import.enabled')) {
            $problems[] = 'Der Mailimport ist deaktiviert (MAIL_IMPORT_ENABLED).';
        }
        $mode = config('mail_import.auth_mode', 'authserv');
        if ($mode === 'authserv') {
            if (! config('mail_import.authentication_results_trusted')) {
                $problems[] = 'Die Absenderprüfung ist noch nicht freigegeben (MAIL_IMPORT_AUTH_RESULTS_TRUSTED).';
            }
            if (! config('mail_import.trusted_authserv_ids')) {
                $problems[] = 'In MAIL_IMPORT_AUTHSERV_IDS fehlt die bestätigte Kennung des empfangenden Mailservers.';
            }
        } elseif ($mode === 'dkim') {
            $problem = DkimMailVerifier::configurationProblem();
            if ($problem !== null) {
                $problems[] = $problem;
            }
        } elseif ($mode !== 'verified_sender') {
            $problems[] = 'MAIL_IMPORT_AUTH_MODE muss authserv, dkim oder verified_sender sein.';
        }

        return $problems === [] ? null : implode(' ', $problems);
    }

    public function releaseForRetry(int $id, ?User $owner = null): bool
    {
        return $this->lock->run('mail-import-service', function () use ($id, $owner): bool {
            $mail = ImportedMail::query()
                ->when($owner, fn ($query) => $query->where('user_id', $owner->id))
                ->findOrFail($id);
            $allowed = $owner ? ['failed'] : ImportedMail::RETRYABLE_STATUSES;
            if (! in_array($mail->status, $allowed, true)) {
                return false;
            }

            return $mail->update(['status' => 'pending', 'attempts' => 0]);
        });
    }

    public function import(int $limit = 0): array
    {
        $problem = self::activationProblem();
        if ($problem !== null) {
            throw new MailImportNotConfigured($problem);
        }

        return $this->lock->run('mail-import-service', function () use ($limit): array {
            $this->mailbox->open();
            $stats = ['imported' => 0, 'booked' => 0, 'ignored' => 0, 'failed' => 0, 'deferred' => 0];
            try {
                $uids = $this->mailbox->matchingUids();
                if ($uids === []) {
                    return $stats;
                }
                sort($uids, SORT_NUMERIC);
                $scanKey = $this->mailbox->scanKey();
                $cursor = Cache::get($scanKey);
                $through = end($uids);
                if ($cursor !== null) {
                    // Finish the previous batch even if new messages arrive on every run.
                    $remaining = array_filter($uids, fn ($uid) => $uid > $cursor['after'] && $uid <= $cursor['through']);
                    if ($remaining !== []) {
                        $uids = $remaining;
                        $through = $cursor['through'];
                    }
                }
                $workLimit = max(1, min(10, $limit ?: config('mail_import.max_messages', 10)));
                $attempted = 0;
                foreach ($this->recordsForScan(array_slice($uids, 0, 1000)) as $uid => $record) {
                    try {
                        $result = $this->importMessage($uid, $record);
                    } catch (Throwable $exception) {
                        $this->logger->error('Mail konnte nicht verarbeitet werden.', ['message_uid' => $uid, 'exception_class' => $exception::class]);
                        $result = 'failed';
                    }
                    if ($result === 'booked') {
                        $stats['booked']++;
                    }
                    $stats[match ($result) {
                        'booked' => 'imported',
                        'duplicate' => 'ignored',
                        'budget_wait' => 'deferred',
                        default => $result,
                    }]++;
                    if (! in_array($result, ['ignored', 'deferred'], true)) {
                        $attempted++;
                    }
                    if ($attempted >= $workLimit) {
                        break;
                    }
                }
                if ($uid < end($uids)) {
                    Cache::put($scanKey, ['after' => $uid, 'through' => $through], now()->addWeek());
                } elseif ($cursor !== null) {
                    Cache::forget($scanKey);
                }
            } finally {
                $this->mailbox->close();
            }

            return $stats;
        });
    }

    /** @return Generator<int, ImportedMail> */
    private function recordsForScan(array $uids): Generator
    {
        foreach (array_chunk($uids, 100) as $chunk) {
            $keys = [];
            foreach ($chunk as $uid) {
                $keys[$uid] = $this->mailbox->key($uid);
            }
            $records = ImportedMail::whereIn('message_id', array_values($keys))->get()->keyBy('message_id');
            foreach ($keys as $uid => $key) {
                yield $uid => $records->get($key) ?? new ImportedMail(['message_id' => $key]);
            }
        }
    }

    private function importMessage(int $uid, ImportedMail $record): string
    {
        if (in_array($record->status, self::FINAL_STATUSES, true)) {
            $this->mailbox->markSeen($uid);

            return 'ignored';
        }
        if ($record->status === 'budget_wait' && $record->updated_at->isToday()) {
            return 'deferred';
        }
        if ($record->attempts >= 3 || (in_array($record->status, ['failed', 'blocked', 'processing'], true) && $record->updated_at?->gt(now()->subMinutes(15)))) {
            return 'deferred';
        }
        // Header reads and sender verification may also fail or be interrupted.
        $record->fill(['attempts' => (int) $record->attempts + 1, 'status' => 'processing',
            'notes' => 'Mail wird verarbeitet.', 'processed_at' => null])->save();
        try {
            $result = $this->processMessage($uid, $record);
        } catch (AiBudgetExceeded) {
            $record->update(['attempts' => $record->attempts - 1, 'status' => 'budget_wait',
                'notes' => 'Tageslimit erreicht. Erneuter Abruf ab dem nächsten Tag.']);

            return 'budget_wait';
        } catch (Throwable $exception) {
            // A lost commit acknowledgement must never turn committed data into a retry.
            $status = $record->fresh()?->status;
            if (in_array($status, self::FINAL_STATUSES, true)) {
                return match ($status) {
                    'duplicate' => 'duplicate',
                    'imported' => 'booked',
                    default => 'imported',
                };
            }
            $record->update(['status' => 'failed', 'notes' => 'Verarbeitung fehlgeschlagen; Wiederholung möglich.', 'processed_at' => now()]);
            $this->logger->error('Mailverarbeitung fehlgeschlagen.', ['imported_mail_id' => $record->id, 'exception_class' => $exception::class]);

            return 'failed';
        }
        if ($result !== 'failed') {
            $this->mailbox->markSeen($uid);
        }

        return $result;
    }

    private function processMessage(int $uid, ImportedMail $record): string
    {
        $headers = $this->mailbox->headers($uid);
        $raw = $this->mailbox->rawHeaders($uid);
        $size = (int) ($headers->Size ?? 0);
        $validSize = $size > 0 && $size <= MailContentReader::MAX_MAIL_BYTES;
        $mode = config('mail_import.auth_mode', 'authserv');
        $user = null;
        $readBody = null;
        if ($validSize && $mode === 'dkim') {
            $from = $this->senders->fromAddress($headers, $raw);
            $user = $from ? $this->identities->verifiedUser($from) : null;
            if ($user) {
                $readBody = fn () => $this->mailbox->body($uid, '');
            }
        }
        $sender = $this->senders->address($headers, $raw, $readBody);
        $user = $sender ? ($user ?? $this->identities->verifiedUser($sender)) : null;
        $subject = mb_scrub(mb_decode_mimeheader((string) ($headers->subject ?? '')), 'UTF-8');
        $record->fill(['sender_email' => $sender, 'subject' => Str::limit($subject, 230, ''), 'user_id' => $user?->id]);
        if (! $user) {
            $reason = $mode === 'verified_sender'
                ? 'Die Von-Adresse muss genau einem bestätigten Reisekonto zugeordnet sein.'
                : 'Absenderauthentifizierung oder Adressbestätigung fehlt.';
            $record->update(['status' => 'blocked', 'notes' => $reason]);
            if ($mode === 'verified_sender') {
                $this->logger->info($reason, ['imported_mail_id' => $record->id]);
            } elseif ($mode === 'dkim') {
                $this->logger->info('Mail zurückgehalten. DKIM-Signatur, signierten Empfänger und bestätigte Absenderadresse prüfen.', ['imported_mail_id' => $record->id]);
            }

            // Leave unread so ownership/configuration can be corrected without losing mail.
            return 'failed';
        }
        $record->save();
        $messageId = $this->messageId($raw);
        // Old releases keyed completed imports directly by the sender's Message-ID.
        if ($messageId !== null && ImportedMail::where('message_id', $messageId)
            ->where('sender_email', $sender)->where('user_id', $user->id)->where('status', 'imported')->exists()) {
            return $this->recordDuplicate($record);
        }
        if (! $validSize) {
            throw new RuntimeException('Mailgrösse ist ungültig.');
        }
        $mail = $this->reader->read($uid);
        if (trim($subject) === '' && trim($mail['body']) === '' && $mail['attachments'] === []) {
            throw new RuntimeException('Die E-Mail enthält keinen auswertbaren Inhalt.');
        }
        $key = null;
        if ($messageId !== null && preg_match('/^<[^<>\s@]+@[^<>\s@]+>$/D', $messageId)) {
            // A sender can reuse a Message-ID for a correction. Compare all imported content, too.
            $files = [];
            foreach ($mail['attachments'] as $file) {
                $files[] = [$file['filename'], $file['mime_type'], hash('sha256', $file['contents'])];
            }
            $key = hash('sha256', serialize(['mail-v1', $user->id, $sender, $messageId, $subject, hash('sha256', $mail['body']), $files]));
            if (BookingImport::where('upload_key', $key)->exists()) {
                return $this->recordDuplicate($record);
            }
        }
        $data = $this->extractor->extract($user, $record->subject, $mail['body'], $mail['attachments']);
        $draft = $this->drafts->mail($user, $record, $mail, $data, $key);
        $booked = $draft->status === 'confirmed';
        $this->logger->info($booked ? 'Buchung mit Beleg erfasst.' : 'Mail zur Prüfung gespeichert.',
            ['imported_mail_id' => $record->id, 'user_id' => $user->id]);

        return $booked ? 'booked' : 'imported';
    }

    private function messageId(string $headers): ?string
    {
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $headers);
        if (preg_match_all('/^Message-ID:([^\r\n]*)/mi', $unfolded, $matches) !== 1) {
            return null;
        }
        $id = trim($matches[1][0]);

        // Historical releases stored the header verbatim, including non-standard provider IDs.
        return preg_match('/^[\x20-\x7e]{1,998}$/D', $id) && ! str_starts_with($id, 'imap:') ? $id : null;
    }

    private function recordDuplicate(ImportedMail $record): string
    {
        $record->update(['status' => 'duplicate', 'notes' => 'Bereits zugestellte E-Mail.', 'processed_at' => now()]);

        return 'duplicate';
    }
}

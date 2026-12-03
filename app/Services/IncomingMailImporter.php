<?php

namespace App\Services;

use App\Exceptions\MailImportNotConfigured;
use App\Models\ImportedMail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class IncomingMailImporter
{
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
        } else {
            $problems[] = 'MAIL_IMPORT_AUTH_MODE muss authserv oder dkim sein.';
        }

        return $problems === [] ? null : implode(' ', $problems);
    }

    public function import(int $limit = 0): array
    {
        $problem = self::activationProblem();
        if ($problem !== null) {
            throw new MailImportNotConfigured($problem);
        }

        return $this->lock->run('mail-import-service', function () use ($limit): array {
            $this->mailbox->open();
            $stats = ['imported' => 0, 'ignored' => 0, 'failed' => 0, 'deferred' => 0];
            try {
                foreach ($this->mailbox->messages(1000) as $uid) {
                    try {
                        $stats[$this->importMessage((int) $uid)]++;
                    } catch (Throwable $exception) {
                        $this->logger->error('Mail konnte nicht verarbeitet werden.', ['message_uid' => $uid, 'exception_class' => $exception::class]);
                        $stats['failed']++;
                    }
                    if (max(1, min(10, $limit ?: config('mail_import.max_messages', 10))) <= $stats['imported'] + $stats['failed']) {
                        break;
                    }
                }
            } finally {
                $this->mailbox->close();
            }

            return $stats;
        });
    }

    private function importMessage(int $uid): string
    {
        $key = $this->mailbox->key($uid);
        $existing = ImportedMail::query()->where('message_id', $key)->first();
        if (in_array($existing?->status, ['imported', 'review', 'discarded'], true)) {
            $this->mailbox->markSeen($uid);

            return 'ignored';
        }
        if ($existing && ($existing->attempts >= 3 || (in_array($existing->status, ['failed', 'blocked'], true) && $existing->updated_at->gt(now()->subMinutes(15))))) {
            return 'deferred';
        }
        $headers = $this->mailbox->headers($uid);
        $raw = $this->mailbox->rawHeaders($uid);
        $size = (int) ($headers->Size ?? 0);
        $validSize = $size > 0 && $size <= MailContentReader::MAX_MAIL_BYTES;
        $user = null;
        $readBody = null;
        if ($validSize && config('mail_import.auth_mode') === 'dkim') {
            $from = $this->senders->fromAddress($headers, $raw);
            $user = $from ? $this->identities->verifiedUser($from) : null;
            if ($user) {
                $readBody = fn () => $this->mailbox->body($uid, '');
            }
        }
        $sender = $this->senders->address($headers, $raw, $readBody);
        $user = $sender ? ($user ?? $this->identities->verifiedUser($sender)) : null;
        // Preserve deduplication of messages already committed by the previous release.
        if (! $existing && $sender !== null && preg_match('/^Message-ID:\s*(.+)$/mi', $raw, $match)
            && ImportedMail::query()->where('message_id', trim($match[1]))->where('sender_email', $sender)->where('status', 'imported')->exists()) {
            $this->mailbox->markSeen($uid);

            return 'ignored';
        }
        $subject = Str::limit(mb_decode_mimeheader((string) ($headers->subject ?? '')), 230, '');
        $record = $existing ?? new ImportedMail(['message_id' => $key]);
        // A repeated rejection must also start a new retry interval when all fields are unchanged.
        $record->fill([
            'sender_email' => $sender ?? '', 'subject' => $subject, 'user_id' => $user?->id,
            'status' => $user ? 'processing' : 'blocked',
            'notes' => $user ? 'Mail wird verarbeitet.' : 'Absenderauthentifizierung oder Adressbestätigung fehlt.',
        ])->updateTimestamps()->save();
        if (! $user) {
            if (config('mail_import.auth_mode') === 'dkim') {
                $this->logger->info('Mail zurückgehalten. DKIM-Signatur, signierten Empfänger und bestätigte Absenderadresse prüfen.', ['imported_mail_id' => $record->id]);
            }

            // Leave unread so ownership/configuration can be corrected without losing mail.
            return 'failed';
        }
        $record->increment('attempts');
        try {
            if (! $validSize) {
                throw new RuntimeException('Mailgrösse ist ungültig.');
            }
            $mail = $this->reader->read($uid);
            $data = $this->extractor->extract($user, $subject, $mail['body'], $mail['attachments']);
            $this->drafts->mail($user, $record, $mail, $data);
        } catch (Throwable $exception) {
            // A lost commit acknowledgement must never turn committed data into a retry.
            if (in_array($record->fresh()?->status, ['imported', 'review', 'discarded'], true)) {
                return 'imported';
            }
            $record->update(['status' => 'failed', 'notes' => 'Verarbeitung fehlgeschlagen; Wiederholung möglich.', 'processed_at' => now()]);
            $this->logger->error('Mailverarbeitung fehlgeschlagen.', ['imported_mail_id' => $record->id, 'exception_class' => $exception::class]);

            return 'failed';
        }
        // These operations must never turn a committed import into a retryable failure.
        $this->logger->info('Mail zur Prüfung gespeichert.', ['imported_mail_id' => $record->id, 'user_id' => $user->id]);
        $this->mailbox->markSeen($uid);

        return 'imported';
    }
}

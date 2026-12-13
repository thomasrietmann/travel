<?php

namespace Tests\Feature;

use App\Models\ImportedMail;
use App\Models\User;
use App\Services\ImapMailbox;
use App\Services\IncomingMailImporter;
use App\Services\MailAiExtractor;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMailbox;
use Tests\TestCase;

class VerifiedSenderMailImportTest extends TestCase
{
    private FakeMailbox $mailbox;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'mail_import.enabled' => true,
            'mail_import.auth_mode' => 'verified_sender',
            'mail_import.authentication_results_trusted' => false,
            'mail_import.trusted_authserv_ids' => [],
        ]);
        $this->mailbox = new FakeMailbox;
        $this->mailbox->auth = '';
        $this->app->instance(ImapMailbox::class, $this->mailbox);
    }

    public static function verifiedAddresses(): array
    {
        return ['primary address' => [false], 'additional address' => [true]];
    }

    #[DataProvider('verifiedAddresses')]
    public function test_verified_address_receives_one_private_draft_without_mail_server_authentication(bool $useAlias): void
    {
        $owner = User::factory()->create(['email' => $useAlias ? 'login@example.test' : $this->mailbox->sender]);
        if ($useAlias) {
            $owner->emailAliases()->create(['email' => $this->mailbox->sender])->forceFill(['verified_at' => now()])->save();
        }
        $this->mock(MailAiExtractor::class)->shouldReceive('extract')->once()->andReturn(['title' => 'Ticket']);

        $this->artisan('mail:import', ['--limit' => 1])->assertSuccessful();
        $this->assertDatabaseHas('booking_imports', ['user_id' => $owner->id, 'source' => 'mail', 'status' => 'review']);
        $this->assertDatabaseHas('imported_mails', ['user_id' => $owner->id, 'sender_email' => $this->mailbox->sender, 'status' => 'review']);
        $this->assertDatabaseCount('booking_import_files', 1);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertSame(1, $this->mailbox->seen);
    }

    public function test_unknown_address_cannot_receive_a_draft(): void
    {
        $this->assertMailIsBlocked();
    }

    public function test_retry_after_mode_change_imports_a_previously_blocked_message_once(): void
    {
        $owner = User::factory()->create(['email' => $this->mailbox->sender]);
        $this->mock(MailAiExtractor::class)->shouldReceive('extract')->once()->andReturn(['title' => 'Ticket']);
        config(['mail_import.auth_mode' => 'dkim']);
        $this->artisan('mail:import', ['--limit' => 1])->assertFailed();
        $mail = ImportedMail::sole();
        $this->assertSame('blocked', $mail->status);

        config(['mail_import.auth_mode' => 'verified_sender']);
        $this->artisan('mail:retry', ['id' => $mail->id])->assertSuccessful();
        $this->artisan('mail:import', ['--limit' => 1])->assertSuccessful();
        $this->assertSame(1, app(IncomingMailImporter::class)->import(1)['ignored']);
        $this->assertDatabaseCount('booking_imports', 1);
        $this->assertDatabaseHas('booking_imports', ['imported_mail_id' => $mail->id, 'user_id' => $owner->id, 'status' => 'review']);
    }

    public function test_sender_check_requires_a_verified_from_address_even_with_a_known_reply_to(): void
    {
        if (! function_exists('imap_rfc822_parse_headers')) {
            $this->markTestSkipped('IMAP-Erweiterung fehlt.');
        }
        $owner = User::factory()->create(['email' => $this->mailbox->sender]);
        $this->mock(MailAiExtractor::class)->shouldNotReceive('extract');
        $path = tempnam(sys_get_temp_dir(), 'tripcontrol-sender-');
        try {
            file_put_contents($path, "From: {$owner->email}\r\nSubject: Ticket\r\n\r\nBuchung");
            $this->artisan('mail:check-sender', ['eml' => $path])->assertSuccessful();

            file_put_contents($path, "From: unknown@example.test\r\nReply-To: {$owner->email}\r\nSubject: Ticket\r\n\r\nBuchung");
            $this->artisan('mail:check-sender', ['eml' => $path])->assertFailed();
            $this->assertDatabaseCount('imported_mails', 0);
        } finally {
            unlink($path);
        }
    }

    public function test_unverified_primary_address_cannot_receive_a_draft(): void
    {
        User::factory()->create(['email' => $this->mailbox->sender, 'email_verified_at' => null]);
        $this->assertMailIsBlocked();
    }

    public function test_unverified_alias_cannot_receive_a_draft(): void
    {
        User::factory()->create()->emailAliases()->create(['email' => $this->mailbox->sender]);
        $this->assertMailIsBlocked();
    }

    public function test_address_shared_by_two_legacy_accounts_cannot_receive_a_draft(): void
    {
        User::factory()->create(['email' => $this->mailbox->sender]);
        User::factory()->create()->emailAliases()->create(['email' => $this->mailbox->sender])->forceFill(['verified_at' => now()])->save();
        $this->assertMailIsBlocked();
    }

    public function test_verified_admin_address_cannot_receive_a_draft(): void
    {
        User::factory()->create(['email' => $this->mailbox->sender, 'is_admin' => true]);
        $this->assertMailIsBlocked();
    }

    public function test_more_than_one_from_header_cannot_receive_a_draft(): void
    {
        User::factory()->create(['email' => $this->mailbox->sender]);
        $this->mailbox->raw = "From: {$this->mailbox->sender}\r\nFrom: second@example.test\r\n";
        $this->assertMailIsBlocked();
    }

    private function assertMailIsBlocked(): void
    {
        $this->mock(MailAiExtractor::class)->shouldNotReceive('extract');
        $this->assertSame(1, app(IncomingMailImporter::class)->import(1)['failed']);
        $this->assertDatabaseHas('imported_mails', ['status' => 'blocked', 'user_id' => null]);
        $this->assertDatabaseCount('booking_imports', 0);
        $this->assertSame(0, $this->mailbox->reads);
        $this->assertSame(0, $this->mailbox->seen);
    }
}

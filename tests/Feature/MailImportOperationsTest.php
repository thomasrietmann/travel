<?php

namespace Tests\Feature;

use App\Models\ImportedMail;
use App\Models\User;
use App\Services\ImapMailbox;
use App\Services\IncomingMailImporter;
use App\Services\MailAiExtractor;
use App\Services\ProcessLock;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\FakeMailbox;
use Tests\TestCase;

class MailImportOperationsTest extends TestCase
{
    public function test_local_imap_distinguishes_no_matches_from_invalid_search_criteria(): void
    {
        if (! function_exists('imap_open')) {
            $this->markTestSkipped('IMAP-Erweiterung fehlt.');
        }
        $path = tempnam(sys_get_temp_dir(), 'tripcontrol-mbox-');
        file_put_contents($path, "From test@example.test Mon Dec  7 12:00:00 2026\nFrom: test@example.test\nSubject: Ticket\n\nEine Testbuchung.\n\n");
        $mailbox = new ImapMailbox;
        try {
            // Use c-client's local mbox driver to test the native search without a server.
            $connection = imap_open($path, '', '', OP_READONLY);
            $this->assertNotFalse($connection);
            (new \ReflectionProperty($mailbox, 'connection'))->setValue($mailbox, $connection);
            config(['mail_import.imap.search' => 'ALL']);
            $this->assertCount(1, $mailbox->matchingUids());
            config(['mail_import.imap.search' => 'SUBJECT "unmatched"']);
            $this->assertSame([], $mailbox->matchingUids());
            config(['mail_import.imap.search' => 'INVALIDSEARCH']);
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('IMAP-Suche fehlgeschlagen');
            $mailbox->matchingUids();
        } finally {
            $mailbox->close();
            unlink($path);
        }
    }

    public function test_cron_reports_mailbox_errors_without_printing_server_details(): void
    {
        config(['mail_import.enabled' => true, 'mail_import.auth_mode' => 'authserv',
            'mail_import.authentication_results_trusted' => true, 'mail_import.trusted_authserv_ids' => ['mx.example.test']]);
        $mailbox = $this->mock(ImapMailbox::class);
        $mailbox->shouldReceive('open')->once();
        $mailbox->shouldReceive('matchingUids')->once()->andThrow(new \RuntimeException('private-server-details'));
        $mailbox->shouldReceive('close')->once();
        $this->assertSame(1, Artisan::call('mail:import'));
        $this->assertStringContainsString('Importprotokoll', Artisan::output());
        $this->assertStringNotContainsString('private-server-details', Artisan::output());
    }

    public function test_scan_continues_past_one_thousand_retained_messages_and_revisits_released_mail(): void
    {
        config(['mail_import.enabled' => true, 'mail_import.auth_mode' => 'authserv',
            'mail_import.authentication_results_trusted' => true, 'mail_import.trusted_authserv_ids' => ['mx.example.test']]);
        $mailbox = new FakeMailbox;
        $this->app->instance(ImapMailbox::class, $mailbox);
        User::factory()->create(['email' => $mailbox->sender]);
        $mailbox->uids = range(1001, 1);
        foreach (array_chunk(range(1, 1000), 100) as $chunk) {
            ImportedMail::insert(array_map(fn ($uid) => [
                'message_id' => $mailbox->key($uid), 'status' => 'failed', 'attempts' => 3, 'updated_at' => now(),
            ], $chunk));
        }
        $this->mock(MailAiExtractor::class)->shouldReceive('extract')->once()->andReturn(['title' => 'Ticket']);
        $importer = app(IncomingMailImporter::class);
        $lookups = 0;
        DB::listen(function (QueryExecuted $query) use (&$lookups) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'imported_mails')) {
                $lookups++;
            }
        });
        $this->assertSame(1000, $importer->import(1)['deferred']);
        $this->assertSame(0, $mailbox->reads);
        $this->assertLessThanOrEqual(10, $lookups);

        $mailbox->uids[] = 1002;
        $this->assertSame(1, $importer->import(1)['imported']);
        $this->assertDatabaseHas('imported_mails', ['message_id' => $mailbox->key(1001), 'status' => 'review']);

        $retained = ImportedMail::where('message_id', $mailbox->key(1))->firstOrFail();
        $this->assertTrue($importer->releaseForRetry($retained->id));
        $this->assertSame(1, $importer->import(1)['ignored']);
        $this->assertSame('duplicate', $retained->fresh()->status);
        $this->assertDatabaseMissing('imported_mails', ['message_id' => $mailbox->key(1002)]);
    }

    public function test_only_an_admin_can_release_a_blocked_message_and_only_once(): void
    {
        $mail = ImportedMail::create(['message_id' => 'imap:blocked', 'status' => 'blocked', 'attempts' => 3]);
        $pendingReview = ImportedMail::create(['message_id' => 'imap:review', 'status' => 'review', 'attempts' => 1]);
        $url = route('admin.mail-import.retry', $mail);
        $this->actingAs(User::factory()->create())->post($url)->assertForbidden();
        $this->assertSame('blocked', $mail->fresh()->status);
        $this->actingAs(User::factory()->create(['is_admin' => true]))->get(route('admin.mail-import.index'))
            ->assertOk()->assertSee($url)->assertDontSee(route('admin.mail-import.retry', $pendingReview));

        app(ProcessLock::class)->run('mail-import-service', function () use ($url, $mail) {
            $this->post($url)->assertSessionHas('error');
            $this->assertSame(3, $mail->fresh()->attempts);
        });
        $this->post($url)->assertRedirect(route('admin.mail-import.index'))->assertSessionHas('status');
        $this->assertDatabaseHas('imported_mails', ['id' => $mail->id, 'status' => 'pending', 'attempts' => 0]);
        $this->post($url)->assertSessionHas('error');
        $this->post(route('admin.mail-import.retry', $pendingReview))->assertSessionHas('error');
        $this->assertSame('review', $pendingReview->fresh()->status);
        Http::assertNothingSent();
    }
}

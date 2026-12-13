<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingImport;
use App\Models\BookingImportFile;
use App\Models\ImportedMail;
use App\Models\Trip;
use App\Models\User;
use App\Services\DocumentStorage;
use App\Services\MailPdfRenderer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MissingMailReceiptTest extends TestCase
{
    private Trip $trip;

    private BookingImport $draft;

    private BookingImportFile $missing;

    private string $original;

    protected function setUp(): void
    {
        parent::setUp();
        $this->trip = Trip::factory()->create(['start_date' => '2027-10-10', 'end_date' => '2027-10-19']);
        $mail = ImportedMail::create(['message_id' => 'imap:missing-file-test', 'user_id' => $this->trip->user_id,
            'subject' => 'Weitergeleitete Flugbestätigung', 'sender_email' => $this->trip->user->email, 'status' => 'review']);
        $this->draft = BookingImport::create([
            'user_id' => $this->trip->user_id, 'trip_id' => $this->trip->id, 'imported_mail_id' => $mail->id,
            'source' => 'mail', 'status' => 'review', 'title' => $mail->subject,
            'source_text' => 'Flug am 12. Oktober. Gesamtpreis CHF 200.',
            'extracted' => ['start_date' => '2027-10-12', 'document_title' => 'Flugbestätigung', 'document_type' => 'confirmation'],
        ]);
        // A real attachment and an app-generated mail PDF could have the same name in an older draft.
        $this->original = app(MailPdfRenderer::class)->render('Flugticket', 'Der eigenständige Originalanhang.');
        $this->missing = $this->draft->files()->create([
            'name' => 'Weitergeleitete E-Mail.pdf', 'file_path' => 'documents/imports/'.$this->draft->id.'/original.pdf',
            'mime_type' => 'application/pdf', 'content_hash' => hash('sha256', $this->original),
        ]);
        $this->actingAs($this->trip->user);
    }

    private function bookingValues(): array
    {
        return ['trip_choice' => (string) $this->trip->id, 'mode' => 'new', 'title' => 'Flug', 'category' => 'flight',
            'amount' => '200.00', 'currency' => 'CHF', 'payment_status' => 'paid', 'booking_status' => 'confirmed'];
    }

    public function test_only_an_explicit_choice_can_archive_the_saved_mail_text_as_a_separate_pdf(): void
    {
        $this->get(route('imports.show', $this->draft))->assertOk()
            ->assertDontSee(route('imports.file', [$this->draft, $this->missing]))
            ->assertSeeText('Gespeicherten Mailtext als PDF-Ersatzbeleg übernehmen')
            ->assertSee('name="original_files['.$this->missing->id.']" form="confirm-import"', false)
            ->assertSee('id="confirm-import"', false);
        $url = route('imports.confirm', $this->draft);
        $this->post($url, $this->bookingValues())->assertSessionHasErrors();
        $this->assertSame('review', $this->draft->refresh()->status);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);

        $values = $this->bookingValues() + ['mail_text_for_file' => (string) $this->missing->id];
        $this->post($url, $values)->assertSessionHasNoErrors();
        $this->post($url, $values)->assertSessionHasNoErrors();

        $booking = Booking::sole();
        $this->assertSame($this->trip->id, $booking->trip_id);
        $this->assertSame($booking->id, $this->draft->refresh()->booking_id);
        $this->assertSame('confirmed', $this->draft->status);
        $this->assertSame('imported', $this->draft->mail->status);
        $document = $booking->documents()->sole();
        $this->assertSame('Kopie des weitergeleiteten Mailtexts.pdf', $document->title);
        $this->assertSame('other', $document->document_type);
        $bytes = Storage::disk('local')->get($document->file_path);
        $this->assertStringStartsWith('%PDF-', $bytes);
        $this->assertNotSame($this->original, $bytes);
        $this->assertSame('Weitergeleitete E-Mail.pdf', $this->missing->refresh()->name);
        $this->assertSame(hash('sha256', $this->original), $this->missing->content_hash);
        Storage::disk('public')->assertMissing($document->file_path);
        $this->get(route('documents.download', $document))->assertOk()->assertDownload();
        $this->assertDatabaseCount('documents', 1);
    }

    public function test_another_missing_attachment_cannot_be_replaced_by_the_mail_text(): void
    {
        $ticket = $this->draft->files()->create(['name' => 'Boardingpass.jpg', 'mime_type' => 'image/jpeg',
            'file_path' => 'documents/imports/'.$this->draft->id.'/ticket.jpg', 'content_hash' => hash('sha256', 'ticket')]);

        $url = route('imports.confirm', $this->draft);
        $originalPath = $this->missing->file_path;
        $this->partialMock(MailPdfRenderer::class)->shouldReceive('render')->once()
            ->with($this->draft->title, $this->draft->source_text)->passthru();
        $this->post($url, $this->bookingValues() + ['mail_text_for_file' => $this->missing->id])->assertSessionHasErrors();
        $this->assertSame('review', $this->draft->refresh()->status);
        $this->assertSame($originalPath, $this->missing->refresh()->file_path);
        $this->assertDatabaseCount('booking_import_files', 2);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);
        app(DocumentStorage::class)->cleanup();
        $this->assertSame([], Storage::disk('local')->allFiles());

        Storage::disk('local')->put($this->missing->file_path, $this->original);
        $this->post($url, $this->bookingValues() + ['mail_text_for_file' => $ticket->id])->assertSessionHasErrors();
        $this->assertSame('review', $this->draft->refresh()->status);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_a_reuploaded_original_must_match_the_hash_and_is_retrievable_after_confirmation(): void
    {
        $url = route('imports.confirm', $this->draft);
        $wrong = UploadedFile::fake()->createWithContent('Ticket.pdf', $this->original."\nAnderer Dateiinhalt");
        $this->post($url, $this->bookingValues() + ['original_files' => [$this->missing->id => $wrong]])->assertSessionHasErrors();
        $this->assertSame('review', $this->draft->refresh()->status);
        $this->assertDatabaseCount('documents', 0);

        $correct = UploadedFile::fake()->createWithContent('Ticket.pdf', $this->original);
        $values = $this->bookingValues() + ['original_files' => [$this->missing->id => $correct]];
        $this->post($url, $values)->assertSessionHasNoErrors();
        $document = Booking::sole()->documents()->sole();
        $this->assertSame($this->original, Storage::disk('local')->get($document->file_path));
        $this->assertSame('confirmation', $document->document_type);
        app(DocumentStorage::class)->cleanup();
        $this->get(route('documents.download', $document))->assertOk()->assertDownload();
    }

    public function test_another_trip_editor_cannot_supply_replacements_for_a_private_draft(): void
    {
        $editor = User::factory()->create();
        $this->trip->sharedUsers()->attach($editor, ['role' => 'editor']);
        $this->actingAs($editor)->get(route('imports.show', $this->draft))->assertNotFound();
        $url = route('imports.confirm', $this->draft);
        $this->post($url, $this->bookingValues() + ['mail_text_for_file' => $this->missing->id])->assertNotFound();
        $this->post($url, $this->bookingValues() + ['original_files' => [
            $this->missing->id => UploadedFile::fake()->createWithContent('Ticket.pdf', $this->original),
        ]])->assertNotFound();
        $this->assertSame('review', $this->draft->refresh()->status);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_restored_original_is_compared_with_existing_booking_documents(): void
    {
        $existing = Booking::factory()->for($this->trip)->create();
        $path = 'documents/'.$this->trip->id.'/ticket.pdf';
        Storage::disk('local')->put($path, $this->original);
        $existing->documents()->create(['trip_id' => $this->trip->id, 'title' => 'Ticket',
            'document_type' => 'ticket', 'file_path' => $path]);

        $this->post(route('imports.confirm', $this->draft), $this->bookingValues() + [
            'original_files' => [$this->missing->id => UploadedFile::fake()->createWithContent('Ticket.pdf', $this->original)],
        ])->assertSessionHasErrors('separate_booking');
        $this->get(route('imports.show', [$this->draft, 'trip_choice' => $this->trip->id]))
            ->assertOk()->assertSee('name="separate_booking"', false);
        $this->assertSame('review', $this->draft->refresh()->status);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('documents', 1);
    }
}

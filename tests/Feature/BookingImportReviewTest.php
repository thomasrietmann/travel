<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingImport;
use App\Models\Document;
use App\Models\ImportedMail;
use App\Models\Trip;
use App\Models\User;
use App\Services\BookingAiExtractor;
use App\Services\BookingImports;
use App\Services\DocumentStorage;
use App\Services\TripSummaryGenerator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class BookingImportReviewTest extends TestCase
{
    private function upload(Trip $trip, string $name = 'hotel.pdf')
    {
        $file = UploadedFile::fake()->createWithContent($name, "%PDF-1.4\nHotel 800 CHF");

        return $this->post(route('trips.bookings.import', $trip), ['booking_documents' => [$file]]);
    }

    private function values(array $overrides = []): array
    {
        return $overrides + ['mode' => 'new', 'title' => 'Hotel am Bahnhof', 'category' => 'hotel', 'amount' => '800.00',
            'currency' => 'CHF', 'payment_status' => 'partially_paid', 'deposit_amount' => '200.00', 'booking_status' => 'confirmed'];
    }

    public function test_web_draft_is_private_reusable_correctable_and_only_confirmed_once(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        $this->mock(TripSummaryGenerator::class)->shouldReceive('regenerate')->once();
        $this->mock(BookingAiExtractor::class)->shouldReceive('extract')->once()->andReturn([
            'title' => 'Hotel', 'amount' => 800, 'deposit_amount' => 200, 'source_excerpt' => 'Anzahlung 200 CHF',
        ]);
        $trip = Trip::factory()->create();
        $this->actingAs($trip->user);
        $this->upload($trip)->assertRedirect();
        $draft = BookingImport::sole();
        $this->upload($trip, 'derselbe-beleg.pdf')->assertRedirect(route('imports.show', $draft));
        $this->assertDatabaseCount('booking_imports', 1);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);
        $page = $this->get(route('imports.show', $draft))->assertOk()->assertSeeText('Anzahlung 200 CHF');
        $this->assertNull($page->viewData('fields')['currency']);
        $this->assertNull($page->viewData('fields')['start_date']);
        $source = $draft->files()->sole();
        Storage::disk('public')->assertMissing($source->file_path);
        $fileUrl = route('imports.file', [$draft, $source]);
        $this->get($fileUrl)->assertOk()->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $other = User::factory()->create();
        $trip->sharedUsers()->attach($other, ['role' => 'editor']);
        $this->actingAs($other)->get($fileUrl)->assertNotFound();
        $this->get(route('imports.show', $draft))->assertNotFound();
        $this->actingAs($trip->user)->post(route('imports.confirm', $draft), $this->values(['amount' => '']))->assertSessionHasErrors('amount');
        $this->assertDatabaseCount('bookings', 0);
        $this->post(route('imports.confirm', $draft), $this->values())->assertSessionHasNoErrors();
        $booking = Booking::sole();
        $this->assertSame(600.0, $booking->open_amount);
        $this->assertSame('Hotel am Bahnhof', $booking->title);
        $this->assertSame($source->file_path, $booking->documents()->sole()->file_path);
        $this->post(route('imports.confirm', $draft), [])->assertRedirect(route('trips.show', [$trip, 'liste' => 1]).'#booking-'.$booking->id);
        $this->assertDatabaseCount('documents', 1);
        $this->get($fileUrl)->assertNotFound();
    }

    public function test_matching_and_stale_bookings_require_an_explicit_decision(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        $this->mock(BookingAiExtractor::class)->shouldReceive('extract')->once()->andReturn([
            'booking_reference' => 'Q-123', 'amount' => 740.50, 'title' => 'Geändertes Hotel',
        ]);
        $trip = Trip::factory()->create();
        $booking = Booking::factory()->for($trip)->create(['booking_reference' => 'q-123', 'category' => 'hotel',
            'amount' => 800, 'currency' => 'CHF', 'start_date' => '2027-06-11', 'title' => 'Bisheriges Hotel']);
        $this->actingAs($trip->user);
        $this->upload($trip);
        $draft = BookingImport::sole();
        $this->get(route('imports.show', $draft))->assertOk()->assertSeeText('Bisheriges Hotel vergleichen');
        $this->post(route('imports.confirm', $draft), $this->values())->assertSessionHasErrors('separate_booking');
        $compare = route('imports.show', [$draft, 'target_id' => $booking->id]);
        $fields = $this->get($compare)->assertOk()->assertSeeText('Bisher 800.00')->viewData('fields');
        $this->assertSame('2027-06-11', $fields['start_date']);
        $this->assertSame('hotel', $fields['category']);
        $version = $booking->fresh()->reviewFingerprint();
        $booking->update(['amount' => 650.00]);
        $values = $this->values(['mode' => 'update', 'target_id' => $booking->id, 'target_version' => $version]);
        $this->from($compare)->post(route('imports.confirm', $draft), $values)->assertSessionHasErrors('target_id');
        $this->assertSame('650.00', $booking->fresh()->amount);
        $this->post(route('imports.confirm', $draft), ['mode' => 'attach', 'target_id' => $booking->id,
            'target_version' => $booking->fresh()->reviewFingerprint()])->assertSessionHasNoErrors();
        $this->assertDatabaseCount('bookings', 1);
        $this->assertSame('650.00', $booking->fresh()->amount);
        $this->assertSame(1, $booking->documents()->count());
    }

    public function test_all_uploads_stay_in_the_inbox_when_one_extraction_fails(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        $this->mock(BookingAiExtractor::class)->shouldReceive('extract')->twice()->andReturnUsing(function ($trip, $file) {
            $this->assertDatabaseCount('booking_imports', 2);
            $this->assertDatabaseCount('booking_import_files', 2);
            if ($file->getClientOriginalName() === 'hotel.pdf') {
                throw new RuntimeException('Vorübergehend nicht verfügbar.');
            }

            return ['title' => 'Ausflug'];
        });
        $trip = Trip::factory()->create();
        $this->actingAs($trip->user)->post(route('trips.bookings.import', $trip), ['booking_documents' => [
            UploadedFile::fake()->createWithContent('hotel.pdf', "%PDF-1.4\nHotel"),
            UploadedFile::fake()->createWithContent('ausflug.pdf', "%PDF-1.4\nAusflug"),
        ]])->assertRedirect(route('imports.index'));
        $this->get(route('imports.index'))->assertOk()->assertSeeText('Auswertung fehlgeschlagen')->assertSeeText('Zur Prüfung');
        $this->assertDatabaseHas('booking_imports', ['title' => 'hotel.pdf', 'status' => 'failed']);
        $this->assertDatabaseHas('booking_imports', ['title' => 'ausflug.pdf', 'status' => 'review']);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_older_manually_attached_file_matches_and_an_approved_update_reuses_its_bytes(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        $this->mock(TripSummaryGenerator::class)->shouldReceive('regenerate')->once();
        $this->mock(BookingAiExtractor::class)->shouldReceive('extract')->once()->andReturn(['amount' => 880]);
        $trip = Trip::factory()->create();
        $booking = Booking::factory()->for($trip)->create(['amount' => 800, 'booking_reference' => null]);
        $original = Document::factory()->for($trip)->for($booking)->create();
        Storage::disk('local')->put($original->file_path, "%PDF-1.4\nHotel 800 CHF");
        $this->actingAs($trip->user);
        $this->upload($trip);
        $draft = BookingImport::sole();
        $this->get(route('imports.show', $draft))->assertOk()->assertSeeText($booking->title.' vergleichen');
        $draftPath = $draft->files()->sole()->file_path;
        $this->post(route('imports.confirm', $draft), $this->values(['mode' => 'update', 'target_id' => $booking->id,
            'target_version' => $booking->fresh()->reviewFingerprint(), 'amount' => '880.00']))->assertSessionHasNoErrors();
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('documents', 1);
        $this->assertSame(680.0, $booking->fresh()->open_amount_chf);
        app(DocumentStorage::class)->cleanup();
        Storage::disk('local')->assertMissing($draftPath);
        Storage::disk('local')->assertExists($original->file_path);
    }

    public function test_mail_only_creates_a_new_trip_with_its_reviewed_dates_on_confirmation(): void
    {
        $user = User::factory()->create();
        $mail = ImportedMail::create(['user_id' => $user->id, 'message_id' => 'new-trip-test', 'sender_email' => $user->email, 'subject' => 'Reisebeleg', 'status' => 'processing']);
        app(BookingImports::class)->mail($user, $mail, ['body' => 'Neue Reise', 'attachments' => []],
            ['trip_start_date' => '2027-10-01', 'trip_end_date' => '2027-10-07', 'trip_title' => 'Vorschlag']);
        $draft = BookingImport::sole();
        $this->actingAs($user)->get(route('imports.show', [$draft, 'trip_choice' => 'new']))->assertOk()->assertSee('2027-10-07');
        $this->assertDatabaseCount('trips', 0);
        $values = ['trip_choice' => 'new', 'new_trip_title' => 'Herbstreise', 'new_trip_type' => 'roadtrip',
            'new_trip_start' => '2027-10-02', 'new_trip_end' => '2027-10-08', 'mode' => 'document'];
        $this->post(route('imports.confirm', $draft), ['new_trip_end' => '2027-10-01'] + $values)->assertSessionHasErrors('new_trip_end');
        $this->assertDatabaseCount('trips', 0);
        $this->post(route('imports.confirm', $draft), $values)->assertSessionHasNoErrors();
        $trip = Trip::sole();
        $this->assertSame('Herbstreise', $trip->title);
        $this->assertSame('2027-10-02', $trip->start_date->toDateString());
        $this->assertSame('2027-10-08', $trip->end_date->toDateString());
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_each_file_has_a_result_and_failed_files_can_be_retried_or_discarded(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        $ai = $this->mock(BookingAiExtractor::class);
        $ai->shouldReceive('extract')->once()->andThrow(new RuntimeException('temporary'));
        $trip = Trip::factory()->create();
        $this->actingAs($trip->user)->post(route('trips.bookings.import', $trip), ['booking_documents' => [
            UploadedFile::fake()->createWithContent('ticket.pdf', "%PDF-1.4\nTicket"),
            UploadedFile::fake()->createWithContent('falsch.txt', 'Textdatei'),
        ]])->assertRedirect(route('imports.index'));
        $this->get(route('imports.index'))->assertOk()->assertSeeText('ticket.pdf')->assertSeeText('falsch.txt')->assertSeeText('Datei abgelehnt.');
        $draft = BookingImport::sole();
        $path = $draft->files()->sole()->file_path;
        $this->assertSame('failed', $draft->status);
        $this->get(route('imports.show', $draft))->assertSeeText('Auswertung erneut versuchen');
        $ai->shouldReceive('extract')->once()->andReturn(['amount' => 0]);
        $this->post(route('imports.retry', $draft))->assertRedirect();
        $this->assertSame(0, $this->get(route('imports.show', $draft))->viewData('fields')['amount']);
        $this->delete(route('imports.discard', $draft))->assertRedirect();
        app(DocumentStorage::class)->cleanup();
        Storage::disk('local')->assertMissing($path);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);
        $this->post(route('imports.confirm', $draft), ['mode' => 'document'])->assertConflict();
    }

    public function test_overlapping_mail_trips_require_a_writable_destination_and_archive_without_a_booking(): void
    {
        $user = User::factory()->create();
        $dates = ['start_date' => '2027-06-01', 'end_date' => '2027-06-18'];
        $first = Trip::factory()->for($user)->create($dates);
        $second = Trip::factory()->create($dates);
        $second->sharedUsers()->attach($user, ['role' => 'editor']);
        $readOnly = Trip::factory()->create([...$dates, 'title' => 'Nur lesbare Testreise']);
        $readOnly->sharedUsers()->attach($user, ['role' => 'reader']);
        $mail = ImportedMail::create(['user_id' => $user->id, 'message_id' => 'test-mail', 'sender_email' => $user->email, 'subject' => 'Hotelbeleg', 'status' => 'processing']);
        app(BookingImports::class)->mail($user, $mail, ['body' => 'Originaler Mailtext', 'attachments' => []],
            ['trip_id' => $first->id, 'start_date' => '2027-06-04', 'amount' => 0]);
        $draft = BookingImport::sole();
        $this->assertNull($draft->trip_id);
        $page = $this->actingAs($user)->get(route('imports.show', $draft))->assertOk()->assertSeeText('Mehrere Reisen passen')
            ->assertSeeText('Originaler Mailtext')->assertDontSeeText($readOnly->title)->assertDontSee('data-import-review');
        $this->assertCount(2, $page->viewData('candidates'));
        $this->post(route('imports.confirm', $draft), ['mode' => 'document'])->assertSessionHasErrors('trip_choice');
        $this->post(route('imports.confirm', $draft), ['mode' => 'document', 'trip_choice' => (string) $readOnly->id])
            ->assertRedirect(route('imports.show', [$draft, 'trip_choice' => $readOnly->id]))->assertSessionHasErrors('trip_choice');
        $this->assertDatabaseCount('documents', 0);
        $this->post(route('imports.confirm', $draft), ['mode' => 'document', 'trip_choice' => (string) $second->id])
            ->assertRedirect(route('trips.show', [$second, 'liste' => 1]).'#documents');
        $this->assertDatabaseCount('bookings', 0);
        $this->assertNull($second->documents()->sole()->booking_id);
        $this->assertSame('imported', $mail->fresh()->status);
    }
}

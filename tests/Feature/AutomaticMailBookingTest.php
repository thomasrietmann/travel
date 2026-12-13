<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingImport;
use App\Models\ImportedMail;
use App\Models\Trip;
use App\Models\User;
use App\Services\ImapMailbox;
use App\Services\MailAiExtractor;
use App\Services\MailPdfRenderer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeMailbox;
use Tests\TestCase;

class AutomaticMailBookingTest extends TestCase
{
    private FakeMailbox $mailbox;

    private User $sender;

    protected function setUp(): void
    {
        parent::setUp();
        config(['mail_import.enabled' => true, 'mail_import.auth_mode' => 'verified_sender']);
        $this->mailbox = new FakeMailbox;
        $this->mailbox->auth = '';
        $this->mailbox->contents = app(MailPdfRenderer::class)->render('Hotelrechnung', 'Hotel Luzern, 17.–19. Mai 2027, CHF 240 bezahlt.');
        $this->app->instance(ImapMailbox::class, $this->mailbox);
        $this->sender = User::factory()->create(['email' => $this->mailbox->sender]);
    }

    private function importReceipt(array $changes = []): void
    {
        $this->mock(MailAiExtractor::class)->shouldReceive('extract')->once()->andReturn($changes + [
            'create_booking' => true, 'title' => 'Hotel Luzern', 'category' => 'hotel', 'provider' => 'Hotel am See',
            'booking_reference' => 'LU-123', 'start_date' => '2027-05-17', 'end_date' => '2027-05-19',
            'amount' => 240.0, 'currency' => 'CHF', 'booking_status' => 'confirmed', 'payment_status' => 'paid',
            'trip_title' => 'Luzern', 'trip_destination' => 'Luzern', 'trip_type' => 'citytrip',
            'document_title' => 'Hotelrechnung', 'document_type' => 'invoice',
        ]);
        $this->artisan('mail:import', ['--limit' => 1])->assertSuccessful();
    }

    public function test_mail_books_one_matching_trip_and_attaches_the_original_private_pdf(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        Http::fake();
        $dates = ['start_date' => '2027-05-16', 'end_date' => '2027-05-21'];
        $trip = Trip::factory()->for($this->sender)->create($dates);
        Trip::factory()->create($dates);

        $this->importReceipt();

        $booking = Booking::sole();
        $this->assertSame($trip->id, $booking->trip_id);
        $this->assertSame('240.00', $booking->amount);
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame('2027-05-19', $booking->end_date->toDateString());
        $document = $booking->documents()->sole();
        $this->assertSame($trip->id, $document->trip_id);
        $this->assertSame('invoice', $document->document_type);
        $this->assertSame($this->mailbox->contents, Storage::disk('local')->get($document->file_path));
        Storage::disk('public')->assertMissing($document->file_path);
        $this->assertDatabaseHas('booking_imports', ['user_id' => $this->sender->id, 'status' => 'confirmed', 'booking_id' => $booking->id]);
        $this->assertDatabaseHas('imported_mails', ['trip_id' => $trip->id, 'status' => 'imported']);
        $this->assertSame(1, $this->mailbox->seen);
        Http::assertNothingSent();
    }

    public function test_mail_creates_one_personal_trip_for_the_booking_period_even_on_redelivery(): void
    {
        Trip::factory()->for($this->sender)->create(['start_date' => '2027-06-01', 'end_date' => '2027-06-07']);
        $foreign = Trip::factory()->create(['start_date' => '2027-05-17', 'end_date' => '2027-05-19']);

        $this->importReceipt();
        $this->mailbox->uids = [2];
        $this->artisan('mail:import', ['--limit' => 1])->assertSuccessful();

        $trip = Booking::sole()->trip;
        $this->assertSame($this->sender->id, $trip->user_id);
        $this->assertSame('2027-05-17', $trip->start_date->toDateString());
        $this->assertSame('2027-05-19', $trip->end_date->toDateString());
        $this->assertSame(0, $foreign->documents()->count());
        $this->assertDatabaseCount('trips', 3);
        $this->assertDatabaseCount('documents', 1);
        $this->assertDatabaseCount('booking_imports', 1);
        $this->assertDatabaseHas('imported_mails', ['message_id' => $this->mailbox->key(2), 'status' => 'duplicate']);
    }

    public function test_two_matching_editable_trips_leave_the_receipt_in_the_inbox(): void
    {
        $dates = ['start_date' => '2027-05-11', 'end_date' => '2027-05-22'];
        Trip::factory()->for($this->sender)->create($dates);
        $shared = Trip::factory()->create($dates);
        $shared->sharedUsers()->attach($this->sender, ['role' => 'editor']);

        $this->importReceipt();

        $this->assertDatabaseCount('trips', 2);
        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('documents', 0);
        $draft = BookingImport::sole();
        $this->assertNull($draft->trip_id);
        $this->assertSame('review', $draft->status);
        Storage::disk('local')->assertExists($draft->files()->sole()->file_path);
    }

    public function test_auto_booked_flight_segments_are_only_applied_on_request_from_the_saved_extraction(): void
    {
        config(['ai.openai.api_key' => 'test-only']);
        Http::fake();
        $this->mailbox->contents = app(MailPdfRenderer::class)->render('Flug LX 18', 'ZRH–EWR am 17. Mai 2027, CHF 240 bezahlt.');
        $this->importReceipt(['category' => 'flight', 'title' => 'Swiss LX 18', 'flight_segments' => [[
            'title' => 'LX 18', 'start_date' => '2027-05-17', 'start_time' => '09:40',
            'end_date' => '2027-05-17', 'end_time' => '12:10', 'start_location' => 'ZRH', 'end_location' => 'EWR',
            'start_timezone' => 'Europe/Zurich', 'end_timezone' => 'America/New_York',
        ]]]);
        $booking = Booking::sole();
        $this->assertSame('extracted', $booking->flightExtractions()->sole()->status);
        $this->assertSame(0, $booking->stops()->count());

        $url = route('bookings.flights.import', $booking);
        $this->actingAs($this->sender)->post($url)->assertRedirect();
        $this->post($url)->assertRedirect();
        $this->assertSame('LX 18', $booking->stops()->sole()->title);
        $this->assertSame('completed', $booking->flightExtractions()->sole()->status);
        Http::assertNothingSent();
    }

    public static function incompleteExtractions(): array
    {
        return [
            'no travel dates, only payment deadline' => [['start_date' => '', 'end_date' => '', 'due_date' => '2027-04-01']],
            'contradictory booking dates' => [['end_date' => '2027-05-15']],
            'missing price' => [['amount' => null]],
        ];
    }

    #[DataProvider('incompleteExtractions')]
    public function test_unclear_receipts_leave_no_partial_trip_or_booking(array $changes): void
    {
        $this->importReceipt($changes);

        $this->assertSame('review', ImportedMail::sole()->status);
        $this->assertSame('review', BookingImport::sole()->status);
        $this->assertDatabaseCount('trips', 0);
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_an_existing_booking_reference_stays_available_for_manual_comparison(): void
    {
        $trip = Trip::factory()->for($this->sender)->create(['start_date' => '2027-05-16', 'end_date' => '2027-05-21']);
        $existing = Booking::factory()->for($trip)->create(['booking_reference' => 'LU-123', 'amount' => 150]);

        $this->importReceipt();

        $this->assertSame('150.00', $existing->refresh()->amount);
        $this->assertDatabaseCount('bookings', 1);
        $this->assertDatabaseCount('documents', 0);
        $this->assertSame('review', BookingImport::sole()->status);
    }
}

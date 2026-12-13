<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\BookingImport;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripSummaryGenerator;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MailReceiptReviewSaveTest extends TestCase
{
    public function test_existing_draft_suggests_a_new_trip_and_returns_to_the_form_after_pdf_preview(): void
    {
        $user = User::factory()->create();
        $draft = BookingImport::create([
            'user_id' => $user->id, 'source' => 'mail', 'status' => 'review', 'title' => 'Hotelbeleg',
            'extracted' => ['start_date' => '2027-05-17', 'end_date' => '2027-05-18', 'title' => 'Hotel Luzern', 'trip_destination' => 'Luzern'],
        ]);
        $contents = "%PDF-1.4\nHotel Luzern";
        $path = 'documents/imports/'.$draft->id.'/beleg.pdf';
        Storage::disk('local')->put($path, $contents);
        $source = $draft->files()->create(['name' => 'beleg.pdf', 'file_path' => $path, 'mime_type' => 'application/pdf', 'content_hash' => hash('sha256', $contents)]);

        $this->actingAs($user)->get(route('imports.show', $draft))->assertOk()->assertViewHas('choice', 'new')
            ->assertSee('value="2027-05-17"', false)->assertSee('value="2027-05-18"', false);
        $this->assertDatabaseCount('trips', 0);
        $this->get(route('imports.file', [$draft, $source]))->assertOk();
        $values = [
            'mode' => 'new', 'trip_choice' => 'new', 'new_trip_start' => '2027-05-17', 'new_trip_end' => '2027-05-18',
            'new_trip_title' => 'Luzern', 'new_trip_type' => 'citytrip', 'title' => 'Hotel Luzern', 'category' => 'hotel',
            'amount' => '120.00', 'currency' => 'CHF', 'payment_status' => 'paid', 'booking_status' => 'confirmed',
        ];
        $review = route('imports.show', [$draft, 'trip_choice' => 'new']);
        $this->post(route('imports.confirm', $draft), ['amount' => ''] + $values)
            ->assertRedirect($review)->assertSessionHasErrors('amount')->assertSessionHasInput('new_trip_title', 'Luzern');
        $this->get($review)->assertOk()->assertSeeText('Bitte prüfe deine Angaben');

        $this->mock(TripSummaryGenerator::class)->shouldReceive('regenerate')->once();
        $response = $this->post(route('imports.confirm', $draft), $values)->assertSessionHasNoErrors();
        $trip = Trip::sole();
        $booking = $trip->bookings()->sole();
        $target = route('trips.show', [$trip, 'liste' => 1]);
        $response->assertRedirect($target.'#booking-'.$booking->id);
        $this->get($target)->assertOk()->assertSeeText('Hotel Luzern');
        $this->get(route('documents.download', $booking->documents()->sole()))->assertOk()->assertDownload();
    }

    public function test_booking_removed_after_opening_the_review_offers_a_new_selection(): void
    {
        $trip = Trip::factory()->create();
        $draft = BookingImport::create(['user_id' => $trip->user_id, 'source' => 'mail', 'status' => 'review', 'title' => 'Beleg']);
        $booking = Booking::factory()->for($trip)->create();
        $selection = ['trip_choice' => (string) $trip->id, 'target_id' => $booking->id];
        $review = route('imports.show', [$draft, ...$selection]);
        $this->actingAs($trip->user)->get($review)->assertOk()->assertSeeText($booking->title);
        $version = $booking->reviewFingerprint();
        $booking->delete();

        $this->post(route('imports.confirm', $draft), $selection + ['mode' => 'attach', 'target_version' => $version])
            ->assertRedirect($review)->assertSessionHasErrors('target_id');
        $this->get($review)->assertOk()->assertSeeText('Bitte prüfe die Auswahl.');
        $this->assertSame('review', $draft->refresh()->status);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Services\TripPlanningContext;
use Tests\TestCase;

class TripPlanningContextTest extends TestCase
{
    public function test_context_preserves_booking_constraints_local_flight_legs_and_manual_entries(): void
    {
        $trip = Trip::factory()->create(['type' => 'coastertrip', 'notes' => "Nachmittags Pause.\nKein Mietwagen."]);
        $flight = $trip->bookings()->create([
            'category' => 'flight', 'title' => 'Hinflug', 'provider' => 'Swiss', 'booking_status' => 'confirmed',
            'start_date' => '2027-06-07', 'end_date' => '2027-06-08', 'notes' => 'Nur Handgepäck.',
            'booking_reference' => 'PRIVATE-REFERENCE', 'amount' => 790,
        ]);
        $leg = $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'SFO → ZRH', 'start_date' => '2027-06-07',
            'start_time' => '19:30:00', 'start_timezone' => 'America/Los_Angeles', 'start_location' => 'SFO',
            'end_date' => '2027-06-08', 'end_time' => '15:20:00', 'end_timezone' => 'Europe/Zurich', 'end_location' => 'ZRH',
        ]);
        $ticket = $trip->bookings()->create(['category' => 'ticket', 'title' => 'Parkeintritt', 'booking_status' => 'requested']);
        $car = $trip->bookings()->create(['category' => 'car', 'title' => 'Mietauto', 'booking_status' => 'open']);
        $manual = $trip->stops()->create([
            'kind' => 'activity', 'title' => 'Mittagessen', 'start_date' => '2027-06-08',
            'start_location' => 'Hotel', 'notes' => 'Reservierung für die ganze Familie',
        ]);
        $drive = $trip->stops()->create([
            'kind' => 'drive', 'title' => 'Transfer', 'start_date' => '2027-06-08', 'start_location' => 'ZRH',
            'end_location' => 'Hotel', 'duration_minutes' => 45, 'distance_km' => '32.50',
        ]);
        $cancelled = $trip->bookings()->create(['category' => 'hotel', 'title' => 'Altes Hotel', 'booking_status' => 'cancelled']);
        $trip->stops()->create(['booking_id' => $cancelled->id, 'title' => 'Alter Check-in', 'start_date' => '2027-06-08']);
        $other = Trip::factory()->create();
        $other->bookings()->create(['category' => 'hotel', 'title' => 'Fremde Buchung']);
        $other->stops()->create(['kind' => 'activity', 'title' => 'Fremder Stopp', 'start_date' => '2027-06-08']);

        $context = (new TripPlanningContext)->forTrip($trip);

        $this->assertSame(['trip', 'bookings', 'stops'], array_keys($context));
        $this->assertSame($trip->notes, $context['trip']['notes']);
        $this->assertSame('coastertrip', $context['trip']['type']);
        $this->assertArrayNotHasKey('user_id', $context['trip']);
        $this->assertSame([$flight->id, $ticket->id, $car->id], array_column($context['bookings'], 'id'));
        $this->assertSame([
            'id' => $flight->id, 'title' => 'Hinflug', 'category' => 'flight',
            'booking_status' => 'confirmed', 'start_date' => '2027-06-07', 'end_date' => '2027-06-08', 'notes' => 'Nur Handgepäck.',
        ], $context['bookings'][0]);
        $this->assertNull($context['bookings'][1]['start_date']);
        $this->assertSame([$leg->id, $manual->id, $drive->id], array_column($context['stops'], 'id'));
        $this->assertSame([
            'id' => $leg->id, 'booking_id' => $flight->id, 'kind' => 'stop', 'planning_category' => null, 'title' => 'SFO → ZRH',
            'start_date' => '2027-06-07', 'start_time' => '19:30', 'start_timezone' => 'America/Los_Angeles', 'start_location' => 'SFO',
            'end_date' => '2027-06-08', 'end_time' => '15:20', 'end_timezone' => 'Europe/Zurich', 'end_location' => 'ZRH',
            'distance_km' => null, 'duration_minutes' => null, 'notes' => null,
        ], $context['stops'][0]);
        $this->assertSame($manual->notes, $context['stops'][1]['notes']);
        $this->assertNull($context['stops'][1]['booking_id']);
        $this->assertSame(45, $context['stops'][2]['duration_minutes']);
        $this->assertSame('32.50', $context['stops'][2]['distance_km']);
    }

    public function test_current_user_inputs_are_used_even_if_previous_data_has_been_loaded(): void
    {
        $trip = Trip::factory()->create(['start_date' => null, 'end_date' => null, 'notes' => 'Alte Vorgabe']);
        $trip->load('bookings', 'stops');
        $requirements = str_repeat("Familienpause einplanen.\n", 150).'Erst danach zum Abendessen.';
        $trip->fresh()->update(['type' => 'daytrip', 'notes' => $requirements]);
        $trip->stops()->create(['kind' => 'activity', 'title' => 'Manueller Stopp', 'start_date' => '2027-06-08']);

        $context = (new TripPlanningContext)->forTrip($trip);

        $this->assertContains('daytrip', Trip::TYPES);
        $this->assertSame('Tagestrip', $trip->fresh()->type_label);
        $this->assertSame('daytrip', $context['trip']['type']);
        $this->assertNull($context['trip']['start_date']);
        $this->assertSame($requirements, $context['trip']['notes']);
        $this->assertSame([], $context['bookings']);
        $this->assertSame(['Manueller Stopp'], array_column($context['stops'], 'title'));
    }
}

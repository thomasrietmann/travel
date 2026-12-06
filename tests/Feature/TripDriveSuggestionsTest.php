<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Trip;
use App\Services\TripDriveSuggestions;
use Tests\TestCase;

class TripDriveSuggestionsTest extends TestCase
{
    private function booking(Trip $trip, string $category, string $title, string $start, ?string $end = null): Booking
    {
        return Booking::factory()->for($trip)->create([
            'booking_status' => 'confirmed', 'category' => $category, 'title' => $title,
            'start_date' => $start, 'end_date' => $end,
        ]);
    }

    private function suggestions(Trip $trip): array
    {
        return (new TripDriveSuggestions)->forTrip($trip->fresh(['bookings', 'stops']));
    }

    public function test_only_the_final_airport_matches_an_unambiguous_hotel_on_the_local_arrival_day(): void
    {
        $trip = Trip::factory()->create();
        $this->booking($trip, 'hotel', 'Altes Hotel', '2027-06-04', '2027-06-08');
        $hotel = $this->booking($trip, 'hotel', 'Parkhotel', '2027-06-08', '2027-06-10');
        $trip->stops()->create([
            'booking_id' => $hotel->id, 'title' => $hotel->title, 'start_date' => '2027-06-08',
            'end_date' => '2027-06-10', 'start_location' => '5 Park St',
        ]);
        $flight = $this->booking($trip, 'flight', 'ZRH–ATL', '2027-06-07', '2027-06-10');
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'TC001', 'start_date' => '2027-06-07', 'start_location' => 'ZRH',
            'end_date' => '2027-06-08', 'end_location' => 'EWR', 'end_time' => '06:00', 'end_timezone' => 'America/New_York',
        ]);
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'TC002', 'start_date' => '2027-06-08', 'start_location' => 'EWR',
            'start_time' => '09:00', 'end_date' => '2027-06-08', 'end_location' => 'ATL', 'end_time' => '11:00',
            'end_timezone' => 'America/New_York',
        ]);
        $this->booking($trip, 'flight', 'EWR - ATL', '2027-06-08'); // Another traveller on the same leg.

        $suggestions = $this->suggestions($trip);
        $this->assertSame(['2027-06-08'], array_keys($suggestions));
        $this->assertCount(1, $suggestions['2027-06-08']);
        $route = $suggestions['2027-06-08'][0];
        $this->assertSame('ATL', $route['from']);
        $this->assertSame('5 Park St', $route['to']);
        $this->assertSame('ATL', $route['fromLabel']);
        $this->assertSame('Parkhotel', $route['toLabel']);
        $this->assertSame('America/New_York', $route['timezone']);
        $this->assertStringContainsString('11:00', $route['reason']);
        $this->assertStringContainsString('5 Park St', $route['reason']);

        $alternative = $this->booking($trip, 'hotel', 'Weiteres Hotel', '2027-06-07', '2027-06-09');
        $this->assertSame([], $this->suggestions($trip));
        $alternative->update(['booking_status' => 'cancelled']);
        $this->assertSame($suggestions, $this->suggestions($trip));
        $trip->stops()->create([
            'kind' => 'drive', 'title' => 'Transfer', 'start_location' => 'ATL',
            'end_location' => 'Parkhotel', 'start_date' => '2027-06-08',
        ]);
        $this->assertSame([], $this->suggestions($trip));
    }

    public function test_a_single_visit_between_hotel_nights_can_have_separate_outbound_and_return_drives(): void
    {
        $trip = Trip::factory()->create();
        $this->booking($trip, 'hotel', 'Parkhotel', '2027-06-08', '2027-06-11');
        foreach (['2027-06-08', '2027-06-09', '2027-06-11'] as $day) {
            $trip->stops()->create(['kind' => 'activity', 'title' => 'Parktag', 'start_date' => $day, 'start_location' => 'Freizeitpark']);
        }
        $suggestions = $this->suggestions($trip);
        $this->assertSame(['2027-06-09'], array_keys($suggestions));
        $this->assertSame(['Parkhotel', 'Freizeitpark'], array_column($suggestions['2027-06-09'], 'from'));
        $this->assertSame(['Freizeitpark', 'Parkhotel'], array_column($suggestions['2027-06-09'], 'to'));

        $trip->stops()->create([
            'kind' => 'drive', 'title' => 'Hinfahrt', 'start_location' => 'parkhotel',
            'end_location' => 'Freizeitpark', 'start_date' => '2027-06-09',
        ]);
        $this->assertSame([$suggestions['2027-06-09'][1]], $this->suggestions($trip)['2027-06-09']);
        $trip->stops()->create(['kind' => 'activity', 'title' => 'Zoobesuch', 'start_date' => '2027-06-09', 'start_location' => 'Zoo']);
        $this->assertSame([], $this->suggestions($trip));
    }
}

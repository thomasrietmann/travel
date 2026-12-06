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

    public function test_checkout_transfer_uses_the_previous_night_and_the_first_flight_segment(): void
    {
        $trip = Trip::factory()->create();
        $day = '2027-06-08';
        $hotel = $this->booking($trip, 'hotel', 'Hotel Ost', '2027-06-07', $day);
        $trip->stops()->create([
            'booking_id' => $hotel->id, 'title' => $hotel->title, 'start_date' => '2027-06-07', 'end_date' => $day,
            'start_location' => 'Hoteleingang', 'end_location' => 'Musterstrasse 10, Newark', 'end_timezone' => 'America/New_York',
        ]);
        $this->booking($trip, 'hotel', 'Hotel West', $day, '2027-06-09');
        $flight = $this->booking($trip, 'flight', 'Hin- und Rückflug', $day, '2027-06-18');
        foreach ([['EWR', '06:00', 'ORD', '07:30'], ['ORD', '08:30', 'CLE', '10:00']] as [$from, $start, $to, $end]) {
            $trip->stops()->create([
                'booking_id' => $flight->id, 'title' => 'Flugsegment', 'start_date' => $day,
                'start_location' => $from, 'start_time' => $start, 'end_date' => $day, 'end_location' => $to, 'end_time' => $end,
            ]);
        }
        $routes = $this->suggestions($trip)[$day];
        $this->assertSame(['Musterstrasse 10, Newark', 'CLE'], array_column($routes, 'from'));
        $this->assertSame(['EWR', 'Hotel West'], array_column($routes, 'to'));
        $this->assertStringContainsString('Abflug um 06:00', $routes[0]['reason']);
        $this->assertNull($routes[0]['start_time'] ?? null);
        $this->assertSame('America/New_York', $routes[0]['timezone']);
        $form = route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $day, 'suggestion' => $routes[0]['key']]);
        $prefilled = $this->actingAs($trip->user)->get($form)->assertOk()->viewData('stop');
        $this->assertSame(['Musterstrasse 10, Newark', 'EWR', null], [
            $prefilled->start_location, $prefilled->end_location, $prefilled->start_time,
        ]);

        $drive = $trip->stops()->create([
            'kind' => 'drive', 'title' => 'Meine Fahrt', 'start_location' => 'Privater Startort',
            'end_location' => 'EWR', 'start_date' => $day,
        ]);
        $this->assertSame([$routes[1]], $this->suggestions($trip)[$day]);
        $this->post(route('trips.drive-suggestions.store', [$trip, $day, $routes[0]['key']]))->assertRedirect();
        $this->assertSame(1, $trip->stops()->where('kind', 'drive')->count());
        $this->assertSame('Privater Startort', $drive->fresh()->start_location);
    }

    public function test_checkout_transfer_requires_one_known_hotel_night_and_one_explicit_departure(): void
    {
        $trip = Trip::factory()->create();
        $day = '2027-06-08';
        $hotel = $this->booking($trip, 'hotel', 'Hotel Ost', '2027-06-07', $day);
        $flight = $this->booking($trip, 'flight', 'EWR–CLE', $day);
        $this->assertSame([], $this->suggestions($trip));
        $leg = $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'TC 100', 'start_date' => $day,
            'start_location' => 'EWR', 'end_location' => 'CLE',
        ]);
        $this->assertSame([], $this->suggestions($trip));
        $leg->update(['start_time' => '06:00', 'start_location' => null]);
        $this->assertSame([], $this->suggestions($trip));
        $leg->update(['start_location' => 'EWR']);
        $this->assertSame(['EWR'], array_column($this->suggestions($trip)[$day], 'to'));
        $hotel->update(['end_date' => '2027-06-09']);
        $this->assertNotContains('EWR', array_column($this->suggestions($trip)[$day] ?? [], 'to'));
        $hotel->update(['end_date' => $day]);
        $other = $this->booking($trip, 'hotel', 'Anderes Hotel', '2027-06-06');
        $this->assertSame([], $this->suggestions($trip));
        $other->update(['end_date' => $day]);
        $this->assertSame([], $this->suggestions($trip));
        $other->update(['booking_status' => 'cancelled']);
        $this->assertSame(['EWR'], array_column($this->suggestions($trip)[$day], 'to'));
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'TC 200', 'start_date' => $day,
            'start_location' => 'JFK', 'start_time' => '07:00', 'end_location' => 'CLE',
        ]);
        $this->assertSame([], $this->suggestions($trip));
    }

    public function test_an_overnight_arrival_and_onward_departure_from_another_airport_is_not_a_hotel_transfer(): void
    {
        $trip = Trip::factory()->create();
        $day = '2027-06-08';
        $this->booking($trip, 'hotel', 'Hotel Ost', '2027-06-07', $day);
        $flight = $this->booking($trip, 'flight', 'Zwei Teilstrecken', '2027-06-07', $day);
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'TC 300', 'start_date' => '2027-06-07', 'start_location' => 'LAX',
            'start_time' => '21:00', 'end_date' => $day, 'end_time' => '05:30', 'end_location' => 'JFK',
        ]);
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'TC 301', 'start_date' => $day, 'start_location' => 'LGA',
            'start_time' => '09:00', 'end_date' => $day, 'end_time' => '11:00', 'end_location' => 'CLE',
        ]);
        $this->assertSame([], $this->suggestions($trip));
    }
}

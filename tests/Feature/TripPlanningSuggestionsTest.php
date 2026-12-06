<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use Tests\TestCase;

class TripPlanningSuggestionsTest extends TestCase
{
    public function test_arrival_offers_an_editable_transfer_on_the_local_landing_day(): void
    {
        $trip = Trip::factory()->create();
        $date = '2027-06-08';
        $flight = $trip->bookings()->create(['title' => 'Flugreise', 'category' => 'flight']);
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'LX 18', 'start_date' => '2027-06-07', 'start_location' => 'ZRH',
            'end_date' => $date, 'end_time' => '20:15', 'end_timezone' => 'America/New_York', 'end_location' => 'EWR',
        ]);
        $trip->bookings()->create(['category' => 'hotel', 'title' => 'Parkhotel Linden', 'start_date' => $date, 'end_date' => '2027-06-10']);
        $this->actingAs($trip->user);
        $page = $this->get(route('trips.show', [$trip, 'tag' => $date]))->assertOk()
            ->assertSeeText('EWR → Parkhotel Linden')->assertSeeText('Vorgeschlagene Fahrt');
        $ideas = $page->viewData('driveSuggestions');
        $this->assertSame([$date], array_keys($ideas));
        $url = route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $date, 'suggestion' => $ideas[$date][0]['key']]);
        $page->assertSee($url);
        $this->get($url)->assertOk()->assertSee('value="EWR"', false)->assertSee('value="Parkhotel Linden"', false)
            ->assertViewHas('stop', fn ($stop) => $stop->start_date->toDateString() === $date
                && $stop->start_timezone === 'America/New_York' && $stop->start_time === null);
        $this->assertDatabaseCount('itinerary_stops', 1);

        $drive = ['kind' => 'drive', 'start_date' => $date, 'start_location' => 'EWR', 'end_location' => 'Parkhotel Linden'];
        $this->from($url)->post(route('trips.stops.store', $trip), [...$drive, 'end_location' => 'Seiteneingang', 'duration_minutes' => -1])
            ->assertSessionHasErrors('duration_minutes')->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('value="Seiteneingang"', false);
        $this->post(route('trips.stops.store', $trip), [...$drive, 'start_time' => '21:00', 'duration_minutes' => 25])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->get(route('trips.show', $trip))->assertOk()->assertDontSeeText('Vorgeschlagene Fahrt')->assertSeeText('Geplante Ankunft 21:25');
        $this->get($url)->assertRedirect(route('trips.show', [$trip, 'tag' => $date]).'#tagesplan');
        $this->assertDatabaseCount('bookings', 2);
        $this->assertDatabaseCount('itinerary_stops', 2);
    }

    public function test_place_picker_reuses_only_places_of_this_trip_and_shows_hotel_names_for_addresses(): void
    {
        $trip = Trip::factory()->create();
        $date = '2027-06-08';
        $trip->bookings()->create(['category' => 'flight', 'title' => 'ZRH–EWR', 'start_date' => $date]);
        $hotel = $trip->bookings()->create(['category' => 'hotel', 'title' => 'Parkhotel Linden', 'start_date' => $date]);
        $trip->stops()->create(['booking_id' => $hotel->id, 'title' => $hotel->title, 'start_date' => $date, 'start_location' => '10 Park Avenue']);
        $trip->stops()->create(['kind' => 'activity', 'title' => 'Parkbesuch', 'start_date' => $date, 'start_location' => 'Eingang West']);
        $drive = $trip->stops()->create([
            'kind' => 'drive', 'title' => 'Autofahrt', 'start_date' => $date, 'start_location' => 'Parkplatz Süd', 'end_location' => '10 Park Avenue',
        ]);
        $trip->bookings()->create(['category' => 'hotel', 'title' => 'Storniertes Hotel', 'booking_status' => 'cancelled']);
        $other = Trip::factory()->create();
        $other->bookings()->create(['category' => 'hotel', 'title' => 'Privates Hotel', 'start_date' => $date]);

        $this->actingAs($trip->user);
        $view = $this->get(route('trips.stops.create', [$trip, 'kind' => 'activity']))->assertOk()
            ->assertDontSee('Storniertes Hotel')->assertDontSee('Privates Hotel');
        $places = collect($view->viewData('places'));
        $this->assertEqualsCanonicalizing(['ZRH', 'EWR', '10 Park Avenue', 'Eingang West', 'Parkplatz Süd'], $places->pluck('value')->all());
        $this->assertSame('Parkhotel Linden', $places->firstWhere('value', '10 Park Avenue')['label']);
        $this->assertSame('Flughafen', $places->firstWhere('value', 'EWR')['type']);
        $this->get(route('trips.stops.edit', [$trip, $drive]))->assertOk()->assertViewHas('places', $places->all())->assertViewHas('driveSuggestions', []);
        $this->get(route('trips.stops.create', [$trip, 'kind' => 'drive', 'return_from' => $drive->id]))
            ->assertOk()->assertViewHas('driveSuggestions', [])
            ->assertViewHas('stop', fn ($stop) => $stop->start_location === '10 Park Avenue' && $stop->end_location === 'Parkplatz Süd');

        $ideas = $this->get(route('trips.show', $trip))->assertOk()->viewData('driveSuggestions');
        $this->assertSame('10 Park Avenue', $ideas[$date][0]['to']);
        $this->get(route('trips.show', [$trip, 'plan' => 'fluege']))->assertOk()->assertViewHas('driveSuggestions', []);
        $viewer = User::factory()->create();
        $trip->sharedUsers()->attach($viewer, ['role' => 'reader']);
        $this->actingAs($viewer)->get(route('trips.show', $trip))->assertOk()->assertDontSeeText('Vorgeschlagene Fahrt');
        $this->get(route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $date, 'suggestion' => $ideas[$date][0]['key']]))->assertForbidden();
    }
}

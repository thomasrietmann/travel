<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use App\Services\DriveRouting;
use Tests\TestCase;

class TripPlanningSuggestionsTest extends TestCase
{
    private function transferBetweenVisits(): array
    {
        $day = '2027-06-08';
        $trip = Trip::factory()->create(['start_date' => $day, 'end_date' => $day]);
        foreach ([['Museum', '09:00', '11:00'], ['Park', '11:45', '15:00']] as [$place, $start, $end]) {
            $trip->stops()->create([
                'kind' => 'activity', 'title' => $place, 'start_location' => $place, 'start_date' => $day,
                'start_time' => $start, 'end_time' => $end, 'start_timezone' => 'Europe/Zurich',
            ]);
        }
        $page = $this->actingAs($trip->user)->get(route('trips.show', $trip))->assertOk();
        $key = $page->viewData('driveSuggestions')[$day][0]['key'];
        $url = route('trips.drive-suggestions.store', [$trip, $day, $key]);
        $page->assertSee($url);

        return [$trip, $day, $key, $url];
    }

    public function test_a_suggested_drive_can_be_added_once_directly_with_its_measured_travel_time(): void
    {
        config(['ai.routing_key' => 'test']);
        [$trip, $day, , $url] = $this->transferBetweenVisits();
        $this->mock(DriveRouting::class)->shouldReceive('measure')->once()->with('Museum', 'Park')
            ->andReturn(['distance_km' => 8.75, 'duration_minutes' => 18]);
        $this->post($url, ['measure_drive' => 1])->assertSessionHasNoErrors()->assertRedirect();
        $this->post($url, ['measure_drive' => 1])->assertRedirect();
        $drive = $trip->stops()->where('kind', 'drive')->sole();
        $this->assertSame(['Museum', 'Park', $day, '8.75', 18], [
            $drive->start_location, $drive->end_location, $drive->start_date->toDateString(), $drive->distance_km, $drive->duration_minutes,
        ]);
        $this->get(route('trips.show', $trip))->assertSeeText('Geplante Ankunft 11:18')->assertDontSeeText('Vorgeschlagene Fahrt');
    }

    public function test_an_unclear_transfer_opens_the_prefilled_form_and_an_overlong_route_preserves_both_visits(): void
    {
        config(['ai.routing_key' => 'test']);
        [$trip, $day, $key, $url] = $this->transferBetweenVisits();
        $routing = $this->mock(DriveRouting::class);
        $routing->failure = 'Ziel konnte nicht eindeutig zugeordnet werden.';
        $routing->choices = ['end_location' => ['query' => 'Park', 'options' => [
            ['label' => 'Park Süd', 'coordinates' => '47.1, 8.2'], ['label' => 'Park Nord', 'coordinates' => '47.2, 8.2'],
        ]]];
        $routing->shouldReceive('measure')->twice()->andReturn(null, ['distance_km' => 30, 'duration_minutes' => 50]);
        $form = route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $day, 'suggestion' => $key]);
        $this->post($url, ['measure_drive' => 1])->assertSessionHasErrors('drive_routing')->assertRedirect($form);
        $this->get($form)->assertOk()->assertSeeText($routing->failure)->assertSee('value="Museum"', false)->assertSee('value="Park"', false)
            ->assertSeeText('Park Süd')->assertSeeText('Park Nord')->assertSee('name="route_choices_token"', false);
        $this->post($url, ['measure_drive' => 1])->assertSessionHas('error', fn ($message) => str_contains($message, '50 Min.'));
        $this->assertDatabaseCount('itinerary_stops', 2);
    }

    public function test_a_suggestion_requires_edit_access_and_works_without_external_routing(): void
    {
        config(['ai.routing_key' => null]);
        [$trip, $day, , $url] = $this->transferBetweenVisits();
        $this->mock(DriveRouting::class)->shouldNotReceive('measure');
        $reader = User::factory()->create();
        $trip->sharedUsers()->attach($reader, ['role' => 'reader']);
        $this->actingAs($reader)->get(route('trips.show', $trip))->assertDontSee($url);
        $this->post($url)->assertForbidden();
        $this->actingAs($trip->user)->post($url)->assertRedirect();
        $drive = $trip->stops()->where('kind', 'drive')->sole();
        $this->assertSame($day, $drive->start_date->toDateString());
        $this->assertNull($drive->duration_minutes);
    }

    public function test_arrival_offers_an_editable_transfer_on_the_local_landing_day(): void
    {
        $trip = Trip::factory()->create(['start_date' => '2027-06-07', 'end_date' => '2027-06-12']);
        config(['ai.openai.api_key' => 'test-only']);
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
            ->assertSee(route('trips.planner.show', [$trip, 'day' => $date, 'focus' => 'drive', 'suggestion' => $ideas[$date][0]['key']]).'#planung')
            ->assertViewHas('stop', fn ($stop) => $stop->start_date->toDateString() === $date
                && $stop->start_timezone === 'America/New_York' && $stop->start_time === null);
        $this->assertDatabaseCount('itinerary_stops', 1);

        $drive = ['kind' => 'drive', 'start_date' => $date, 'start_location' => 'EWR', 'end_location' => 'Parkhotel Linden'];
        $this->from($url)->post(route('trips.stops.store', $trip), [...$drive, 'end_location' => 'Seiteneingang', 'duration_minutes' => -1])
            ->assertSessionHasErrors('duration_minutes')->assertRedirect($url);
        $this->get($url)->assertOk()->assertSee('value="Seiteneingang"', false)->assertDontSeeText('Fahrt planen lassen');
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

<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use App\Services\DriveRouting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TripDayPlanningTest extends TestCase
{
    public function test_geocoding_accepts_nearby_duplicates_of_the_same_address(): void
    {
        config(['ai.routing_key' => 'test-key']);
        $hit = fn ($latitude) => ['properties' => ['confidence' => 0.95, 'label' => 'Teststrasse 10, Zürich'],
            'geometry' => ['coordinates' => [8.54, $latitude]]];
        Http::fake([
            'https://api.heigit.org/pelias/*' => Http::response(['features' => [$hit(47.378), $hit(47.3781)]]),
            'https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 2400, 'duration' => 270]]]]),
        ]);
        $route = (new DriveRouting)->measure('Teststrasse 10, Zürich', '47.3664, 8.5476');
        $this->assertSame(2.4, $route['distance_km']);
        $this->assertSame(5, $route['duration_minutes']);
        Http::assertSentCount(2);
    }

    public function test_routing_check_distinguishes_driving_access_from_geocoding_access(): void
    {
        config(['ai.routing_key' => 'test-key']);
        Http::fake([
            'https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 2400, 'duration' => 270]]]]),
            'https://api.heigit.org/pelias/*' => Http::response([], 403),
        ]);
        $this->artisan('routing:check')->expectsOutputToContain('2.4 km · 5 Min.')
            ->expectsOutputToContain('Ortssuche (Start) (HTTP 403)')->assertExitCode(1);
        Http::assertSent(fn ($request) => $request->method() === 'POST'
            && $request['coordinates'] === [[8.5402, 47.3781], [8.5476, 47.3664]]);
        Http::assertSentCount(2);
    }

    public function test_drive_calculation_saves_missing_values_and_keeps_manual_values_on_edit(): void
    {
        $trip = Trip::factory()->create();
        $this->actingAs($trip->user);
        config(['ai.routing_key' => 'test-key']);
        $fields = ['kind' => 'drive', 'start_date' => '2027-06-08', 'start_location' => 'Hotel', 'end_location' => 'Park', 'measure_drive' => 1];
        $routing = $this->mock(DriveRouting::class);
        $routing->shouldReceive('measure')->with('Hotel', 'Park')->times(3)->andReturn(
            ['distance_km' => 12.75, 'duration_minutes' => 20], ['distance_km' => 12.75, 'duration_minutes' => 20], null,
        );
        $form = route('trips.stops.create', [$trip, 'kind' => 'drive']);
        $this->get($form)->assertOk()->assertSee('name="measure_drive" value="1" checked', false)
            ->assertSeeText('Fehlende Distanz und Fahrzeit berechnen')->assertSeeText('Fahrt speichern');
        $this->post(route('trips.stops.store', $trip), $fields)->assertSessionHasNoErrors();
        $drive = $trip->stops()->sole();
        $this->assertEquals([12.75, 20], [$drive->distance_km, $drive->duration_minutes]);
        $edit = route('trips.stops.update', [$trip, $drive]);
        $this->put($edit, [...$fields, 'distance_km' => '15.50', 'duration_minutes' => ''])->assertSessionHasNoErrors();
        $editForm = route('trips.stops.edit', [$trip, $drive]);
        $this->get($editForm)->assertOk()->assertDontSee('name="measure_drive" value="1" checked', false);
        $this->from($editForm)->put($edit, [...$fields, 'distance_km' => '', 'duration_minutes' => '', 'notes' => 'Pause am See'])
            ->assertSessionHasErrors('drive_routing')->assertRedirect($editForm);
        $this->get($editForm)->assertOk()->assertSeeText('Die Route konnte nicht berechnet werden.')->assertSee('value="Hotel"', false)
            ->assertSee('value="Park"', false)->assertSeeText('Pause am See')->assertSee('name="measure_drive" value="1" checked', false);
        $drive->refresh();
        $this->assertEquals([15.50, 20], [$drive->distance_km, $drive->duration_minutes]);
        $this->put($edit, [...$fields, 'measure_drive' => '0', 'notes' => 'Pause am See', 'distance_km' => '', 'duration_minutes' => ''])
            ->assertSessionHasNoErrors();
        $this->assertSame('Pause am See', $drive->fresh()->notes);
        $this->assertNull($drive->fresh()->distance_km);
        $this->assertSame(1, $trip->stops()->count());
        Http::assertNothingSent();
    }

    public function test_outbound_drive_park_visit_and_return_share_one_day_without_bookings(): void
    {
        $trip = Trip::factory()->create(['start_date' => '2027-06-06']);
        $day = '2027-06-08';
        $this->actingAs($trip->user);
        $store = route('trips.stops.store', $trip);
        $planUrl = route('trips.show', [$trip, 'tag' => $day]).'#tagesplan';
        $drive = [
            'kind' => 'drive', 'start_date' => $day, 'start_time' => '08:20', 'start_timezone' => 'America/New_York',
            'start_location' => 'Parkhotel', 'end_location' => 'Freizeitpark',
            'distance_km' => '12.75', 'duration_minutes' => 35,
        ];
        $activity = [
            'kind' => 'activity', 'start_date' => $day, 'title' => 'Parkbesuch',
            'start_time' => '09:00', 'end_time' => '17:30', 'start_location' => 'Haupteingang',
            'notes' => 'Fastpass gekauft, gültig ab 10 Uhr.',
        ];
        $this->get(route('trips.show', $trip))->assertOk()->assertSeeText('Fahrt hinzufügen')->assertSeeText('Aktivität planen');
        $this->get(route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $day]))
            ->assertOk()->assertSee($day)->assertSee('name="distance_km"', false);
        $firstSave = $this->post($store, $drive)->assertSessionHasNoErrors();
        $outbound = $trip->stops()->sole();
        $firstSave->assertRedirect($outbound->dayPlanUrl());
        $returnUrl = route('trips.stops.create', [$trip, 'kind' => 'drive', 'return_from' => $outbound->id]);
        $this->get($returnUrl)->assertOk()->assertViewHas('stop', fn ($stop) =>
            $stop->start_location === 'Freizeitpark' && $stop->end_location === 'Parkhotel'
            && $stop->start_date->toDateString() === $day && $stop->start_time === null
            && $stop->start_timezone === 'America/New_York' && $stop->duration_minutes === 35 && (float) $stop->distance_km === 12.75
        );
        config(['ai.routing_key' => 'test-only']);
        $this->get($returnUrl)->assertOk()->assertViewHas('stop', fn ($stop) => $stop->distance_km === null && $stop->duration_minutes === null)
            ->assertSee('name="measure_drive" value="1" checked', false);
        $this->assertDatabaseCount('itinerary_stops', 1);
        $returnSave = $this->post($store, [...$drive, 'start_time' => '18:00', 'start_location' => 'Freizeitpark', 'end_location' => 'Parkhotel'])
            ->assertSessionHasNoErrors();
        $returnSave->assertRedirect($trip->stops()->where('start_location', 'Freizeitpark')->sole()->dayPlanUrl());
        $this->post($store, $activity)->assertSessionHasNoErrors()->assertRedirect($planUrl);

        $response = $this->get($planUrl)->assertOk()->assertSee($returnUrl)
            ->assertSeeTextInOrder(['Parkhotel → Freizeitpark', 'Geplante Ankunft 08:55', 'Parkbesuch', 'Ende 17:30', $activity['notes'], 'Freizeitpark → Parkhotel'])
            ->assertSeeText('12,75 km · 35 Min.')->assertSeeText('Fahrten gesamt · 25,5 km · 1 Std. 10 Min.');
        $this->assertSame(['Autofahrt', 'Aktivität', 'Autofahrt'], $response->viewData('plan')['days'][$day]->pluck('label')->all());
        $this->get(route('trips.show', [$trip, 'plan' => 'fluege']))->assertOk()
            ->assertDontSeeText('Parkbesuch')->assertDontSeeText('Parkhotel → Freizeitpark')->assertDontSeeText('Fahrten gesamt');

        $visit = $trip->stops()->where('kind', 'activity')->sole();
        $this->get(route('trips.stops.edit', [$trip, $visit]))->assertOk()->assertSee($activity['notes']);
        $this->put(route('trips.stops.update', [$trip, $visit]), [...$activity, 'end_time' => '', 'notes' => ''])
            ->assertSessionHasNoErrors()->assertRedirect($planUrl);
        $this->get($planUrl)->assertDontSeeText($activity['notes'])->assertDontSeeText('Ende 17:30');
        $this->delete(route('trips.stops.destroy', [$trip, $outbound]))->assertRedirect($planUrl);
        $this->get($planUrl)->assertDontSeeText('Parkhotel → Freizeitpark')->assertSeeText('Freizeitpark → Parkhotel');
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_drives_with_open_estimates_and_drives_across_midnight(): void
    {
        $trip = Trip::factory()->create();
        $this->actingAs($trip->user);
        $drive = [
            'kind' => 'drive', 'start_date' => '2027-06-06', 'start_location' => 'Flughafen', 'end_location' => 'Hotel',
            'start_time' => '23:40', 'start_timezone' => 'America/New_York', 'duration_minutes' => 35, 'distance_km' => '18',
        ];
        $this->post(route('trips.stops.store', $trip), $drive)->assertSessionHasNoErrors();
        $this->post(route('trips.stops.store', $trip), [
            'kind' => 'drive', 'start_date' => '2027-06-06', 'start_location' => 'Hotel', 'end_location' => 'Park',
        ])->assertSessionHasNoErrors();
        $this->get(route('trips.show', $trip))->assertOk()
            ->assertSeeText('Geplante Ankunft 07.06.2027 00:15 America/New_York')
            ->assertSeeText('18 km · 35 Min.')->assertSeeText('Hotel → Park')->assertDontSeeText('Fahrten gesamt');
    }

    public function test_planning_fields_and_return_drive_templates_are_scoped_to_their_trip_and_type(): void
    {
        $trip = Trip::factory()->create();
        $other = Trip::factory()->create();
        $booking = $trip->bookings()->create(['category' => 'ticket', 'title' => 'Ticket', 'amount' => 20]);
        $drive = [
            'kind' => 'drive', 'start_date' => '2027-06-08', 'start_location' => 'Hotel', 'end_location' => 'Park',
        ];
        $store = route('trips.stops.store', $trip);
        $this->actingAs($trip->user);
        $this->post($store, [...$drive, 'booking_id' => $booking->id])->assertSessionHasErrors();
        $this->post($store, [...$drive, 'distance_km' => '-1', 'duration_minutes' => '3.5', 'end_location' => ''])
            ->assertSessionHasErrors(['end_location', 'distance_km', 'duration_minutes']);
        $this->post($store, ['kind' => 'activity', 'start_date' => '2027-06-08', 'start_time' => '12:00', 'end_time' => '10:00', 'title' => 'Besuch'])
            ->assertSessionHasErrors('end_time');
        $this->post($store, $drive)->assertSessionHasNoErrors();
        $saved = $trip->stops()->sole();
        $this->put(route('trips.stops.update', [$trip, $saved]), [...$drive, 'kind' => 'activity', 'title' => 'Besuch'])
            ->assertSessionHasErrors('kind');

        $viewer = User::factory()->create();
        $trip->sharedUsers()->attach($viewer, ['role' => 'reader']);
        $this->actingAs($viewer)->get(route('trips.show', $trip))->assertOk()
            ->assertSeeText('Hotel → Park')->assertDontSeeText('Fahrt hinzufügen')->assertDontSeeText('Rückfahrt planen');
        $this->post($store, $drive)->assertForbidden();
        $this->get(route('trips.stops.create', [$trip, 'kind' => 'drive', 'return_from' => $saved->id]))->assertForbidden();
        $this->actingAs($other->user)->get(route('trips.stops.create', [$other, 'kind' => 'drive', 'return_from' => $saved->id]))->assertNotFound();
    }
}

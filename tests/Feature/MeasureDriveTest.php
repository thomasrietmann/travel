<?php

namespace Tests\Feature;

use App\Models\ItineraryStop;
use App\Models\Trip;
use App\Models\User;
use App\Services\DriveRouting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MeasureDriveTest extends TestCase
{
    public function test_editor_fills_missing_values_from_day_plan_and_gets_an_arrival_time(): void
    {
        config(['ai.routing_key' => 'test-only']);
        $trip = Trip::factory()->create();
        $stop = $this->drive($trip, ['duration_minutes' => 35, 'start_time' => '08:00']);
        $editor = User::factory()->create();
        $trip->sharedUsers()->attach($editor, ['role' => 'editor']);
        $before = ['url' => 'https://example.org', 'title' => 'Quelle'];
        $stop->forceFill(['planning_sources' => [$before]])->save();
        $routing = $this->mock(DriveRouting::class);
        $routing->shouldReceive('measure')->once()->with('Bahnhof', 'Park')->andReturn(['distance_km' => 11.5, 'duration_minutes' => 21]);

        $date = $stop->start_date->toDateString();
        $day = route('trips.show', [$trip, 'tag' => $date]);
        $measure = route('trips.stops.measure', [$trip, $stop]);
        $this->actingAs($editor)->get($day)->assertOk()->assertSee($measure)
            ->assertSeeText('Distanz berechnen')->assertSeeText('Start und Ziel gehen an openrouteservice.');
        $this->post($measure, ['route_version' => $stop->driveRouteVersion(), 'duration_minutes' => 500])
            ->assertRedirect($day.'#fahrt-'.$stop->id)->assertSessionHas('status');
        $stop->refresh();
        $this->assertSame('11.50', $stop->distance_km);
        $this->assertSame(35, $stop->duration_minutes);
        $this->assertEquals([$before, DriveRouting::SOURCE], $stop->planning_sources);
        $this->get($day)->assertOk()->assertDontSee($measure)->assertSeeText('Geplante Ankunft 08:35')->assertSeeText('11,5 km');
        $this->post($measure, ['route_version' => $stop->driveRouteVersion()])->assertRedirect($day.'#fahrt-'.$stop->id);
    }

    public function test_current_route_and_user_estimates_win_over_inflight_calculation(): void
    {
        $trip = Trip::factory()->create();
        $stop = $this->drive($trip);
        $url = route('trips.stops.measure', [$trip, $stop]);
        $params = ['route_version' => $stop->driveRouteVersion()];
        $routing = $this->mock(DriveRouting::class);
        $routing->shouldReceive('measure')->once()->andReturnUsing(function () use ($stop) {
            $stop->update(['end_location' => 'Anderer Park']);

            return ['distance_km' => 24, 'duration_minutes' => 21];
        });
        $this->actingAs($trip->user)->post($url, $params)->assertRedirect(route('trips.stops.edit', [$trip, $stop]))->assertSessionHas('error');
        $this->assertNull($stop->refresh()->distance_km);
        $this->post($url, $params)->assertSessionHas('error');
        $routing = $this->mock(DriveRouting::class);
        $routing->shouldReceive('measure')->once()->andReturnUsing(function () use ($stop) {
            $stop->update(['distance_km' => 12.25]);

            return ['distance_km' => 24, 'duration_minutes' => 21];
        });
        $this->post($url, ['route_version' => $stop->driveRouteVersion()])->assertSessionHas('status');
        $this->assertSame('12.25', $stop->refresh()->distance_km);
        $this->assertSame(21, $stop->duration_minutes);
    }

    public function test_ambiguous_or_missing_location_can_be_corrected_without_changing_the_drive(): void
    {
        config(['ai.routing_key' => 'test-only']);
        $trip = Trip::factory()->create();
        $stop = $this->drive($trip);
        $edit = route('trips.stops.edit', [$trip, $stop]);
        $measure = route('trips.stops.measure', [$trip, $stop]);
        $point = fn ($label, $lon) => ['properties' => ['confidence' => 0.9, 'label' => $label], 'geometry' => ['coordinates' => [$lon, 47]]];
        Http::fake(['https://api.heigit.org/pelias/*' => Http::response(['features' => [$point('Bahnhof Nord', 8), $point('Bahnhof Süd', 9)]])]);
        $this->actingAs($trip->user)->post($measure, ['route_version' => $stop->driveRouteVersion()])->assertRedirect($edit);
        $this->get($edit)->assertOk()->assertSeeText('Bahnhof Nord')->assertSeeText('Bahnhof Süd')->assertSee('value="Bahnhof"', false)
            ->assertSee('name="measure_drive" value="1" checked', false);
        $this->assertNull($stop->refresh()->duration_minutes);
        $stop->update(['start_location' => null]);
        $this->post($measure, ['route_version' => $stop->driveRouteVersion()])->assertRedirect($edit)->assertSessionHas('error');
        $this->get(route('trips.show', $trip))->assertOk()->assertSeeText('Fahrorte ergänzen')->assertDontSee($measure);
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
    }

    public function test_only_editors_of_this_trip_can_measure_a_drive_and_missing_key_does_not_dispatch(): void
    {
        $trip = Trip::factory()->create();
        $stop = $this->drive($trip);
        $url = route('trips.stops.measure', [$trip, $stop]);
        $data = ['route_version' => $stop->driveRouteVersion()];
        $viewer = User::factory()->create();
        $trip->sharedUsers()->attach($viewer, ['role' => 'reader']);
        $this->actingAs($viewer)->post($url, $data)->assertForbidden();
        $this->get(route('trips.show', $trip))->assertDontSee($url);
        $other = Trip::factory()->create();
        $this->actingAs($other->user)->post($url, $data)->assertForbidden();
        $this->post(route('trips.stops.measure', [$other, $stop]), $data)->assertNotFound();
        $activity = $trip->stops()->create(['kind' => 'activity', 'title' => 'Mittagessen', 'start_date' => '2027-06-08']);
        $this->actingAs($trip->user)->post(route('trips.stops.measure', [$trip, $activity]))->assertNotFound();
        config(['ai.routing_key' => null]);
        $this->get(route('trips.show', $trip))->assertOk()->assertSeeText('Fahrdaten eintragen')->assertDontSee($url);
        $this->post($url, $data)->assertRedirect(route('trips.stops.edit', [$trip, $stop]))->assertSessionHas('error');
        Http::assertNothingSent();
    }

    private function drive(Trip $trip, array $fields = []): ItineraryStop
    {
        return $trip->stops()->create($fields + ['kind' => 'drive', 'title' => 'Autofahrt', 'start_date' => '2027-06-08',
            'start_location' => 'Bahnhof', 'end_location' => 'Park']);
    }
}

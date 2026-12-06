<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Services\DriveLocationChoices;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DriveLocationChoiceTest extends TestCase
{
    public function test_confirmed_hotel_point_and_resolved_destination_are_used_without_another_search(): void
    {
        config(['ai.routing_key' => 'test-only']);
        $trip = Trip::factory()->create();
        $form = route('trips.stops.create', [$trip, 'kind' => 'drive']);
        $store = route('trips.stops.store', $trip);
        $fields = [
            'kind' => 'drive', 'start_date' => '2027-06-08', 'start_time' => '06:00',
            'start_location' => 'Parkhotel', 'end_location' => 'Testflughafen', 'measure_drive' => 1,
        ];
        $feature = fn ($label, $lon) => ['properties' => ['label' => $label, 'confidence' => 0.95], 'geometry' => ['coordinates' => [$lon, 47.5]]];
        Http::fake([
            'https://api.heigit.org/pelias/*' => Http::sequence()
                ->push(['features' => [$feature('Parkhotel, Linden', 8.1), $feature('Parkhotel, Seedorf', 8.2)]])
                ->push(['features' => [$feature('Testflughafen', 8.3)]]),
            'https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 12750, 'duration' => 1200]]]]),
        ]);
        $this->actingAs($trip->user)->from($form)->post($store, $fields)->assertRedirect($form)->assertSessionHasErrors('drive_routing');
        $page = $this->get($form)->assertOk()->assertSeeText('Parkhotel, Linden')->assertSeeText('Parkhotel, Seedorf')
            ->assertSee('value="06:00"', false)->assertSee('name="route_choice[start_location]"', false)
            ->assertDontSee('name="route_choice[end_location]"', false);
        $token = $page->viewData('routingChoicesToken');
        $options = $page->viewData('routingChoices')['start_location']['options'];
        $choice = collect($options)->first(fn ($option) => str_contains($option['label'], 'Seedorf'));
        $this->post($store, [...$fields, 'route_choices_token' => $token, 'route_choice' => ['start_location' => '0, 0']])
            ->assertSessionHasErrors('route_choice.start_location');
        $this->assertSame(0, $trip->stops()->count());
        Http::assertSentCount(2);
        $this->post($store, [...$fields, 'route_choices_token' => $token, 'route_choice' => ['start_location' => $choice['coordinates']]])
            ->assertSessionHasNoErrors()->assertRedirect();
        $stop = $trip->stops()->sole();
        $this->assertSame(['Parkhotel', 'Testflughafen', '06:00', '12.75', 20], [
            $stop->start_location, $stop->end_location, substr($stop->start_time, 0, 5), $stop->distance_km, $stop->duration_minutes,
        ]);
        Http::assertSent(fn (Request $request) => $request->method() === 'POST' && $request['coordinates'] === [[8.2, 47.5], [8.3, 47.5]]);
        Http::assertSentCount(3);
    }

    public function test_editing_a_place_or_turning_off_routing_overrides_any_previous_choice(): void
    {
        config(['ai.routing_key' => 'test-only']);
        $trip = Trip::factory()->create();
        $fields = ['kind' => 'drive', 'start_date' => '2027-06-08', 'start_location' => 'Parkhotel', 'end_location' => '47.5, 8.3'];
        $choices = ['start_location' => ['query' => 'Parkhotel', 'options' => [['label' => 'Hotel am See', 'coordinates' => '47.5, 8.1']]]];
        $token = DriveLocationChoices::token($choices, $trip);
        $this->assertSame([], DriveLocationChoices::read($token, Trip::factory()->create()));
        $this->assertSame([], DriveLocationChoices::read('falscher-token', $trip));
        $store = route('trips.stops.store', $trip);
        $this->actingAs($trip->user)->post($store, [...$fields, 'route_choices_token' => $token, 'measure_drive' => 0])->assertSessionHasNoErrors();
        $this->assertNull($trip->stops()->sole()->duration_minutes);
        Http::assertNothingSent();
        Http::fake(['https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 5000, 'duration' => 500]]]])]);
        $this->post($store, [...$fields, 'start_location' => '47.5, 8.2', 'route_choices_token' => $token,
            'route_choice' => ['start_location' => '47.5, 8.1'], 'measure_drive' => 1])->assertSessionHasNoErrors();
        Http::assertSent(fn (Request $request) => $request['coordinates'] === [[8.2, 47.5], [8.3, 47.5]]);
        Http::assertSentCount(1);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\TripPlanningDraft;
use App\Services\TripPlanningContext;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TripPlannerDriveCorrectionTest extends TestCase
{
    private const DAY = '2027-06-08';
    private const IDEA = [
        'category' => 'drive', 'title' => 'Transfer zum Park', 'description' => 'Transfer', 'date' => self::DAY,
        'from_location' => 'Parkhotel', 'to_location' => 'Park', 'start_time' => '08:00', 'sources' => [],
    ];
    private const CORRECTION = [
        'day' => self::DAY, 'from_location' => '47.00, 8.00', 'to_location' => '47.15, 8.15',
        'measure_drive' => 1, 'start_time' => '07:20',
    ];

    public function test_stale_draft_is_rejected_before_sending_corrected_addresses(): void
    {
        [$trip, $draft] = $this->draft();
        $trip->stops()->create(['kind' => 'activity', 'title' => 'Extra Eintritt', 'start_date' => self::DAY]);
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $draft->id, ...self::CORRECTION])
            ->assertRedirect()->assertSessionHas('status', fn ($message) => str_contains($message, 'Reisedaten haben sich geändert'));
        Http::assertNothingSent();
        $this->assertSame([], $draft->fresh()->content['accepted']);
        $this->assertSame(0, $trip->stops()->where('kind', 'drive')->count());
    }

    public function test_user_edit_during_routing_is_rechecked_before_saving(): void
    {
        [$trip, $draft] = $this->draft();
        Http::fake(function () use ($trip) {
            $this->assertSame(0, $trip->getConnection()->transactionLevel());
            $trip->update(['destination' => 'Neuer Zielort']);

            return Http::response(['routes' => [['summary' => ['duration' => 1800, 'distance' => 17000]]]]);
        });
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $draft->id, ...self::CORRECTION])
            ->assertRedirect()->assertSessionHas('status', fn ($message) => str_contains($message, 'Reisedaten haben sich geändert'));
        Http::assertSentCount(1);
        $this->assertSame([], $draft->fresh()->content['accepted']);
        $this->assertSame(0, $trip->stops()->count());
    }

    public function test_failed_routing_preserves_only_the_selected_cards_corrections_and_allows_retry(): void
    {
        [$trip, $draft] = $this->draft();
        Http::fake(['https://api.heigit.org/openrouteservice/*' => Http::sequence()->push([], 429)
            ->push(['routes' => [['summary' => ['duration' => 1800, 'distance' => 17000]]]])]);
        $url = route('trips.planner.apply', [$trip, 1]);
        $payload = ['draft_id' => $draft->id, ...self::CORRECTION];
        $page = route('trips.planner.show', [$trip, 'day' => self::DAY]);
        $this->post($url, $payload)->assertRedirect($page.'#vorschlaege')
            ->assertSessionHasErrors('measure_drive')->assertSessionHasInput('idea_index', 1)
            ->assertSessionHasInput('start_time', self::CORRECTION['start_time'])
            ->assertSessionHasInput('from_location', self::CORRECTION['from_location'])
            ->assertSessionHasInput('to_location', self::CORRECTION['to_location']);
        $response = $this->get($page)->assertOk()->assertSeeText('Anfragelimit erreicht.', escape: false);
        foreach (['from_location', 'to_location', 'start_time'] as $key) {
            $this->assertSame(1, substr_count($response->getContent(), 'value="'.self::CORRECTION[$key].'"'));
        }
        $this->assertDatabaseCount('itinerary_stops', 0);
        $this->post($url, $payload)->assertSessionHasNoErrors();
        $this->post($url, $payload)->assertSessionHas('status', 'Dieser Vorschlag wurde bereits übernommen.');
        $ride = $trip->stops()->sole();
        $this->assertSame(self::CORRECTION['from_location'], $ride->start_location);
        $this->assertSame(self::CORRECTION['to_location'], $ride->end_location);
        $this->assertSame('07:20', substr($ride->start_time, 0, 5));
        $this->assertSame('17.00', $ride->distance_km);
        Http::assertSentCount(2);
    }

    public function test_verified_route_with_unchanged_endpoints_is_reused(): void
    {
        [$trip, $draft] = $this->draft(['route' => ['from' => 'Parkhotel', 'to' => 'Park', 'distance_km' => 13.6, 'duration_minutes' => 20]]);
        $this->post(route('trips.planner.apply', [$trip, 0]), [
            'draft_id' => $draft->id, ...self::CORRECTION, 'from_location' => self::IDEA['from_location'], 'to_location' => self::IDEA['to_location'],
        ])->assertSessionHasNoErrors();
        $this->assertSame('13.60', $trip->stops()->sole()->distance_km);
        Http::assertNothingSent();
    }

    private function draft(array $updates = []): array
    {
        $trip = Trip::factory()->create(['start_date' => self::DAY, 'end_date' => self::DAY]);
        config(['ai.routing_key' => 'test-only', 'ai.openai.api_key' => 'test-only']);
        $this->actingAs($trip->user);
        $draft = TripPlanningDraft::create([
            'user_id' => $trip->user_id, 'trip_id' => $trip->id,
            'fingerprint' => TripPlanningDraft::fingerprint(app(TripPlanningContext::class)->forTrip($trip)),
            'content' => ['day' => self::DAY, 'destination' => 'Rust', 'routing' => true, 'research' => false, 'focus' => 'drive',
                'wishes' => '', 'questions' => [], 'accepted' => [],
                'suggestions' => [[...self::IDEA, ...$updates], [...self::IDEA, 'title' => 'Rückfahrt', 'from_location' => 'Park', 'to_location' => 'Parkhotel']]],
        ]);

        return [$trip, $draft];
    }
}

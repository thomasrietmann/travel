<?php

namespace Tests\Feature;

use App\Services\DriveRouting;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DriveRoutingChoicesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.routing_key' => 'test-only']);
    }

    public function test_two_ambiguous_ends_have_separate_bounded_choices_and_selection_uses_only_directions(): void
    {
        $start = [
            $this->hit('Park', [8.5, 47.2], 0.95, ['street' => 'Seestrasse', 'housenumber' => '10', 'locality' => 'Thalwil']),
            $this->hit('Park', [8.5, 47.20005], 0.95),
            $this->hit('Park', [8.6, 47.3], 0.94, ['locality' => 'Küsnacht']),
            $this->hit('Kaputter Punkt', [-500, -150]),
            $this->hit('Zu weit gegriffen', [8.7, 47.4], 0.2),
            $this->hit('Ausserhalb des Limits', [9.2, 47.4]),
        ];
        $end = [$this->hit('Hotel Stadt', [8.8, 47.6]), $this->hit('Hotel Stadt', [8.9, 47.7])];
        Http::fake([
            'https://api.heigit.org/pelias/*' => Http::sequence()->push(['features' => $start])->push(['features' => $end]),
            'https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 8500, 'duration' => 480]]]]),
        ]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $this->assertNull($routing->measure('Ein Park', 'Ein Hotel'));
        $this->assertSame(['start_location', 'end_location'], array_keys($routing->choices));
        $choices = $routing->choices;
        $this->assertSame('Ein Park', $choices['start_location']['query']);
        $this->assertSame('Ein Hotel', $choices['end_location']['query']);
        $this->assertSame(['Park, Seestrasse 10, Thalwil', 'Park, Küsnacht'], array_column($choices['start_location']['options'], 'label'));
        $this->assertSame(['47.2000000, 8.5000000', '47.3000000, 8.6000000'], array_column($choices['start_location']['options'], 'coordinates'));
        $labels = array_column($choices['end_location']['options'], 'label');
        $this->assertCount(2, array_unique($labels));
        $this->assertSame('Wähle für Start und Ziel jeweils den passenden Kartenpunkt.', $routing->failure);
        Http::assertSentCount(2);

        $from = $choices['start_location']['options'][1]['coordinates'];
        $to = $choices['end_location']['options'][0]['coordinates'];
        $result = $routing->measure($from, $to);
        $this->assertSame(8.5, $result['distance_km']);
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['coordinates'] === [[8.6, 47.3], [8.8, 47.6]]);
        $this->assertSame([], $routing->choices);
        $this->assertSame('', $routing->failure);
        $this->assertNull($routing->measure('Ein Park', 'Ein Hotel'));
        $this->assertSame($choices, $routing->choices);
        Http::assertSentCount(3);
    }

    public function test_unambiguous_opposite_end_is_retained_in_either_direction_and_missing_hits_short_circuit(): void
    {
        $ambiguous = ['features' => [$this->hit('A', [8, 47]), $this->hit('B', [9, 48])]];
        Http::fake(['https://api.heigit.org/pelias/*' => Http::sequence()
            ->push($ambiguous)->push(['features' => [$this->hit('Parkhotel', [8.5, 47.2], 0.99)]])->push(['features' => []])]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $expected = ['query' => 'Hotel', 'options' => [], 'resolved' => '47.2000000, 8.5000000'];
        $this->assertNull($routing->measure('Bahnhof', 'Hotel'));
        $this->assertSame($expected, $routing->choices['end_location']);
        $this->assertArrayNotHasKey('resolved', $routing->choices['start_location']);
        $this->assertNull($routing->measure('Hotel', 'Bahnhof'));
        $this->assertSame($expected, $routing->choices['start_location']);
        $this->assertCount(2, $routing->choices['end_location']['options']);
        Http::assertSentCount(2);
        $this->assertNull($routing->measure('Kein Treffer', 'Anderes Ziel'));
        $this->assertSame([], $routing->choices);
        $this->assertStringContainsString('kein Treffer', $routing->failure);
        Http::assertSentCount(3);
    }

    public function test_background_agent_stops_after_ambiguous_start_and_result_isolated_from_interactive_mode(): void
    {
        Http::fake(['https://api.heigit.org/pelias/*' => Http::sequence()->push([
            'features' => [$this->hit('Park A', [8, 47]), $this->hit('Park B', [9, 48])],
        ])->push(['features' => [$this->hit('Hotel', [9.4, 48.1])]])]);
        $routing = new DriveRouting;
        $this->assertNull($routing->measure('Park', 'Hotel'));
        $this->assertSame([], $routing->choices);
        Http::assertSentCount(1);
        $routing->interactive = true;
        $this->assertNull($routing->measure('Park', 'Hotel'));
        $this->assertCount(2, $routing->choices['start_location']['options']);
        $this->assertSame('48.1000000, 9.4000000', $routing->choices['end_location']['resolved']);
        $routing->interactive = false;
        $this->assertNull($routing->measure('Park', 'Hotel'));
        $this->assertSame([], $routing->choices);
        Http::assertSentCount(2);
    }

    public function test_a_weak_plausible_result_requires_user_selection_and_invalid_points_are_never_selectable(): void
    {
        Http::fake(['https://api.heigit.org/pelias/*' => Http::response(['features' => [
            $this->hit('Invalid', [900, 0], 1), $this->hit('Möglich', [8.4, 47.3], 0.74),
            $this->hit('Keine Adresse', ['bad', 0]), $this->hit('   ', [8.9, 47.7]),
        ]])]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $this->assertNull($routing->measure('Park', '47.9, 8.95'));
        $this->assertSame([['label' => 'Möglich', 'coordinates' => '47.3000000, 8.4000000']], $routing->choices['start_location']['options']);
        Http::assertSentCount(1);
    }

    public function test_invalid_strong_competitor_prevents_automatic_selection_and_mixed_numeric_types_represent_the_same_point(): void
    {
        Http::fake(['https://api.heigit.org/pelias/*' => Http::sequence()->push(['features' => [
            $this->hit('Bahnhof', [8, 47], 0.95), $this->hit('Ungültiger Ort', [8, 370], 0.94),
        ]])->push(['features' => [$this->hit('Hotel', [8, 47.0], 1)]])]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $this->assertNull($routing->measure('Station', '47.1, 8.1'));
        $this->assertSame([['label' => 'Bahnhof', 'coordinates' => '47.0000000, 8.0000000']], $routing->choices['start_location']['options']);
        $this->assertNull($routing->measure('Hotel', '47.0, 8.0'));
        $this->assertStringContainsString('denselben Kartenpunkt', $routing->failure);
        Http::assertSentCount(2);
    }

    public function test_hotel_to_airport_terminal_uses_matching_street_addresses_for_the_route(): void
    {
        $start = 'Holiday Inn Express & Suites Linden – Newark South';
        $end = 'EWR Terminal A';
        Http::fake([
            'https://api.heigit.org/pelias/*' => Http::sequence()->push(['features' => [
                $this->hit('Holiday Inn Express & Suites, Zanesville, OH, USA', [-82, 40], 1),
                $this->hit('West Edgar Road, Linden, NJ, USA', [-74.2, 40.62], 1),
                $this->hit('750 W. Edgar Rd, Linden, NJ, USA', [-74.25, 40.62], 0.95),
            ]])->push(['features' => [
                $this->hit('Newark Liberty International Airport, Newark, NJ, USA', [-74.17, 40.69], 1),
                $this->hit('6 Earhart Dr, Newark, NJ, USA', [-74.18, 40.68], 0.98),
            ]]),
            'https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 15000, 'duration' => 1200]]]]),
        ]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $route = $routing->measure($start, $end);
        $this->assertSame(20, $route['duration_minutes']);
        $this->assertSame([], $routing->choices);
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'text=750 West Edgar Road, Linden, NJ, USA'));
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'text=6 Earhart Drive, Newark, NJ, USA'));
        Http::assertSent(fn ($request) => $request->method() === 'POST' && $request['coordinates'] === [[-74.25, 40.62], [-74.18, 40.68]]);
        Http::assertSentCount(3);
    }

    public function test_terminal_search_rejects_airport_centres_wrong_terminals_and_unrelated_places(): void
    {
        Http::fake(['https://api.heigit.org/pelias/*' => Http::sequence()->push(['features' => []])->push(['features' => [
            $this->hit('Newark Liberty International Airport, Newark, NJ', [-74, 40], 1),
            $this->hit('EWR Betriebsstelle, Austria', [10, 47], 1),
            $this->hit('Terminal B, EWR, Parking Lot A', [-74, 40], 1),
            $this->hit('Terminal A, JFK', [-73, 40], 1),
        ]])]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $this->assertNull($routing->measure('40.6, -74.2', 'EWR Terminal A'));
        $this->assertSame([], $routing->choices);
        $this->assertStringContainsString('EWR Terminal A', $routing->failure);
        Http::assertSentCount(2);
    }

    public function test_other_branches_are_filtered_even_when_the_provider_ranks_them_above_the_local_hotel(): void
    {
        $wrong = array_fill(0, 6, $this->hit('Grand Hotel, Bern', [7.44, 46.95], 1));
        Http::fake(['https://api.heigit.org/pelias/*' => Http::response(['features' => [
            ...$wrong, $this->hit('Grand Hôtel, Genève', [6.14, 46.2], 0.72),
        ]])]);
        $routing = new DriveRouting;
        $routing->interactive = true;
        $this->assertNull($routing->measure('Grand Hotel Genève', '46.19, 6.15'));
        $this->assertSame(['Grand Hôtel, Genève'], array_column($routing->choices['start_location']['options'], 'label'));
        Http::assertSentCount(1);
    }

    private function hit(string $label, array $coordinates, float $score = 0.95, array $address = []): array
    {
        return [
            'properties' => ['label' => $label, 'confidence' => $score, ...$address],
            'geometry' => ['type' => 'Point', 'coordinates' => $coordinates],
        ];
    }
}

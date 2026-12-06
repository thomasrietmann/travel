<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\TripPlanningDraft;
use App\Models\User;
use App\Services\ProcessLock;
use App\Services\TripPlanningAgent;
use App\Services\TripPlanningContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class TripPlannerTest extends TestCase
{
    use \Tests\Support\FakesPlanningSession;

    private const DAY = '2027-05-08';

    private const MEAL = [
        'category' => 'meal', 'date' => self::DAY, 'title' => 'Mittagessen am See',
        'from_location' => null, 'to_location' => 'Seerestaurant',
    ];

    private const DRIVE = [
        'category' => 'drive', 'date' => self::DAY, 'title' => 'Fahrt zum Park',
        'from_location' => 'Hotel am See', 'to_location' => 'Eingang West',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.openai.api_key' => 'test-only']);
    }

    public function test_reviewed_meal_and_drive_reach_the_itinerary_only_after_individual_approval(): void
    {
        $trip = $this->trip();
        $booking = $trip->bookings()->create([
            'category' => 'hotel', 'title' => 'Hotel am See', 'booking_status' => 'confirmed',
            'start_date' => self::DAY, 'end_date' => '2027-05-09', 'amount' => '9876.54',
            'booking_reference' => 'PRIVATE-REF', 'notes' => 'PRIVATE-BOOKING-NOTE',
        ]);
        $trip->stops()->create([
            'kind' => 'activity', 'title' => 'Parkbesuch', 'start_date' => self::DAY,
            'start_location' => 'Eingang West', 'start_time' => '10:30',
            'start_timezone' => 'Europe/Zurich', 'notes' => 'PRIVATE-STOP-NOTE',
        ]);
        $trip->bookings()->create(['category' => 'flight', 'title' => 'CANCELLED-TITLE', 'booking_status' => 'cancelled']);
        $trip->documents()->create(['title' => 'PRIVATE-RECEIPT', 'document_type' => 'other', 'file_path' => 'PRIVATE-PATH']);
        $original = $booking->fresh()->getRawOriginal();

        $source = ['title' => 'Ausflugsführer am See', 'url' => 'https://example.org/ausflug'];
        $candidates = [self::MEAL, self::DRIVE, [...self::MEAL, 'title' => 'Zweites Hotel buchen', 'category' => 'hotel']];
        $ideas = array_map(fn ($candidate) => [...$candidate, 'description' => 'Hinweis zu '.$candidate['title'], 'source_ids' => [1]], $candidates);
        $this->sessionFake($candidates, json_encode(['suggestions' => $ideas, 'questions' => []]), [
            'https://api.openai.com/v1/responses' => Http::response(['status' => 'completed', 'output' => [
                ['type' => 'web_search_call', 'status' => 'completed', 'action' => ['sources' => [$source]]],
                ['type' => 'message', 'content' => [['type' => 'output_text', 'text' => 'Der Park und das Restaurant liegen am See.']]],
            ]]),
        ]);

        $this->actingAs($trip->user)->get(route('trips.show', $trip))->assertOk()->assertSee(route('trips.planner.show', $trip));
        $this->get(route('trips.planner.show', $trip))->assertOk()->assertSeeText('Hotel am See')->assertSeeText('Europe/Zurich');
        Http::assertNothingSent();
        $this->generate($trip, [
            'destination' => 'Luzern', 'focus' => 'overview', 'wishes' => 'Pause am See', 'research' => 1,
        ])->assertRedirect(route('trips.planner.show', $trip).'#vorschlaege');
        $search = Http::recorded()->first()[0];
        $this->assertSame(['destination' => 'Luzern', 'focus' => 'Gesamte Reise'], json_decode($search['input'], true));
        $sent = $this->toolResults()[0]['reiseauftrag'];
        $this->assertSame(['Familienferien', 'Pause am See'], [$sent['type'], $sent['wishes']]);
        $this->assertSame(['Hotel am See'], array_column($sent['bookings'], 'title'));
        $this->assertSame(['10:30', 'Europe/Zurich', 'Eingang West'], [
            $sent['stops'][0]['start_time'], $sent['stops'][0]['start_timezone'], $sent['stops'][0]['start_location'],
        ]);
        $checks = $this->toolResults()[1]['checks'];
        $this->assertSame([true, true, false], array_column($checks, 'fits'));
        foreach (Http::recorded()->pluck(0) as $request) {
            foreach (['PRIVATE-', '9876.54', 'CANCELLED-TITLE'] as $private) {
                $this->assertStringNotContainsString($private, $request->body());
            }
        }

        $draft = $this->get(route('trips.planner.show', $trip))->assertOk()->assertSee($source['url'])->viewData('draft');
        $this->assertSame([self::MEAL['title'], self::DRIVE['title']], array_column($draft['suggestions'], 'title'));
        $this->assertCount(1, $trip->stops()->get());
        $this->assertSame(2, $trip->bookings()->count());
        $apply = ['draft_id' => $draft['id'], 'title' => 'Ungeprüfter Clientwert', 'booking_id' => $booking->id];
        $this->post(route('trips.planner.apply', [$trip, 0]), $apply)->assertRedirect();
        $this->post(route('trips.planner.apply', [$trip, 0]), $apply)->assertRedirect();
        $this->post(route('trips.planner.apply', [$trip, 1]), $apply)->assertRedirect();

        $meal = $trip->stops()->where('planning_category', 'meal')->sole();
        $drive = $trip->stops()->where('planning_category', 'drive')->sole();
        $this->assertSame(['activity', self::MEAL['title'], 'Seerestaurant', null], [$meal->kind, $meal->title, $meal->start_location, $meal->booking_id]);
        $this->assertSame(['drive', 'Hotel am See', 'Eingang West', null], [$drive->kind, $drive->start_location, $drive->end_location, $drive->booking_id]);
        $this->assertEquals([$source], $meal->planning_sources);
        $this->assertSame($ideas[1]['description'], $drive->notes);
        $this->assertSame($original, $booking->fresh()->getRawOriginal());
        $this->assertSame(3, $trip->stops()->count());
        $this->get(route('trips.show', $trip))->assertOk()->assertSeeText('Verpflegung')->assertSeeText($ideas[1]['description'])->assertSee($source['url']);
        $this->assertSame('DELETE', Http::recorded()->last()[0]->method());
    }

    public function test_drafts_are_private_to_the_editing_user_and_scoped_to_the_trip(): void
    {
        $trip = $this->trip();
        $editor = User::factory()->create();
        $reader = User::factory()->create();
        $other = Trip::factory()->create(['user_id' => $trip->user_id]);
        $trip->sharedUsers()->attach($editor, ['role' => 'editor']);
        $trip->sharedUsers()->attach($reader, ['role' => 'reader']);
        $show = route('trips.planner.show', $trip);
        $apply = route('trips.planner.apply', [$trip, 0]);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->twice()->andReturn($this->plan());

        $this->actingAs($trip->user)->generate($trip, ['focus' => 'meal', 'wishes' => 'Persönlicher Entwurf'])->assertRedirect();
        $ownerId = $this->get($show)->assertOk()->viewData('draft')['id'];
        $this->post(route('trips.planner.apply', [$other, 0]), ['draft_id' => $ownerId])->assertNotFound();
        $this->actingAs($editor)->get($show)->assertOk()->assertDontSeeText('Persönlicher Entwurf')->assertViewHas('draft', fn ($draft) => $draft === null);
        $this->post($apply, ['draft_id' => $ownerId])->assertNotFound();
        $this->generate($trip, ['focus' => 'meal'])->assertRedirect();
        $editorId = $this->get($show)->assertOk()->viewData('draft')['id'];
        $this->assertNotSame($ownerId, $editorId);
        $this->post($apply, ['draft_id' => $editorId])->assertRedirect();
        $this->assertSame(1, $trip->stops()->count());

        foreach ([$reader, User::factory()->create()] as $unauthorized) {
            $this->actingAs($unauthorized)->get($show)->assertForbidden();
            $this->generate($trip, ['focus' => 'meal'])->assertForbidden();
            $this->post($apply, ['draft_id' => $ownerId])->assertForbidden();
        }
        $this->actingAs($reader)->get(route('trips.show', $trip))->assertOk()->assertDontSeeText('KI-Reiseplaner');
        Http::assertNothingSent();
    }

    public function test_a_user_edit_during_generation_makes_the_result_stale_before_application(): void
    {
        $trip = $this->trip();
        $booking = $trip->bookings()->create(['category' => 'ticket', 'title' => 'Eintritt', 'start_date' => self::DAY]);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()->andReturnUsing(function () use ($booking) {
            $booking->update(['notes' => 'Treffpunkt wurde verschoben.']);

            return $this->plan();
        });
        $this->actingAs($trip->user)->generate($trip, ['focus' => 'meal'])->assertRedirect();
        $page = $this->get(route('trips.planner.show', $trip))->assertOk();
        $draft = $page->viewData('draft');
        $this->assertTrue($draft['stale']);
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $draft['id']])->assertRedirect();
        $this->assertSame(0, $trip->stops()->count());
        $this->assertSame('Treffpunkt wurde verschoben.', $booking->fresh()->notes);
    }

    public function test_only_the_latest_successful_request_can_be_applied(): void
    {
        $trip = $this->trip();
        $mock = $this->mock(TripPlanningAgent::class);
        $mock->shouldReceive('generate')->once()->ordered()->andReturn($this->plan());
        $mock->shouldReceive('generate')->once()->ordered()->andThrow(new RuntimeException('Provider unavailable'));
        $mock->shouldReceive('generate')->once()->ordered()->andReturn($this->plan([...self::MEAL, 'title' => 'Vegetarisches Mittagessen']));
        $this->actingAs($trip->user)->generate($trip, ['focus' => 'overview'])->assertRedirect();
        $old = TripPlanningDraft::query()->sole();
        $this->generate($trip, ['focus' => 'meal'])->assertSessionHas('error');
        $this->assertSame($old->content, $old->fresh()->content);
        $this->travel(61)->seconds();
        $this->generate($trip, ['focus' => 'meal', 'wishes' => 'Vegetarisch'])->assertRedirect();
        $new = TripPlanningDraft::query()->sole();
        $this->assertNotSame($old->id, $new->id);
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $old->id])->assertNotFound();
        $this->post(route('trips.planner.apply', [$trip, 9]), ['draft_id' => $new->id])->assertNotFound();
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $new->id])->assertRedirect();
        $this->assertSame('Vegetarisches Mittagessen', $trip->stops()->sole()->title);
    }

    public function test_replanning_uses_a_new_trip_destination_and_keeps_a_deliberate_override_while_it_still_applies(): void
    {
        $trip = $this->trip();
        $trip->update(['destination' => 'Paris']);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()->andReturn($this->plan());
        $this->actingAs($trip->user)->generate($trip, [
            'focus' => 'overview', 'destination' => 'Paris und Versailles',
        ])->assertRedirect();
        $url = route('trips.planner.show', $trip);
        $trip->update(['notes' => 'Die Familie reist mit.']);
        $this->get($url)->assertOk()->assertSee('value="Paris und Versailles"', false);
        $trip->update(['destination' => 'Tokio']);
        $this->get($url)->assertOk()->assertSee('value="Tokio"', false)->assertDontSee('value="Paris und Versailles"', false);
    }

    public function test_open_form_must_show_the_latest_trip_and_bookings_before_the_agent_runs(): void
    {
        $trip = $this->trip();
        $url = route('trips.planner.show', $trip);
        $page = $this->actingAs($trip->user)->get($url)->assertOk();
        $version = $page->viewData('contextVersion');
        $page->assertSee('name="context_version" value="'.$version.'"', false);
        $trip->bookings()->create(['category' => 'ticket', 'title' => 'Neue Konzertbuchung', 'start_date' => self::DAY]);
        $this->mock(TripPlanningAgent::class)->shouldNotReceive('generate');
        $input = ['context_version' => $version, 'destination' => 'Altes Wunschziel', 'focus' => 'meal', 'wishes' => 'Vegetarisch', 'research' => 1];

        $this->post(route('trips.planner.generate', $trip), $input)->assertRedirect($url)->assertSessionHas('error')
            ->assertSessionHasInput('focus', 'meal')->assertSessionHasInput('wishes', 'Vegetarisch')
            ->assertSessionHasInput('research', 1)->assertSessionMissingInput('destination');
        $page = $this->get($url)->assertOk()->assertSeeText('Neue Konzertbuchung')->assertSeeText('Vegetarisch')
            ->assertDontSee('value="Altes Wunschziel"', false);
        $this->assertNotSame($version, $page->viewData('contextVersion'));

        $input['context_version'] = $page->viewData('contextVersion');
        $trip->update(['destination' => 'Tokio']);
        $this->post(route('trips.planner.generate', $trip), $input)->assertRedirect($url)->assertSessionHas('error');
        $this->get($url)->assertOk()->assertSee('value="Tokio"', false)->assertDontSee('value="Altes Wunschziel"', false);
        $this->assertDatabaseEmpty('trip_planning_drafts');
        Http::assertNothingSent();
    }

    public function test_generation_requires_a_form_version_and_web_research_requires_a_destination(): void
    {
        $trip = $this->trip();
        $this->actingAs($trip->user)->post(route('trips.planner.generate', $trip), ['focus' => 'overview'])->assertSessionHasErrors('context_version');
        $this->generate($trip, ['focus' => 'overview', 'research' => 1])->assertSessionHasErrors([
            'destination' => 'Gib ein Reiseziel für die öffentliche Webrecherche ein.',
        ]);
        Http::assertNothingSent();
    }

    public function test_undated_ideas_stay_in_the_draft_when_applied_directly(): void
    {
        $trip = $this->trip();
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()
            ->andReturn($this->plan([...self::MEAL, 'date' => null]));
        $this->actingAs($trip->user)->generate($trip, ['focus' => 'meal'])->assertRedirect();
        $page = $this->get(route('trips.planner.show', $trip))->assertOk()->assertSeeText('Datum offen')
            ->assertDontSeeText('Als ungebuchten Stopp übernehmen');
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $page->viewData('draft')['id']])->assertRedirect();
        $this->assertSame([], TripPlanningDraft::query()->sole()->content['accepted']);
        $this->assertSame(0, $trip->stops()->count());
    }

    public function test_overlapping_generations_do_not_dispatch_another_agent_run(): void
    {
        $trip = $this->trip();
        $this->mock(TripPlanningAgent::class)->shouldNotReceive('generate');
        $this->actingAs($trip->user);
        app(ProcessLock::class)->run('trip-planner-'.$trip->id.'-'.$trip->user_id, function () use ($trip) {
            $this->generate($trip, ['focus' => 'hotel'])->assertSessionHas('error');
        });
        $this->assertDatabaseEmpty('trip_planning_drafts');
        Http::assertNothingSent();
    }

    public function test_missing_key_keeps_planner_readable_and_does_not_dispatch_requests(): void
    {
        config(['ai.openai.api_key' => '']);
        $trip = $this->trip();
        $this->actingAs($trip->user)->get(route('trips.planner.show', $trip))->assertOk()->assertSeeText('OpenAI-API-Schlüssel');
        $this->generate($trip, ['focus' => 'meal'])->assertRedirect()->assertSessionHas('error');
        $this->assertDatabaseEmpty('trip_planning_drafts');
        Http::assertNothingSent();
    }

    public function test_day_planning_checks_the_route_and_creates_one_drive_with_measured_values(): void
    {
        config(['ai.routing_key' => 'routing-test-key']);
        $trip = $this->trip();
        $trip->bookings()->create(['title' => 'Hotel am See', 'category' => 'hotel', 'start_date' => '2027-05-07', 'end_date' => '2027-05-09']);
        $this->actingAs($trip->user)->get(route('trips.planner.show', [$trip, 'day' => self::DAY]))
            ->assertOk()->assertSee('name="day" value="'.self::DAY.'"', false);
        $place = fn ($name, $coords) => ['features' => [[
            'geometry' => ['coordinates' => $coords], 'properties' => ['label' => $name, 'confidence' => 1.0],
        ]]];
        Http::fake([
            'https://api.heigit.org/pelias/v1/search*' => Http::sequence()
                ->push($place('See Hotel, Luzern', [8.3, 47.0]))->push($place('Eingang West, Park Luzern', [8.4, 47.1])),
            'https://api.heigit.org/openrouteservice/v2/directions/driving-car/json' => Http::response([
                'routes' => [['summary' => ['distance' => 12345, 'duration' => 1261]]],
            ]),
        ]);
        $otherDay = [...self::DRIVE, 'date' => '2027-05-09'];
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()->andReturnUsing(function ($brief, $research, $user, $check) use ($otherDay) {
            $this->assertSame(self::DAY, $brief['planning_day']);
            $this->assertSame('2027-05-07', $brief['bookings'][0]['start_date']);
            $checks = $check([self::DRIVE, $otherDay])['checks'];
            $this->assertSame([true, false], array_column($checks, 'fits'));
            $this->assertSame(22, $checks[0]['route']['duration_minutes']);
            $this->assertSame([8.3, 47], $checks[0]['route']['from_coordinates']);
            $this->assertSame([8.4, 47.1], $checks[0]['route']['to_coordinates']);

            return ['questions' => [], 'suggestions' => [
                $this->plan([...self::DRIVE, 'start_time' => '06:00'])['suggestions'][0], $this->plan($otherDay)['suggestions'][0],
            ]];
        });
        $this->generate($trip, ['day' => self::DAY, 'focus' => 'drive', 'routing' => 1])->assertRedirect();
        $draft = TripPlanningDraft::sole();
        $this->assertCount(1, $draft->content['suggestions']);
        $this->get(route('trips.planner.show', $trip))->assertOk()->assertSee('value="06:00"', false)->assertSeeText('22 Min.')->assertSeeText('Fahrt übernehmen');
        $this->assertDatabaseEmpty('itinerary_stops');
        foreach ([1, 2] as $attempt) {
            $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $draft->id])->assertRedirect();
        }
        $drive = $trip->stops()->sole();
        $this->assertSame(self::DAY, $drive->start_date->toDateString());
        $this->assertSame('06:00', substr($drive->start_time, 0, 5));
        $this->assertSame('12.35', $drive->distance_km);
        $this->assertSame(22, $drive->duration_minutes);
        $this->get(route('trips.planner.show', $trip))->assertOk()->assertSeeText('Im Tagesplan übernommen')
            ->assertSee(route('trips.stops.edit', [$trip, $drive]))->assertDontSee(route('trips.planner.apply', [$trip, 0]))
            ->assertDontSee('name="reply_to"', false);
        Http::assertSentCount(3);
    }

    public function test_transfer_between_two_visits_is_prefilled_and_checked_against_the_available_time(): void
    {
        config(['ai.routing_key' => 'test-routing']);
        $trip = $this->trip();
        foreach ([['Museum', 'Hotel am See', '09:00', '10:00'], ['Park', 'Eingang West', '10:45', '13:00']] as [$title, $place, $start, $end]) {
            $trip->stops()->create(['kind' => 'activity', 'title' => $title, 'start_location' => $place,
                'start_date' => self::DAY, 'end_date' => self::DAY, 'start_time' => $start, 'end_time' => $end,
                'start_timezone' => 'Europe/Zurich']);
        }
        $this->actingAs($trip->user);
        $page = $this->get(route('trips.show', $trip))->assertOk()->assertSeeText('Restaurant finden');
        $transfer = $page->viewData('driveSuggestions')[self::DAY][0];
        $url = route('trips.planner.show', [$trip, 'day' => self::DAY, 'focus' => 'drive', 'suggestion' => $transfer['key']]);
        $editTransfer = route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => self::DAY, 'suggestion' => $transfer['key']]);
        $page->assertSee($editTransfer);
        $this->get($editTransfer)->assertOk()->assertSee($url);
        $this->get($url)->assertOk()->assertViewIs('trips.show')->assertViewHas('openDay', self::DAY)
            ->assertSeeText('Plane die Fahrt von Hotel am See nach Eingang West.');
        Http::assertNothingSent();
        $geo = fn ($point, $name) => ['features' => [['geometry' => ['coordinates' => $point], 'properties' => ['label' => $name, 'confidence' => 1]]]];
        Http::fake([
            'https://api.heigit.org/pelias/*' => Http::sequence()->push($geo([8, 47], 'Hotel am See'))->push($geo([8.1, 47], 'Park West, Eingang West'))
                ->push($geo([8, 47], 'Hotel am See'))->push($geo([8.1, 47], 'Park West, Eingang West')),
            'https://api.heigit.org/openrouteservice/*' => Http::sequence()
                ->push(['routes' => [['summary' => ['distance' => 10000, 'duration' => 1200]]]])
                ->push(['routes' => [['summary' => ['distance' => 10000, 'duration' => 3000]]]]),
        ]);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->twice()->andReturn($this->plan(self::DRIVE));
        $settings = ['day' => self::DAY, 'focus' => 'drive', 'routing' => 1];
        $this->generate($trip, $settings)->assertSessionHasNoErrors();
        $url = route('trips.planner.show', [$trip, 'day' => self::DAY]);
        $this->get($url)->assertOk()
            ->assertSeeText('Späteste Abfahrt ohne Puffer · 10:25 (Europe/Zurich)');
        $this->generate($trip, $settings)->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertSeeText('Fahrt von ca. 50 Min.')->assertDontSeeText('Fahrt übernehmen');
        $this->assertSame(2, $trip->stops()->count());
    }

    public function test_corrected_drive_addresses_and_departure_are_saved_with_verified_metrics(): void
    {
        $trip = $this->trip();
        config(['ai.routing_key' => 'test-key']);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()->andReturn($this->plan(self::DRIVE));
        $point = fn ($lon, $label) => ['features' => [['properties' => ['confidence' => 1, 'label' => $label], 'geometry' => ['coordinates' => [$lon, 47]]]]];
        Http::fake([
            'https://api.heigit.org/pelias/*' => Http::sequence()->push(['features' => []])->push($point(8, 'Hotelstrasse 1'))->push($point(9, 'Flughafenstrasse 2')),
            'https://api.heigit.org/openrouteservice/*' => Http::response(['routes' => [['summary' => ['distance' => 13000, 'duration' => 1200]]]]),
        ]);
        $this->actingAs($trip->user)->generate($trip, ['day' => self::DAY, 'focus' => 'drive', 'routing' => 1])->assertRedirect();
        $this->post(route('trips.planner.apply', [$trip, 0]), [
            'draft_id' => TripPlanningDraft::sole()->id, 'start_time' => '06:00', 'measure_drive' => 1,
            'from_location' => 'Hotelstrasse 1', 'to_location' => 'Flughafenstrasse 2',
        ])->assertSessionHasNoErrors();
        $drive = $trip->stops()->sole();
        $this->assertSame('06:00', substr($drive->start_time, 0, 5));
        $this->assertSame('Hotelstrasse 1', $drive->start_location);
        $this->assertSame('Flughafenstrasse 2', $drive->end_location);
        $this->assertSame('13.00', $drive->distance_km);
        $this->assertSame(20, $drive->duration_minutes);
    }

    public function test_outside_days_are_rejected_and_ambiguous_routes_have_no_invented_values(): void
    {
        $trip = $this->trip();
        $this->actingAs($trip->user)->generate($trip, ['day' => '2027-05-10', 'focus' => 'drive'])->assertSessionHasErrors('day');
        config(['ai.routing_key' => 'test-key']);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()->andReturn($this->plan(self::DRIVE));
        $candidate = ['properties' => ['confidence' => 1, 'label' => 'Hotel'], 'geometry' => ['coordinates' => [8, 47]]];
        Http::fake(['https://api.heigit.org/pelias/v1/search*' => Http::response(['features' => [$candidate, [...$candidate, 'geometry' => ['coordinates' => [9, 47]]]]])]);
        $this->generate($trip, ['day' => self::DAY, 'focus' => 'drive', 'routing' => 1])->assertRedirect();
        $draft = TripPlanningDraft::sole();
        $this->assertNull($draft->content['suggestions'][0]['route']);
        $this->get(route('trips.planner.show', $trip))->assertOk()->assertSeeTextInOrder([
            'Distanz und Fahrzeit sind offen.', 'Fahrt ohne Distanz und Fahrzeit übernehmen', 'Route mit genauer Adresse berechnen',
        ]);
        $this->post(route('trips.planner.apply', [$trip, 0]), ['draft_id' => $draft->id])->assertRedirect();
        $this->assertNull($trip->stops()->sole()->distance_km);
        $this->assertNull($trip->stops()->sole()->duration_minutes);
        Http::assertSentCount(1);
    }

    public function test_drive_routing_choice_is_visible_and_continuing_an_unmeasured_drive_keeps_that_choice(): void
    {
        config(['ai.routing_key' => 'test-key']);
        $trip = $this->trip();
        $url = route('trips.planner.show', [$trip, 'day' => self::DAY, 'focus' => 'drive']);
        $this->actingAs($trip->user)->get($url)->assertOk()
            ->assertSee('name="routing" value="1" checked', false)->assertSeeText('Fahrt vorschlagen')
            ->assertDontSeeText('Ohne Fahrdaten planen');
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->once()->andReturn($this->plan(self::DRIVE));
        $this->generate($trip, ['focus' => 'drive', 'day' => self::DAY, 'routing' => 0])->assertRedirect();
        $this->get($url)->assertOk()->assertDontSee('name="routing" value="1" checked', false)
            ->assertSeeText('Fahrt ohne Distanz und Fahrzeit übernehmen');
        $trip->update(['destination' => 'Basel']);
        $this->get($url)->assertOk()->assertSeeText('Die Reisedaten haben sich geändert.')
            ->assertDontSee(route('trips.planner.apply', [$trip, 0]));
        Http::assertNothingSent();
    }

    public function test_switching_topics_keeps_unsent_input_and_does_not_start_a_planning_run(): void
    {
        $trip = $this->trip();
        $this->mock(TripPlanningAgent::class)->shouldNotReceive('generate');
        $this->actingAs($trip->user);
        $page = $this->get(route('trips.planner.show', $trip))->assertOk();
        $target = route('trips.planner.show', [$trip, 'day' => self::DAY, 'focus' => 'meal', 'neu' => 1]);
        $this->post(route('trips.planner.topic', $trip), ['topic' => 'meal', 'day' => self::DAY,
            'wishes' => 'Zehn Minuten vom Bahnhof', 'destination' => 'Basel', 'search_area' => 'Kleinbasel',
            'context_version' => $page->viewData('contextVersion')])->assertRedirect($target.'#planung');
        $this->get($target)->assertOk()->assertSeeText('Zehn Minuten vom Bahnhof')->assertSee('value="Kleinbasel"', false)
            ->assertSee('name="focus" value="meal"', false)->assertSeeText('Restaurants im Web suchen');
        $this->assertDatabaseEmpty('trip_planning_drafts');
        Http::assertNothingSent();
    }

    public function test_day_planning_keeps_the_wish_and_answers_together_without_a_ticket_checklist(): void
    {
        $trip = $this->trip();
        $trip->bookings()->create(['category' => 'ticket', 'title' => 'Parkpass', 'start_date' => self::DAY, 'end_date' => '2027-05-09']);
        $trip->bookings()->create(['category' => 'hotel', 'title' => 'Hotel am See', 'start_date' => '2027-05-07', 'end_date' => '2027-05-09']);
        $trip->stops()->create(['kind' => 'activity', 'title' => 'Parkbesuch', 'start_date' => self::DAY, 'start_time' => '10:30']);
        $scope = ['day' => self::DAY, 'focus' => 'meal'];
        $url = route('trips.planner.show', [$trip, ...$scope]);
        $this->actingAs($trip->user)->get($url)->assertOk()->assertSeeTextInOrder(['Parkbesuch', 'Wo möchtest du suchen?', 'Beim Hotel · Hotel am See', 'Restaurants im Web suchen'])
            ->assertDontSee('name="routing"', false);
        Http::assertNothingSent();
        $question = 'Wie weit möchtest du vom Hotel laufen?';
        $review = 'An welchem Tag des Gültigkeitszeitraums möchtest du «Parkpass» einplanen?';
        $briefs = [];
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->times(3)->andReturnUsing(function ($brief) use (&$briefs, $question) {
            $briefs[] = $brief;
            return count($briefs) === 1 ? ['suggestions' => [], 'questions' => [$question]] : $this->plan();
        });
        $this->generate($trip, [...$scope, 'destination' => 'Luzern', 'wishes' => 'Abendessen beim Hotel'])->assertSessionHasNoErrors();
        $first = TripPlanningDraft::sole();
        $this->assertSame([$question], $first->content['questions']);
        // A saved draft from before the inline reply feature can also be continued.
        $legacy = $first->content;
        unset($legacy['refinements']);
        $legacy['questions'][] = $review;
        $first->update(['content' => $legacy]);
        $this->get($url)->assertOk()->assertSeeTextInOrder(['Abendessen beim Hotel', $question, 'Deine Antwort'])
            ->assertDontSeeText($review)->assertDontSee('id="wishes"', false);
        $this->generate($trip, [...$scope, 'reply_to' => $first->id, 'reply' => 'Zehn Minuten zu Fuss.',
            'wishes' => 'Ungeprüfter Ersatz', 'destination' => 'Falsches Ziel', 'refinements' => ['Fremder Auftrag']])->assertSessionHasNoErrors();
        $second = TripPlanningDraft::sole();
        $this->assertSame('Luzern', $briefs[1]['destination']);
        $this->assertSame('Abendessen beim Hotel', $briefs[1]['wishes']);
        $this->assertSame([['questions' => [$question], 'options' => [], 'reply' => 'Zehn Minuten zu Fuss.']], $briefs[1]['refinements']);
        $this->get($url)->assertOk()->assertSeeTextInOrder([self::MEAL['title'], 'In den Tagesplan übernehmen', 'Was möchtest du ändern?']);
        $next = [...$scope, 'reply_to' => $second->id, 'reply' => 'Die erste Option bitte später.'];
        $this->generate($trip, $next)->assertStatus(303)->assertHeader('Retry-After')->assertSessionHasInput('reply', $next['reply']);
        $this->get($url)->assertOk()->assertSeeText($next['reply']);
        $this->travel(61)->seconds();
        $this->generate($trip, $next)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['Zehn Minuten zu Fuss.', 'Die erste Option bitte später.'], array_column($briefs[2]['refinements'], 'reply'));
        $this->assertSame([self::MEAL['title']], $briefs[2]['refinements'][1]['options']);
        $this->assertSame('Seerestaurant', $briefs[2]['previous_suggestions'][0]['to_location']);
        $this->get(route('trips.planner.show', [$trip, ...$scope, 'neu' => 1]))->assertOk()->assertSee('id="wishes"', false)->assertDontSeeText('Zehn Minuten zu Fuss.');
        $this->assertSame(1, $trip->stops()->count());
    }

    public function test_a_reply_requires_its_own_current_draft_trip_day_and_topic_before_consulting_agents(): void
    {
        $trip = $this->trip();
        $other = Trip::factory()->create(['user_id' => $trip->user_id, 'start_date' => self::DAY, 'end_date' => '2027-05-09']);
        $editor = User::factory()->create();
        $trip->sharedUsers()->attach($editor, ['role' => 'editor']);
        $this->mock(TripPlanningAgent::class)->shouldReceive('generate')->twice()->andReturn($this->plan());
        $scope = ['day' => self::DAY, 'focus' => 'meal'];
        $this->actingAs($trip->user)->generate($trip, $scope)->assertSessionHasNoErrors();
        $reply = [...$scope, 'reply_to' => TripPlanningDraft::sole()->id, 'reply' => 'Etwas später.'];
        $this->actingAs($editor)->generate($trip, $reply)->assertSessionHasErrors('reply');
        $this->actingAs($trip->user)->generate($other, $reply)->assertSessionHasErrors('reply');
        $this->travel(61)->seconds();
        $this->generate($trip, [...$reply, 'day' => '2027-05-09'])->assertSessionHasErrors('reply');
        $this->generate($trip, [...$reply, 'focus' => 'drive'])->assertSessionHasErrors('reply');
        $this->travel(61)->seconds();
        $this->generate($trip, [...$reply, 'reply' => ''])->assertSessionHasErrors('reply');
        $this->generate($trip, $scope)->assertSessionHasNoErrors();
        $this->travel(61)->seconds();
        $this->generate($trip, $reply)->assertSessionHasErrors('reply');
        $reply['reply_to'] = TripPlanningDraft::sole()->id;
        $trip->update(['destination' => 'Anderes Reiseziel']);
        $this->generate($trip, $reply)->assertSessionHasErrors('reply');
        Http::assertNothingSent();
    }

    private function generate(Trip $trip, array $settings): TestResponse
    {
        $context = app(TripPlanningContext::class)->forTrip($trip);

        return $this->post(route('trips.planner.generate', $trip), ['context_version' => TripPlanningDraft::fingerprint($context), ...$settings]);
    }

    private function trip(): Trip
    {
        return Trip::factory()->create([
            'title' => 'PRIVATE-TITLE', 'type' => 'family_camper', 'destination' => 'PRIVATE-ORIGINAL-DESTINATION',
            'start_date' => self::DAY, 'end_date' => '2027-05-09', 'notes' => 'PRIVATE-TRIP-NOTE',
        ]);
    }

    private function plan(array $suggestion = self::MEAL): array
    {
        return ['suggestions' => [[...$suggestion, 'description' => 'Pause am See', 'sources' => []]], 'questions' => []];
    }
}

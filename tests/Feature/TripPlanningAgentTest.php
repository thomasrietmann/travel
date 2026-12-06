<?php

namespace Tests\Feature;

use App\Services\TripPlanningAgent;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TripPlanningAgentTest extends TestCase
{
    use \Tests\Support\FakesPlanningSession;

    private const URL = 'https://api.openai.com/v1/responses';

    private const CANDIDATE = [
        'category' => 'meal', 'title' => 'Essen am Fluss', 'date' => '2027-04-02',
        'from_location' => null, 'to_location' => 'Altstadt',
    ];

    private const BRIEF = [
        'destination' => 'Basel', 'type' => 'Familienferien', 'focus' => 'Verpflegung',
        'start_date' => '2027-04-02', 'end_date' => '2027-04-02', 'wishes' => 'Mittagspause am Fluss',
        'account' => 'private-account',
        'bookings' => [['title' => 'Eintritt 1', 'booking_status' => 'confirmed', 'notes' => 'private-note', 'amount' => 'private-amount']],
        'stops' => [['title' => 'Bahnhof', 'start_time' => '18:00', 'booking_reference' => 'private-ref']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.openai.api_key' => 'test-only', 'ai.openai.planner_model' => 'test-planner']);
    }

    public function test_native_delegation_uses_only_disclosed_fields_and_deletes_the_session(): void
    {
        $this->sessionFake([self::CANDIDATE], $this->answer());
        $result = $this->generate(function ($candidates) {
            $this->assertSame([self::CANDIDATE], $candidates);

            return ['checks' => [['index' => 0, 'fits' => true, 'local_note' => 'private-review']]];
        });
        $this->assertSame([], $result['suggestions'][0]['sources']);
        $this->assertSame('Essen am Fluss', $result['suggestions'][0]['title']);
        $this->assertArrayNotHasKey('source_ids', $result['suggestions'][0]);
        $create = Http::recorded()->first()[0];
        $this->assertSame('test-planner', $create['agent']['model']);
        $this->assertTrue($create['agent']['multi_agent']['enabled']);
        $this->assertSame('none', $create['environment']['type']);
        $this->assertSame(['load_trip', 'check_plan'], array_column($create['agent']['tools'], 'name'));
        $this->assertStringNotContainsString('Mittagspause am Fluss', $create->body());
        [$brief, $checks] = $this->toolResults();
        $this->assertSame('Mittagspause am Fluss', $brief['reiseauftrag']['wishes']);
        $this->assertSame('Eintritt 1', $brief['reiseauftrag']['bookings'][0]['title']);
        $this->assertSame(['checks' => [['index' => 0, 'fits' => true]]], $checks);
        foreach (Http::recorded()->pluck(0) as $request) {
            $this->assertTrue($request->hasHeader('OpenAI-Beta', 'agents=v1'));
            $this->assertStringNotContainsString('private-', $request->body());
        }
        $this->assertSame('DELETE', Http::recorded()->last()[0]->method());
        $this->assertDatabaseEmpty('planning_session_cleanup');
        $this->assertDatabaseEmpty('bookings');
        $this->assertDatabaseEmpty('itinerary_stops');
    }

    public function test_search_is_isolated_and_suggestions_reference_only_real_public_source_metadata(): void
    {
        $url = 'https://www.basel.com/de/essen';
        $research = $this->message('Das Restaurant liegt in der Altstadt.', [
            ['type' => 'url_citation', 'title' => 'Basel Tourismus', 'url' => $url],
        ]);
        array_unshift($research['output'], [
            'type' => 'web_search_call', 'status' => 'completed',
            'action' => ['type' => 'search', 'sources' => [
                ['url' => 'javascript:alert(1)'], ['url' => 'https://127.0.0.1/private'],
                ['url' => 'https://someone:password@basel.com/private'], ['url' => $url],
            ]],
        ]);
        $this->sessionFake([self::CANDIDATE], $this->answer(['source_ids' => [1]]), [self::URL => Http::response($research)]);
        $result = $this->generate(research: true);
        $this->assertSame([['url' => $url, 'title' => 'Basel Tourismus']], $result['suggestions'][0]['sources']);
        $search = Http::recorded()->first()[0];
        $this->assertSame(['destination' => 'Basel', 'focus' => 'Verpflegung'], json_decode($search['input'], true));
        $this->assertSame('required', $search['tool_choice']);
        $this->assertSame('web_search', $search['tools'][0]['type']);
        $this->assertSame(3, $search['max_tool_calls']);
        $private = $this->toolResults()[0];
        $this->assertSame([['id' => 1, 'url' => $url, 'title' => 'Basel Tourismus']], $private['recherche']['sources']);
    }

    #[DataProvider('invalidOutput')]
    public function test_rejects_incomplete_refused_or_unusable_outputs(string $case): void
    {
        $candidate = match ($case) {
            'date' => ['date' => '2027-04-03'],
            'invalid-calendar' => ['date' => '2027-02-30'],
            'drive' => ['category' => 'drive', 'from_location' => null],
            'sources' => ['source_ids' => [27]],
            'extra-field' => ['booking_reference' => 'not-allowed'],
            default => [],
        };
        $response = $case === 'invalid-json' ? 'oops' : $this->answer($candidate);
        $this->sessionFake([self::CANDIDATE], $response);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('gültigen Planungsvorschlag');
        $this->generate();
    }

    public static function invalidOutput(): array
    {
        return array_map(fn ($case) => [$case], ['date', 'invalid-calendar', 'drive', 'sources', 'extra-field', 'invalid-json']);
    }

    public function test_unknown_tool_is_never_called(): void
    {
        $this->sessionFake([], '{}', tool: 'make_booking');
        try {
            $this->generate(fn () => $this->fail('Unknown tool ran'));
            $this->fail('Unknown tool was accepted');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('nicht abschliessen', $error->getMessage());
            $this->assertSame('DELETE', Http::recorded()->last()[0]->method());
        }
    }

    public function test_failed_root_turn_leaves_failed_deletion_for_cleanup(): void
    {
        $this->sessionFake([self::CANDIDATE], $this->answer(), turnStatus: 'failed', deleteStatus: 503);
        try {
            $this->generate();
            $this->fail('Failed turn accepted');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('nicht abschliessen', $error->getMessage());
            $this->assertDatabaseHas('planning_session_cleanup', ['session_id' => 'sess_test']);
        }
        $this->artisan('planner:cleanup')->assertSuccessful();
        $this->assertDatabaseEmpty('planning_session_cleanup');
    }

    public function test_missing_specialist_can_be_started_before_the_plan_is_checked(): void
    {
        $this->sessionFake([self::CANDIDATE], $this->answer(), retryDelegation: true);
        $checks = 0;
        $this->generate(function () use (&$checks) {
            $checks++;
            return ['checks' => [['index' => 0, 'fits' => true]]];
        });
        $this->assertSame(1, $checks);
        $this->assertSame('delegation_required', $this->toolResults()[1]['status']);
        $this->assertDatabaseEmpty('planning_session_cleanup');
    }

    public function test_result_requires_native_delegation(): void
    {
        $this->sessionFake([self::CANDIDATE], $this->answer(), delegated: false);
        try {
            $this->generate();
            $this->fail('Undelegated answer accepted');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('nicht abschliessen', $error->getMessage());
            $this->assertDatabaseEmpty('planning_session_cleanup');
        }
    }

    public function test_budget_is_checked_before_starting_session(): void
    {
        config(['ai.daily_limit' => 1]);
        app(\App\Services\AiBudget::class)->consume(503);
        $this->expectExceptionMessage('tägliche AI-Limit');
        $this->generate();
    }

    public function test_http_errors_are_generic(): void
    {
        Http::fake([self::SESSIONS => Http::response('private-provider-error', 400)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenAI konnte die Reiseplanung nicht abschliessen.');
        $this->generate();
    }

    private function generate(?callable $callback = null, bool $research = false): array
    {
        return app(TripPlanningAgent::class)->generate(self::BRIEF, $research, 503,
            $callback ?? fn () => ['checks' => [['index' => 0, 'fits' => true]]]);
    }

    private function answer(array $changes = []): string
    {
        $suggestion = [...self::CANDIDATE, 'description' => 'Pause für ein gemeinsames Essen.', 'source_ids' => [], ...$changes];

        return json_encode(['suggestions' => [$suggestion], 'questions' => []]);
    }

    private function message(string $text, array $annotations = []): array
    {
        return ['status' => 'completed', 'output' => [
            ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => 'Ich plane.']]],
            ['type' => 'message', 'phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => $annotations]]],
        ]];
    }
}

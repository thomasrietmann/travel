<?php

namespace Tests\Feature;

use App\Services\TripPlanningAgent;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TripPlanningAgentTest extends TestCase
{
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

    public function test_plan_replays_checked_candidates_and_encrypted_reasoning_without_writes(): void
    {
        Http::fake([self::URL => Http::sequence()->push($this->toolResponse())->push($this->answer())]);
        $result = $this->generate(function ($candidates) {
            $this->assertSame([self::CANDIDATE], $candidates);

            return ['checks' => [['index' => 0, 'fits' => true, 'local_note' => 'private-review']]];
        });
        $this->assertSame([], $result['suggestions'][0]['sources']);
        $this->assertSame('Essen am Fluss', $result['suggestions'][0]['title']);
        $this->assertArrayNotHasKey('source_ids', $result['suggestions'][0]);
        [$first, $final] = Http::recorded()->pluck(0);
        $this->assertCount(2, Http::recorded());
        foreach ([$first, $final] as $request) {
            $this->assertFalse($request['store']);
            $this->assertSame('test-planner', $request['model']);
            $this->assertStringContainsString('Eintritt 1', $request->body());
            $this->assertStringContainsString('Mittagspause am Fluss', $request->body());
            $this->assertStringNotContainsString('private-', $request->body());
            $this->assertArrayNotHasKey('previous_response_id', $request->data());
        }
        $this->assertSame('check_plan', $first['tool_choice']['name']);
        $this->assertSame(['reasoning.encrypted_content'], $first['include']);
        $this->assertSame('encrypted-test', $final['input'][1]['encrypted_content']);
        $this->assertSame('function_call', $final['input'][2]['type']);
        $this->assertSame('call-trip', $final['input'][3]['call_id']);
        $this->assertSame(['checks' => [['index' => 0, 'fits' => true]]], json_decode($final['input'][3]['output'], true));
        $this->assertSame('none', $final['tool_choice']);
        $this->assertTrue($final['text']['format']['strict']);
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
        Http::fake([self::URL => Http::sequence()->push($research)->push($this->toolResponse())->push($this->answer(['source_ids' => [1]]))]);
        $result = $this->generate(research: true);
        $this->assertSame([['url' => $url, 'title' => 'Basel Tourismus']], $result['suggestions'][0]['sources']);
        [$search, $plan, $final] = Http::recorded()->pluck(0);
        $this->assertSame(['destination' => 'Basel', 'focus' => 'Verpflegung'], json_decode($search['input'], true));
        $this->assertSame('required', $search['tool_choice']);
        $this->assertSame('web_search', $search['tools'][0]['type']);
        $this->assertSame(3, $search['max_tool_calls']);
        foreach ([$plan, $final] as $privateRequest) {
            $this->assertSame(['function'], array_column($privateRequest['tools'], 'type'));
            $this->assertStringNotContainsString('javascript:', $privateRequest->body());
            $this->assertStringNotContainsString('127.0.0.1', $privateRequest->body());
        }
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
        $response = match ($case) {
            'invalid-json' => $this->message('oops'),
            'incomplete' => ['status' => 'incomplete', 'output' => []],
            'refused' => ['status' => 'completed', 'output' => [['type' => 'message', 'content' => [['type' => 'refusal']]]]],
            default => $this->answer($candidate),
        };
        Http::fake([self::URL => Http::sequence()->push($this->toolResponse())->push($response)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('gültigen Planungsvorschlag');
        $this->generate();
    }

    public static function invalidOutput(): array
    {
        return array_map(fn ($case) => [$case], ['date', 'invalid-calendar', 'drive', 'sources', 'extra-field', 'invalid-json', 'incomplete', 'refused']);
    }

    public function test_unknown_tool_is_never_called(): void
    {
        $response = $this->toolResponse();
        $response['output'][1]['name'] = 'make_booking';
        Http::fake([self::URL => Http::response($response)]);
        try {
            $this->generate(fn () => $this->fail('Unknown tool ran'));
            $this->fail('Unknown tool was accepted');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('gültigen Planungsvorschlag', $error->getMessage());
            Http::assertSentCount(1);
        }
    }

    public function test_budget_is_charged_for_each_request(): void
    {
        config(['ai.daily_limit' => 1]);
        Http::fake([self::URL => Http::response($this->toolResponse())]);
        try {
            $this->generate();
            $this->fail('Expected exhausted budget');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('tägliche AI-Limit', $error->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_http_errors_are_generic(): void
    {
        Http::fake([self::URL => Http::response('private-provider-error', 400)]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OpenAI konnte die Reiseplanung nicht abschliessen.');
        $this->generate();
    }

    private function generate(?callable $callback = null, bool $research = false): array
    {
        return app(TripPlanningAgent::class)->generate(self::BRIEF, $research, 503,
            $callback ?? fn () => ['checks' => [['index' => 0, 'fits' => true]]]);
    }

    private function toolResponse(): array
    {
        return ['status' => 'completed', 'output' => [
            ['type' => 'reasoning', 'summary' => [], 'encrypted_content' => 'encrypted-test'],
            ['type' => 'function_call', 'name' => 'check_plan', 'call_id' => 'call-trip',
                'arguments' => json_encode(['suggestions' => [self::CANDIDATE]])],
        ]];
    }

    private function answer(array $changes = []): array
    {
        $suggestion = [...self::CANDIDATE, 'description' => 'Pause für ein gemeinsames Essen.', 'source_ids' => [], ...$changes];

        return $this->message(json_encode(['suggestions' => [$suggestion], 'questions' => []]));
    }

    private function message(string $text, array $annotations = []): array
    {
        return ['status' => 'completed', 'output' => [
            ['type' => 'message', 'phase' => 'commentary', 'content' => [['type' => 'output_text', 'text' => 'Ich plane.']]],
            ['type' => 'message', 'phase' => 'final_answer', 'content' => [['type' => 'output_text', 'text' => $text, 'annotations' => $annotations]]],
        ]];
    }
}

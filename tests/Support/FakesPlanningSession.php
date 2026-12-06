<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Http;

trait FakesPlanningSession
{
    private const SESSIONS = 'https://api.openai.com/v1/agents/sessions';

    private function sessionFake(array $candidates, string $answer, array $other = [], string $tool = 'check_plan',
        string $turnStatus = 'completed', int $deleteStatus = 200, bool $delegated = true, bool $retryDelegation = false): void
    {
        \Illuminate\Support\Sleep::fake();
        $session = self::SESSIONS.'/sess_test';
        $pending = fn ($name, $arguments) => ['status' => 'requires_action', 'required_actions' => [[
            'type' => 'function_call', 'turn_id' => 'turn_test', 'call_id' => 'call_'.$name,
            'name' => $name, 'arguments' => $arguments,
        ]]];
        Http::fake($other + [
            self::SESSIONS => Http::response(['id' => 'sess_test']),
            $session => function ($request) use ($pending, $tool, $candidates, $deleteStatus, $retryDelegation) {
                static $poll = 0, $deletes = 0;
                if ($request->method() === 'DELETE') {
                    return ++$deletes === 1
                        ? Http::response(['id' => 'sess_test', 'deleted' => true], $deleteStatus)
                        : Http::response([], 404);
                }

                return Http::response(match (++$poll) {
                    1 => $pending('load_trip', []),
                    2 => $pending($tool, ['suggestions' => $candidates]),
                    3 => $retryDelegation ? ['status' => 'requires_action', 'required_actions' => [[
                        ...$pending($tool, ['suggestions' => $candidates])['required_actions'][0], 'call_id' => 'call_retry',
                    ]]] : ['status' => 'idle'],
                    default => ['status' => 'idle'],
                });
            },
            $session.'/subagents*' => $retryDelegation ? Http::sequence()->push(['data' => []])->push(['data' => [['id' => 'specialist']]]) : Http::response(['data' => $delegated ? [['id' => 'specialist']] : []]),
            $session.'/events' => Http::response([]),
            $session.'/turns/turn_test' => Http::response(['status' => $turnStatus]),
            $session.'/turns/turn_test/items*' => Http::response(['data' => [[
                'type' => 'message', 'role' => 'assistant', 'status' => 'completed', 'phase' => 'final_answer',
                'content' => [['type' => 'output_text', 'text' => $answer]],
            ]]]),
        ]);
    }

    private function toolResults(): array
    {
        return Http::recorded()->pluck(0)->filter(fn ($r) => str_ends_with($r->url(), '/events'))
            ->map(fn ($r) => json_decode($r['events'][0]['output'], true))->values()->all();
    }
}

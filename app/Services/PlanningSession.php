<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use RuntimeException;

class PlanningSession
{
    use UsesOpenAi;

    private const URL = 'https://api.openai.com/v1/agents/sessions';

    private const ERROR = 'OpenAI konnte die Reiseplanung nicht abschliessen.';

    private function api(): PendingRequest
    {
        return $this->client()->withoutRedirecting()->withHeaders(['OpenAI-Beta' => 'agents=v1']);
    }

    public function run(array $agent, array $brief, callable $check): string
    {
        // Bootstrap without trip data so a lost create response cannot orphan a private plan.
        try {
            return $this->start($agent, $brief, $check);
        } catch (ConnectionException) {
            throw new RuntimeException(self::ERROR);
        }
    }

    private function start(array $agent, array $brief, callable $check): string
    {
        $session = $this->body($this->api()->post(self::URL, [
            'agent' => $agent, 'environment' => ['type' => 'none'],
            'input' => 'Lade den Auftrag mit load_trip. Starte danach mindestens einen nativen Subagenten für den gewünschten Schwerpunkt, auch bei einem einfachen Auftrag. Warte auf seinen Vorschlag, prüfe ihn mit check_plan und erstelle die Antwort.',
        ]));
        $id = $session['id'] ?? null;
        if (! is_string($id) || ! preg_match('/\A[a-zA-Z0-9_-]{1,200}\z/', $id)) {
            throw new RuntimeException(self::ERROR);
        }
        try {
            DB::table('planning_session_cleanup')->insert(['session_id' => $id, 'retry_after' => now()->addMinutes(15)]);

            return $this->runTurn(self::URL.'/'.$id, $brief, $check);
        } finally {
            if (! $this->delete($id)) {
                DB::table('planning_session_cleanup')->where('session_id', $id)->update(['retry_after' => now()]);
            }
        }
    }

    private function runTurn(string $url, array $brief, callable $check): string
    {
        $deadline = microtime(true) + max(5, min(180, (int) config('ai.openai.timeout')));
        $turn = null;
        $handled = [];
        $checked = false;
        $pollDelayMs = 500;
        do {
            $session = $this->body($this->api()->get($url));
            $status = $session['status'] ?? '';
            if ($status === 'idle' && $turn !== null) {
                if (! $checked) {
                    throw new RuntimeException(self::ERROR);
                }
                return $this->result($url, $turn);
            }
            if (! in_array($status, ['idle', 'requires_action', 'in_progress'], true)) {
                throw new RuntimeException(self::ERROR);
            }
            $previousCount = count($handled);
            foreach ($session['required_actions'] ?? [] as $action) {
                $call = $action['call_id'] ?? null;
                if (($action['type'] ?? null) !== 'function_call' || ! is_string($call) || $call === ''
                    || ! is_string($action['turn_id'] ?? null) || $action['turn_id'] === '') {
                    throw new RuntimeException(self::ERROR);
                }
                if (isset($handled[$call])) {
                    continue;
                }
                if ($turn === null && $action['name'] === 'load_trip') {
                    $turn = $action['turn_id'];
                    $output = $brief;
                } elseif ($action['name'] === 'check_plan' && $action['turn_id'] === $turn && count($handled) < 4) {
                    if (! $checked) {
                        $specialists = $this->body($this->api()->get($url.'/subagents', ['limit' => 1]));
                    }
                    if (! $checked && empty($specialists['data'][0]['id'])) {
                        $output = ['status' => 'delegation_required', 'instruction' =>
                            'Die Prüfung steht aus. Starte jetzt einen nativen Subagenten für den Schwerpunkt, warte auf seinen Beitrag und rufe check_plan erneut auf.'];
                    } else {
                        $output = $check($action['arguments'] ?? null);
                        $checked = true;
                    }
                } else {
                    throw new RuntimeException(self::ERROR);
                }
                $this->body($this->api()->post($url.'/events', ['events' => [[
                    'type' => 'agent.session.input.tool_result', 'turn_id' => $turn,
                    'call_id' => $call, 'success' => true, 'output' => json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]]]));
                $handled[$call] = true;
            }
            $pollDelayMs = count($handled) > $previousCount ? 500 : min(2000, $pollDelayMs * 2);
            Sleep::for($pollDelayMs)->milliseconds();
        } while (microtime(true) < $deadline);
        throw new RuntimeException(self::ERROR);
    }

    private function result(string $url, string $turnId): string
    {
        $turnUrl = $url.'/turns/'.rawurlencode($turnId);
        $turn = $this->body($this->api()->get($turnUrl));
        if (($turn['status'] ?? null) !== 'completed' || isset($turn['subagent_id'])) {
            throw new RuntimeException(self::ERROR);
        }
        $items = $this->body($this->api()->get($turnUrl.'/items', ['order' => 'desc', 'limit' => 100]));
        foreach ($items['data'] ?? [] as $item) {
            if (($item['type'] ?? null) === 'message' && ($item['role'] ?? null) === 'assistant'
                && ($item['phase'] ?? null) === 'final_answer' && ($item['status'] ?? null) === 'completed') {
                foreach ($item['content'] ?? [] as $part) {
                    if (($part['type'] ?? null) === 'output_text' && is_string($part['text'] ?? null)) {
                        return $part['text'];
                    }
                }
            }
        }
        throw new RuntimeException(self::ERROR);
    }

    public function delete(string $id): bool
    {
        $url = self::URL.'/'.rawurlencode($id);
        try {
            $response = $this->api()->delete($url);
            if ($response->status() === 409) {
                $this->api()->post($url.'/events', ['events' => [['type' => 'agent.session.input.cancel']]]);
                $response = $this->api()->delete($url);
            }
            if ($response->status() === 404 || ($response->successful() && $response->json('deleted') === true
                && $response->json('id') === $id)) {
                DB::table('planning_session_cleanup')->where('session_id', $id)->delete();
                return true;
            }
        } catch (ConnectionException) {
            // The durable cleanup record survives connection failures and process restarts.
        }
        Log::warning('Löschung einer Planungssitzung steht aus.');
        return false;
    }

    private function body(Response $response): array
    {
        if (! $response->successful()) {
            Log::warning('OpenAI-Planungssitzung fehlgeschlagen.', ['http_status' => $response->status()]);
            throw new RuntimeException(self::ERROR);
        }
        $body = $response->json();
        return is_array($body) ? $body : [];
    }
}

<?php

namespace App\Http\Controllers;

use App\Exceptions\AiBudgetExceeded;
use App\Exceptions\ProcessLockBusy;
use App\Models\Trip;
use App\Services\ProcessLock;
use App\Services\TripPlanner;
use App\Services\TripPlanningAgent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class TripPlannerController extends Controller
{
    public function topic(Request $request, Trip $trip): RedirectResponse
    {
        $this->authorize('update', $trip);
        $input = $request->validate([
            'topic' => ['required', 'string', Rule::in(array_keys(TripPlanner::FOCUS_OPTIONS))],
            'day' => TripPlanner::dayRules($trip->planningDates()),
            'context_version' => ['required', 'string', 'size:64'],
            'wishes' => ['nullable', 'string', 'max:3000'],
            'destination' => ['nullable', 'string', 'max:255'], 'search_area' => ['nullable', 'string', 'max:255'],
        ]);

        return redirect()->route('trips.planner.show', [$trip, 'day' => $input['day'] ?? null, 'focus' => $input['topic'], 'neu' => 1])
            ->withFragment('planung')->withInput([...$input, 'focus' => $input['topic']]);
    }

    public function generate(Request $request, Trip $trip, TripPlanner $planner, TripPlanningAgent $agent, ProcessLock $lock): RedirectResponse
    {
        $this->authorize('update', $trip);
        $input = $request->validate([
            'day' => TripPlanner::dayRules($trip->planningDates()),
            'routing' => ['sometimes', 'boolean'], 'web_routing' => ['sometimes', 'boolean'],
            'context_version' => ['bail', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'destination' => [Rule::requiredIf($request->boolean('research') && ! $request->has('search_area')), 'nullable', 'string', 'max:255'],
            'search_area' => [Rule::requiredIf($request->boolean('research') && $request->has('search_area')), 'nullable', 'string', 'max:255'],
            'focus' => ['required', 'string', Rule::in(array_keys(TripPlanner::FOCUS_OPTIONS))],
            'wishes' => ['nullable', 'string', 'max:3000'],
            'research' => ['sometimes', 'boolean'],
            'reply_to' => ['sometimes', 'integer', 'min:1'],
            'reply' => [Rule::requiredIf($request->has('reply_to') && ! $request->boolean('research')), 'nullable', 'string', 'max:3000'],
        ], [
            'context_version.*' => 'Lade den Reiseplaner neu und prüfe die aktuellen Reisedaten.',
            'destination.required' => 'Gib ein Reiseziel für die öffentliche Webrecherche ein.',
            'search_area.required' => 'Gib einen Suchort ein oder wähle einen Ort aus der Reise.',
            'reply.required' => 'Schreibe eine Antwort oder einen Änderungswunsch.',
            'reply.max' => 'Deine Antwort darf höchstens 3000 Zeichen lang sein.',
            'focus.in' => 'Wähle einen gültigen Planungsschwerpunkt.', 'wishes.max' => 'Die Wünsche dürfen höchstens 3000 Zeichen lang sein.',
        ]);
        $settings = [
            'day' => $input['day'] ?? null, 'routing' => ($request->boolean('routing') || ($request->boolean('research') && $request->boolean('web_routing'))) && filled(config('ai.routing_key')) && in_array($input['focus'], ['overview', 'drive'], true),
            'destination' => $input['destination'] ?? '', 'focus' => $input['focus'],
            'wishes' => $input['wishes'] ?? '', 'research' => $request->boolean('research'),
            'search_area' => $request->boolean('research') ? ($input['search_area'] ?? $input['destination'] ?? null) : null,
        ];
        $redirect = redirect()->route('trips.planner.show', [$trip, 'day' => $settings['day']]);
        if (! filled(config('ai.openai.api_key'))) {
            return $redirect->withInput($input)->with('error', 'Für den KI-Reiseplaner fehlt der OpenAI-API-Schlüssel.');
        }
        $user = $request->user();
        try {
            $created = $lock->run('trip-planner-'.$trip->id.'-'.$user->id, fn () => $planner->generate(
                $trip, $user, $settings, $agent, $input['context_version'], isset($input['reply_to']) ? (int) $input['reply_to'] : null, $input['reply'] ?? null,
            ));
        } catch (ValidationException $exception) {
            return $redirect->withInput($input)->withErrors($exception->errors())->withFragment('planung');
        } catch (ProcessLockBusy|AiBudgetExceeded $exception) {
            return $redirect->withInput($input)->with('error', $exception->getMessage());
        } catch (RuntimeException) {
            return $redirect->withInput($input)->with('error', 'Der Planungsauftrag konnte nicht abgeschlossen werden. Bitte versuche es später erneut.');
        }
        if (! $created) {
            return $redirect->withInput($request->only('focus', 'wishes', 'research', 'routing', 'day', 'reply', 'reply_to'))->with('error',
                'Die Reise wurde seit dem Öffnen des Formulars geändert. Prüfe das aktuelle Ziel und die Fixpunkte und sende deinen Auftrag erneut.');
        }

        return $redirect->withFragment('vorschlaege');
    }

    public function apply(Request $request, Trip $trip, int $index, TripPlanner $planner): RedirectResponse
    {
        $this->authorize('update', $trip);
        $input = $request->validate([
            'draft_id' => ['required', 'integer', 'min:1'],
            'start_time' => ['nullable', 'date_format:H:i'],
            'measure_drive' => ['sometimes', 'accepted'],
            'from_location' => ['required_with:measure_drive', 'nullable', 'string', 'max:255'],
            'to_location' => ['required_with:measure_drive', 'nullable', 'string', 'max:255'],
            'day' => TripPlanner::dayRules($trip->planningDates()),
        ]);
        $redirect = redirect()->route('trips.planner.show', [$trip, 'day' => $input['day'] ?? null])->withFragment('vorschlaege');
        try {
            $message = $planner->apply($trip, $request->user(), $request->integer('draft_id'), $index, $input);
        } catch (ValidationException $error) {
            return $redirect->withErrors($error->errors())->withInput([...$input, 'idea_index' => $index]);
        }

        return $redirect->with('status', $message);
    }
}

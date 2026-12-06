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
use RuntimeException;

class TripPlannerController extends Controller
{
    public function generate(Request $request, Trip $trip, TripPlanner $planner, TripPlanningAgent $agent, ProcessLock $lock): RedirectResponse
    {
        $this->authorize('update', $trip);
        $input = $request->validate([
            'day' => TripPlanner::dayRules($trip->planningDates()),
            'routing' => ['sometimes', 'boolean'],
            'context_version' => ['bail', 'required', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
            'destination' => [Rule::requiredIf($request->boolean('research')), 'nullable', 'string', 'max:255'],
            'focus' => ['required', 'string', Rule::in(array_keys(TripPlanner::FOCUS_OPTIONS))],
            'wishes' => ['nullable', 'string', 'max:3000'],
            'research' => ['sometimes', 'boolean'],
        ], [
            'context_version.*' => 'Lade den Reiseplaner neu und prüfe die aktuellen Reisedaten.',
            'destination.required' => 'Gib ein Reiseziel für die öffentliche Webrecherche ein.',
            'focus.in' => 'Wähle einen gültigen Planungsschwerpunkt.', 'wishes.max' => 'Die Wünsche dürfen höchstens 3000 Zeichen lang sein.',
        ]);
        $settings = [
            'day' => $input['day'] ?? null, 'routing' => $request->boolean('routing') && filled(config('ai.routing_key')),
            'destination' => $input['destination'] ?? '', 'focus' => $input['focus'],
            'wishes' => $input['wishes'] ?? '', 'research' => $request->boolean('research'),
        ];
        $redirect = redirect()->route('trips.planner.show', [$trip, 'day' => $settings['day']]);
        if (! filled(config('ai.openai.api_key'))) {
            return $redirect->withInput($input)->with('error', 'Für den KI-Reiseplaner fehlt der OpenAI-API-Schlüssel.');
        }
        $user = $request->user();
        try {
            $created = $lock->run('trip-planner-'.$trip->id.'-'.$user->id, fn () => $planner->generate($trip, $user, $settings, $agent, $input['context_version']));
        } catch (ProcessLockBusy|AiBudgetExceeded $exception) {
            return $redirect->withInput($input)->with('error', $exception->getMessage());
        } catch (RuntimeException) {
            return $redirect->withInput($input)->with('error', 'Der Planungsauftrag konnte nicht abgeschlossen werden. Bitte versuche es später erneut.');
        }
        if (! $created) {
            return $redirect->withInput($request->only('focus', 'wishes', 'research', 'routing', 'day'))->with('error',
                'Die Reise wurde seit dem Öffnen des Formulars geändert. Prüfe das aktuelle Ziel und die Fixpunkte und sende deinen Auftrag erneut.');
        }

        return $redirect->withFragment('vorschlaege');
    }

    public function apply(Request $request, Trip $trip, int $index, TripPlanner $planner): RedirectResponse
    {
        $this->authorize('update', $trip);
        $input = $request->validate([
            'draft_id' => ['required', 'integer', 'min:1'],
            'day' => TripPlanner::dayRules($trip->planningDates()),
        ]);
        $message = $planner->apply($trip, $request->user(), $request->integer('draft_id'), $index);

        return redirect()->route('trips.planner.show', [$trip, 'day' => $input['day'] ?? null])->withFragment('vorschlaege')->with('status', $message);
    }
}

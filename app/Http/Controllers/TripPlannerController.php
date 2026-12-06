<?php

namespace App\Http\Controllers;

use App\Exceptions\AiBudgetExceeded;
use App\Exceptions\ProcessLockBusy;
use App\Models\Trip;
use App\Models\TripPlanningDraft;
use App\Services\ProcessLock;
use App\Services\TripPlanner;
use App\Services\TripPlanningAgent;
use App\Services\TripPlanningContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use RuntimeException;

class TripPlannerController extends Controller
{
    public function show(Request $request, Trip $trip, TripPlanningContext $planningContext): View
    {
        $this->authorize('update', $trip);
        $context = $planningContext->forTrip($trip);
        $selection = $request->validate(['day' => $this->dayRules($context['trip'])]);
        $contextVersion = TripPlanningDraft::fingerprint($context);
        $saved = TripPlanningDraft::forPlanner($trip, $request->user()->id)->first();
        $draft = $saved ? [
            ...$saved->content, 'id' => $saved->id,
            'stale' => $saved->fingerprint !== $contextVersion,
        ] : null;

        return view('planner.show', [
            'trip' => $trip, 'context' => $context, 'contextVersion' => $contextVersion,
            'selectedDay' => $selection['day'] ?? null, 'draft' => $draft, 'focusOptions' => TripPlanner::FOCUS_OPTIONS,
        ]);
    }

    public function generate(Request $request, Trip $trip, TripPlanner $planner, TripPlanningAgent $agent, ProcessLock $lock): RedirectResponse
    {
        $this->authorize('update', $trip);
        $input = $request->validate([
            'day' => $this->dayRules($trip->planningDates()),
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
        $redirect = redirect()->route('trips.planner.show', $trip);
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

    private function dayRules(array $trip): array
    {
        return array_filter([
            'bail', 'nullable', 'date_format:Y-m-d',
            $trip['start_date'] ? 'after_or_equal:'.$trip['start_date'] : null,
            $trip['end_date'] ? 'before_or_equal:'.$trip['end_date'] : null,
        ]);
    }

    public function apply(Request $request, Trip $trip, int $index, TripPlanner $planner): RedirectResponse
    {
        $this->authorize('update', $trip);
        $request->validate(['draft_id' => ['required', 'integer', 'min:1']]);
        $message = $planner->apply($trip, $request->user(), $request->integer('draft_id'), $index);

        return redirect()->route('trips.planner.show', $trip)->withFragment('vorschlaege')->with('status', $message);
    }
}

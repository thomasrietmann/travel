<?php

namespace App\Http\Controllers;

use App\Http\Requests\TripRequest;
use App\Models\BookingImport;
use App\Models\Trip;
use App\Models\TripPlanningDraft;
use App\Services\DocumentStorage;
use App\Services\TripDriveSuggestions;
use App\Services\TripItinerary;
use App\Services\TripPlaces;
use App\Services\TripPlanner;
use App\Services\TripPlanningConstraints;
use App\Services\TripPlanningContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TripController extends Controller
{
    public function index(Request $request): RedirectResponse
    {
        return redirect()->route('dashboard');
    }

    public function create(): View
    {
        return view('trips.create', ['trip' => new Trip]);
    }

    public function store(TripRequest $request): RedirectResponse
    {
        $trip = $request->user()->trips()->create($request->validated());

        return redirect()->route('trips.show', $trip)->with('status', 'Reise wurde erstellt.');
    }

    public function show(Request $request, Trip $trip, TripItinerary $itinerary, TripDriveSuggestions $suggestions): View|RedirectResponse
    {
        $this->authorize('view', $trip);

        $planning = $request->routeIs('trips.planner.show');
        if ($planning) {
            $this->authorize('update', $trip);
        }
        $trip->load([
            'bookings' => fn ($query) => $query
                ->orderByRaw('start_date is null')
                ->orderBy('start_date')
                ->orderByRaw("case category when 'flight' then 0 when 'car' then 1 when 'hotel' then 2 else 3 end")
                ->orderBy('title'),
            'bookings.documents',
            'bookings.flightExtractions',
            'stops',
            'tasks',
            'documents.booking',
            'user',
            'sharedUsers',
        ]);

        $flightsOnly = $request->query('plan') === 'fluege';
        $plan = $itinerary->forTrip($trip, $flightsOnly);
        $canEdit = $request->user()->can('update', $trip);
        $driveSuggestions = $canEdit && ! $flightsOnly ? $suggestions->forTrip($trip, $plan['days']) : [];
        $dates = $plan['days']->keys();
        $plannerData = [];
        $personalDraft = TripPlanningDraft::forPlanner($trip, $request->user()->id);
        if ($planning) {
            $context = app(TripPlanningContext::class)->forTrip($trip);
            $selection = $request->validate([
                'day' => TripPlanner::dayRules($context['trip']),
                'focus' => ['sometimes', 'string', Rule::in(array_keys(TripPlanner::FOCUS_OPTIONS))],
                'suggestion' => ['sometimes', 'string', 'regex:/\A[a-f0-9]{16}\z/'],
            ]);
            $contextVersion = TripPlanningDraft::fingerprint($context);
            $saved = $personalDraft->first();
            $draft = $saved ? [...$saved->content, 'id' => $saved->id, 'stale' => $saved->fingerprint !== $contextVersion] : null;
            if ($draft) {
                $draft['questions'] = app(TripPlanningConstraints::class)->draftQuestions($context, $draft);
            }
            $newRequest = $request->boolean('neu') || ($request->session()->hasOldInput('focus') && ! $request->old('reply_to'));
            $resume = ! $newRequest && ! $request->hasAny(['day', 'focus', 'suggestion']);
            $selectedDay = $selection['day'] ?? ($resume ? ($draft['day'] ?? null) : null);
            $selectedFocus = $selection['focus'] ?? null;
            $transfer = isset($selection['suggestion'])
                ? collect($driveSuggestions[$selectedDay] ?? [])->firstWhere('key', '===', $selection['suggestion']) : null;
            if (isset($selection['suggestion']) && ! $transfer) {
                return redirect()->route('trips.show', [$trip, 'tag' => $selectedDay])->withFragment('tagesplan')
                    ->with('status', 'Der Transfer hat sich geändert. Prüfe die aktuellen Stopps.');
            }
            $plannerData = compact('context', 'contextVersion', 'draft', 'selectedDay', 'selectedFocus', 'transfer', 'newRequest')
                + ['focusOptions' => TripPlanner::FOCUS_OPTIONS, 'places' => app(TripPlaces::class)->forTrip($trip)];
        }
        $hasPlanningDraft = $planning ? $draft !== null : $canEdit && $personalDraft->exists();
        $requestedDay = $selectedDay ?? $request->query('tag');
        $today = today()->toDateString();
        $openDay = $dates->containsStrict($requestedDay)
            ? $requestedDay
            : ($dates->first(fn ($date) => $date >= $today) ?? $dates->first());

        return view('trips.show', compact('trip', 'plan', 'flightsOnly', 'openDay', 'canEdit', 'driveSuggestions', 'planning', 'hasPlanningDraft') + $plannerData);
    }

    public function edit(Trip $trip): View
    {
        $this->authorize('update', $trip);

        return view('trips.edit', ['trip' => $trip]);
    }

    public function update(TripRequest $request, Trip $trip): RedirectResponse
    {
        $this->authorize('update', $trip);

        $trip->update($request->validated());

        return redirect()->route('trips.show', $trip)->with('status', 'Reise wurde aktualisiert.');
    }

    public function destroy(Trip $trip, DocumentStorage $storage): RedirectResponse
    {
        $this->authorize('delete', $trip);

        $storage->transaction(function () use ($trip, $storage): void {
            $current = Trip::query()->lockForUpdate()->findOrFail($trip->id);
            foreach ($current->documents()->get() as $document) {
                $storage->scheduleDeletion($document->file_path);
            }
            foreach (BookingImport::where('source', 'web')->where('trip_id', $current->id)->with('files')->get() as $draft) {
                foreach ($draft->files->whereNotNull('file_path') as $file) {
                    $storage->scheduleDeletion($file->file_path);
                }
                $draft->delete();
            }
            $current->delete();
        });

        return redirect()->route('dashboard')->with('status', 'Reise wurde geloescht.');
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\ItineraryStopRequest;
use App\Models\ItineraryStop;
use App\Models\Trip;
use App\Services\DriveLocationChoices;
use App\Services\DriveRouting;
use App\Services\TripDriveSuggestions;
use App\Services\TripPlaces;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ItineraryStopController extends Controller
{
    public function create(Request $request, Trip $trip, TripPlaces $tripPlaces, TripDriveSuggestions $suggestions): View|RedirectResponse
    {
        $this->authorize('update', $trip);
        $query = Validator::make($request->query(), [
            'kind' => ['sometimes', 'string', Rule::in(ItineraryStop::KINDS)],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'return_from' => ['sometimes', 'integer'],
            'suggestion' => ['sometimes', 'required', 'string', 'max:64', 'prohibits:return_from,booking'],
        ]);
        abort_if($query->fails(), 404);
        $kind = $request->query('kind', $request->filled('return_from') ? 'drive' : 'stop');
        abort_if($request->has('suggestion') && ($kind !== 'drive' || ! $request->filled('date')), 404);
        $booking = $request->filled('booking') ? $trip->bookings()->findOrFail($request->integer('booking')) : null;
        abort_if($booking && $kind !== 'stop', 404);
        $start = $booking?->start_date ?? $trip->start_date;
        if (in_array($booking?->category, ['ticket', 'insurance'], true) && $booking->end_date && $start && $trip->start_date?->betweenIncluded($start, $booking->end_date)) {
            $start = $trip->start_date;
        }
        $stop = new ItineraryStop([
            'kind' => $kind,
            'title' => $booking?->title,
            'start_date' => $start,
            'end_date' => in_array($booking?->category, ['hotel', 'car', 'camper'], true) ? $booking->end_date : null,
        ]);
        if ($request->filled('return_from')) {
            abort_unless($kind === 'drive', 404);
            $outbound = $trip->stops()->where('kind', 'drive')->findOrFail($request->integer('return_from'));
            $stop->fill([
                'start_date' => $outbound->start_date,
                'start_location' => $outbound->end_location,
                'end_location' => $outbound->start_location,
                'start_timezone' => $outbound->start_timezone,
            ]);
            // When routing is available, measure the return direction on save.
            if (blank(config('ai.routing_key'))) {
                $stop->distance_km = $outbound->distance_km;
                $stop->duration_minutes = $outbound->duration_minutes;
            }
        }
        if (! $booking && $request->filled('date')) {
            $stop->start_date = $request->query('date');
        }

        $places = $this->placesForForm($trip, $stop, $tripPlaces);
        $driveSuggestions = $kind === 'drive' && ! $request->filled('return_from') ? $suggestions->forTrip($trip) : [];
        $selectedSuggestion = null;
        if ($request->filled('suggestion')) {
            $date = $stop->start_date->toDateString();
            $selectedSuggestion = collect($driveSuggestions[$date] ?? [])->firstWhere('key', '===', $request->query('suggestion'));
            if (! $selectedSuggestion) {
                return redirect()->to(route('trips.show', [$trip, 'tag' => $date]).'#tagesplan')
                    ->with('status', 'Der Fahrtvorschlag ist nicht mehr aktuell. Hier siehst du den aktuellen Tagesplan.');
            }
            $stop->fill([
                'start_location' => $selectedSuggestion['from'],
                'end_location' => $selectedSuggestion['to'],
                'start_timezone' => $selectedSuggestion['timezone'],
                'start_time' => $selectedSuggestion['start_time'] ?? null,
            ]);
        }

        return view('itinerary.form', compact('trip', 'booking', 'stop', 'places', 'driveSuggestions', 'selectedSuggestion')
            + DriveLocationChoices::formData($trip));
    }

    public function store(ItineraryStopRequest $request, Trip $trip): RedirectResponse
    {
        $stop = $trip->stops()->create($this->stopData($request));

        return redirect()->to($stop->dayPlanUrl())->with('status', 'Eintrag zum Tagesplan hinzugefügt.');
    }

    public function edit(Trip $trip, ItineraryStop $stop, TripPlaces $tripPlaces): View
    {
        $this->authorize('update', $trip);

        return view('itinerary.form', [
            'trip' => $trip, 'stop' => $stop, 'booking' => $stop->booking,
            'places' => $this->placesForForm($trip, $stop, $tripPlaces), 'driveSuggestions' => [], 'selectedSuggestion' => null,
        ] + DriveLocationChoices::formData($trip, $stop));
    }

    public function update(ItineraryStopRequest $request, Trip $trip, ItineraryStop $stop): RedirectResponse
    {
        $data = $this->stopData($request);
        unset($data['booking_id'], $data['kind']);
        $stop->update($data);

        return redirect()->to($stop->dayPlanUrl())->with('status', 'Eintrag aktualisiert.');
    }

    public function destroy(Trip $trip, ItineraryStop $stop): RedirectResponse
    {
        $this->authorize('update', $trip);
        $stop->delete();

        return redirect()->to($stop->dayPlanUrl())->with('status', 'Eintrag aus dem Tagesplan entfernt.');
    }

    private function stopData(ItineraryStopRequest $request): array
    {
        $data = $request->validated();
        if ($data['kind'] === 'drive' && $request->boolean('measure_drive')
            && (! isset($data['distance_km']) || ! isset($data['duration_minutes']))) {
            $routing = app(DriveRouting::class);
            $routing->interactive = true;
            $trip = $request->route('trip');
            $stop = $request->route('stop');
            $choices = DriveLocationChoices::read($request->input('route_choices_token'), $trip, $stop);
            $points = DriveLocationChoices::selectedPoints($choices, $data, $request->array('route_choice'));
            $route = $routing->measure($points['start_location'] ?? $data['start_location'], $points['end_location'] ?? $data['end_location']);
            if (! $route) {
                $retry = array_intersect_key($choices, $points) + $routing->choices;
                $request->session()->flash('route_choices_token', DriveLocationChoices::token($retry, $trip, $stop));
                throw ValidationException::withMessages(['drive_routing' => $routing->failure ?: 'Die Route konnte nicht berechnet werden.']);
            }
            $data['distance_km'] ??= $route['distance_km'];
            $data['duration_minutes'] ??= $route['duration_minutes'];
        }

        return $data;
    }

    private function placesForForm(Trip $trip, ItineraryStop $stop, TripPlaces $tripPlaces): array
    {
        if (! in_array($stop->kind, ['drive', 'activity'], true)) {
            return [];
        }
        $trip->loadMissing(['bookings', 'stops']);

        return $tripPlaces->forTrip($trip);
    }
}

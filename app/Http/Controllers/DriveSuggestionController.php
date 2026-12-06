<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use App\Services\DriveLocationChoices;
use App\Services\DriveRouting;
use App\Services\TripDriveSuggestions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DriveSuggestionController extends Controller
{
    public function __invoke(Request $request, Trip $trip, string $day, string $key, TripDriveSuggestions $suggestions, DriveRouting $routing): RedirectResponse
    {
        $this->authorize('update', $trip);
        $find = fn (Trip $current) => collect($suggestions->forTrip($current)[$day] ?? [])->firstWhere('key', '===', $key);
        $dayUrl = route('trips.show', [$trip, 'tag' => $day]);
        $outdated = 'Dieser Fahrtvorschlag ist nicht mehr offen. Hier siehst du den aktuellen Tagesplan.';
        $suggestion = $find($trip);
        if (! $suggestion) {
            return redirect()->to($dayUrl)->with('status', $outdated);
        }

        $route = null;
        if ($request->boolean('measure_drive')) {
            $routing->interactive = true;
            $route = $routing->measure($suggestion['from'], $suggestion['to']);
            if (! $route) {
                return redirect()->route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $day, 'suggestion' => $key])
                    ->with('route_choices_token', DriveLocationChoices::token($routing->choices, $trip))
                    ->withErrors(['drive_routing' => $routing->failure ?: 'Die Fahrdaten konnten nicht berechnet werden.']);
            }
        }

        // Recheck the suggestion after routing, so concurrent clicks only add one drive.
        return DB::transaction(function () use ($trip, $day, $find, $dayUrl, $outdated, $route) {
            $current = Trip::query()->lockForUpdate()->findOrFail($trip->id);
            $this->authorize('update', $current);
            $suggestion = $find($current);
            if (! $suggestion) {
                return redirect()->to($dayUrl)->with('status', $outdated);
            }
            if ($route && isset($suggestion['available_minutes']) && $route['duration_minutes'] > $suggestion['available_minutes']) {
                return redirect()->to($dayUrl)->with('error', 'Die Fahrt dauert '.$route['duration_minutes'].' Min. und passt nicht zwischen die eingetragenen Termine. Prüfe die Zeiten im Tagesplan.');
            }
            $stop = $current->stops()->make([
                'kind' => 'drive', 'title' => 'Autofahrt', 'start_date' => $day,
                'start_location' => $suggestion['from'], 'end_location' => $suggestion['to'],
                'start_time' => $suggestion['start_time'] ?? null, 'start_timezone' => $suggestion['timezone'],
                'distance_km' => $route['distance_km'] ?? null, 'duration_minutes' => $route['duration_minutes'] ?? null,
            ]);
            if ($route) {
                $stop->planning_sources = [DriveRouting::SOURCE];
            }
            $stop->save();

            return redirect()->to($stop->dayPlanUrl())->with('status', 'Fahrt zum Tagesplan hinzugefügt.');
        }, attempts: 3);
    }
}

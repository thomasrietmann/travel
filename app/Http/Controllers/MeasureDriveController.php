<?php

namespace App\Http\Controllers;

use App\Models\ItineraryStop;
use App\Models\Trip;
use App\Services\DriveLocationChoices;
use App\Services\DriveRouting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MeasureDriveController extends Controller
{
    public function __invoke(Request $request, Trip $trip, ItineraryStop $stop, DriveRouting $routing): RedirectResponse
    {
        $this->authorize('update', $trip);
        abort_unless($stop->kind === 'drive', 404);
        $version = $request->input('route_version');
        $edit = route('trips.stops.edit', [$trip, $stop]);
        if ($version !== $stop->driveRouteVersion()) {
            return redirect()->to($edit)->with('error', 'Die Strecke hat sich geändert. Prüfe Start und Ziel vor der Berechnung.');
        }
        if ($stop->distance_km !== null && $stop->duration_minutes !== null) {
            return redirect()->to($stop->dayPlanUrl())->with('status', 'Distanz und Fahrzeit sind bereits eingetragen.');
        }
        if (blank($stop->start_location) || blank($stop->end_location)) {
            return redirect()->to($edit)->with('error', 'Ergänze den fehlenden Start- oder Zielort, damit sich die Fahrt berechnen lässt.');
        }

        $routing->interactive = true;
        $route = $routing->measure($stop->start_location, $stop->end_location);
        if ($route === null) {
            return redirect()->to($edit)->withInput(['measure_drive' => '1'])
                ->with('route_choices_token', DriveLocationChoices::token($routing->choices, $trip, $stop))
                ->with('error', $routing->failure ?: 'Die Fahrdaten konnten nicht berechnet werden.');
        }

        // Geocoding and routing can take several seconds. Hold a row lock only while applying the result.
        return DB::transaction(function () use ($trip, $stop, $route, $version, $edit) {
            $this->authorize('update', $trip->fresh());
            $current = $trip->stops()->where('kind', 'drive')->lockForUpdate()->findOrFail($stop->id);
            if ($current->driveRouteVersion() !== $version) {
                return redirect()->to($edit)->with('error', 'Start oder Ziel wurden während der Berechnung geändert. Prüfe die neue Strecke.');
            }
            if ($current->distance_km !== null && $current->duration_minutes !== null) {
                return redirect()->to($current->dayPlanUrl())->with('status', 'Distanz und Fahrzeit sind bereits eingetragen.');
            }
            $current->distance_km ??= $route['distance_km'];
            $current->duration_minutes ??= $route['duration_minutes'];
            $sources = collect($current->planning_sources ?? []);
            if (! $sources->contains('url', DriveRouting::SOURCE['url'])) {
                $sources->push(DriveRouting::SOURCE);
                $current->planning_sources = $sources->values()->all();
            }
            $current->save();

            return redirect()->to($current->dayPlanUrl())->with('status', 'Fehlende Fahrdaten wurden ergänzt.');
        }, attempts: 3);
    }
}

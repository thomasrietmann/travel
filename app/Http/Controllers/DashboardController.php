<?php

namespace App\Http\Controllers;

use App\Models\Trip;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request): View
    {
        $allTrips = Trip::query()
            ->with(['bookings', 'tasks'])
            ->visibleTo($request->user())
            ->orderBy('title')
            ->get();

        [$past, $current] = $allTrips->partition(fn (Trip $trip) => $trip->is_past || $trip->status === 'completed');
        $current = $current->sortBy(fn (Trip $trip) => [$trip->is_active ? 0 : 1, $trip->start_date?->timestamp ?? PHP_INT_MAX]);
        $past = $past->sortByDesc(fn (Trip $trip) => $trip->end_date?->timestamp ?? $trip->start_date?->timestamp ?? PHP_INT_MIN);
        $query = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $defaultPeriod = $current->isEmpty() && $past->isNotEmpty() ? 'vergangen' : 'aktuell';
        $period = $request->query('zeitraum');
        if (! in_array($period, ['aktuell', 'vergangen', 'alle'], true)) {
            $period = $query === '' ? $defaultPeriod : 'alle';
        }
        $trips = match ($period) {
            'alle' => $current->concat($past),
            'vergangen' => $past,
            default => $current,
        };
        if ($query !== '') {
            $trips = $trips->filter(fn (Trip $trip) => Str::contains($trip->title, $query, ignoreCase: true)
                || Str::contains($trip->destination ?? '', $query, ignoreCase: true));
        }
        $featured = $query === '' && $period !== 'vergangen' ? $current->first(fn (Trip $trip) => $trip->start_date !== null) : null;
        $deadlines = $allTrips->flatMap(fn (Trip $trip) => $trip->deadlines->map(fn (array $item) => $item + ['trip' => $trip]))
            ->sortBy('date')->values();
        $unclear = $allTrips->filter(fn (Trip $trip) => $trip->unclear_balances->isNotEmpty());

        return view('dashboard.index', compact('trips', 'featured', 'deadlines', 'unclear', 'query', 'period') + [
            'hasTrips' => $allTrips->isNotEmpty(),
        ]);
    }
}

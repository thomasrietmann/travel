@if ($stop->distance_km === null || $stop->duration_minutes === null)
    @if (blank($stop->start_location) || blank($stop->end_location))
        <a href="{{ route('trips.stops.edit', [$trip, $stop]) }}" class="planner-secondary">Fahrorte ergänzen</a>
    @elseif (filled(config('ai.routing_key')))
        <form method="POST" action="{{ route('trips.stops.measure', [$trip, $stop]) }}" data-drive-submit>
            @csrf
            <input type="hidden" name="route_version" value="{{ $stop->driveRouteVersion() }}">
            <button type="submit" class="planner-secondary" data-busy-label="Wird berechnet …" aria-describedby="fahrdaten-{{ $stop->id }}">{{ $stop->distance_km === null && $stop->duration_minutes === null ? 'Fahrdaten berechnen' : ($stop->distance_km === null ? 'Distanz berechnen' : 'Fahrzeit berechnen') }}</button>
            <p id="fahrdaten-{{ $stop->id }}" class="planner-hint">Start und Ziel gehen an openrouteservice.</p>
        </form>
    @else
        <a href="{{ route('trips.stops.edit', [$trip, $stop, 'fahrdaten' => 1]) }}#distance_km" class="planner-secondary">Fahrdaten eintragen</a>
    @endif
@endif

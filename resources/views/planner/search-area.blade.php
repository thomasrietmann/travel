@php
    $searchArea = $replying ? ($draft['search_area'] ?? $destination) : $destination;
    if (old('context_version') === $contextVersion) $searchArea = $oldText('search_area', $searchArea);
    $dayHotels = collect($places)->filter(fn ($place) => $selectedDay && $place['type'] === 'Hotel'
        && (in_array($selectedDay, $place['dates'], true)
            || collect($place['stays'])->contains(fn ($stay) => $stay['from'] <= $selectedDay && $stay['until'] >= $selectedDay)));
@endphp
<div class="planner-search">
    <label for="search-area">Wo möchtest du suchen?</label>
    <input id="search-area" name="search_area" list="planner-places" maxlength="255" value="{{ $searchArea }}"
           placeholder="Ort, Hotelname oder Adresse" aria-describedby="search-disclosure" autocomplete="off">
    <datalist id="planner-places">
        @foreach ($places as $place) <option value="{{ $place['value'] }}">{{ $place['label'] }}</option> @endforeach
    </datalist>
    @foreach ($dayHotels as $hotel)
        <button hidden type="button" data-planner-place data-planner-day="{{ $selectedDay }}" value="{{ $hotel['value'] }}" class="planner-place">Beim Hotel · {{ $hotel['label'] }}</button>
    @endforeach
    <p id="search-disclosure" class="planner-hint">Für die Websuche werden nur dieser Suchort und das gewählte Thema verwendet.</p>
</div>

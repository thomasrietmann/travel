<div class="grid gap-3">
    @foreach ($draft['suggestions'] as $index => $idea)
        @php
            $drive = $idea['category'] === 'drive';
            $accepted = in_array($index, $draft['accepted'] ?? [], true);
            $hasRoute = ! empty($idea['route']);
            $departure = substr((string) ($idea['start_time'] ?? ''), 0, 5);
            $sameIdea = filter_var(old('draft_id'), FILTER_VALIDATE_INT) === $draft['id']
                && filter_var(old('idea_index'), FILTER_VALIDATE_INT) === $index;
            $retryRoute = $sameIdea && old('measure_drive');
            $savedId = $draft['stop_ids'][$index] ?? null;
            $savedStop = $savedId ? $trip->stops->find($savedId) : null;
        @endphp
        <article class="planner-idea">
            <p class="text-xs font-medium text-slate-600">{{ \App\Models\ItineraryStop::PLANNING_CATEGORIES[$idea['category']] }} · {{ $dateLabel($idea['date']) ?? 'Datum offen' }}</p>
            <h4 class="mt-1 break-words text-base font-semibold text-slate-950">{{ $idea['title'] }}</h4>
            @if ($idea['from_location'] || $idea['to_location'])
                <p class="mt-1 break-words text-sm text-slate-600">{{ collect([$idea['from_location'], $idea['to_location']])->filter()->implode(' → ') }}</p>
            @endif
            <p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $idea['description'] }}</p>
            @if ($hasRoute)
                <p class="mt-2 text-sm"><strong>{{ number_format($idea['route']['distance_km'], 1, ',', '’') }} km · ca. {{ $idea['route']['duration_minutes'] }} Min.</strong></p>
                @if (! empty($idea['route']['window']))
                    <p class="text-sm">Späteste Abfahrt ohne Puffer · {{ $idea['route']['window']['latest'] }} ({{ $idea['route']['window']['timezone'] }})</p>
                @endif
                <a target="_blank" rel="noopener noreferrer" class="text-sm underline" href="https://www.google.com/maps/dir/?{{ http_build_query(['api' => 1, 'origin' => $idea['route']['from'], 'destination' => $idea['route']['to'], 'travelmode' => 'driving']) }}">Start und Ziel in Google Maps öffnen</a>
                @if ($idea['route']['from'] !== $idea['from_location'] || $idea['route']['to'] !== $idea['to_location'])
                    <p class="text-xs text-slate-600">{{ $idea['route']['from'] }} → {{ $idea['route']['to'] }}</p>
                @endif
                <p class="text-xs text-slate-600">© openrouteservice.org by HeiGIT · © OpenStreetMap contributors</p>
            @elseif ($drive && ! $accepted)
                <p class="mt-2 text-sm text-slate-600">Distanz und Fahrzeit sind offen. {{ $idea['routing_error'] ?? '' }}</p>
            @endif
            @if (! empty($idea['anchors']))
                <details class="mt-2 text-sm text-slate-600">
                    <summary class="cursor-pointer">Berücksichtigte Buchungen und Stopps</summary>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        @foreach ($idea['anchors'] as $anchor) <li class="break-words">{{ $anchor }}</li> @endforeach
                    </ul>
                </details>
            @endif
            @if (! empty($idea['sources']))
                <ul aria-label="Quellen zu {{ $idea['title'] }}" class="mt-2 space-y-1 text-sm">
                    @foreach ($idea['sources'] as $source)
                        @if (in_array(parse_url($source['url'], PHP_URL_SCHEME), ['https', 'http'], true))
                            <li><span class="text-slate-600">Quelle · </span><a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer" class="planner-link break-words">{{ $source['title'] ?: $source['url'] }}</a></li>
                        @endif
                    @endforeach
                </ul>
            @endif
            @if ($accepted)
                <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                    <strong class="text-teal-800">{{ $savedId && ! $savedStop ? 'Aus dem Tagesplan entfernt' : 'Im Tagesplan übernommen' }}</strong>
                    @if ($drive && $departure)
                        <span>Abfahrt · {{ $departure }} Uhr</span>
                    @endif
                    @if ($drive && $savedStop)
                        <a class="planner-link" href="{{ route('trips.stops.edit', [$trip, $savedStop]) }}">Fahrt bearbeiten</a>
                    @endif
                    @if (! $savedId || $savedStop)
                        @php($savedDay = $savedStop?->start_date?->toDateString() ?? $idea['date'])
                        <a class="planner-link" href="{{ route('trips.show', [$trip, 'tag' => $savedDay]) }}#tag-{{ $savedDay }}">Tag ansehen</a>
                    @endif
                </div>
            @elseif ($idea['date'] && ! $draft['stale'])
                <form class="mt-3" method="POST" action="{{ route('trips.planner.apply', [$trip, 'index' => $index]) }}">
                    @csrf
                    <input type="hidden" name="day" value="{{ $draft['day'] ?? '' }}">
                    <input type="hidden" name="draft_id" value="{{ $draft['id'] }}">
                    <input type="hidden" name="idea_index" value="{{ $index }}">
                    @if ($drive)
                        <label class="mb-3 block text-sm font-medium">Abfahrt (Ortszeit, optional)
                            <input type="time" name="start_time" class="ml-2" value="{{ $sameIdea && ! $retryRoute ? $oldText('start_time') : $departure }}">
                        </label>
                    @endif
                    <button type="submit" class="{{ $drive ? 'planner-primary' : 'planner-secondary' }}">{{ $drive ? ($hasRoute ? 'Fahrt übernehmen' : 'Fahrt ohne Distanz und Fahrzeit übernehmen') : 'In den Tagesplan übernehmen' }}</button>
                </form>
                @if ($drive && ! $hasRoute && filled(config('ai.routing_key')))
                    <details class="planner-settings mt-3" @if ($retryRoute && $errors->any()) open @endif>
                        <summary>Route mit genauer Adresse berechnen</summary>
                        <form class="mt-2" method="POST" action="{{ route('trips.planner.apply', [$trip, 'index' => $index]) }}">
                            @csrf
                            <input type="hidden" name="day" value="{{ $draft['day'] ?? '' }}">
                            <input type="hidden" name="draft_id" value="{{ $draft['id'] }}">
                            <input type="hidden" name="idea_index" value="{{ $index }}">
                            @if ($retryRoute && $errors->has('measure_drive'))
                                <p class="planner-feedback" role="alert">{{ $errors->first('measure_drive') }}</p>
                            @endif
                            <label class="mt-2 block text-sm">Startadresse<input class="block w-full" name="from_location" maxlength="255" value="{{ $retryRoute ? $oldText('from_location') : $idea['from_location'] }}"></label>
                            <label class="mt-2 block text-sm">Zieladresse<input class="block w-full" name="to_location" maxlength="255" value="{{ $retryRoute ? $oldText('to_location') : $idea['to_location'] }}"></label>
                            <label class="mt-2 block text-sm">Abfahrt für diese Route (Ortszeit, optional)
                                <input type="time" name="start_time" class="ml-2" value="{{ $retryRoute ? $oldText('start_time') : $departure }}">
                            </label>
                            <p class="my-2 text-xs">Für die Berechnung erhält openrouteservice diese Adressen.</p>
                            <button type="submit" class="planner-secondary" name="measure_drive" value="1">Route berechnen und Fahrt übernehmen</button>
                        </form>
                    </details>
                @endif
            @elseif (! $draft['stale'])
                <p class="planner-hint">Nenne unten einen Reisetag, um diesen Vorschlag zu übernehmen.</p>
            @endif
        </article>
    @endforeach
</div>

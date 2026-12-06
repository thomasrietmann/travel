<div class="grid gap-3">
    @foreach ($draft['suggestions'] as $index => $idea)
        @php($accepted = in_array($index, $draft['accepted'], true))
        <article class="planner-idea">
            <p class="text-xs font-medium text-slate-600">{{ \App\Models\ItineraryStop::PLANNING_CATEGORIES[$idea['category']] }} · {{ $dateLabel($idea['date']) ?? 'Datum offen' }}</p>
            <h4 class="mt-1 break-words text-base font-semibold text-slate-950">{{ $idea['title'] }}</h4>
            @if ($idea['from_location'] || $idea['to_location'])
                <p class="mt-1 break-words text-sm text-slate-600">{{ collect([$idea['from_location'], $idea['to_location']])->filter()->implode(' → ') }}</p>
            @endif
            <p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $idea['description'] }}</p>
            @if (! empty($idea['route']))
                <p class="mt-2 text-sm"><strong>{{ number_format($idea['route']['distance_km'], 1, ',', '’') }} km · ca. {{ $idea['route']['duration_minutes'] }} Min.</strong></p>
                @if (! empty($idea['route']['window']))
                    <p class="text-sm">Späteste Abfahrt ohne Puffer · {{ $idea['route']['window']['latest'] }} ({{ $idea['route']['window']['timezone'] }})</p>
                @endif
                <a target="_blank" rel="noopener noreferrer" class="text-sm underline" href="https://www.google.com/maps/dir/?{{ http_build_query(['api' => 1, 'origin' => $idea['route']['from'], 'destination' => $idea['route']['to'], 'travelmode' => 'driving']) }}">Start und Ziel in Google Maps öffnen</a>
                <p class="text-xs text-slate-600">{{ $idea['route']['from'] }} → {{ $idea['route']['to'] }} · © openrouteservice.org by HeiGIT · © OpenStreetMap contributors</p>
            @elseif ($idea['category'] === 'drive' && ! empty($draft['routing']))
                <p class="mt-2 text-sm text-slate-600">Fahrdaten offen. Prüfe die Start- und Zieladresse oder ergänze die Werte nach dem Anlegen.</p>
            @endif
            @if (! empty($idea['anchors']))
                <details class="mt-2 text-sm text-slate-600">
                    <summary class="cursor-pointer">Berücksichtigte Buchungen und Stopps</summary>
                    <ul class="mt-1 list-disc space-y-1 pl-5">
                        @foreach ($idea['anchors'] as $anchor) <li class="break-words">{{ $anchor }}</li> @endforeach
                    </ul>
                </details>
            @endif
            @if ($idea['sources'])
                <ul aria-label="Quellen zu {{ $idea['title'] }}" class="mt-2 space-y-1 text-sm">
                    @foreach ($idea['sources'] as $source)
                        @if (in_array(parse_url($source['url'], PHP_URL_SCHEME), ['https', 'http'], true))
                            <li><span class="text-slate-600">Quelle · </span><a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer" class="planner-link break-words">{{ $source['title'] ?: $source['url'] }}</a></li>
                        @endif
                    @endforeach
                </ul>
            @endif
            @if ($idea['date'])
                <form class="mt-3" method="POST" action="{{ route('trips.planner.apply', [$trip, 'index' => $index]) }}">
                    @csrf
                    <input type="hidden" name="day" value="{{ $draft['day'] ?? '' }}">
                    <input type="hidden" name="draft_id" value="{{ $draft['id'] }}">
                    @if ($idea['category'] === 'drive' && ! $accepted && ! $draft['stale'])
                        <label class="mb-3 block text-sm font-medium">Abfahrt (Ortszeit)
                            <input type="time" name="start_time" class="ml-2" value="{{ $idea['start_time'] ?? '' }}">
                        </label>
                    @elseif ($idea['category'] === 'drive' && ! empty($idea['start_time']))
                        <p class="mb-2 text-sm">Abfahrt · {{ substr($idea['start_time'], 0, 5) }} Uhr</p>
                    @endif
                    @if ($idea['category'] === 'drive' && empty($idea['route']) && ! empty($draft['routing']) && ! $accepted && ! $draft['stale'])
                        <details class="mb-3">
                            <summary class="planner-link cursor-pointer">Route mit genauer Adresse berechnen</summary>
                            <label class="mt-2 block text-sm">Startadresse<input class="block w-full" name="from_location" maxlength="255" value="{{ old('from_location', $idea['from_location']) }}"></label>
                            <label class="mt-2 block text-sm">Zieladresse<input class="block w-full" name="to_location" maxlength="255" value="{{ old('to_location', $idea['to_location']) }}"></label>
                            <p class="my-2 text-xs">openrouteservice erhält diese beiden Adressen.</p>
                            <button class="planner-primary" name="measure_drive" value="1">Route berechnen und Fahrt übernehmen</button>
                        </details>
                    @endif
                    <button type="submit" @disabled($draft['stale'] || $accepted) class="planner-secondary">{{ $accepted ? 'Im Tagesplan übernommen' : ($idea['category'] === 'drive' ? (empty($idea['route']) && ! empty($draft['routing']) ? 'Fahrt ohne Fahrdaten übernehmen' : 'Fahrt im Tagesplan erstellen') : 'In den Tagesplan übernehmen') }}</button>
                    @if ($accepted && $idea['category'] === 'drive' && isset($draft['stop_ids'][$index]) && $trip->stops->contains('id', $draft['stop_ids'][$index]))
                        <a class="planner-link ml-2 text-sm" href="{{ route('trips.stops.edit', [$trip, $draft['stop_ids'][$index]]) }}">Fahrtdaten bearbeiten</a>
                    @endif
                    @if ($accepted)
                        <a class="planner-link ml-2 text-sm" href="{{ route('trips.show', [$trip, 'tag' => $idea['date']]) }}#tag-{{ $idea['date'] }}">Tag ansehen</a>
                    @endif
                </form>
            @elseif (! $draft['stale'])
                <p class="planner-hint">Nenne unten einen Reisetag, um diesen Vorschlag zu übernehmen.</p>
            @endif
        </article>
    @endforeach
</div>

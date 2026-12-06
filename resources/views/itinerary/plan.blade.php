@php
    $range = $trip->planningDates();
@endphp
<section id="tagesplan" tabindex="-1" aria-labelledby="plan-heading" class="surface overflow-hidden">
    <header class="flex flex-wrap items-center justify-between gap-3 px-4 pb-4 pt-5 sm:px-6">
        <h2 id="plan-heading" class="text-xl font-semibold tracking-tight">Tagesplan</h2>
        @if ($canEdit)
            <div class="flex flex-wrap items-center gap-2 text-sm font-medium">
                @if ($hasPlanningDraft && ! $planning)
                    <a href="{{ route('trips.planner.show', $trip) }}#vorschlaege" class="planner-link">Letzten Entwurf öffnen</a>
                @endif
                <a href="{{ route('trips.planner.show', [$trip, 'neu' => 1]) }}#planung" class="planner-primary">Reise planen</a>
                <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $openDay]) }}" class="planner-secondary">Fahrt hinzufügen</a>
                <details class="planner-manual">
                    <summary>Weitere Einträge</summary>
                    <div>
                        <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'activity', 'date' => $openDay]) }}">Aktivität planen</a>
                        <a href="{{ route('trips.stops.create', $trip) }}">Stopp hinzufügen</a>
                    </div>
                </details>
            </div>
        @endif
    </header>

    @if ($planning && (! $selectedDay || ! $plan['days']->has($selectedDay)))
        @include('planner.panel')
    @endif

    @if ($plan['hasFlights'] || $flightsOnly)
        <nav aria-label="Tagesplan filtern" class="flex gap-1 px-4 pb-4 text-sm sm:px-6">
            @foreach (['alle' => 'Alle Einträge', 'fluege' => 'Nur Flüge'] as $filter => $label)
                @php
                    $active = ($filter === 'fluege') === $flightsOnly;
                @endphp
                <a href="{{ route('trips.show', [$trip, 'plan' => $filter === 'fluege' ? $filter : null]) }}#tagesplan"
                   @if ($active) aria-current="page" @endif
                   @class(['rounded-md px-3 py-1.5 font-medium', 'bg-slate-100 text-slate-950' => $active, 'text-slate-600 hover:bg-slate-50' => ! $active])>{{ $label }}</a>
            @endforeach
        </nav>
    @endif

    @foreach ($plan['days'] as $date => $events)
        @php
            $day = \Illuminate\Support\Carbon::parse($date)->locale('de');
            $hasTimedEntries = $events->contains(fn ($entry) => $entry['time'] !== null);
            $canPlanDay = (! $range['start_date'] || $date >= $range['start_date']) && (! $range['end_date'] || $date <= $range['end_date']);
        @endphp
        <details id="tag-{{ $date }}" class="itinerary-day scroll-mt-4 border-t border-slate-200" @if ($flightsOnly || $openDay === $date) open @endif>
            <summary class="flex cursor-pointer items-center gap-3 px-4 py-3 hover:bg-slate-50 sm:px-6">
                <span class="min-w-0 flex-1">
                    <time datetime="{{ $date }}" class="block font-semibold text-slate-900">{{ $day->isoFormat('dddd, D. MMMM YYYY') }}</time>
                    <span class="day-preview mt-0.5 block text-xs text-slate-600">{{ $events->pluck('label')->unique()->implode(' · ') }}</span>
                    @if ($plan['driveTotals'][$date] !== '')
                        <span class="mt-0.5 block text-xs text-slate-600">Fahrten gesamt · {{ $plan['driveTotals'][$date] }}</span>
                    @endif
                </span>
                <span class="shrink-0 text-xs text-slate-600">{{ $events->count() }} {{ $events->count() === 1 ? 'Eintrag' : 'Einträge' }}</span>
            </summary>
            @if (! empty($driveSuggestions[$date]))
                <div class="mx-4 mt-3 rounded-md border border-slate-200 bg-slate-50 px-3 py-2.5 sm:mx-6">
                    <h3 class="text-xs font-semibold text-slate-600">{{ count($driveSuggestions[$date]) === 1 ? 'Vorgeschlagene Fahrt' : 'Vorgeschlagene Fahrten' }}</h3>
                    @if (filled(config('ai.routing_key')))
                        <p class="mt-1 text-xs text-slate-600">Beim Hinzufügen berechnet openrouteservice aus Start und Ziel die Distanz und Fahrzeit.</p>
                    @endif
                    <ul class="divide-y divide-slate-200">
                        @foreach ($driveSuggestions[$date] as $suggestion)
                            <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-1.5">
                                <div class="min-w-0 break-words">
                                    <p class="text-sm font-semibold text-slate-950">{{ $suggestion['fromLabel'] }} → {{ $suggestion['toLabel'] }}</p>
                                    <p class="text-xs text-slate-600">{{ $suggestion['reason'] }}@if (isset($suggestion['start_time'])) · Abfahrt {{ $suggestion['start_time'] }}@endif</p>
                                </div>
                                <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                                    <form data-drive-submit method="POST" action="{{ route('trips.drive-suggestions.store', [$trip, $date, $suggestion['key']]) }}">
                                        @csrf
                                        @if (filled(config('ai.routing_key')))
                                            <input type="hidden" name="measure_drive" value="1">
                                        @endif
                                        <button type="submit" class="planner-secondary" data-busy-label="Wird hinzugefügt …"
                                                aria-label="Fahrt von {{ $suggestion['fromLabel'] }} nach {{ $suggestion['toLabel'] }} hinzufügen">Fahrt hinzufügen</button>
                                    </form>
                                    <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $date, 'suggestion' => $suggestion['key']]) }}"
                                       class="planner-link text-sm" aria-label="Fahrt von {{ $suggestion['fromLabel'] }} nach {{ $suggestion['toLabel'] }} anpassen">Anpassen</a>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <ol class="divide-y divide-slate-100 px-4 pb-2 sm:px-6">
                @foreach ($events as $event)
                    @php
                        $booking = $event['booking'];
                        $stop = $event['stop'];
                        $flight = ($booking?->category ?? $stop?->planning_category) === 'flight';
                    @endphp
                    <li @if ($stop?->kind === 'drive') id="fahrt-{{ $stop->id }}" @endif class="grid min-w-0 scroll-mt-4 grid-cols-1 items-baseline gap-y-1 py-3 text-sm target:bg-teal-50 sm:grid-cols-[8rem_minmax(0,1fr)_auto] sm:gap-4">
                        <div class="col-start-1 row-start-1 min-w-0 break-words text-xs leading-5 text-slate-600">
                            <span class="font-semibold text-slate-700">{{ $event['label'] }}{{ $stop?->planning_category ? ' · geplant' : '' }}</span>
                            @if ($event['time'])
                                <span class="ml-1 sm:ml-0 sm:block"><span class="font-medium tabular-nums">{{ $event['time'] }}</span> {{ $event['zone'] }}</span>
                            @elseif ($flight || $hasTimedEntries)
                                <span class="ml-1 sm:ml-0 sm:block">Uhrzeit offen</span>
                            @endif
                        </div>
                        <div class="min-w-0 break-words sm:col-start-2 sm:row-start-1">
                            <p class="font-semibold text-slate-950">
                                @if ($booking)
                                    <a href="{{ $canEdit ? route('bookings.edit', $booking) : route('trips.show', [$trip, 'liste' => 1]).'#booking-'.$booking->id }}" class="hover:underline">{{ $event['title'] }}</a>
                                @else
                                    {{ $event['title'] }}
                                @endif
                            </p>
                            @if ($event['location']) <p class="mt-0.5 text-slate-700">{{ $event['location'] }}</p> @endif
                            @if (!empty($event['driveDetails']))
                                <p class="mt-0.5 text-sm text-slate-700">{{ $event['driveDetails'] }}</p>
                            @endif
                            @if ($canEdit && $stop?->kind === 'drive')
                                @include('itinerary.measure-drive')
                            @endif
                            @if ($event['endClock'])
                                <p class="text-xs text-slate-600">{{ $stop?->kind === 'drive' ? 'Geplante Ankunft' : ($flight ? 'Ankunft' : 'Ende') }} {{ $event['endClock'] }} {{ $event['endZone'] }}</p>
                            @endif
                            @if (filled($stop?->notes))
                                <p class="mt-0.5 whitespace-pre-line text-sm text-slate-700">{{ $stop->notes }}</p>
                            @endif
                            @if ($stop?->planning_sources)
                                <ul aria-label="Quellen zu {{ $event['title'] }}" class="mt-1 space-y-1 text-xs">
                                    @foreach ($stop->planning_sources as $source)
                                        @if (in_array(parse_url($source['url'], PHP_URL_SCHEME), ['https', 'http'], true))
                                            <li><a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer" class="break-words text-slate-700 underline">{{ $source['title'] ?: $source['url'] }}</a></li>
                                        @endif
                                    @endforeach
                                </ul>
                            @endif
                            @if ($booking)
                                @include('itinerary.booking-meta')
                                @foreach ($booking->documents as $document)
                                    <a href="{{ route('documents.download', $document) }}" class="mr-3 inline-block py-1 text-xs font-medium text-slate-700 underline">{{ $document->title }}</a>
                                @endforeach
                            @endif
                        </div>
                        <div class="event-actions flex flex-wrap items-center gap-x-4 text-sm sm:col-start-3 sm:row-start-1 sm:flex-col sm:items-end">
                            @if ($canEdit && $stop)
                                <a href="{{ route('trips.stops.edit', [$trip, $stop]) }}" class="py-1 font-medium text-slate-700 hover:underline">Bearbeiten</a>
                                @if ($stop->kind === 'drive')
                                    <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'drive', 'return_from' => $stop->id]) }}" class="py-1 font-medium text-slate-700 hover:underline">Rückfahrt planen</a>
                                @endif
                            @endif
                            @if ($canEdit && $booking && (! $stop || $booking->category === 'flight'))
                                <a href="{{ route('trips.stops.create', [$trip, 'booking' => $booking->id]) }}" class="py-1 font-medium text-slate-700 hover:underline">{{ $stop ? 'Weitere Teilstrecke' : 'Zeit und Ort ergänzen' }}</a>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
            @if ($planning && $selectedDay === $date)
                @include('planner.panel')
            @elseif ($canEdit && ! $flightsOnly)
                <div class="flex flex-wrap items-start gap-2 px-4 pb-4 text-sm font-medium sm:px-6">
                    @if ($canPlanDay)
                        <a href="{{ route('trips.planner.show', [$trip, 'day' => $date, 'focus' => 'overview']) }}#planung" class="planner-primary">Tag planen</a>
                    @endif
                    <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $date]) }}" class="planner-secondary">{{ empty($driveSuggestions[$date]) ? 'Fahrt hinzufügen' : 'Eigene Fahrt hinzufügen' }}</a>
                    @if ($canPlanDay)
                        <a href="{{ route('trips.planner.show', [$trip, 'day' => $date, 'focus' => 'meal']) }}#planung" class="planner-secondary">Restaurant finden</a>
                    @endif
                    <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'activity', 'date' => $date]) }}" class="planner-manual px-2 py-2.5 hover:underline">Aktivität hinzufügen</a>
                </div>
            @endif
        </details>
    @endforeach

    @if ($plan['days']->isEmpty())
        <p class="border-t border-slate-200 px-4 py-5 text-sm text-slate-600 sm:px-6">{{ $flightsOnly ? 'Noch keine Flüge mit festem Reisetag.' : 'Noch keine Einträge mit festem Reisetag.' }}
            @if ($canEdit && ! $flightsOnly && $trip->bookings->isEmpty())
                <a class="text-link mt-2 block" href="#bookings">Erste Buchung hinzufügen</a>
            @endif
        </p>
    @endif

    @if ($plan['unplaced'])
        <section class="border-t border-slate-200 bg-slate-50 px-4 py-4 sm:px-6">
            <h3 class="mb-2 font-semibold">Ohne Tageszuordnung</h3>
            <ul class="divide-y divide-slate-200">
                @foreach ($plan['unplaced'] as $entry)
                    @php
                        $booking = $entry['booking'];
                    @endphp
                    <li class="flex flex-col justify-between gap-1 py-2.5 text-sm sm:flex-row sm:items-center sm:gap-4">
                        <div class="min-w-0 break-words">
                            <a href="{{ $canEdit ? route('bookings.edit', $booking) : route('trips.show', [$trip, 'liste' => 1]).'#booking-'.$booking->id }}" class="font-medium text-slate-950 hover:underline">{{ $booking->title }}</a>
                            <p class="mt-0.5 text-xs text-slate-600">{{ $entry['reason'] }} @if ($booking->start_date || $booking->end_date) · {{ $booking->date_range_label }} @endif</p>
                            @include('itinerary.booking-meta')
                            @if ($canEdit && $booking->category === 'flight')
                                <div class="mt-3">
                                    @include('itinerary.flight-import')
                                </div>
                            @endif
                        </div>
                        @if ($canEdit)
                            <a href="{{ route('trips.stops.create', [$trip, 'booking' => $booking->id]) }}" class="shrink-0 py-1 font-medium text-slate-700 hover:underline">{{ $booking->category === 'flight' ? 'Teilstrecke hinzufügen' : 'Tag zuweisen' }}</a>
                        @endif
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</section>

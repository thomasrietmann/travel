@extends('layouts.app')

@section('content')
    @php
        $dateLabel = fn ($date) => $date ? \Illuminate\Support\Carbon::parse($date)->format('d.m.Y') : null;
        $startLabel = $dateLabel($context['trip']['start_date']);
        $endLabel = $dateLabel($context['trip']['end_date']);
        $destination = $context['trip']['destination'];
        if ($draft && ($draft['trip_destination'] ?? null) === $destination) {
            $destination = $draft['destination'];
        }
        $available = filled(config('ai.openai.api_key'));
    @endphp
    <header class="mb-6">
        <a class="text-sm font-medium text-slate-600 hover:underline" href="{{ route('trips.show', $trip) }}#tagesplan">Zurück zum Tagesplan</a>
        <h1 class="mt-3 text-3xl font-semibold tracking-tight">KI-Reiseplaner</h1>
        <p class="mt-2 break-words text-slate-700">{{ $trip->title }}</p>
    </header>

    @if ($errors->any())
        <div class="mb-4 rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-700" role="alert">
            @foreach ($errors->all() as $error) <p>{{ $error }}</p> @endforeach
        </div>
    @endif

    <div class="grid items-start gap-5 lg:grid-cols-3">
        <div class="min-w-0 space-y-5 lg:col-span-2">
            <section class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
                <h2 class="text-lg font-semibold">Was möchtest du planen?</h2>
                <p class="mt-1 text-sm text-slate-600">Deine Vorgaben, Buchungen und Tagesplaneinträge bilden die Grundlage für die Vorschläge.</p>
                @unless ($available)
                    <p role="status" class="mt-4 rounded-md bg-amber-50 p-3 text-sm text-amber-800">Für neue Vorschläge muss die Administration den OpenAI-API-Schlüssel in TripControl hinterlegen.</p>
                @endunless
                <form method="POST" action="{{ route('trips.planner.generate', $trip) }}" class="mt-5 space-y-4">
                    @csrf
                    <input type="hidden" name="context_version" value="{{ $contextVersion }}">
                    <dl class="flex flex-wrap gap-x-6 gap-y-2 text-sm">
                        <div><dt class="text-slate-600">Reisetyp</dt><dd class="font-medium">{{ \App\Models\Trip::TYPE_LABELS[$context['trip']['type']] ?? 'Sonstiges' }}</dd></div>
                        <div><dt class="text-slate-600">Zeitraum</dt><dd class="font-medium">
                            @if ($startLabel && $startLabel === $endLabel)
                                {{ $startLabel }}
                            @else
                                {{ $startLabel ?? 'Beginn offen' }} – {{ $endLabel ?? 'Ende offen' }}
                            @endif
                        </dd></div>
                    </dl>
                    <div>
                        <label for="day" class="block text-sm font-medium">Einzelnen Reisetag planen</label>
                        <input type="date" id="day" name="day" value="{{ old('day', $selectedDay ?? $draft['day'] ?? '') }}"
                               min="{{ $context['trip']['start_date'] }}" max="{{ $context['trip']['end_date'] }}"
                               class="mt-1 rounded-md border border-slate-300 px-3 py-2 text-sm">
                        <p class="mt-1 text-xs text-slate-600">Leer lassen, um die gesamte Reise zu planen.</p>
                    </div>
                    <div>
                        <label for="destination" class="block text-sm font-medium">Reiseziel für den Planungsauftrag</label>
                        <input id="destination" name="destination" type="text" maxlength="255" value="{{ old('context_version') === $contextVersion ? old('destination', $destination) : $destination }}" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm">
                    </div>
                    <div>
                        <label for="focus" class="block text-sm font-medium">Schwerpunkt</label>
                        <select id="focus" name="focus" class="mt-1 w-full rounded-md border border-slate-300 bg-white px-3 py-2 text-sm">
                            @foreach ($focusOptions as $value => $label)
                                <option value="{{ $value }}" @selected(old('focus', $draft['focus'] ?? array_key_first($focusOptions)) === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="wishes" class="block text-sm font-medium">Deine Wünsche und Vorgaben <span class="font-normal text-slate-600">(optional)</span></label>
                        <textarea id="wishes" name="wishes" rows="3" maxlength="3000" class="mt-1 w-full rounded-md border border-slate-300 px-3 py-2 text-sm" placeholder="Nach der Landung direkt ins Hotel. Am Parktag eine lange Mittagspause einplanen.">{{ old('wishes', $draft['wishes'] ?? '') }}</textarea>
                        <p class="mt-1 text-xs text-slate-600">Übertrage wichtige Vorgaben aus deinen lokalen Notizen in dieses Feld, wenn der Agent sie berücksichtigen soll.</p>
                    </div>
                    <div>
                        <input type="hidden" name="research" value="0">
                        <label for="research" class="flex items-center gap-2 text-sm font-medium">
                            <input type="checkbox" name="research" id="research" value="1" @checked(old('research', $draft['research'] ?? false))>
                            Öffentliche Webquellen einbeziehen
                        </label>
                    </div>
                    @if (filled(config('ai.routing_key')))
                        <input type="hidden" name="routing" value="0">
                        <label class="block text-sm font-medium"><input type="checkbox" name="routing" value="1" @checked(old('routing', $draft['routing'] ?? false))>
                            Fahrzeit und Strassenkilometer berechnen
                        </label>
                        <p class="text-xs text-slate-600">Dafür erhält openrouteservice die Start- und Zielorte der vorgeschlagenen Autofahrten.</p>
                    @else
                        <p class="text-xs text-slate-600">Für die Berechnung von Fahrzeit und Kilometern benötigt TripControl einen openrouteservice-Schlüssel.</p>
                    @endif
                    <p class="text-xs leading-5 text-slate-600">Beim Erstellen erhält OpenAI das hier angegebene Reiseziel, Reisetyp, Zeitraum, Schwerpunkt und Wünsche sowie Titel, Orte und Zeiten der aktiven Buchungen und Stopps. Gespeicherte Notizen, Belege, Referenzen und Zahlungsdaten bleiben in TripControl.</p>
                    <button type="submit" @disabled(! $available) class="rounded-md bg-slate-950 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800 disabled:cursor-not-allowed disabled:opacity-50">{{ $draft ? 'Neue Vorschläge erstellen' : 'Vorschläge erstellen' }}</button>
                </form>
            </section>

            @if ($draft && (! $selectedDay || $selectedDay === ($draft['day'] ?? null)))
                <section id="vorschlaege" aria-labelledby="suggestions-heading" class="scroll-mt-4 rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
                    <h2 id="suggestions-heading" class="text-lg font-semibold">Planungsvorschläge{{ ! empty($draft['day']) ? ' für den '.$dateLabel($draft['day']) : '' }}</h2>
                    <details class="mt-2 text-sm text-slate-600">
                        <summary class="cursor-pointer">Auftrag für diesen Entwurf ansehen</summary>
                        <p class="mt-2">{{ $focusOptions[$draft['focus']] }}@if (filled($draft['destination'])) · {{ $draft['destination'] }} @endif</p>
                        @if (filled($draft['wishes'])) <p class="mt-1 whitespace-pre-line break-words">{{ $draft['wishes'] }}</p> @endif
                    </details>
                    @if ($draft['stale'])
                        <p role="status" class="mt-3 rounded-md bg-amber-50 p-3 text-sm text-amber-800">Die Reisedaten haben sich geändert. Erstelle neue Vorschläge, damit die aktuellen Vorgaben berücksichtigt werden.</p>
                    @endif
                    @if ($draft['questions'])
                        <div class="mt-4 rounded-md bg-slate-50 p-4">
                            <h3 class="font-semibold">Rückfragen zur Planung</h3>
                            <ul class="mt-2 list-disc space-y-1 pl-5 text-sm">
                                @foreach ($draft['questions'] as $question) <li class="break-words">{{ $question }}</li> @endforeach
                            </ul>
                            <a href="#wishes" class="mt-3 inline-block text-sm font-medium underline">Antworten in den Vorgaben ergänzen</a>
                            <a href="#fixpunkte" class="ml-2 mt-3 inline-block text-sm font-medium underline">Buchungstermine prüfen</a>
                        </div>
                    @endif
                    <div class="mt-3 divide-y divide-slate-200">
                        @forelse ($draft['suggestions'] as $index => $idea)
                            @php($accepted = in_array($index, $draft['accepted'], true))
                            <article class="min-w-0 py-4">
                                <p class="text-xs font-medium text-slate-600">{{ \App\Models\ItineraryStop::PLANNING_CATEGORIES[$idea['category']] }} · {{ $dateLabel($idea['date']) ?? 'Datum offen' }}</p>
                                <h3 class="mt-1 break-words font-semibold">{{ $idea['title'] }}</h3>
                                @if ($idea['from_location'] || $idea['to_location'])
                                    <p class="mt-1 break-words text-sm text-slate-600">{{ collect([$idea['from_location'], $idea['to_location']])->filter()->implode(' → ') }}</p>
                                @endif
                                <p class="mt-2 whitespace-pre-line break-words text-sm leading-6">{{ $idea['description'] }}</p>
                                @if (! empty($idea['route']))
                                    <p class="mt-2 text-sm"><strong>{{ number_format($idea['route']['distance_km'], 1, ',', '’') }} km · ca. {{ $idea['route']['duration_minutes'] }} Min.</strong></p>
                                    <a target="_blank" rel="noopener noreferrer" class="text-sm underline" href="https://www.google.com/maps/dir/?{{ http_build_query(['api' => 1, 'origin' => $idea['route']['from'], 'destination' => $idea['route']['to'], 'travelmode' => 'driving']) }}">Start und Ziel in Google Maps öffnen</a>
                                    <p class="text-xs text-slate-600">{{ $idea['route']['from'] }} → {{ $idea['route']['to'] }} · © openrouteservice.org by HeiGIT · © OpenStreetMap contributors</p>
                                @elseif ($idea['category'] === 'drive' && ! empty($draft['routing']))
                                    <p class="mt-2 text-sm text-slate-600">Fahrdaten offen. Prüfe die Start- und Zieladresse oder ergänze die Werte nach dem Anlegen.</p>
                                @endif
                                @if (! empty($idea['anchors']))
                                    <div class="mt-2 rounded-md bg-slate-50 p-3 text-sm">
                                        <h4 class="font-medium">Bei der Planung berücksichtigen</h4>
                                        <ul class="mt-1 list-disc space-y-1 pl-5">
                                            @foreach ($idea['anchors'] as $anchor) <li class="break-words">{{ $anchor }}</li> @endforeach
                                        </ul>
                                    </div>
                                @endif
                                @if ($idea['sources'])
                                    <ul aria-label="Quellen zu {{ $idea['title'] }}" class="mt-2 space-y-1 text-sm">
                                        @foreach ($idea['sources'] as $source)
                                            @if (in_array(parse_url($source['url'], PHP_URL_SCHEME), ['https', 'http'], true))
                                                <li><a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer" class="break-words text-slate-700 underline">{{ $source['title'] ?: $source['url'] }}</a></li>
                                            @endif
                                        @endforeach
                                    </ul>
                                @endif
                                @if ($idea['date'])
                                    <form class="mt-3" method="POST" action="{{ route('trips.planner.apply', [$trip, 'index' => $index]) }}">
                                        @csrf
                                        <input type="hidden" name="draft_id" value="{{ $draft['id'] }}">
                                        <button type="submit" @disabled($draft['stale'] || $accepted) class="rounded-md border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50">{{ $accepted ? 'Im Tagesplan übernommen' : ($idea['category'] === 'drive' ? 'Fahrt im Tagesplan erstellen' : 'Als ungebuchten Stopp übernehmen') }}</button>
                                    </form>
                                @endif
                            </article>
                        @empty
                            <p class="py-3 text-sm text-slate-600">Für diese Vorgaben liegen noch keine passenden Vorschläge vor.</p>
                        @endforelse
                    </div>
                </section>
            @endif
        </div>

        <aside id="fixpunkte" aria-labelledby="anchors-heading" class="min-w-0 rounded-lg border border-slate-200 bg-white p-5">
            <h2 id="anchors-heading" class="text-lg font-semibold">Fixpunkte der Reise</h2>
            @if (filled($context['trip']['notes'] ?? null))
                <details class="mt-3 text-sm">
                    <summary class="cursor-pointer font-medium">Reisenotizen lesen</summary>
                    <p class="mt-1 whitespace-pre-line break-words text-slate-700">{{ $context['trip']['notes'] }}</p>
                </details>
            @endif
            <h3 class="mt-4 text-sm font-semibold">Buchungen</h3>
            <ul class="mt-1 divide-y divide-slate-100 text-sm">
                @forelse ($context['bookings'] as $booking)
                    <li class="py-2">
                        <p class="break-words font-medium">{{ $booking['title'] }}</p>
                        <p class="text-xs text-slate-600">{{ \App\Models\Booking::CATEGORY_LABELS[$booking['category']] ?? $booking['category'] }} · {{ \App\Models\Booking::BOOKING_STATUS_LABELS[$booking['booking_status']] ?? $booking['booking_status'] }}</p>
                        <p class="text-xs text-slate-600">{{ $dateLabel($booking['start_date']) ?? 'Beginn offen' }}@if ($booking['end_date'] && $booking['end_date'] !== $booking['start_date']) – {{ $dateLabel($booking['end_date']) }}@endif</p>
                        <div class="flex flex-wrap gap-x-3 text-xs">
                            <a class="py-1 underline" href="{{ route('bookings.edit', $booking['id']) }}">Buchung bearbeiten</a>
                            <a class="py-1 underline" href="{{ route('trips.stops.create', [$trip, 'booking' => $booking['id']]) }}">Im Tagesplan einordnen</a>
                        </div>
                        @if (filled($booking['notes'] ?? null))
                            <details class="mt-1 text-xs"><summary class="cursor-pointer">Buchungsnotiz lesen</summary>
                                <p class="mt-1 whitespace-pre-line break-words">{{ $booking['notes'] }}</p>
                            </details>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-slate-600">Noch keine aktiven Buchungen.</li>
                @endforelse
            </ul>
            <h3 class="mt-4 text-sm font-semibold">Tagesplaneinträge</h3>
            <ul class="mt-1 divide-y divide-slate-100 text-sm">
                @forelse ($context['stops'] as $stop)
                    <li class="py-2">
                        <p class="break-words font-medium">{{ $stop['title'] }}</p>
                        @foreach (['start' => 'Beginn', 'end' => 'Ende'] as $prefix => $label)
                            @if ($stop[$prefix.'_date'] || $stop[$prefix.'_time'] || $stop[$prefix.'_location'])
                                <p class="break-words text-xs text-slate-600">{{ $label }} · {{ collect([$dateLabel($stop[$prefix.'_date']), substr((string) $stop[$prefix.'_time'], 0, 5), $stop[$prefix.'_timezone'], $stop[$prefix.'_location']])->filter()->implode(' · ') }}</p>
                            @endif
                        @endforeach
                        @if (filled($stop['notes'] ?? null))
                            <details class="mt-1 text-xs"><summary class="cursor-pointer">Notiz zum Eintrag lesen</summary>
                                <p class="mt-1 whitespace-pre-line break-words">{{ $stop['notes'] }}</p>
                            </details>
                        @endif
                    </li>
                @empty
                    <li class="py-2 text-slate-600">Noch keine Tagesplaneinträge.</li>
                @endforelse
            </ul>
        </aside>
    </div>
@endsection

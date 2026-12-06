@php
    $dateLabel = fn ($date) => $date ? \Illuminate\Support\Carbon::parse($date)->format('d.m.Y') : null;
    $oldText = fn ($key, $default = '') => is_string(old($key)) ? old($key) : $default;
    $showDraft = $draft && ! $newRequest && ! $transfer && $selectedDay === ($draft['day'] ?? null)
        && (! $selectedFocus || $selectedFocus === $draft['focus']);
    $replying = $showDraft && ! $draft['stale'];
    $focus = $showDraft ? $draft['focus'] : $oldText('focus', $selectedFocus ?? 'overview');
    if (! isset($focusOptions[$focus])) $focus = 'overview';
    $driveDraft = $showDraft && $focus === 'drive';
    $driveComplete = $driveDraft && $draft['suggestions'] && ! array_diff(array_keys($draft['suggestions']), $draft['accepted'] ?? []);
    $headings = [
        'overview' => $selectedDay ? 'Tag planen' : 'Reise planen', 'flight' => 'Flug planen',
        'drive' => 'Fahrt planen', 'hotel' => 'Unterkunft finden', 'activity' => 'Aktivität planen', 'meal' => 'Restaurant finden',
    ];
    $destination = $context['trip']['destination'];
    if ($showDraft && ($draft['trip_destination'] ?? null) === $destination) {
        $destination = $draft['destination'];
    }
    if (old('context_version') === $contextVersion) $destination = $oldText('destination', $destination);
    $scopeLabel = $selectedDay ? \Illuminate\Support\Carbon::parse($selectedDay)->locale('de')->isoFormat('dddd, D. MMMM YYYY') : 'Gesamte Reise';
    $available = filled(config('ai.openai.api_key'));
@endphp
<section id="planung" aria-labelledby="planner-heading" class="planner-panel">
    <div @if ($showDraft) id="vorschlaege" @endif class="planner-sheet">
        <header>
            <p class="break-words text-xs font-medium text-teal-800">{{ $scopeLabel }}@if (filled($destination)) · {{ $destination }}@endif</p>
            <div class="mt-1 flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                <h3 id="planner-heading" class="text-xl font-semibold tracking-tight text-slate-950">{{ $headings[$focus] }}</h3>
                <div class="flex flex-wrap items-center gap-x-4 text-sm">
                    @if ($showDraft)
                        <a class="planner-link" href="{{ route('trips.planner.show', [$trip, 'day' => $selectedDay, 'focus' => $focus, 'neu' => 1]) }}#planung">Neuer Wunsch</a>
                    @elseif ($hasPlanningDraft)
                        <a class="planner-link" href="{{ route('trips.planner.show', $trip) }}#vorschlaege">Letzten Entwurf öffnen</a>
                    @endif
                    <a class="text-slate-600 hover:underline" aria-label="Planung schliessen" href="{{ route('trips.show', [$trip, 'tag' => $selectedDay]) }}#{{ $selectedDay && $plan['days']->has($selectedDay) ? 'tag-'.$selectedDay : 'tagesplan' }}">Schliessen</a>
                </div>
            </div>
        </header>

        @if ($errors->any() || session('error'))
            <div class="planner-feedback" role="alert">
                @if (session('error')) <p>{{ session('error') }}</p> @endif
                @foreach ($errors->all() as $error) <p>{{ $error }}</p> @endforeach
            </div>
        @endif
        @unless ($available)
            <p class="planner-feedback" role="status">Für neue Vorschläge muss die Administration den OpenAI-API-Schlüssel in TripControl hinterlegen.</p>
        @endunless

        @if ($showDraft)
            @php($turns = $draft['refinements'] ?? [])
            @if (filled($draft['wishes']) || $turns)
                <div class="planner-request">
                    <span class="text-xs font-semibold text-teal-800">{{ $turns ? 'Dein letzter Auftrag' : 'Dein Wunsch' }}</span>
                    <p>{{ $turns ? last($turns)['reply'] : $draft['wishes'] }}</p>
                    @if ($turns)
                        <details class="planner-settings mt-2">
                            <summary>Bisherigen Austausch ansehen</summary>
                            @if (filled($draft['wishes'])) <p>{{ $draft['wishes'] }}</p> @endif
                            @foreach ($turns as $turn)
                                @foreach ($turn['questions'] as $question) <p>{{ $question }}</p> @endforeach
                                @if ($turn['options']) <p>{{ implode(' · ', $turn['options']) }}</p> @endif
                                <p class="font-medium">{{ $turn['reply'] }}</p>
                            @endforeach
                        </details>
                    @endif
                </div>
            @endif
            @if ($draft['stale'])
                <p class="planner-feedback" role="status">Die Reisedaten haben sich geändert. Prüfe deinen Wunsch unten und starte die Planung mit den aktuellen Buchungen erneut.</p>
            @endif
            @if ($draft['suggestions'])
                <div>
                    <h4 class="text-sm font-semibold text-slate-700">{{ count($draft['suggestions']) === 1 ? 'Vorschlag' : 'Vorschläge' }}</h4>
                    @unless ($driveComplete)
                        <p class="planner-hint">Beim Übernehmen entsteht ein ungebuchter Eintrag im Tagesplan.</p>
                    @endunless
                </div>
                @include('planner.ideas')
            @elseif (! $draft['questions'])
                <p class="text-sm text-slate-700">Für diesen Wunsch liegt noch kein passender Vorschlag vor. Welchen Ort oder Zeitpunkt möchtest du ausprobieren?</p>
            @endif
            @if ($draft['questions'] && ! $draft['stale'])
                <div id="planner-questions" class="planner-questions">
                    <h4>{{ count($draft['questions']) === 1 ? 'Rückfrage' : 'Rückfragen' }}</h4>
                    @foreach ($draft['questions'] as $question) <p>{{ $question }}</p> @endforeach
                </div>
            @endif
        @endif

        @if ($driveDraft && ! $draft['stale'] && $draft['suggestions'] && ! $draft['questions'])
            @unless ($driveComplete)
                <details class="planner-settings" @if ($errors->any() || old('reply_to')) open @endif>
                    <summary>Änderungswunsch eingeben</summary>
                    @include('planner.form')
                </details>
            @endunless
        @else
            @include('planner.form')
        @endif
    </div>
</section>

@php
    $examples = [
        'overview' => 'Am Nachmittag Zeit für eine Pause lassen.',
        'flight' => 'Ab Zürich, mit genug Zeit zum Umsteigen.',
        'drive' => 'Vom Hotel zum Park, vor der Öffnung ankommen.',
        'hotel' => 'Ein Familienzimmer in der Nähe des Bahnhofs.',
        'activity' => 'Ein Ausflug für den freien Nachmittag.',
        'meal' => 'Nach der Rückfahrt beim Hotel vegetarisch essen.',
    ];
    $actions = ['overview' => $selectedDay ? 'Tagesablauf vorschlagen' : 'Reiseablauf vorschlagen',
        'flight' => 'Flug vorschlagen', 'drive' => 'Fahrt vorschlagen', 'hotel' => 'Unterkunft vorschlagen',
        'activity' => 'Aktivität vorschlagen', 'meal' => 'Mit Reisedaten planen'];
    $wishes = $transfer ? 'Plane die Fahrt von '.$transfer['from'].' nach '.$transfer['to'].'.' : ($showDraft ? $draft['wishes'] : '');
    $sameReply = $showDraft && filter_var(old('reply_to'), FILTER_VALIDATE_INT) === $draft['id'];
    if ($showDraft && $draft['stale']) {
        $wishes = collect([$wishes, ...array_column($draft['refinements'] ?? [], 'reply'), $sameReply ? $oldText('reply') : ''])->filter()->implode("\n");
    }
    $measureDrive = $focus === 'drive' && filled(config('ai.routing_key'));
    $webFirst = $focus === 'meal' && (! $replying || $draft['research'] || ! $draft['suggestions']);
    $webAction = $focus === 'meal' ? 'Restaurants im Web suchen' : 'Mit Webquellen planen';
    $privateAction = $replying ? ($draft['questions'] ? 'Antwort senden' : 'Vorschlag anpassen') : $actions[$focus];
@endphp
<form data-planning-form method="POST" action="{{ route('trips.planner.generate', $trip) }}" class="planner-form">
    @csrf
    <input type="hidden" name="context_version" value="{{ $contextVersion }}">
    <input type="hidden" name="focus" value="{{ $focus }}">
    @if (! $replying && $focus === 'overview')
        <div class="planner-topics">
            <p class="text-sm font-medium text-slate-700">Was möchtest du planen?</p>
            @include('planner.topics')
        </div>
    @endif
    @if ($webFirst && ! $replying)
        @include('planner.search-area')
    @endif
    @if ($replying)
        <input type="hidden" name="reply_to" value="{{ $draft['id'] }}">
        <input type="hidden" name="day" value="{{ $selectedDay }}">
        <input type="hidden" name="destination" value="{{ $destination }}">
        <label for="reply">{{ $draft['questions'] ? 'Deine Antwort' : 'Was möchtest du ändern?' }}</label>
        <textarea id="reply" name="reply" rows="2" maxlength="3000" @if ($draft['questions']) aria-describedby="planner-questions" @endif
                  placeholder="{{ $focus === 'meal' ? 'Zu Fuss erreichbar und nach 20 Uhr.' : 'Schreibe, was bei der Planung berücksichtigt werden soll.' }}">{{ $sameReply ? $oldText('reply') : '' }}</textarea>
    @else
        <label for="wishes">Dein Wunsch <span class="font-normal text-slate-500">(optional)</span></label>
        <textarea id="wishes" name="wishes" rows="2" maxlength="3000" placeholder="{{ $examples[$focus] }}">{{ $oldText('wishes', $wishes) }}</textarea>
        <details class="planner-settings" @if ($errors->has('day') || $errors->has('destination')) open @endif>
            <summary>{{ $focus === 'overview' ? 'Reisetag oder Reiseziel ändern' : 'Thema, Tag oder Reiseziel ändern' }}</summary>
            @if ($focus !== 'overview')
                <div class="planner-topics">@include('planner.topics')</div>
            @endif
            <div class="mt-2 grid gap-3 sm:grid-cols-2">
                <div>
                    <label for="day">Planungstag</label>
                    <input type="date" id="day" name="day" value="{{ $oldText('day', $selectedDay) }}" min="{{ $context['trip']['start_date'] }}" max="{{ $context['trip']['end_date'] }}">
                    <p class="planner-hint">Leer lassen für die ganze Reise.</p>
                </div>
                <div>
                    <label for="destination">Reiseziel</label>
                    <input id="destination" name="destination" maxlength="255" value="{{ $destination }}">
                </div>
            </div>
        </details>
    @endif

    @if ($focus === 'overview' && filled(config('ai.routing_key')))
        <div>
            <label class="planner-route"><input type="checkbox" name="routing" value="1" @checked(old('routing', $replying && ! empty($draft['routing'])))> Fahrzeit und Kilometer berechnen</label>
            <p class="planner-hint">openrouteservice erhält dafür Start und Ziel der vorgeschlagenen Fahrten.</p>
        </div>
    @elseif ($measureDrive)
        <p class="planner-hint">Beim Berechnen erhält openrouteservice Start und Ziel der Fahrt.</p>
    @elseif ($focus === 'drive')
        <p class="planner-hint">Für die automatische Berechnung muss der openrouteservice-Schlüssel hinterlegt sein.</p>
    @endif

    @if ($webFirst && $replying)
        @include('planner.search-area')
    @endif
    <details class="planner-disclosure">
        <summary>Welche Reisedaten erhält OpenAI beim Senden?</summary>
        <p>OpenAI erhält Reiseziel, Reisetyp, Zeitraum, Thema, Wünsche und den Austausch zu diesem Entwurf sowie Titel, Orte und Zeiten aktiver Buchungen und Stopps. TripControl veranlasst nach jedem Auftrag die Löschung der Sitzung. Gespeicherte Notizen, Belege, Referenzen und Zahlungsdaten bleiben in TripControl.</p>
    </details>
    <div class="flex flex-wrap items-center gap-2">
        @if ($webFirst)
            <button type="submit" name="research" value="1" class="planner-primary" @disabled(! $available)>{{ $webAction }}</button>
        @endif
        @if ($measureDrive)
            <button type="submit" name="routing" value="1" class="planner-primary" @disabled(! $available)>Fahrt mit Distanz und Dauer planen</button>
        @endif
        <button type="submit" name="research" value="0" class="{{ $webFirst || $measureDrive ? 'planner-secondary' : 'planner-primary' }}" @disabled(! $available)>{{ $measureDrive ? 'Ohne Fahrdaten planen' : $privateAction }}</button>
    </div>
    @unless ($webFirst)
        <details class="planner-settings" @if ($errors->has('search_area') || old('research')) open @endif>
            <summary>Öffentliche Quellen durchsuchen</summary>
            <div class="mt-2 space-y-3">
                @include('planner.search-area')
                @if ($measureDrive)
                    <label><input type="checkbox" name="web_routing" value="1"> Bei der Websuche auch Fahrdaten berechnen</label>
                @endif
                <button type="submit" name="research" value="1" class="planner-secondary" @disabled(! $available)>{{ $webAction }}</button>
            </div>
        </details>
    @endunless
</form>
<p id="planner-status" class="planner-status" role="status" aria-live="polite"></p>

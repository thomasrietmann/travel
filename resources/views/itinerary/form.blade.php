@extends('layouts.app')

@php
    $category = $booking?->category ?? $stop->planning_category;
    $flight = $category === 'flight';
    $name = match ($stop->kind) {
        'drive' => 'Autofahrt',
        'activity' => 'Aktivität',
        default => $flight ? 'Teilstrecke' : 'Stopp',
    };
    $drive = $stop->kind === 'drive';
    $returnDrive = $drive && ! $stop->exists && request()->filled('return_from');
    $title = $returnDrive ? 'Rückfahrt planen' : $name.' '.($stop->exists ? 'bearbeiten' : 'hinzufügen');
    $canMeasureDrive = $drive && filled(config('ai.routing_key'));
    $day = $stop->start_date?->toDateString();
    $range = $trip->planningDates();
    $offerPlanner = $drive && ! $stop->exists && ! session()->hasOldInput() && $day && filled(config('ai.openai.api_key'))
        && (! $range['start_date'] || $day >= $range['start_date']) && (! $range['end_date'] || $day <= $range['end_date']);
    $returnUrl = route('trips.show', [$trip, 'tag' => $stop->start_date?->toDateString()]).'#tagesplan';
    $inputClass = 'mt-1 block w-full min-w-0 rounded-md border border-slate-300 bg-white px-3 py-2 text-sm focus:border-slate-700';
    $headings = match ($category) {
        'flight' => ['Abflug', 'Ankunft'],
        'hotel' => ['Check-in', 'Check-out'],
        'car', 'camper' => ['Abholung', 'Rückgabe'],
        default => ['Start', 'Ende'],
    };
@endphp

@section('title', $title)

@section('content')
    <div class="mx-auto max-w-3xl">
        <a href="{{ $returnUrl }}" class="back-link"><span aria-hidden="true">←</span> Zurück zum Tagesplan</a>
        <h1 class="mt-2 text-3xl font-semibold tracking-tight">{{ $title }}</h1>
        <p class="mt-1 text-sm text-slate-600">{{ $trip->title }} @if ($booking) · {{ $booking->title }} @if ($booking->booking_reference) · Ref. {{ $booking->booking_reference }} @endif @if ($booking->start_date || $booking->end_date) · {{ $booking->date_range_label }} @endif @endif</p>
        @if ($flight && $booking)
            <p class="mt-2 text-sm text-slate-600">Erfasse jeden Flugabschnitt mit seinen Ortszeiten. Preis und Belege gehören zur gemeinsamen Flugbuchung.</p>
        @endif

        @if ($offerPlanner)
            <a href="{{ route('trips.planner.show', [$trip, 'day' => $day, 'focus' => 'drive', 'suggestion' => $selectedSuggestion['key'] ?? null]) }}#planung"
               target="_blank" rel="noopener noreferrer" class="mt-2 inline-block text-sm font-medium text-teal-800 underline">Fahrt planen lassen <span class="sr-only">(öffnet in einem neuen Tab)</span></a>
        @endif
        <form @if ($drive) id="fahrt" data-drive-submit @endif method="POST" action="{{ $stop->exists ? route('trips.stops.update', [$trip, $stop]) : route('trips.stops.store', $trip) }}" class="surface mt-5 space-y-5 p-4 sm:p-6">
            @csrf
            @if ($drive && ! empty($routingChoices) && filled($routingChoicesToken ?? null))
                <input type="hidden" name="route_choices_token" value="{{ $routingChoicesToken }}">
            @endif
            @if ($stop->exists)
                @method('PUT')
            @elseif ($booking)
                <input name="booking_id" type="hidden" value="{{ $booking->id }}">
            @endif
            @error('booking_id') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
            @error('kind') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
            @error('drive_routing') <p role="alert" class="planner-feedback">{{ $message }}</p> @enderror
            @if (in_array($stop->kind, ['drive', 'activity'], true))
                <input type="hidden" name="kind" value="{{ $stop->kind }}">
                @include('itinerary.planning-fields')
            @else
                <div>
                    <label for="title" class="text-sm font-medium">{{ $flight ? 'Flugnummer oder Bezeichnung' : 'Bezeichnung' }}</label>
                    <input id="title" name="title" required maxlength="255" value="{{ old('title', $stop->title) }}" class="{{ $inputClass }}">
                    @error('title') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                </div>

                @foreach (['start' => $headings[0], 'end' => $headings[1]] as $prefix => $heading)
                    <fieldset class="min-w-0 border-t border-slate-200">
                        <legend class="pr-3 font-semibold">{{ $heading }} @if ($prefix === 'end') <span class="text-xs font-normal text-slate-600">(optional)</span> @endif</legend>
                        <div class="mt-3 grid gap-3 sm:grid-cols-2">
                            <div>
                                <label for="{{ $prefix }}_date" class="text-sm font-medium">Ortsdatum</label>
                                <input type="date" id="{{ $prefix }}_date" name="{{ $prefix }}_date" @required($prefix === 'start') value="{{ old($prefix.'_date', $stop->{$prefix.'_date'}?->toDateString()) }}" class="{{ $inputClass }}">
                                @error($prefix.'_date') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="{{ $prefix }}_time" class="text-sm font-medium">Ortszeit</label>
                                <input type="time" id="{{ $prefix }}_time" name="{{ $prefix }}_time" value="{{ old($prefix.'_time', substr((string) $stop->{$prefix.'_time'}, 0, 5)) }}" class="{{ $inputClass }}">
                                @error($prefix.'_time') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="{{ $prefix }}_location" class="text-sm font-medium">{{ $flight ? 'Flughafen' : 'Ort oder Adresse' }}</label>
                                <input id="{{ $prefix }}_location" name="{{ $prefix }}_location" maxlength="255" value="{{ old($prefix.'_location', $stop->{$prefix.'_location'}) }}" class="{{ $inputClass }}">
                                @error($prefix.'_location') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="{{ $prefix }}_timezone" class="text-sm font-medium">Zeitzone</label>
                                <input id="{{ $prefix }}_timezone" name="{{ $prefix }}_timezone" list="timezones" placeholder="z. B. Europe/Zurich" value="{{ old($prefix.'_timezone', $stop->{$prefix.'_timezone'}) }}" class="{{ $inputClass }}">
                                @error($prefix.'_timezone') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                            </div>
                        </div>
                    </fieldset>
                @endforeach
            @endif
            @if ($canMeasureDrive)
                <div>
                    <input type="hidden" name="measure_drive" value="0">
                    <label for="measure_drive" class="flex items-start gap-2 text-sm font-medium">
                        <input id="measure_drive" type="checkbox" name="measure_drive" value="1" @checked(old('measure_drive', ! $stop->exists)) aria-describedby="measure-hint" class="mt-1">
                        Fehlende Distanz und Fahrzeit berechnen
                    </label>
                    <p id="measure-hint" class="planner-hint">Beim Speichern erhält openrouteservice Start und Ziel, wenn ein Fahrwert fehlt. Für eine Fahrt ohne Berechnung entferne das Häkchen.</p>
                </div>
            @elseif ($returnDrive && ($stop->distance_km !== null || $stop->duration_minutes !== null))
                <p class="planner-hint">Die vorhandenen Fahrwerte stammen von der Hinfahrt. Unter «Fahrtdetails und Notizen» kannst du sie ändern.</p>
            @endif
            <details class="form-extra" @if ($errors->hasAny(['start_timezone', 'distance_km', 'duration_minutes', 'notes']) || ($drive && request()->boolean('fahrdaten')) || (! $drive && filled(old('notes', $stop->notes)))) open @endif>
                <summary>{{ $drive ? 'Fahrtdetails und Notizen' : 'Notizen' }}</summary>
                @if ($drive)
                    <div class="mb-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="distance_km" class="text-sm font-medium">Distanz in km</label>
                            <input type="number" id="distance_km" name="distance_km" inputmode="decimal" min="0" max="999999.99" step="0.01" value="{{ old('distance_km', $stop->distance_km) }}" class="{{ $inputClass }}">
                            @error('distance_km') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="duration_minutes" class="text-sm font-medium">Fahrzeit in Minuten</label>
                            <input type="number" id="duration_minutes" name="duration_minutes" inputmode="numeric" min="1" max="4294967295" step="1" value="{{ old('duration_minutes', $stop->duration_minutes) }}" class="{{ $inputClass }}">
                            @error('duration_minutes') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="start_timezone" class="text-sm font-medium">Zeitzone der Abfahrt</label>
                            <input id="start_timezone" name="start_timezone" list="timezones" placeholder="z. B. Europe/Zurich" value="{{ old('start_timezone', $stop->start_timezone) }}" class="{{ $inputClass }}">
                            @error('start_timezone') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                        </div>
                    </div>
                @endif
                <label for="notes" class="{{ $drive ? 'text-sm font-medium' : 'sr-only' }}">Notizen</label>
                <textarea id="notes" name="notes" rows="3" maxlength="4000" @if ($stop->kind === 'activity') placeholder="z. B. Fastpass gekauft, Zeitfenster 10–11 Uhr" @endif class="{{ $inputClass }}">{{ old('notes', $stop->notes) }}</textarea>
                @error('notes') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                @if ($drive)
                    <a hidden data-drive-directions target="_blank" rel="noopener noreferrer" class="mt-2 text-sm font-medium text-slate-700 underline">Route in Google Maps ansehen</a>
                @endif
            </details>
            <datalist id="timezones">
                @foreach (\DateTimeZone::listIdentifiers() as $zone)
                    <option value="{{ $zone }}"></option>
                @endforeach
            </datalist>
            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-slate-200 pt-4">
                @if ($stop->exists)
                    <button form="remove-stop" class="mr-auto rounded-md px-2 py-2 text-sm font-medium text-red-700 hover:underline">Eintrag entfernen</button>
                @endif
                <a href="{{ $returnUrl }}" class="px-2 py-2 text-sm font-medium text-slate-600">Abbrechen</a>
                <button type="submit" @if ($drive) data-busy-label="Fahrt wird gespeichert …" @endif class="ui-primary">{{ $drive ? 'Fahrt speichern' : 'Speichern' }}</button>
            </div>
        </form>
        @if ($stop->exists)
            <form id="remove-stop" method="POST" action="{{ route('trips.stops.destroy', [$trip, $stop]) }}" data-confirm="Diesen Eintrag aus dem Tagesplan entfernen?">
                @csrf
                @method('DELETE')
            </form>
        @endif
    </div>
@endsection

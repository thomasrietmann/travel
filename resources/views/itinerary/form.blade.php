@extends('layouts.app')

@php
    $category = $booking?->category ?? $stop->planning_category;
    $flight = $category === 'flight';
    $name = match ($stop->kind) {
        'drive' => 'Autofahrt',
        'activity' => 'Aktivität',
        default => $flight ? 'Teilstrecke' : 'Stopp',
    };
    $title = $name.' '.($stop->exists ? 'bearbeiten' : 'hinzufügen');
    $canMeasureDrive = $stop->kind === 'drive' && filled(config('ai.routing_key'));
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

        <form method="POST" action="{{ $stop->exists ? route('trips.stops.update', [$trip, $stop]) : route('trips.stops.store', $trip) }}" class="surface mt-5 space-y-5 p-4 sm:p-6">
            @csrf
            @if ($stop->exists)
                @method('PUT')
            @elseif ($booking)
                <input name="booking_id" type="hidden" value="{{ $booking->id }}">
            @endif
            @error('booking_id') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
            @error('kind') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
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
            <details class="form-extra" @if (filled(old('notes', $stop->notes)) || $errors->has('notes')) open @endif>
                <summary>Notizen</summary>
                <label for="notes" class="sr-only">Notizen</label>
                <textarea id="notes" name="notes" rows="3" maxlength="4000" @if ($stop->kind === 'activity') placeholder="z. B. Fastpass gekauft, Zeitfenster 10–11 Uhr" @endif class="{{ $inputClass }}">{{ old('notes', $stop->notes) }}</textarea>
                @error('notes') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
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
                <button class="{{ $canMeasureDrive ? 'ui-secondary' : 'ui-primary' }}">Speichern</button>
                @if ($canMeasureDrive)
                    <button type="submit" name="measure_drive" value="1" class="ui-primary">Fehlende Fahrdaten berechnen und speichern</button>
                @endif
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

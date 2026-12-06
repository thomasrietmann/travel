<datalist id="trip-places">
    @foreach ($places as $place)
        <option value="{{ $place['value'] }}" label="{{ $place['type'] }} · {{ $place['label'] }}"
                data-title="{{ $place['label'] }}" data-type="{{ $place['type'] }}"
                data-dates="{{ implode(' ', $place['dates']) }}" data-stays="{{ json_encode($place['stays'] ?? []) }}"></option>
    @endforeach
</datalist>
<div class="grid gap-3 sm:grid-cols-2">
    @if ($drive)
        @include('itinerary.place-field', ['field' => 'start_location', 'label' => 'Startort', 'required' => true])
        @include('itinerary.place-field', ['field' => 'end_location', 'label' => 'Zielort', 'required' => true])
    @else
        <div>
            <label for="title" class="text-sm font-medium">Bezeichnung</label>
            <input id="title" name="title" required maxlength="255" placeholder="z. B. Parkbesuch" value="{{ old('title', $stop->title) }}" class="{{ $inputClass }}">
            @error('title') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
        </div>
        @include('itinerary.place-field', ['field' => 'start_location', 'label' => 'Ort', 'required' => false])
    @endif
</div>
<div class="grid gap-3 sm:grid-cols-2">
    <div>
        <label for="start_date" class="text-sm font-medium">Reisetag</label>
        <input type="date" id="start_date" name="start_date" required value="{{ old('start_date', $stop->start_date?->toDateString()) }}" class="{{ $inputClass }}">
        @error('start_date') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
    </div>
    <div>
        <label for="start_time" class="text-sm font-medium">{{ $drive ? 'Abfahrt' : 'Beginn' }} <span class="font-normal text-slate-600">(optional)</span></label>
        <input type="time" id="start_time" name="start_time" value="{{ old('start_time', substr((string) $stop->start_time, 0, 5)) }}" class="{{ $inputClass }}">
        @error('start_time') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
    </div>
    @if (! $drive)
        <div>
            <label for="end_time" class="text-sm font-medium">Ende am selben Tag <span class="font-normal text-slate-600">(optional)</span></label>
            <input type="time" id="end_time" name="end_time" value="{{ old('end_time', substr((string) $stop->end_time, 0, 5)) }}" class="{{ $inputClass }}">
            @error('end_time') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
        </div>
        <div>
            <label for="start_timezone" class="text-sm font-medium">Zeitzone <span class="font-normal text-slate-600">(optional)</span></label>
            <input id="start_timezone" name="start_timezone" list="timezones" placeholder="z. B. America/New_York" value="{{ old('start_timezone', $stop->start_timezone) }}" class="{{ $inputClass }}">
            @error('start_timezone') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
        </div>
    @endif
</div>

@if ($drive && $driveSuggestions)
    @include('itinerary.drive-suggestions')
@endif

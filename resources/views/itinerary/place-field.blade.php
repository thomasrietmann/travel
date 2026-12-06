@php
    $value = old($field, $stop->{$field});
    $value = is_string($value) ? $value : '';
    $choice = $routingChoices[$field] ?? null;
@endphp
<div class="min-w-0">
    <div data-trip-place>
        <div class="flex flex-wrap items-baseline justify-between gap-x-2">
            <label for="{{ $field }}" class="text-sm font-medium">
                {{ $label }} @unless ($required) <span class="font-normal text-slate-600">(optional)</span> @endunless
            </label>
            @if ($places)
                <button type="button" hidden data-place-open aria-label="{{ $label }} aus dieser Reise wählen" aria-expanded="false" aria-haspopup="listbox" aria-controls="{{ $field }}-options" class="py-1 text-xs font-medium text-slate-700 underline">Aus Reise wählen</button>
            @endif
        </div>
        <div class="relative">
            <input id="{{ $field }}" name="{{ $field }}" @required($required) maxlength="255" list="trip-places"
                   placeholder="{{ $stop->kind === 'drive' ? 'Adresse mit Ort oder Koordinaten' : ($places ? 'Reiseort suchen oder Adresse eingeben' : 'Ort oder Adresse eingeben') }}"
                   value="{{ $value }}" class="{{ $inputClass }}"
                   @error($field) aria-invalid="true" aria-describedby="{{ $field }}-error" @enderror>
            @if ($places)
                <div data-place-popup hidden class="absolute z-10 mt-1 w-full overflow-hidden rounded-md border border-slate-300 bg-white shadow-md">
                    <ul id="{{ $field }}-options" role="listbox" aria-label="{{ $label }} aus dieser Reise" class="max-h-56 overflow-y-auto"></ul>
                    <div data-place-empty hidden class="px-3 py-2">
                        <p role="status" class="text-sm text-slate-600">Kein passender Reiseort. Du kannst deine Eingabe verwenden.</p>
                        <a data-place-search hidden target="_blank" rel="noopener noreferrer" class="text-xs font-medium text-slate-700 underline">Ort in Google Maps suchen</a>
                    </div>
                </div>
            @else
                <a data-place-search hidden target="_blank" rel="noopener noreferrer" class="text-xs font-medium text-slate-700 underline">Ort in Google Maps suchen</a>
            @endif
        </div>
        @error($field) <p id="{{ $field }}-error" class="text-sm text-red-700">{{ $message }}</p> @enderror
    </div>
    @if ($choice && $choice['query'] === $value && ! empty($choice['options']))
        <fieldset data-routing-field="{{ $field }}" data-routing-query="{{ $choice['query'] }}" aria-describedby="{{ $field }}-routing-hint"
                  class="mt-3 min-w-0 rounded-md border border-slate-300 px-3 pb-2">
            <legend class="pr-3 text-sm font-semibold">Welcher {{ $label }} ist gemeint?</legend>
            <p id="{{ $field }}-routing-hint" class="mt-1 break-words text-xs text-slate-600">Wähle den passenden Ort zu «{{ $choice['query'] }}» oder ändere die Adresse im Feld darüber.</p>
            @foreach ($choice['options'] as $option)
                <label class="mt-1 flex cursor-pointer items-start gap-2 py-1 text-sm">
                    <input type="radio" name="route_choice[{{ $field }}]" value="{{ $option['coordinates'] }}" class="mt-1"
                           @checked(old('route_choice.'.$field, $choice['selected'] ?? null) === $option['coordinates'])>
                    <span class="min-w-0 break-words">{{ $option['label'] }}</span>
                </label>
            @endforeach
        </fieldset>
    @endif
    @error('route_choice.'.$field) <p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p> @enderror
</div>

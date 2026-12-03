@php
    $bookingClass = \App\Models\Booking::class;
    $options = ['category' => $bookingClass::CATEGORY_LABELS, 'currency' => array_combine($bookingClass::CURRENCIES, $bookingClass::CURRENCIES),
        'booking_status' => $bookingClass::BOOKING_STATUS_LABELS, 'payment_status' => $bookingClass::PAYMENT_STATUS_LABELS];
    $labels = ['title' => 'Buchungstitel', 'category' => 'Kategorie', 'provider' => 'Anbieter', 'booking_reference' => 'Buchungsreferenz',
        'amount' => 'Gesamtpreis', 'currency' => 'Währung', 'deposit_amount' => 'Bezahlte Anzahlung', 'payment_status' => 'Zahlungsstatus',
        'booking_status' => 'Buchungsstatus', 'start_date' => 'Beginn', 'end_date' => 'Ende', 'due_date' => 'Zahlungsfrist',
        'cancellation_deadline' => 'Stornofrist', 'notes' => 'Notizen'];
    $dates = ['start_date', 'end_date', 'due_date', 'cancellation_deadline'];
    $required = ['title', 'category', 'amount', 'currency', 'payment_status', 'booking_status'];
@endphp
<fieldset data-review-fields class="space-y-3 border-t border-slate-200 pt-4">
    <legend class="font-semibold">Buchungsangaben prüfen</legend>
    <p class="text-sm text-slate-600">Ergänze die Pflichtfelder (*). Eine unbekannte Anzahlung kannst du offenlassen.</p>
    <div class="grid gap-3 sm:grid-cols-2">
        @foreach ($labels as $key => $label)
            <div>
                <label for="review-{{ $key }}" class="block text-sm font-medium">{{ $label }}{{ in_array($key, $required) ? ' *' : '' }}</label>
                @if (isset($options[$key]))
                    <select id="review-{{ $key }}" name="{{ $key }}" class="mt-1 w-full rounded-md border-slate-300 text-sm">
                        <option value="">Unbekannt · bitte auswählen</option>
                        @foreach ($options[$key] as $value => $name)<option value="{{ $value }}" @selected(old($key, $fields[$key]) === $value)>{{ $name }}</option>@endforeach
                    </select>
                @elseif ($key === 'notes')
                    <textarea name="notes" id="review-notes" class="mt-1 w-full rounded-md border-slate-300 text-sm">{{ old('notes', $fields['notes']) }}</textarea>
                @else
                    <input id="review-{{ $key }}" name="{{ $key }}" value="{{ old($key, $fields[$key]) }}" class="mt-1 w-full rounded-md border-slate-300 text-sm"
                        @if (in_array($key, $dates)) type="date" @elseif (in_array($key, ['amount', 'deposit_amount'])) type="number" min="0" step="0.01" @else type="text" @endif
                        @if (! in_array($key, $dates)) placeholder="Unbekannt" @endif>
                @endif
                @if (! $target && in_array($key, $dates) && ! $fields[$key])
                    <p class="mt-1 text-xs text-slate-600">Im Beleg unbekannt</p>
                @endif
                @if ($target)
                    @php($previous = $target->$key instanceof \DateTimeInterface ? $target->$key->format('Y-m-d') : $target->$key)
                    <p class="mt-1 break-words text-xs text-slate-600">Bisher {{ $options[$key][$previous] ?? $previous ?? 'unbekannt' }}{{ blank(data_get($draft->extracted, $key)) ? ' · Keine neue Angabe im Beleg' : '' }}</p>
                @endif
                @error($key)<p class="text-sm text-red-700">{{ $message }}</p>@enderror
            </div>
        @endforeach
    </div>
    @if ($segments = data_get($draft->extracted, 'flight_segments'))
        <h3 class="text-sm font-semibold">Erkannte Flugstrecken</h3>
        <ul class="text-sm">@foreach ($segments as $segment)<li>{{ $segment['title'] ?? 'Flug' }} · {{ $segment['start_location'] ?? '?' }} → {{ $segment['end_location'] ?? '?' }} · {{ $segment['start_date'] ?? '?' }} {{ $segment['start_time'] ?? '' }} / {{ $segment['end_date'] ?? '?' }} {{ $segment['end_time'] ?? '' }}</li>@endforeach</ul>
        <label class="block text-sm"><input type="checkbox" name="apply_segments" value="1" @checked(old('apply_segments', ! $target))> Diese Strecken in den Tagesplan übernehmen</label>
    @endif
</fieldset>

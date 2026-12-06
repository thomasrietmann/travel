@php
    $day = old('start_date', $stop->start_date?->toDateString());
    $from = old('start_location', $stop->start_location);
    $to = old('end_location', $stop->end_location);
@endphp
<section data-drive-suggestions @unless (isset($driveSuggestions[$day])) hidden @endunless
         aria-label="Fahrtvorschläge" class="rounded-md border border-slate-200 bg-slate-50 p-3 sm:p-4">
    @foreach ($driveSuggestions as $date => $ideas)
        @php
            $single = count($ideas) === 1 ? $ideas[0] : null;
            $compact = $single && $date === $day && $from === $single['from'] && $to === $single['to'];
        @endphp
        <div data-drive-day="{{ $date }}" @if ($date !== $day) hidden @endif>
            @if ($single)
                <div data-drive-confirmation tabindex="-1" @unless ($compact) hidden @endunless>
                    <p class="text-sm font-semibold">{{ $single['fromLabel'] }} → {{ $single['toLabel'] }}</p>
                    <p class="text-xs text-slate-600">Aus dem Tagesplan · {{ $single['reason'] }}</p>
                </div>
            @endif
            <div data-drive-options @if ($compact) hidden @endif>
                <h2 class="text-sm font-semibold">Passende Fahrten für diesen Tag</h2>
                <ul class="mt-2 space-y-2">
                    @foreach ($ideas as $idea)
                        @php
                            $chosen = $date === $day && $selectedSuggestion && $selectedSuggestion['key'] === $idea['key'] && $from === $idea['from'] && $to === $idea['to'];
                        @endphp
                        <li>
                            <a href="{{ route('trips.stops.create', [$trip, 'kind' => 'drive', 'date' => $date, 'suggestion' => $idea['key']]) }}"
                               data-drive-suggestion data-from="{{ $idea['from'] }}" data-to="{{ $idea['to'] }}" data-zone="{{ $idea['timezone'] }}"
                               class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1 rounded-md border border-slate-200 bg-white px-3 py-2 text-sm hover:border-slate-400">
                                <span class="min-w-0 break-words">
                                    <span class="block font-semibold text-slate-900">{{ $idea['fromLabel'] }} → {{ $idea['toLabel'] }}</span>
                                    <span class="block text-xs text-slate-600">{{ $idea['reason'] }}</span>
                                </span>
                                <span data-drive-action class="text-xs font-medium text-slate-700">{{ $chosen ? 'Übernommen' : 'Übernehmen' }}</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endforeach
</section>

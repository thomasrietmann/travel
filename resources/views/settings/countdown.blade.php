<section id="countdown" class="rounded-lg border border-slate-200 bg-white p-6 shadow-sm">
    <h2 class="text-lg font-semibold">Öffentlicher Countdown-Link</h2>
    <p class="mt-2 text-sm text-slate-600">Jeder mit dem Link sieht Titel, Ziel und Zeitraum der ausgewählten Reisen. Geburtstage teilen zusätzlich Namen, Datum und Alter.</p>
    @php
        $selection = old('countdown_selection') ? (array) old('trip_ids', []) : ($user->countdown_trip_ids ?? []);
        $includeBirthdays = old('countdown_selection') ? old('include_birthdays', false) : $user->countdown_birthdays;
    @endphp
    <form method="POST" action="{{ route('settings.countdown.preview') }}" class="mt-4 space-y-3 text-sm">
        @csrf<input type="hidden" name="countdown_selection" value="1">
        <fieldset><legend class="mb-2 font-medium">Kommende Reisen auswählen</legend>
            @forelse ($upcomingTrips as $trip)
                <label class="mb-2 flex items-baseline gap-2"><input type="checkbox" name="trip_ids[]" value="{{ $trip->id }}" @checked(in_array($trip->id, $selection))>
                    {{ $trip->title }} · {{ $trip->start_date->format('d.m.Y') }}</label>
            @empty
                <p class="text-slate-600">Es gibt derzeit keine kommende Reise.</p>
            @endforelse
        </fieldset>
        <label class="block"><input type="checkbox" name="include_birthdays" value="1" @checked($includeBirthdays)> Meine Geburtstage einschliessen</label>
        @error('trip_ids')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
        @error('trip_ids.*')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
        <button class="rounded-md bg-slate-950 px-4 py-2.5 font-medium text-white">Empfängervorschau anzeigen</button>
    </form>
    @if ($shareUrl)
        <div class="mt-5 border-t border-slate-200 pt-3 text-sm">
            <p class="font-medium">Aktiver Link</p>
            <a href="{{ $shareUrl }}" target="_blank" rel="noopener" class="mt-1 block break-all underline">{{ $shareUrl }}</a>
            <form method="POST" action="{{ route('settings.countdown.rotate') }}" class="mt-3" data-confirm="Einen neuen Link erstellen? Der bisherige Link wird ungültig.">@csrf<button class="underline">Link erneuern</button></form>
            <form method="POST" action="{{ route('settings.countdown.revoke') }}" class="mt-2">@csrf @method('DELETE')<button class="text-red-700 underline">Link deaktivieren</button></form>
        </div>
    @endif
</section>

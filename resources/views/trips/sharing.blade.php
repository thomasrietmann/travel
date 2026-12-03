<section id="sharing" class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
    <h2 class="text-lg font-semibold">Freigaben</h2>
    <p class="mt-1 text-sm text-slate-600">Reise von {{ $trip->user->name }}</p>
    @can('share', $trip)
        <p class="mt-4 text-sm">Teile die Reise mit einem bestehenden TripControl-Konto. Wer mitliest, sieht auch Zahlungen und Dokumente. Wer bearbeiten darf, kann Reiseinhalte hinzufügen, ändern und löschen. Du verwaltest die Freigaben.</p>
        <form method="POST" action="{{ route('trips.shares.store', $trip) }}" class="mt-4 flex flex-wrap items-end gap-3 text-sm">
            @csrf
            <label>E-Mail des Kontos<input class="mt-1 block w-full rounded-md border-slate-300" name="email" type="email" value="{{ old('email') }}" placeholder="name@example.com" required></label>
            <label>Zugriff<select class="mt-1 block rounded-md border-slate-300" name="role">
                <option value="reader" @selected(old('role') !== 'editor')>Kann lesen</option>
                <option value="editor" @selected(old('role') === 'editor')>Kann bearbeiten</option>
            </select></label>
            <button class="rounded-md bg-slate-950 px-4 py-2.5 font-medium text-white">Reise teilen</button>
        </form>
        @error('email')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        @error('role')<p class="mt-2 text-sm text-red-700">{{ $message }}</p>@enderror
        <h3 class="mt-6 text-sm font-semibold">Geteilt mit</h3>
        <ul class="divide-y divide-slate-100">
            @forelse ($trip->sharedUsers as $person)
                <li class="flex flex-wrap items-center gap-3 py-3 text-sm">
                    <span class="min-w-0 flex-1 break-words">{{ $person->name }} · {{ $person->email }}</span>
                    <form method="POST" action="{{ route('trips.shares.update', [$trip, $person]) }}">
                        @csrf @method('PATCH')
                        <select name="role" aria-label="Rolle für {{ $person->name }}" class="rounded-md border-slate-300 text-sm">
                            <option value="reader" @selected($person->pivot->role === 'reader')>Kann lesen</option>
                            <option value="editor" @selected($person->pivot->role === 'editor')>Kann bearbeiten</option>
                        </select>
                        <button class="ml-1 underline">Rolle speichern</button>
                    </form>
                    <form method="POST" action="{{ route('trips.shares.destroy', [$trip, $person]) }}" data-confirm="Freigabe für {{ $person->name }} entfernen?">
                        @csrf @method('DELETE')<button class="text-red-700 underline">Entfernen</button>
                    </form>
                </li>
            @empty
                <li class="py-3 text-sm text-slate-600">Diese Reise ist noch mit niemandem geteilt.</li>
            @endforelse
        </ul>
    @else
        <p class="mt-2 text-sm">Dein Zugriff · <strong>{{ $canEdit ? 'Kann bearbeiten' : 'Kann lesen' }}</strong></p>
    @endcan
</section>

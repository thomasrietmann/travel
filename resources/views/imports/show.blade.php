@extends('layouts.app')

@section('content')
    <a href="{{ route('imports.index') }}" class="text-sm underline">Mein Belegeingang</a>
    <h1 class="mt-4 text-3xl font-semibold">Beleg prüfen</h1>
    <p class="my-3 break-words">{{ $draft->title }} · {{ $draft->status_label }}</p>

    @if ($errors->any())
        <div role="alert" class="my-4 rounded-md border border-red-200 bg-red-50 p-4">
            <h2 class="font-semibold">Bitte prüfe deine Angaben</h2>
            @foreach ($errors->all() as $error) <p class="text-sm">{{ $error }}</p> @endforeach
        </div>
    @endif

    @if (in_array($draft->status, ['confirmed', 'discarded'], true))
        @if ($draft->status === 'confirmed' && $draft->trip && auth()->user()->can('view', $draft->trip))
            <a class="underline" href="{{ route('trips.show', [$draft->trip, 'liste' => 1]) }}#{{ $draft->booking_id ? 'booking-'.$draft->booking_id : 'documents' }}">Übernommenen Beleg in der Reise öffnen</a>
        @endif
    @else
        <p class="mb-5 text-sm text-slate-600">Der Entwurf ist nur für dich sichtbar. Erst mit «Beleg übernehmen» speicherst du ihn in der Reise.</p>
        @if (in_array($draft->status, ['failed', 'processing'], true) && $draft->source === 'web')
            <div role="status" class="mb-4 rounded-md bg-amber-50 p-4 text-sm">
                <p>{{ $draft->status === 'failed' ? 'Die KI konnte den Beleg nicht auswerten. Du kannst die Angaben selbst eintragen oder den Beleg nochmals auslesen.' : 'Der Beleg wird ausgelesen. Lade die Seite erneut, um den aktuellen Stand zu sehen.' }}</p>
                <form method="POST" action="{{ route('imports.retry', $draft) }}" class="mt-2">@csrf<button class="underline">Auswertung erneut versuchen</button></form>
            </div>
        @endif
        <div class="grid items-start gap-5 lg:grid-cols-2">
            <section class="min-w-0 rounded-lg border border-slate-200 bg-white p-4 sm:p-5">
                <h2 class="text-lg font-semibold">Originalbeleg</h2>
                @foreach ($draft->files as $file)
                    @unless ($verifiedPaths->has($file->id))
                        <div class="my-3 space-y-2 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm">
                            <p><strong>{{ $file->name }}</strong> · Keine Kopie mit passender Prüfsumme gefunden.</p>
                            @if (($trip || $choice === 'new') && $draft->status !== 'processing')
                                <label class="block">Originaldatei erneut auswählen
                                    <input type="file" name="original_files[{{ $file->id }}]" form="confirm-import" accept="{{ $file->mime_type }}" class="mt-1 block w-full">
                                </label>
                                @if ($draft->canUseMailTextFor($file))
                                    <label class="flex items-baseline gap-2"><input type="checkbox" name="mail_text_for_file" value="{{ $file->id }}" form="confirm-import" @checked((string) old('mail_text_for_file') === (string) $file->id)>
                                        Gespeicherten Mailtext als PDF-Ersatzbeleg übernehmen</label>
                                @endif
                            @endif
                        </div>
                        @continue
                    @endunless
                    @php($url = route('imports.file', [$draft, $file]))
                    <a class="my-3 block break-words text-sm underline" href="{{ $url }}" target="_blank" rel="noopener">{{ $file->name }} öffnen</a>
                    @if ($file->mime_type === 'application/pdf')
                        <iframe title="{{ $file->name }}" src="{{ $url }}" loading="lazy" class="h-96 w-full rounded border border-slate-200"></iframe>
                    @else
                        <img src="{{ $url }}" alt="{{ $file->name }}" class="max-w-full rounded" loading="lazy">
                    @endif
                @endforeach
                @if ($draft->source_text)
                    <details class="mt-3 text-sm"><summary class="cursor-pointer font-medium">Weitergeleiteten Mailtext lesen</summary>
                        <p class="mt-2 max-h-96 overflow-y-auto whitespace-pre-wrap break-words">{{ $draft->source_text }}</p>
                    </details>
                @endif
                @if ($excerpt = data_get($draft->extracted, 'source_excerpt'))
                    <h3 class="mt-4 text-sm font-semibold">Von der KI zitierte Fundstelle</h3>
                    <blockquote class="mt-1 border-l-2 border-slate-300 pl-3 text-sm">{{ $excerpt }}</blockquote>
                @endif
            </section>
            @if ($draft->status !== 'processing')
                <div class="min-w-0 space-y-4">
                    <section class="rounded-lg border border-slate-200 bg-white p-4 sm:p-5">
                        <h2 class="text-lg font-semibold">Reise und Buchung zuordnen</h2>
                        <form method="GET" action="{{ route('imports.show', $draft) }}" class="mt-3 space-y-2 text-sm">
                            @if ($draft->source === 'mail')
                                @if ($candidates->count() > 1)<p>Mehrere Reisen passen zum Zeitraum. Wähle die richtige Reise.</p>@endif
                                <label class="block font-medium" for="trip_choice">Reise</label>
                                <select id="trip_choice" name="trip_choice" class="w-full rounded-md border-slate-300">
                                    <option value="">Reise auswählen</option>
                                    @foreach ($trips as $option)
                                        <option value="{{ $option->id }}" @selected((string) $choice === (string) $option->id)>{{ $option->title }}{{ $candidates->contains('id', $option->id) ? ' · vorgeschlagen' : '' }}</option>
                                    @endforeach
                                    <option value="new" @selected($choice === 'new')>Neue Reise anlegen</option>
                                </select>
                            @else
                                <p>Reise <strong>{{ $trip?->title }}</strong></p>
                            @endif
                            @if ($bookings->isNotEmpty())
                                <label for="target_id" class="block font-medium">Vorhandene Buchung vergleichen oder ergänzen</label>
                                <select name="target_id" id="target_id" class="w-full rounded-md border-slate-300">
                                    <option value="">Keine Buchung ausgewählt</option>
                                    @foreach ($bookings as $existing)
                                        <option value="{{ $existing->id }}" @selected($target?->is($existing))>{{ $existing->title }}{{ $matches->contains('id', $existing->id) ? ' · möglicher Treffer' : '' }}</option>
                                    @endforeach
                                </select>
                            @endif
                            @if ($draft->source === 'mail' || $bookings->isNotEmpty())<button class="rounded-md border border-slate-300 px-3 py-2">Auswahl anzeigen</button>@endif
                        </form>
                        @if ($matches->isNotEmpty())
                            <p class="mt-4 text-sm font-medium">Mögliche bestehende Buchung</p>
                            @foreach ($matches as $match)
                                <a class="mt-1 block text-sm underline" href="{{ route('imports.show', [$draft, 'trip_choice' => $choice, 'target_id' => $match->id]) }}">{{ $match->title }} vergleichen</a>
                            @endforeach
                        @endif
                    </section>
                    @if ($trip || $choice === 'new')
                        <form id="confirm-import" method="POST" enctype="multipart/form-data" action="{{ route('imports.confirm', $draft) }}" data-import-review class="space-y-4 rounded-lg border border-slate-200 bg-white p-4 sm:p-5">
                            @csrf
                            <input type="hidden" name="trip_choice" value="{{ $choice }}">
                            @if ($choice === 'new')
                                <label class="block text-sm font-medium">Titel der neuen Reise
                                    <input class="mt-1 w-full rounded-md border-slate-300" name="new_trip_title" value="{{ old('new_trip_title', $newTrip['new_trip_title']) }}" required>
                                </label>
                                <label class="block text-sm">Reiseziel<input name="new_trip_destination" class="mt-1 w-full rounded-md border-slate-300" value="{{ old('new_trip_destination', $newTrip['new_trip_destination']) }}"></label>
                                <label class="block text-sm">Reisetyp<select name="new_trip_type" class="mt-1 w-full rounded-md border-slate-300">
                                    @foreach (\App\Models\Trip::TYPE_LABELS as $type => $label)<option value="{{ $type }}" @selected(old('new_trip_type', $newTrip['new_trip_type']) === $type)>{{ $label }}</option>@endforeach
                                </select></label>
                                <div class="grid gap-3 sm:grid-cols-2">
                                    <label class="text-sm">Reisebeginn<input name="new_trip_start" type="date" class="mt-1 w-full rounded-md border-slate-300" value="{{ old('new_trip_start', $newTrip['new_trip_start']) }}"></label>
                                    <label class="text-sm">Reiseende<input name="new_trip_end" type="date" class="mt-1 w-full rounded-md border-slate-300" value="{{ old('new_trip_end', $newTrip['new_trip_end']) }}"></label>
                                </div>
                            @endif
                            @if ($target)
                                <input type="hidden" name="target_id" value="{{ $target->id }}">
                                <input type="hidden" name="target_version" value="{{ $target->reviewFingerprint() }}">
                                <a class="block text-sm underline" href="{{ route('imports.show', [$draft, 'trip_choice' => $choice]) }}">Separate Buchung mit den Angaben aus dem Beleg anlegen</a>
                                <p class="text-sm">Gewählte Buchung <strong>{{ $target->title }}</strong> · {{ $target->date_range_label }} · {{ $target->amount }} {{ $target->currency }}</p>
                            @endif
                            <fieldset class="space-y-2 text-sm">
                                <legend class="mb-2 font-semibold">Wie möchtest du den Beleg übernehmen?</legend>
                                @php($defaultMode = $target ? 'attach' : (data_get($draft->extracted, 'create_booking') === false ? 'document' : 'new'))
                                @foreach (['attach' => 'Nur Beleg an die gewählte Buchung anhängen', 'update' => 'Gewählte Buchung mit geprüften Angaben aktualisieren', 'new' => 'Neue Buchung anlegen', 'document' => 'Nur als Reisedokument ablegen'] as $value => $label)
                                    @continue((in_array($value, ['attach', 'update']) && ! $target) || ($value === 'new' && $target))
                                    <label class="flex items-baseline gap-2"><input name="mode" type="radio" value="{{ $value }}" @checked(old('mode', $defaultMode) === $value)> {{ $label }}</label>
                                @endforeach
                            </fieldset>
                            @include('imports.fields')
                            @if (($matches->isNotEmpty() || $errors->has('separate_booking')) && ! $target)
                                <label class="block text-sm" data-new-booking><input type="checkbox" name="separate_booking" value="1" @checked(old('separate_booking'))> Trotz des Treffers eine separate Buchung anlegen</label>
                            @endif
                            <button class="rounded-md bg-slate-950 px-4 py-2.5 text-sm font-medium text-white">Beleg übernehmen</button>
                        </form>
                    @endif
                </div>
            @endif
        </div>
        <form method="POST" action="{{ route('imports.discard', $draft) }}" class="mt-5" data-confirm="Entwurf und private Originalbelege verwerfen?">
            @csrf @method('DELETE')<button class="text-sm text-red-700 underline">Entwurf verwerfen</button>
        </form>
    @endif
@endsection

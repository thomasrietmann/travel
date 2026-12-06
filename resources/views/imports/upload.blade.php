<details id="booking-entry" class="upload-entry" @if ($errors->has('booking_documents') || $errors->has('booking_documents.*')) open @endif>
    <summary>{{ $trip->bookings->isEmpty() ? 'Erste Buchungsbestätigung hinzufügen' : 'Buchungsbestätigung hinzufügen' }}</summary>
    <div class="pb-4">
        @if (config('ai.openai.api_key'))
            <form method="POST" action="{{ route('trips.bookings.import', $trip) }}" enctype="multipart/form-data" data-booking-import-form class="mt-3 space-y-3">
                @csrf
                <p class="text-sm text-slate-600">Die ausgewählten Belege werden von OpenAI gelesen. Du prüfst Original, Beträge und Termine, bevor eine Buchung entsteht.</p>
                <label for="booking_documents" data-booking-dropzone class="block cursor-pointer rounded-md border border-dashed border-slate-300 p-3 text-sm">
                    <span class="block font-medium">PDF oder Bild auswählen oder hierher ziehen</span>
                    <input id="booking_documents" name="booking_documents[]" type="file" accept=".pdf,image/jpeg,image/png,image/webp" multiple required data-booking-file-input class="mt-2 block w-full">
                    <span class="mt-1 block text-xs text-slate-600">Maximal drei Dateien mit je 10 MB. PDF, JPG, PNG und WebP.</span>
                </label>
                <ul data-booking-file-name class="space-y-1 text-sm" aria-live="polite"></ul>
                @foreach ($errors->get('booking_documents.*') as $messages)
                    @foreach ($messages as $message)<p class="text-sm text-red-700">{{ $message }}</p>@endforeach
                @endforeach
                @error('booking_documents') <p class="text-sm text-red-700">{{ $message }}</p> @enderror
                <button class="rounded-md bg-slate-950 px-4 py-2 text-sm font-medium text-white">Belege zur Prüfung einlesen</button>
                <span data-upload-progress class="text-sm text-slate-600" role="status"></span>
            </form>
        @else
            <p class="mt-2 text-sm text-slate-600">Die KI-Erfassung ist hier nicht eingerichtet. Du kannst deine Buchung mit Beleg manuell erfassen.</p>
        @endif
        @if (config('mail_import.enabled'))
            <p class="mt-3 text-sm">Per E-Mail an <strong>{{ config('mail_import.recipient') }}</strong> weiterleiten. Deine Login-Adresse ist {{ auth()->user()->hasVerifiedEmail() ? 'bestätigt' : 'noch unbestätigt' }}. <a class="underline" href="{{ route('settings.index') }}">Absender verwalten</a></p>
        @endif
        <div class="mt-3 flex flex-wrap gap-x-5 gap-y-2 text-sm font-medium">
            <a class="underline" href="{{ route('trips.bookings.create', $trip) }}">Manuell erfassen</a>
            <a class="underline" href="{{ route('trips.documents.create', $trip) }}">Nur als Dokument ablegen</a>
            <a class="underline" href="{{ route('imports.index') }}">Mein Belegeingang</a>
        </div>
    </div>
</details>

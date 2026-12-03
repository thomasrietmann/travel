@extends('layouts.app')

@section('content')
    <h1 class="text-3xl font-semibold tracking-tight">Mein Belegeingang</h1>
    <section class="my-5 rounded-lg border border-slate-200 bg-white p-5">
        <h2 class="font-semibold">Buchungsbestätigung per E-Mail</h2>
        @if (config('mail_import.enabled'))
            <p class="mt-2 text-sm">Leite die Mail von einer bestätigten Adresse an <strong>{{ config('mail_import.recipient') }}</strong> weiter (An oder Cc).</p>
            <p class="mt-1 text-sm">Deine Login-Adresse ist {{ auth()->user()->hasVerifiedEmail() ? 'bestätigt' : 'noch unbestätigt' }}. <a href="{{ route('settings.index') }}" class="underline">Absenderadressen verwalten</a></p>
        @else
            <p class="mt-2 text-sm">Der Mailimport ist zurzeit deaktiviert. Du kannst Belege direkt in deiner Reise hinzufügen.</p>
        @endif
    </section>
    @if (session('import_results'))
        <section class="mb-5 rounded-lg border border-slate-200 bg-white p-5" role="status">
            <h2 class="font-semibold">Ergebnis der Dateiauswahl</h2>
            @foreach (session('import_results') as $result)
                <p class="mt-2 text-sm">{{ $result['name'] }} · {{ $result['message'] }}
                    @if (isset($result['id'])) <a class="underline" href="{{ route('imports.show', $result['id']) }}">Öffnen</a> @endif
                </p>
            @endforeach
        </section>
    @endif
    <section class="rounded-lg border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold">Meine Belege</h2>
        <ul class="divide-y divide-slate-100">
            @forelse ($imports as $draft)
                <li class="py-3 text-sm">
                    <a class="font-semibold underline" href="{{ route('imports.show', $draft) }}">{{ $draft->title }}</a>
                    <span class="block text-slate-600">{{ $draft->source === 'mail' ? 'E-Mail' : 'Datei' }} · {{ $draft->created_at->format('d.m.Y H:i') }} · {{ $draft->status_label }}
                        @if ($draft->trip && auth()->user()->can('view', $draft->trip))
                            · {{ $draft->trip->title }}
                            @if ($draft->status === 'confirmed') · <a class="underline" href="{{ route('trips.show', [$draft->trip, 'liste' => 1]) }}#{{ $draft->booking_id ? 'booking-'.$draft->booking_id : 'documents' }}">{{ $draft->booking_id ? 'Zur Buchung' : 'Zu den Dokumenten' }}</a>@endif
                        @endif
                    </span>
                </li>
            @empty
                <li class="py-3 text-sm text-slate-600">Hier erscheinen deine hochgeladenen und weitergeleiteten Belege.</li>
            @endforelse
        </ul>
        {{ $imports->links() }}
    </section>
    @if ($mailHistory->isNotEmpty())
        <section class="mt-5 rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Weitere Mailvorgänge</h2>
            @foreach ($mailHistory as $mail)
                <div class="mt-3 text-sm">{{ $mail->subject ?: 'Weitergeleitete E-Mail' }} ·
                    {{ $mail->status_label }}
                    @if ($mail->trip && auth()->user()->can('view', $mail->trip)) · <a class="underline" href="{{ route('trips.show', $mail->trip) }}">{{ $mail->trip->title }}</a> @endif
                    @if ($mail->status === 'failed') <form method="POST" action="{{ route('imports.mail.retry', $mail) }}">@csrf<button class="underline">Beim nächsten Abruf erneut prüfen</button></form> @endif
                </div>
            @endforeach
            {{ $mailHistory->links() }}
        </section>
    @endif
@endsection

@extends('layouts.app')

@section('title', 'E-Mail-Import')

@section('content')
    <div class="mb-8 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-sm font-medium uppercase tracking-wide text-slate-500">Administration</p>
            <h1 class="mt-1 text-3xl font-semibold tracking-tight text-slate-950">E-Mail-Import</h1>
        </div>
        <form method="POST" action="{{ route('admin.mail-import.store') }}">
            @csrf
            <button class="inline-flex items-center justify-center rounded-md bg-slate-950 px-4 py-2.5 text-sm font-medium text-white hover:bg-slate-800">Postfach jetzt abrufen</button>
        </form>
    </div>

    <section class="surface p-5">
        <h2 class="text-lg font-semibold">Importversuche</h2>
        @if ($imports->isEmpty())
            <p class="mt-2 text-sm text-slate-600">Auf dieser Seite sind keine Importversuche vorhanden.</p>
        @else
            <p class="mt-2 text-sm text-slate-600">Nach der Fehlerkorrektur kannst du eine zurückgehaltene E-Mail erneut zum Abruf freigeben. Sie muss noch im überwachten Postfach liegen.</p>
            <div class="mt-4 overflow-auto">
                <table class="w-full text-left text-sm">
                    <thead><tr><th scope="col">ID</th><th scope="col">Status</th><th scope="col">Versuche</th><th scope="col">Aktualisiert</th><th scope="col">Aktion</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @foreach ($imports as $import)
                            <tr>
                                <td class="py-2 pr-3">{{ $import->id }}</td>
                                <td class="py-2 pr-3">{{ $import->status_label }}</td>
                                <td class="py-2 pr-3">{{ $import->attempts }}</td>
                                <td class="py-2 pr-3">{{ $import->updated_at?->format('d.m.Y H:i') }}</td>
                                <td class="py-2">
                                    @if (in_array($import->status, \App\Models\ImportedMail::RETRYABLE_STATUSES, true))
                                        <form method="POST" action="{{ route('admin.mail-import.retry', $import) }}">
                                            @csrf
                                            <button class="underline" aria-label="Import {{ $import->id }} erneut freigeben">Erneut freigeben</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        {{ $imports->links() }}
    </section>

    <details class="form-extra mt-5">
        <summary>Importprotokoll · letzte 50 Zeilen</summary>
        <p class="my-2 break-words text-sm text-slate-600">{{ $logPath }}</p>
        @if (empty($logLines))
            <p class="text-sm">Für heute liegen keine Protokolleinträge vor.</p>
        @else
            <pre class="max-h-[32rem] overflow-auto rounded-md bg-slate-950 p-4 text-xs leading-relaxed text-slate-100">{{ implode("\n", $logLines) }}</pre>
        @endif
    </details>
@endsection

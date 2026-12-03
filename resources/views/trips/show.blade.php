@extends('layouts.app')

@section('content')
    @php
        $canEdit = auth()->user()->can('update', $trip);
        $lightClass = [
            'green' => 'bg-emerald-500',
            'yellow' => 'bg-amber-400',
            'red' => 'bg-red-500',
        ][$trip->traffic_light];
    @endphp

    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <a href="{{ route('dashboard') }}" class="text-sm font-medium text-slate-600 hover:text-slate-950">Zurück zur Übersicht</a>
            <div class="mt-3 flex items-center gap-3">
                <span class="h-3 w-3 shrink-0 rounded-full {{ $lightClass }}" aria-hidden="true"></span>
                <h1 class="text-3xl font-semibold tracking-tight text-slate-950">{{ $trip->title }}</h1>
            </div>
            <p class="mt-2 text-slate-600">
                {{ $trip->destination ?: 'Keine Destination' }} -
                {{ $trip->start_date?->format('d.m.Y') ?? 'ohne Start' }}
                @if ($trip->end_date)
                    - {{ $trip->end_date->format('d.m.Y') }}
                @endif
            </p>
            <div class="mt-3 flex flex-wrap gap-2 text-xs font-medium">
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700">{{ $trip->type_label }}</span>
                <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700">{{ $trip->status_label }}</span>
                @unless ($trip->isOwnedBy(auth()->user()))<span class="rounded-full bg-slate-100 px-2.5 py-1">{{ $canEdit ? 'Kann bearbeiten' : 'Kann lesen' }}</span>@endunless
                <span class="px-1 py-1">{{ $trip->traffic_light_label }}</span>
            </div>
        </div>

        <div class="flex gap-2">
            @if ($canEdit)
                <a href="{{ route('trips.edit', $trip) }}" class="rounded-md border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-100">Bearbeiten</a>
            @endif
            @can('delete', $trip)
                <form method="POST" action="{{ route('trips.destroy', $trip) }}" data-confirm="Reise wirklich löschen?">
                    @csrf
                    @method('DELETE')
                    <button class="rounded-md border border-red-200 px-3 py-2 text-sm font-medium text-red-700 hover:bg-red-50">Löschen</button>
                </form>
            @endcan
        </div>
    </div>

    <div class="mb-6 flex gap-2 overflow-x-auto border-b border-slate-200 text-sm font-medium">
        <a href="#tagesplan" class="px-3 py-2 text-slate-700 hover:text-slate-950">Tagesplan</a>
        <a href="{{ route('trips.show', [$trip, 'liste' => 1]) }}#bookings" class="px-3 py-2 text-slate-700 hover:text-slate-950">Buchungen</a>
        <a href="#overview" class="px-3 py-2 text-slate-700 hover:text-slate-950">Übersicht</a>
        <a href="#payments" class="px-3 py-2 text-slate-700 hover:text-slate-950">Zahlungen</a>
        <a href="#tasks" class="px-3 py-2 text-slate-700 hover:text-slate-950">Aufgaben</a>
        <a href="#documents" class="px-3 py-2 text-slate-700 hover:text-slate-950">Dokumente</a>
        <a href="#sharing" class="px-3 py-2 text-slate-700 hover:text-slate-950">Freigaben</a>
    </div>

    @can('update', $trip)
        @include('imports.upload')
    @endcan

    @include('itinerary.plan')

    <section id="overview" class="mb-8 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <div class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Buchungen bestätigt</p>
            <p class="mt-2 text-2xl font-semibold">{{ $trip->booking_completion_percentage }}%</p>
        </div>
        <div class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Vollständig bezahlt</p>
            <p class="mt-2 text-2xl font-semibold">{{ $trip->active_bookings->where('payment_status', 'paid')->count() }} von {{ $trip->active_bookings->count() }}</p>
        </div>
        <div class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Offene Aufgaben</p>
            <p class="mt-2 text-2xl font-semibold">{{ $trip->open_tasks_count }}</p>
        </div>
        <div class="rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-sm text-slate-500">Nächste Handlung</p>
            @if ($next = $trip->deadlines->first())
                <a href="{{ route('trips.show', [$trip, 'liste' => 1]) }}#{{ $next['anchor'] }}" class="mt-2 block font-semibold underline">{{ $next['group'] }} · {{ $next['date']->format('d.m.') }} · {{ $next['title'] }}</a>
            @else
                <p class="mt-2 font-semibold">Keine offene Frist</p>
            @endif
        </div>
    </section>

    @if ($trip->deadlines->isNotEmpty())
        <section id="deadlines" class="mb-8 rounded-lg border border-slate-200 bg-white p-5">
            <h2 class="text-lg font-semibold">Offene Fristen</h2>
            @foreach ($trip->deadlines->groupBy('group') as $group => $items)
                <h3 class="mt-3 text-sm font-semibold">{{ $group }}</h3>
                <ul class="mt-1 space-y-1 text-sm">
                    @foreach ($items as $item)
                        <li><a class="underline" href="{{ route('trips.show', [$trip, 'liste' => 1]) }}#{{ $item['anchor'] }}">{{ $item['date']->format('d.m.Y') }} · {{ $item['title'] }}</a></li>
                    @endforeach
                </ul>
            @endforeach
        </section>
    @endif

    @if ($trip->summary)
        <section class="mb-8 rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-lg font-semibold">Reise-Summary</h2>
            <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $trip->summary }}</p>
        </section>
    @endif

    @if ($trip->notes)
        <section class="mb-8 rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-lg font-semibold">Notizen</h2>
            <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $trip->notes }}</p>
        </section>
    @endif

    <details id="bookings" class="mb-8 rounded-lg border border-slate-200 bg-white shadow-sm" @if (request()->boolean('liste') || $errors->has('booking_documents') || $errors->has('booking_documents.*')) open @endif>
        <summary class="cursor-pointer p-5 font-semibold">Buchungsliste ({{ $trip->bookings->count() }})</summary>
        <div class="flex flex-wrap items-center justify-between gap-3 border-y border-slate-200 p-5">
            <h2 class="text-lg font-semibold">Buchungen</h2>
            @if ($canEdit)
                <a href="{{ route('trips.bookings.create', $trip) }}" class="rounded-md bg-slate-950 px-3 py-2 text-sm font-medium text-white hover:bg-slate-800">Neue Buchung</a>
            @endif
        </div>
        <div class="overflow-x-auto">
            <table class="booking-list min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-xs font-semibold uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-5 py-3">Titel</th>
                        <th class="px-5 py-3">Status</th>
                        <th class="px-5 py-3">Referenz</th>
                        <th class="px-5 py-3">Zeitraum</th>
                        <th class="px-5 py-3">Zahlung</th>
                        <th class="px-5 py-3">Betrag</th>
                        <th class="px-5 py-3">Deadline</th>
                        <th class="px-5 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($trip->bookings as $booking)
                        <tr id="booking-{{ $booking->id }}">
                            <td class="px-5 py-4">
                                <div class="flex items-start gap-3">
                                    <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-md bg-slate-100 text-base font-semibold text-slate-700" title="{{ $booking->category_label }}">{{ $booking->category_icon }}</span>
                                    <div class="min-w-0 break-words">
                                        <div class="font-medium text-slate-950">{{ $booking->title }}</div>
                                        <div class="text-slate-500">{{ $booking->provider ?: $booking->category_label }}</div>
                                        @foreach ($booking->documents as $file)
                                            <a href="{{ route('documents.download', $file) }}" class="block text-xs underline">Beleg öffnen · {{ $file->title }}</a>
                                        @endforeach
                                    </div>
                                </div>
                            </td>
                            <td class="px-5 py-4">{{ $booking->booking_status_label }}</td>
                            <td class="px-5 py-4"><span class="sm:hidden">Referenz · </span>{{ $booking->booking_reference ?: 'Unbekannt' }}</td>
                            <td class="px-5 py-4"><span class="sm:hidden">Zeitraum · </span>{{ $booking->date_range_label }}</td>
                            <td class="px-5 py-4">
                                {{ $booking->payment_status_label }}
                                @if ($booking->booking_status === 'cancelled')
                                    <a href="#payments" class="block text-xs underline">Stornoabrechnung ansehen</a>
                                @elseif ($booking->payment_status === 'partially_paid' && $booking->deposit_amount !== null)
                                    <div class="text-xs text-slate-500">Anzahlung {{ number_format((float) $booking->deposit_amount, 2) }} {{ $booking->currency }}</div>
                                    <div class="text-xs text-slate-500">Offen {{ number_format($booking->open_amount, 2) }} {{ $booking->currency }}</div>
                                @elseif ($booking->payment_status === 'partially_paid')
                                    <span class="block text-xs text-amber-800">Restbetrag ungeklärt</span>
                                @elseif ($booking->payment_status === 'unpaid')
                                    <span class="block text-xs">Offen {{ number_format($booking->open_amount, 2) }} {{ $booking->currency }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-4">
                                <div><span class="sm:hidden">Gesamtpreis · </span>{{ number_format((float) $booking->amount, 2) }} {{ $booking->currency }}</div>
                                @if ($booking->currency !== 'CHF')
                                    <div class="text-xs text-slate-500">{{ number_format($booking->amount_chf, 2) }} CHF</div>
                                @endif
                            </td>
                            <td class="px-5 py-4">
                                @if ($booking->booking_status !== 'cancelled' && $booking->payment_status !== 'paid' && $booking->open_amount !== 0.0)
                                    {{ $booking->due_date ? 'Zahlung bis '.$booking->due_date->format('d.m.Y') : 'Zahlungsfrist unbekannt' }}
                                @endif
                                @if ($booking->booking_status !== 'cancelled' && $booking->cancellation_deadline?->gte(today()))
                                    <span class="block">Storno bis {{ $booking->cancellation_deadline->format('d.m.Y') }}</span>
                                @endif
                            </td>
                            <td class="px-5 py-4 text-right">
                                @if ($canEdit)
                                    <a href="{{ route('bookings.edit', $booking) }}" class="font-medium text-slate-700 hover:text-slate-950">Bearbeiten</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="px-5 py-8 text-center text-slate-500">Keine Buchungen vorhanden.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </details>

    <section id="payments" class="mb-8 rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-lg font-semibold">Zahlungen</h2>
        <div class="mt-4 grid gap-4 md:grid-cols-3">
            <div>
                <p class="text-sm text-slate-500">Aktive Buchungen · Total</p>
                <p class="mt-1 font-semibold">{{ number_format($trip->total_amount_chf, 2) }} CHF</p>
            </div>
            <div>
                <p class="text-sm text-slate-500">Bekannt bezahlt</p>
                <p class="mt-1 font-semibold">{{ number_format($trip->paid_amount_chf, 2) }} CHF</p>
            </div>
            <div>
                <p class="text-sm text-slate-500">Bekannter Restbetrag</p>
                <p class="mt-1 font-semibold">{{ number_format($trip->open_amount_chf, 2) }} CHF</p>
            </div>
        </div>
        @foreach ($trip->unclear_balances as $booking)
            <p class="mt-3 text-sm text-amber-800">
                {{ $booking->title }} · Anzahlung unbekannt. Der Restbetrag ist in der Summe noch nicht enthalten.
                @if ($canEdit)<a href="{{ route('bookings.edit', $booking) }}#deposit_amount" class="underline">Anzahlung ergänzen</a>@endif
            </p>
        @endforeach
        @foreach ($trip->bookings->where('booking_status', 'cancelled') as $booking)
            <p class="mt-3 text-sm"><strong>{{ $booking->title }} · Storniert</strong><br>
                Stornogebühr {{ $booking->cancellation_fee === null ? 'ungeklärt' : number_format($booking->cancellation_fee, 2).' '.$booking->currency.' · '.((float) $booking->cancellation_fee === 0.0 ? 'keine Gebühr' : ($booking->fee_settled ? 'beglichen' : 'offen')) }} ·
                Erstattung {{ $booking->refund_amount === null ? 'ungeklärt' : number_format($booking->refund_amount, 2).' '.$booking->currency.' · '.((float) $booking->refund_amount === 0.0 ? 'keine Erstattung' : ($booking->refund_received ? 'erhalten' : 'ausstehend')) }}
            </p>
        @endforeach
        <p class="mt-4 text-xs text-slate-500">Währungsumrechnung mit festen Kursen: {{ config('exchange.source') }}.</p>
    </section>

    <section id="tasks" class="mb-8 rounded-lg border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-200 p-5">
            <h2 class="text-lg font-semibold">Aufgaben</h2>
            @if ($canEdit)
                <a href="{{ route('trips.tasks.create', $trip) }}" class="rounded-md bg-slate-950 px-3 py-2 text-sm font-medium text-white hover:bg-slate-800">Neue Aufgabe</a>
            @endif
        </div>
        <div class="divide-y divide-slate-100">
            @forelse ($trip->tasks as $task)
                <div id="task-{{ $task->id }}" class="flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="font-medium text-slate-950">{{ $task->title }}</p>
                        <p class="mt-1 text-sm text-slate-500">{{ $task->priority_label }} - {{ $task->status_label }} - {{ $task->due_date?->format('d.m.Y') ?? 'ohne Deadline' }}</p>
                    </div>
                    @if ($canEdit)
                        <a href="{{ route('tasks.edit', $task) }}" class="text-sm font-medium text-slate-700 hover:text-slate-950">Bearbeiten</a>
                    @endif
                </div>
            @empty
                <p class="p-5 text-sm text-slate-500">Keine Aufgaben vorhanden.</p>
            @endforelse
        </div>
    </section>

    <section id="documents" class="mb-8 rounded-lg border border-slate-200 bg-white shadow-sm">
        <div class="flex items-center justify-between border-b border-slate-200 p-5">
            <h2 class="text-lg font-semibold">Dokumente</h2>
            @if ($canEdit)
                <a href="{{ route('trips.documents.create', $trip) }}" class="rounded-md bg-slate-950 px-3 py-2 text-sm font-medium text-white hover:bg-slate-800">Dokument hochladen</a>
            @endif
        </div>
        <div class="divide-y divide-slate-100">
            @forelse ($trip->documents as $document)
                <div class="flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <a href="{{ route('documents.download', $document) }}" class="font-medium text-slate-950 hover:underline">{{ $document->title }}</a>
                        <p class="mt-1 text-sm text-slate-500">{{ $document->document_type_label }}@if ($document->booking) - {{ $document->booking->title }} @endif</p>
                    </div>
                    @if ($canEdit)
                        <a href="{{ route('documents.edit', $document) }}" class="text-sm font-medium text-slate-700 hover:text-slate-950">Bearbeiten</a>
                    @endif
                </div>
            @empty
                <p class="p-5 text-sm text-slate-500">Keine Dokumente vorhanden.</p>
            @endforelse
        </div>
    </section>

    @include('trips.sharing')
@endsection

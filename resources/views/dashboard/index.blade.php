@extends('layouts.app')

@section('content')
    <div class="mb-8 flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-sm font-medium uppercase tracking-wide text-slate-500">Übersicht</p>
            <h1 class="mt-1 text-3xl font-semibold tracking-tight text-slate-950">Deine Reisen</h1>
        </div>
        <a href="{{ route('trips.create') }}" class="inline-flex items-center justify-center rounded-md bg-slate-950 px-4 py-2.5 text-sm font-medium text-white hover:bg-slate-800">Reise erstellen</a>
    </div>

    @if ($trips->isEmpty())
        <div class="rounded-lg border border-dashed border-slate-300 bg-white p-10 text-center">
            <h2 class="text-lg font-semibold">Noch keine Reisen</h2>
            <p class="mt-2 text-sm text-slate-600">Erstelle deine erste Reise und sammle Buchungen, Aufgaben und Dokumente an einem Ort.</p>
        </div>
    @else
        <div class="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
            @foreach ($trips as $trip)
                @php
                    $lightClass = [
                        'green' => 'bg-emerald-500',
                        'yellow' => 'bg-amber-400',
                        'red' => 'bg-red-500',
                    ][$trip->traffic_light];
                    $cardClass = match (true) {
                        $trip->is_active => 'border-emerald-300 bg-emerald-50 ring-1 ring-emerald-200 hover:-translate-y-0.5 hover:shadow-md',
                        $trip->is_past => 'border-slate-200 bg-slate-100 opacity-70 hover:opacity-85',
                        default => 'border-slate-200 bg-white hover:-translate-y-0.5 hover:shadow-md',
                    };
                @endphp
                <article class="rounded-lg border p-5 shadow-sm {{ $cardClass }}">
                    <div class="flex items-start justify-between gap-4">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-950"><a class="hover:underline" href="{{ route('trips.show', $trip) }}">{{ $trip->title }}</a></h2>
                            <p class="mt-1 text-sm text-slate-600">
                                {{ $trip->start_date?->format('d.m.Y') ?? 'ohne Start' }}
                                @if ($trip->end_date)
                                    - {{ $trip->end_date->format('d.m.Y') }}
                                @endif
                            </p>
                        </div>
                        <span class="flex items-center gap-2 text-xs font-medium"><span aria-hidden="true" class="h-3 w-3 shrink-0 rounded-full {{ $lightClass }}"></span>{{ $trip->traffic_light_label }}</span>
                    </div>

                    <div class="mt-4 flex flex-wrap gap-2 text-xs font-medium">
                        @if ($trip->is_active)
                            <span class="rounded-full bg-emerald-600 px-2.5 py-1 text-white">{{ $trip->active_trip_label }}</span>
                        @endif
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700">{{ $trip->type_label }}</span>
                        <span class="rounded-full bg-slate-100 px-2.5 py-1 text-slate-700">{{ $trip->status_label }}</span>
                    </div>

                    <dl class="mt-5 grid grid-cols-2 gap-4 text-sm">
                        <div>
                            <dt class="text-slate-500">Buchungen</dt>
                            <dd class="font-semibold">{{ $trip->bookings->count() }} / {{ $trip->bookings->where('booking_status', 'open')->count() }} offen</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Aufgaben offen</dt>
                            <dd class="font-semibold">{{ $trip->open_tasks_count }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Bis zum Start</dt>
                            <dd class="font-semibold">{{ $trip->starts_in_label }}</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Bekannt bezahlt</dt>
                            <dd class="font-semibold">{{ number_format($trip->paid_amount_chf, 2) }} CHF</dd>
                        </div>
                        <div>
                            <dt class="text-slate-500">Bekannter Restbetrag</dt>
                            <dd class="font-semibold">{{ number_format($trip->open_amount_chf, 2) }} CHF</dd>
                        </div>
                    </dl>

                    <div class="mt-5 border-t border-slate-100 pt-4 text-sm text-slate-600">
                        @if ($trip->unclear_balances->isNotEmpty())
                            <a href="{{ route('trips.show', $trip) }}#payments" class="mb-2 block font-medium text-amber-800 underline">Anzahlung ungeklärt ({{ $trip->unclear_balances->count() }})</a>
                        @endif
                        @forelse ($trip->deadlines->groupBy('group') as $group => $items)
                            @php($next = $items->first())
                            <a class="mb-1 block font-medium underline" href="{{ route('trips.show', [$trip, 'liste' => 1]) }}#{{ $next['anchor'] }}">{{ $group }} · {{ $next['date']->format('d.m.Y') }} · {{ $next['title'] }}</a>
                            @if ($items->count() > 1)
                                <a class="mb-2 block text-xs underline" href="{{ route('trips.show', $trip) }}#deadlines">Alle {{ $items->count() }} Fristen in «{{ $group }}» ansehen</a>
                            @endif
                        @empty
                            Keine offene Frist
                        @endforelse
                    </div>
                </article>
            @endforeach
        </div>
        <p class="mt-4 text-xs text-slate-500">Währungsumrechnung in CHF mit festen Kursen: {{ config('exchange.source') }}.</p>
    @endif
@endsection

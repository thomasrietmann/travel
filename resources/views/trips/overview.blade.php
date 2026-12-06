<h2 id="overview" tabindex="-1" class="mb-4 text-xl font-semibold">Reisedetails</h2>
<div class="mb-5 grid gap-3 sm:grid-cols-2">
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
        <p class="text-sm text-slate-500">{{ $trip->traffic_light_label }}</p>
        @if ($next = $trip->deadlines->first())
            <a href="{{ route('trips.show', [$trip, 'liste' => 1]) }}#{{ $next['anchor'] }}" class="mt-2 block font-semibold underline">{{ $next['group'] }} · {{ $next['date']->format('d.m.') }} · {{ $next['title'] }}</a>
        @else
            <p class="mt-2 font-semibold">Keine offene Frist</p>
        @endif
    </div>
</div>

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
        <h2 class="text-lg font-semibold">Zusammenfassung</h2>
        <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $trip->summary }}</p>
    </section>
@endif

@if ($trip->notes)
    <section class="mb-8 rounded-lg border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-lg font-semibold">Notizen</h2>
        <p class="mt-2 whitespace-pre-line text-sm leading-6 text-slate-700">{{ $trip->notes }}</p>
    </section>
@endif

@include('trips.sharing')

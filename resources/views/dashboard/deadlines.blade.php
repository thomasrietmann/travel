<aside class="surface deadline-panel" aria-labelledby="deadline-heading">
    <div class="section-heading"><x-ui-icon name="clock"/><h2 id="deadline-heading">Offene Fristen</h2></div>
    @forelse ($deadlines->take(3) as $item)
        @include('dashboard.deadline')
    @empty
        <p class="quiet-state">Aktuell sind keine Fristen offen.</p>
    @endforelse
    @if ($deadlines->count() > 3)
        <details class="more-deadlines"><summary>Weitere Fristen ({{ $deadlines->count() - 3 }})</summary>
            @foreach ($deadlines->skip(3) as $item) @include('dashboard.deadline') @endforeach
        </details>
    @endif
    @foreach ($unclear as $trip)
        <a class="balance-link" href="{{ route('trips.show', $trip) }}#payments">{{ $trip->title }} · Anzahlung ungeklärt ({{ $trip->unclear_balances->count() }})</a>
    @endforeach
    <a class="panel-footer" href="{{ route('tasks.index') }}">Alle offenen Aufgaben <x-ui-icon name="arrow"/></a>
</aside>

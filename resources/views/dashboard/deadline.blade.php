<a class="deadline-item" href="{{ route('trips.show', [$item['trip'], 'liste' => 1]) }}#{{ $item['anchor'] }}">
    <span @class(['deadline-date', 'deadline-urgent' => $item['group'] !== 'Demnächst'])>{{ $item['group'] }} · {{ $item['date']->format('d.m.Y') }}</span>
    <strong>{{ $item['title'] }}</strong>
    <span>{{ $item['trip']->title }}</span>
</a>

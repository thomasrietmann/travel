<div role="group" aria-label="Planungsthema auswählen">
    @foreach ($headings as $value => $label)
        <button type="submit" formaction="{{ route('trips.planner.topic', $trip) }}" formnovalidate name="topic" value="{{ $value }}" @disabled($value === $focus)>{{ $value === 'overview' ? 'Ablauf' : $label }}</button>
    @endforeach
</div>

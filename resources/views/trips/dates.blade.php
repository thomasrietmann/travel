@if ($trip->start_date)
    <time datetime="{{ $trip->start_date->toDateString() }}">{{ $trip->start_date->format('d.m.Y') }}</time>@if ($trip->end_date && ! $trip->end_date->isSameDay($trip->start_date)) – <time datetime="{{ $trip->end_date->toDateString() }}">{{ $trip->end_date->format('d.m.Y') }}</time>@endif
@elseif ($trip->end_date)
    Bis <time datetime="{{ $trip->end_date->toDateString() }}">{{ $trip->end_date->format('d.m.Y') }}</time>
@else
    Reisedaten offen
@endif

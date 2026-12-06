@extends('layouts.app')
@section('title', 'Deine Reisen')

@section('content')
    <header class="page-heading">
        <h1>Deine Reisen</h1>
        @if ($hasTrips)<a href="{{ route('trips.create') }}" class="ui-primary"><x-ui-icon name="plus"/>Reise erstellen</a>@endif
    </header>

    @if (! $hasTrips)
        <section class="trip-hero">
            <div class="hero-copy">
                <h2>Wohin geht deine erste Reise?</h2>
                <p>Gib deiner Reise einen Namen. Reisedaten, Buchungen und Stopps kannst du später ergänzen.</p>
                <a class="hero-open" href="{{ route('trips.create') }}">Erste Reise anlegen <x-ui-icon name="arrow"/></a>
            </div>
        </section>
    @else
        <div @class(['dashboard-grid' => $query === '', 'max-w-4xl' => $query !== ''])>
            @if ($featured)
                <article class="trip-hero">
                    <div class="hero-copy">
                        <p class="hero-label"><span aria-hidden="true"></span>{{ $featured->is_active ? 'Aktuelle Reise' : 'Nächste Reise' }} · {{ $featured->starts_in_label }}</p>
                        <h2><a href="{{ route('trips.show', $featured) }}">{{ $featured->title }}</a></h2>
                        <div class="hero-meta">
                            @if ($featured->destination)<span><x-ui-icon name="pin"/>{{ $featured->destination }}</span>@endif
                            <span><x-ui-icon name="tagesplan"/>@include('trips.dates', ['trip' => $featured])</span>
                        </div>
                        <a class="hero-open" href="{{ route('trips.show', $featured) }}#tagesplan">Tagesplan öffnen <x-ui-icon name="arrow"/></a>
                    </div>
                </article>
            @endif
            @if ($featured && $deadlines->isNotEmpty())
                @include('dashboard.deadlines')
            @endif

            <section class="surface trip-library" aria-label="Reisen durchsuchen">
                <form action="{{ route('dashboard') }}" method="GET" role="search" class="trip-search">
                    @if (request()->has('zeitraum'))<input type="hidden" name="zeitraum" value="{{ $period }}">@endif
                    <x-library-search id="trip-search" label="Reise suchen" placeholder="Reisename oder Ziel" :value="$query"/>
                    @if ($query !== '')<a class="text-link mt-3 inline-block" href="{{ route('dashboard', ['zeitraum' => $period]) }}">Suche zurücksetzen</a>@endif
                </form>
                <nav class="period-filter" aria-label="Reisen nach Zeitraum">
                    @foreach (['aktuell' => 'Aktuell & geplant', 'vergangen' => 'Vergangen', 'alle' => 'Alle'] as $value => $label)
                        <a href="{{ route('dashboard', array_filter(['zeitraum' => $value, 'q' => $query], fn ($v) => $v !== '')) }}" @if ($period === $value) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <ul class="travel-list">
                    @forelse ($trips->reject(fn ($trip) => $featured?->is($trip)) as $trip)
                        <li><a href="{{ route('trips.show', $trip) }}">
                            <div class="min-w-0">
                                <h2>{{ $trip->title }}</h2>
                                <p>@if ($trip->destination){{ $trip->destination }} · @endif @include('trips.dates')</p>
                            </div>
                            <span class="trip-state">{{ $trip->status_label }}</span>
                            <x-ui-icon name="arrow"/>
                        </a></li>
                    @empty
                        <li class="list-empty">
                            @if ($query !== '')
                                Keine Reise für «{{ $query }}» in diesem Zeitraum.
                                @if ($period !== 'alle')
                                    <a class="text-link" href="{{ route('dashboard', ['zeitraum' => 'alle', 'q' => $query]) }}">In allen Reisen suchen</a>
                                @endif
                            @elseif ($featured)
                                Keine weiteren Reisen in diesem Zeitraum.
                            @else
                                Keine Reisen in diesem Zeitraum.
                            @endif
                        </li>
                    @endforelse
                </ul>
            </section>

            @if ($query === '' && (! $featured || $deadlines->isEmpty()))
                @include('dashboard.deadlines')
            @endif
        </div>
    @endif
@endsection

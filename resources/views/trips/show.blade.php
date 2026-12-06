@extends('layouts.app')
@section('title', $trip->title)

@section('content')
    <a class="back-link" href="{{ route('dashboard') }}"><span aria-hidden="true">←</span> Alle Reisen</a>
    <header class="trip-heading">
        <div class="min-w-0">
            <p class="trip-type">{{ $trip->type_label }}</p>
            <h1>{{ $trip->title }}</h1>
            <div class="trip-meta">
                @if ($trip->destination)<span><x-ui-icon name="pin"/>{{ $trip->destination }}</span>@endif
                <span><x-ui-icon name="tagesplan"/>@include('trips.dates')</span>
                <span class="trip-state">{{ $trip->status_label }}</span>
                @unless ($trip->isOwnedBy(auth()->user()))<span>{{ $canEdit ? 'Kann bearbeiten' : 'Kann lesen' }}</span>@endunless
            </div>
        </div>
        <div class="flex flex-wrap items-center gap-2">
            @if ($canEdit)<a class="ui-secondary" href="{{ route('trips.edit', $trip) }}">Reise bearbeiten</a>@endif
            @can('share', $trip)<a class="text-link px-2 py-2" href="#sharing">Teilen</a>@endcan
        </div>
    </header>

    @php
        $sections = ['tagesplan' => 'Tagesplan', 'bookings' => 'Buchungen', 'tasks' => 'Aufgaben', 'documents' => 'Dokumente', 'payments' => 'Zahlungen', 'overview' => 'Reisedetails'];
        $requestedSection = request()->query('bereich');
        $defaultSection = match (true) {
            $errors->hasAny(['email', 'role']) => 'overview',
            $errors->has('booking_documents') || $errors->has('booking_documents.*') => 'bookings',
            is_string($requestedSection) && isset($sections[$requestedSection]) => $requestedSection,
            ! $planning && request()->boolean('liste') => 'bookings',
            default => 'tagesplan',
        };
    @endphp
    <div class="trip-workspace" data-trip-workspace>
        <nav class="trip-nav" aria-label="Bereiche dieser Reise">
            @foreach ($sections as $key => $label)
                <a href="{{ request()->fullUrlWithQuery(['bereich' => $key]) }}#{{ $key }}" data-trip-link="{{ $key }}" @if ($defaultSection === $key) aria-current="location" @endif>
                    <x-ui-icon :name="$key"/>{{ $label }}
                </a>
            @endforeach
        </nav>
        <div class="trip-panes">
            @foreach ($sections as $key => $label)
                <div data-trip-pane="{{ $key }}" @if ($key === $defaultSection) data-default @endif>
                    @include($key === 'tagesplan' ? 'itinerary.plan' : 'trips.'.$key)
                </div>
            @endforeach
        </div>
    </div>
@endsection

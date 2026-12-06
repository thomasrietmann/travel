@extends('layouts.app')

@section('title', 'Buchung erstellen')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}#bookings" class="back-link"><span aria-hidden="true">←</span> Zu den Buchungen</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Buchung erstellen</h1>
        </div>

        <form method="POST" action="{{ route('trips.bookings.store', $trip) }}" enctype="multipart/form-data" class="space-y-6">
            @csrf
            @include('bookings._form')
            <div class="flex justify-end gap-3">
                <a href="{{ route('trips.show', $trip) }}#bookings" class="ui-secondary">Abbrechen</a>
                <button class="ui-primary">Buchung erstellen</button>
            </div>
        </form>
    </div>
@endsection

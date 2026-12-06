@extends('layouts.app')

@section('title', 'Buchung bearbeiten')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}#bookings" class="back-link"><span aria-hidden="true">←</span> Zu den Buchungen</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Buchung bearbeiten</h1>
        </div>

        @if ($booking->category === 'flight')
            <section id="flugstrecken" class="mb-6 rounded-lg border border-slate-200 bg-white p-5">
                <h2 class="mb-3 text-base font-semibold text-slate-950">Flugstrecken im Tagesplan</h2>
                @include('itinerary.flight-import')
                <a href="{{ route('trips.stops.create', [$trip, 'booking' => $booking->id]) }}" class="mt-3 inline-block text-sm font-medium text-slate-700 underline">Teilstrecke manuell hinzufügen</a>
            </section>
        @endif

        <form method="POST" action="{{ route('bookings.update', $booking) }}" enctype="multipart/form-data" class="space-y-6">
            @csrf
            @method('PUT')
            @include('bookings._form')
            <div class="flex flex-col gap-3 sm:flex-row sm:justify-between">
                <button form="delete-booking" class="rounded-md border border-red-200 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">Löschen</button>
                <div class="flex justify-end gap-3">
                    <a href="{{ route('trips.show', $trip) }}#bookings" class="ui-secondary">Abbrechen</a>
                    <button class="ui-primary">Änderungen speichern</button>
                </div>
            </div>
        </form>

        <form id="delete-booking" method="POST" action="{{ route('bookings.destroy', $booking) }}" data-confirm="Buchung wirklich löschen?">
            @csrf
            @method('DELETE')
        </form>
    </div>
@endsection

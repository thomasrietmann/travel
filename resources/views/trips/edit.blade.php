@extends('layouts.app')

@section('title', 'Reise bearbeiten')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}" class="back-link"><span aria-hidden="true">←</span> Zurück zur Reise</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Reise bearbeiten</h1>
        </div>

        <form method="POST" action="{{ route('trips.update', $trip) }}" class="surface p-4 sm:p-6">
            @csrf
            @method('PUT')
            @include('trips._form')
            <div class="mt-6 flex justify-end gap-3">
                <a href="{{ route('trips.show', $trip) }}" class="ui-secondary">Abbrechen</a>
                <button class="ui-primary">Änderungen speichern</button>
            </div>
        </form>
        @can('delete', $trip)
            <details class="form-extra mt-6">
                <summary>Reise löschen</summary>
                <form class="pt-3" method="POST" action="{{ route('trips.destroy', $trip) }}" data-confirm="Reise wirklich löschen?">
                    @csrf @method('DELETE')
                    <p class="mb-3 text-sm text-slate-600">Dabei werden auch die Buchungen, Aufgaben und Dokumente dieser Reise gelöscht.</p>
                    <button class="rounded-md border border-red-300 px-4 py-2 text-sm font-semibold text-red-800">Reise endgültig löschen</button>
                </form>
            </details>
        @endcan
    </div>
@endsection

@extends('layouts.app')

@section('title', 'Aufgabe erstellen')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}#tasks" class="back-link"><span aria-hidden="true">←</span> Zu den Aufgaben</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Aufgabe erstellen</h1>
        </div>

        <form method="POST" action="{{ route('trips.tasks.store', $trip) }}" class="surface p-4 sm:p-6">
            @csrf
            @include('tasks._form')
            <div class="mt-6 flex justify-end gap-3">
                <a href="{{ route('trips.show', $trip) }}#tasks" class="ui-secondary">Abbrechen</a>
                <button class="ui-primary">Aufgabe erstellen</button>
            </div>
        </form>
    </div>
@endsection

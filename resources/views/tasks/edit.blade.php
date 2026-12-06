@extends('layouts.app')

@section('title', 'Aufgabe bearbeiten')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}#tasks" class="back-link"><span aria-hidden="true">←</span> Zu den Aufgaben</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Aufgabe bearbeiten</h1>
        </div>

        <form method="POST" action="{{ route('tasks.update', $task) }}" class="surface p-4 sm:p-6">
            @csrf
            @method('PUT')
            @include('tasks._form')
            <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-between">
                <button form="delete-task" class="rounded-md border border-red-200 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">Löschen</button>
                <div class="flex justify-end gap-3">
                    <a href="{{ route('trips.show', $trip) }}#tasks" class="ui-secondary">Abbrechen</a>
                    <button class="ui-primary">Änderungen speichern</button>
                </div>
            </div>
        </form>

        <form id="delete-task" method="POST" action="{{ route('tasks.destroy', $task) }}" data-confirm="Aufgabe wirklich löschen?">
            @csrf
            @method('DELETE')
        </form>
    </div>
@endsection

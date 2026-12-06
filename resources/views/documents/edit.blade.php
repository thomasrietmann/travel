@extends('layouts.app')

@section('title', 'Dokument bearbeiten')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}#documents" class="back-link"><span aria-hidden="true">←</span> Zu den Dokumenten</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Dokument bearbeiten</h1>
        </div>

        <form method="POST" action="{{ route('documents.update', $document) }}" enctype="multipart/form-data" class="surface p-4 sm:p-6">
            @csrf
            @method('PUT')
            @include('documents._form')
            <div class="mt-6 flex flex-col gap-3 sm:flex-row sm:justify-between">
                <button form="delete-document" class="rounded-md border border-red-200 px-4 py-2 text-sm font-medium text-red-700 hover:bg-red-50">Löschen</button>
                <div class="flex justify-end gap-3">
                    <a href="{{ route('trips.show', $trip) }}#documents" class="ui-secondary">Abbrechen</a>
                    <button class="ui-primary">Änderungen speichern</button>
                </div>
            </div>
        </form>

        <form id="delete-document" method="POST" action="{{ route('documents.destroy', $document) }}" data-confirm="Dokument wirklich löschen?">
            @csrf
            @method('DELETE')
        </form>
    </div>
@endsection

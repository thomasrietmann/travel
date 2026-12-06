@extends('layouts.app')

@section('title', 'Dokument hochladen')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('trips.show', $trip) }}#documents" class="back-link"><span aria-hidden="true">←</span> Zu den Dokumenten</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Dokument hochladen</h1>
        </div>

        <form method="POST" action="{{ route('trips.documents.store', $trip) }}" enctype="multipart/form-data" class="surface p-4 sm:p-6">
            @csrf
            @include('documents._form')
            <div class="mt-6 flex justify-end gap-3">
                <a href="{{ route('trips.show', $trip) }}#documents" class="ui-secondary">Abbrechen</a>
                <button class="ui-primary">Hochladen</button>
            </div>
        </form>
    </div>
@endsection

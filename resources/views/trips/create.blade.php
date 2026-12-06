@extends('layouts.app')

@section('title', 'Reise erstellen')

@section('content')
    <div class="form-page">
        <div class="mb-6">
            <a href="{{ route('dashboard') }}" class="back-link"><span aria-hidden="true">←</span> Alle Reisen</a>
            <h1 class="mt-3 text-3xl font-semibold tracking-tight">Reise erstellen</h1>
        </div>

        <form method="POST" action="{{ route('trips.store') }}" class="surface p-4 sm:p-6">
            @csrf
            @include('trips._form')
            <div class="mt-6 flex justify-end gap-3">
                <a href="{{ route('dashboard') }}" class="ui-secondary">Abbrechen</a>
                <button class="ui-primary">Reise erstellen</button>
            </div>
        </form>
    </div>
@endsection

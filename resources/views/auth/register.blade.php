@extends('layouts.app')

@section('title', 'Konto erstellen')

@section('content')
    <div class="mx-auto max-w-md">
        <div class="mb-8">
            <h1 class="text-3xl font-semibold tracking-tight">Konto erstellen</h1>
        </div>

        <form method="POST" action="{{ route('register') }}" class="surface space-y-5 p-6">
            @csrf

            <div>
                <label for="name" class="block text-sm font-medium text-slate-700">Name</label>
                <input id="name" name="name" autocomplete="name" value="{{ old('name') }}" required class="mt-1 w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="email" class="block text-sm font-medium text-slate-700">E-Mail</label>
                <input id="email" name="email" autocomplete="email" type="email" value="{{ old('email') }}" required class="mt-1 w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password" class="block text-sm font-medium text-slate-700">Passwort</label>
                <input id="password" name="password" autocomplete="new-password" type="password" required class="mt-1 w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('password') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password_confirmation" class="block text-sm font-medium text-slate-700">Passwort bestätigen</label>
                <input id="password_confirmation" name="password_confirmation" autocomplete="new-password" type="password" required class="mt-1 w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
            </div>

            <button class="ui-primary w-full">Registrieren</button>
        </form>
    </div>
@endsection

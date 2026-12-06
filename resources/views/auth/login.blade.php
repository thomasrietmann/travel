@extends('layouts.app')

@section('title', 'Anmelden')

@section('content')
    <div class="mx-auto max-w-md">
        <div class="mb-8">
            <h1 class="text-3xl font-semibold tracking-tight">Anmelden</h1>
        </div>

        <form method="POST" action="{{ route('login') }}" class="surface space-y-5 p-6">
            @csrf

            <div>
                <label for="email" class="block text-sm font-medium text-slate-700">E-Mail</label>
                <input id="email" name="email" autocomplete="username" type="email" value="{{ old('email') }}" required autofocus class="mt-1 w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="password" class="block text-sm font-medium text-slate-700">Passwort</label>
                <input id="password" name="password" autocomplete="current-password" type="password" required class="mt-1 w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('password') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>

            <label class="flex items-center gap-2 text-sm text-slate-600">
                <input type="checkbox" name="remember" class="rounded border-slate-300 text-slate-950 focus:ring-slate-900">
                Angemeldet bleiben
            </label>

            <button class="ui-primary w-full">Anmelden</button>
        </form>
    </div>
@endsection

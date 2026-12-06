@extends('layouts.app')

@section('title', 'Einstellungen')

@section('content')
    <header class="page-heading"><h1>Einstellungen</h1></header>
    <nav class="settings-nav" aria-label="Einstellungsbereiche">
        <a href="#addresses">E-Mail-Adressen</a>
        <a href="#countdown">Countdown-Link</a>
        <a href="#birthdays">Geburtstage</a>
    </nav>
    <div id="addresses" class="grid items-start gap-5 md:grid-cols-2">
        <section class="surface p-6">
            <h2 class="text-lg font-semibold text-slate-950">Anmeldeadresse</h2>
            <p class="mt-2 text-sm text-slate-600">Bestätige diese Adresse, um Buchungsbelege per E-Mail weiterzuleiten.</p>
            <p class="mt-4 rounded-md bg-slate-50 px-3 py-2 text-sm font-medium text-slate-800">{{ $user->email }}</p>
            @if ($user->hasVerifiedEmail())
                <p class="mt-2 text-sm text-green-700">Bestätigt</p>
            @else
                <form method="POST" action="{{ route('verification.send') }}" class="mt-3">@csrf<button class="text-sm underline">Bestätigungsmail senden</button></form>
            @endif
        </section>

        <section class="surface p-6">
            <h2 class="text-lg font-semibold text-slate-950">Weitere E-Mail-Adressen</h2>
            <p class="mt-2 text-sm text-slate-600">Wenn du Mails von einer anderen persönlichen Adresse an {{ config('mail_import.recipient') }} weiterleitest, füge sie hier hinzu.</p>

            <form method="POST" action="{{ route('settings.email-aliases.store') }}" class="mt-5 flex flex-col gap-3 sm:flex-row">
                @csrf
                <div class="flex-1">
                    <label for="email" class="sr-only">E-Mail-Adresse</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" placeholder="name@example.com" class="w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                    @error('email') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
                </div>
                <button class="rounded-md bg-slate-950 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800">Hinzufügen</button>
            </form>

            <div class="mt-6 divide-y divide-slate-100">
                @forelse ($user->emailAliases as $alias)
                    <div class="flex flex-wrap items-center justify-between gap-3 py-3">
                        <span class="text-sm font-medium text-slate-800">{{ $alias->email }} · {{ $alias->verified_at ? 'Bestätigt' : 'Unbestätigt' }}</span>
                        @unless ($alias->verified_at)
                            <form method="POST" action="{{ route('settings.email-aliases.send', $alias) }}">@csrf<button class="text-sm underline">Bestätigung senden</button></form>
                        @endunless
                        <form method="POST" action="{{ route('settings.email-aliases.destroy', $alias) }}">
                            @csrf
                            @method('DELETE')
                            <button class="rounded-md border border-red-200 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50">Entfernen</button>
                        </form>
                    </div>
                @empty
                    <p class="py-4 text-sm text-slate-500">Noch keine zusätzlichen Adressen erfasst.</p>
                @endforelse
            </div>
        </section>
    </div>

    <div class="mt-5">@include('settings.countdown')</div>
    <section id="birthdays" class="surface mt-5 p-6">
        <h2 class="text-lg font-semibold text-slate-950">Geburtstage</h2>
        <p class="mt-2 text-sm text-slate-600">Diese Personen erscheinen auf der Countdown-Seite mit dem jeweils nächsten Geburtstag.</p>

        <form method="POST" action="{{ route('settings.birthdays.store') }}" class="mt-5 grid gap-3 sm:grid-cols-[1fr_220px_auto]">
            @csrf
            <div>
                <label for="birthday_name" class="sr-only">Name</label>
                <input id="birthday_name" name="name" type="text" value="{{ old('name') }}" placeholder="Name" class="w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('name') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <label for="birth_date" class="sr-only">Geburtstag</label>
                <input id="birth_date" name="birth_date" type="date" value="{{ old('birth_date') }}" class="w-full rounded-md border-slate-300 shadow-sm focus:border-slate-900 focus:ring-slate-900">
                @error('birth_date') <p class="mt-1 text-sm text-red-600">{{ $message }}</p> @enderror
            </div>
            <button class="rounded-md bg-slate-950 px-4 py-2 text-sm font-medium text-white hover:bg-slate-800">Hinzufügen</button>
        </form>

        <div class="mt-6 divide-y divide-slate-100">
            @forelse ($user->birthdays as $birthday)
                <div class="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <p class="text-sm font-medium text-slate-800">{{ $birthday->name }}</p>
                        <p class="mt-1 text-sm text-slate-500">{{ $birthday->birth_date->format('d.m.Y') }} - nächster Geburtstag am {{ $birthday->nextBirthdayDate()->format('d.m.Y') }}</p>
                    </div>
                    <form method="POST" action="{{ route('settings.birthdays.destroy', $birthday) }}">
                        @csrf
                        @method('DELETE')
                        <button class="rounded-md border border-red-200 px-3 py-1.5 text-sm font-medium text-red-700 hover:bg-red-50">Entfernen</button>
                    </form>
                </div>
            @empty
                <p class="py-4 text-sm text-slate-500">Noch keine Geburtstage erfasst.</p>
            @endforelse
        </div>
    </section>
@endsection

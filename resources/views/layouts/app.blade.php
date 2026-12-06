<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@hasSection('title')@yield('title') · @endif{{ config('app.name', 'TripControl') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('brand/tripcontrol-icon.svg') }}">
    <link rel="apple-touch-icon" href="{{ asset('brand/apple-touch-icon.png') }}">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('brand/apple-touch-icon-180x180.png') }}">
    <link rel="apple-touch-icon" sizes="167x167" href="{{ asset('brand/apple-touch-icon-167x167.png') }}">
    <link rel="apple-touch-icon" sizes="152x152" href="{{ asset('brand/apple-touch-icon-152x152.png') }}">
    <link rel="apple-touch-icon" sizes="120x120" href="{{ asset('brand/apple-touch-icon-120x120.png') }}">
    <link rel="stylesheet" href="{{ asset('build/app.css') }}?v={{ filemtime(public_path('build/app.css')) }}">
    <script src="{{ asset('assets/app.js') }}?v={{ filemtime(public_path('assets/app.js')) }}" defer></script>
</head>
<body class="app-body min-h-screen antialiased">
    <a class="skip-link" href="#inhalt">Zum Inhalt</a>
    <header class="site-header">
        <div class="site-bar">
            <a href="{{ auth()->user()?->is_admin ? route('admin.dashboard') : route('dashboard') }}" class="site-brand">
                <img src="{{ asset('brand/tripcontrol-logo.svg') }}" alt="TripControl">
            </a>
            @auth
                @php
                    $links = auth()->user()->is_admin
                        ? [['admin.dashboard', 'Benutzer', ['admin.dashboard', 'admin.users.*']], ['admin.mail-import.index', 'E-Mail-Import', ['admin.mail-import.*']]]
                        : [
                            ['dashboard', 'Reisen', ['dashboard', 'trips.*', 'bookings.*', 'stops.*', 'tasks.edit', 'documents.edit']],
                            ['tasks.index', 'Aufgaben', ['tasks.index']],
                            ['imports.index', 'Belegeingang', ['imports.*']],
                            ['documents.index', 'Dokumente', ['documents.index']],
                        ];
                @endphp
                <nav class="site-nav" aria-label="Hauptnavigation">
                    @foreach ($links as [$route, $label, $patterns])
                        <a href="{{ route($route) }}" @if (request()->routeIs(...$patterns)) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
                <details class="account-menu">
                    <summary @class(['is-current' => request()->routeIs('settings.*', 'countdown.index')])>Mehr</summary>
                    <div class="account-popover">
                        <span class="account-name">{{ auth()->user()->name }}</span>
                        @unless (auth()->user()->is_admin)
                            <a href="{{ route('countdown.index') }}" @if (request()->routeIs('countdown.index')) aria-current="page" @endif>Countdown</a>
                            <a href="{{ route('settings.index') }}" @if (request()->routeIs('settings.*')) aria-current="page" @endif>Einstellungen</a>
                        @endunless
                        <form method="POST" action="{{ route('logout') }}">@csrf<button>Abmelden</button></form>
                    </div>
                </details>
            @else
                <nav class="guest-nav" aria-label="Konto">
                    <a href="{{ route('login') }}">Anmelden</a>
                    <a href="{{ route('register') }}" class="ui-secondary">Registrieren</a>
                </nav>
            @endauth
        </div>
    </header>

    <main id="inhalt" tabindex="-1" class="app-main mx-auto max-w-7xl px-4 py-6 sm:px-6 sm:py-8 lg:px-8">
        @if (session('status'))
            <div role="status" class="mb-6 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                {{ session('status') }}
            </div>
        @endif

        @if (session('error') && ! request()->routeIs('trips.planner.show'))
            <div role="alert" class="mb-6 rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">
                {{ session('error') }}
            </div>
        @endif

        @yield('content')
    </main>
</body>
</html>

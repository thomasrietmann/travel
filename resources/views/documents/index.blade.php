@extends('layouts.app')

@section('title', 'Dokumente')

@section('content')
    <header class="page-heading"><h1>Alle Dokumente</h1></header>
    <form method="GET" action="{{ route('documents.index') }}" role="search" class="surface trip-search mb-5 pb-5">
        <x-library-search id="document-search" label="Dokument suchen" placeholder="Dokument, Buchung oder Reise" :value="$query"/>
        @if ($query !== '')<a href="{{ route('documents.index') }}" class="text-link mt-3 inline-block">Suche zurücksetzen</a>@endif
    </form>

    @if ($documentsByTrip->isEmpty())
        <div class="surface p-6">
            <h2 class="text-lg font-semibold">{{ $query === '' ? 'Keine Dokumente vorhanden' : 'Keine passenden Dokumente' }}</h2>
            @if ($query === '')
                <p class="mt-2 text-sm text-slate-600">Lade Dokumente im Bereich «Dokumente» deiner Reise hoch.</p>
                <a class="text-link mt-3 inline-block" href="{{ route('dashboard') }}">Zu meinen Reisen</a>
            @endif
        </div>
    @else
        <div class="space-y-5">
            @foreach ($documentsByTrip as $documents)
                @php($trip = $documents->first()->trip)

                <section class="surface overflow-hidden">
                    <div class="flex flex-col gap-2 border-b border-slate-200 bg-slate-50 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                        <div>
                            <h2 class="text-lg font-semibold text-slate-950">{{ $trip->title }}</h2>
                            <p class="mt-1 text-sm text-slate-500">@if ($trip->destination){{ $trip->destination }} · @endif{{ $documents->count() }} {{ $documents->count() === 1 ? 'Dokument' : 'Dokumente' }}</p>
                        </div>
                        <a href="{{ route('trips.show', $trip) }}#documents" class="text-sm font-medium text-slate-700 hover:text-slate-950 hover:underline">Dokumente der Reise</a>
                    </div>

                    <div class="divide-y divide-slate-100">
                        @foreach ($documents as $document)
                            <div class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-center sm:justify-between">
                                <div>
                                    <a href="{{ route('documents.download', $document) }}" class="font-medium text-slate-950 hover:underline">{{ $document->title }}</a>
                                    <p class="mt-1 text-sm text-slate-500">
                                        {{ $document->document_type_label }}
                                        @if ($document->booking)
                                            · {{ $document->booking->title }}
                                        @endif
                                        · {{ $document->created_at?->format('d.m.Y') ?? '-' }}
                                    </p>
                                    @if ($document->notes)
                                        <p class="mt-1 max-w-xl text-sm text-slate-500">{{ $document->notes }}</p>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
    @endif
@endsection

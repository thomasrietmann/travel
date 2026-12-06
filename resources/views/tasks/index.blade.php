@extends('layouts.app')
@section('title', 'Offene Aufgaben')

@section('content')
    <header class="page-heading"><h1>Offene Aufgaben</h1></header>
    @if ($tasks->isEmpty())
        <section class="surface p-6">
            <h2 class="text-lg font-semibold">Keine offenen Aufgaben</h2>
            <p class="mt-2 text-sm text-slate-600">Aufgaben kannst du in der jeweiligen Reise anlegen.</p>
            <a href="{{ route('dashboard') }}" class="text-link mt-3 inline-block">Zu meinen Reisen</a>
        </section>
    @else
        <ul class="surface divide-y divide-slate-200">
            @foreach ($tasks as $task)
                <li class="task-line">
                    <div class="min-w-0">
                        <a class="font-semibold hover:underline" href="{{ route('trips.show', $task->trip) }}#task-{{ $task->id }}">{{ $task->title }}</a>
                        <p class="mt-1 text-sm text-slate-600">{{ $task->trip->title }} · Priorität {{ $task->priority_label }}</p>
                        @if ($task->notes)<p class="mt-1 text-sm text-slate-600">{{ $task->notes }}</p>@endif
                    </div>
                    <span @class(['task-due', 'deadline-urgent' => $task->due_date?->lte(today())])>
                        <x-ui-icon name="clock"/>
                        @if ($task->due_date)
                            {{ $task->due_date->lt(today()) ? 'Überfällig seit' : ($task->due_date->isToday() ? 'Heute fällig ·' : 'Fällig am') }} {{ $task->due_date->format('d.m.Y') }}
                        @else
                            Termin offen
                        @endif
                    </span>
                    @can('update', $task) @include('tasks.actions', ['from' => 'tasks']) @endcan
                </li>
            @endforeach
        </ul>
    @endif
@endsection

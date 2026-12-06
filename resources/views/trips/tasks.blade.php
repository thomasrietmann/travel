<section id="tasks" tabindex="-1" class="surface">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-5">
        <h2 class="text-lg font-semibold">Aufgaben</h2>
        @if ($canEdit)
            <a href="{{ route('trips.tasks.create', $trip) }}" class="ui-primary">Neue Aufgabe</a>
        @endif
    </div>
    <div class="divide-y divide-slate-100">
        @forelse ($trip->tasks as $task)
            <div id="task-{{ $task->id }}" class="flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <p class="font-medium text-slate-950">{{ $task->title }}</p>
                    <p class="mt-1 text-sm text-slate-500">Priorität {{ $task->priority_label }} · {{ $task->status_label }} · {{ $task->due_date?->format('d.m.Y') ?? 'Termin offen' }}</p>
                </div>
                @if ($canEdit)
                    @include('tasks.actions', ['from' => 'trip'])
                @endif
            </div>
        @empty
            <p class="p-5 text-sm text-slate-500">Keine Aufgaben vorhanden.</p>
        @endforelse
    </div>
</section>

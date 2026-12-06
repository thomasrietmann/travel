<div class="flex flex-wrap items-center gap-3">
    <form method="POST" action="{{ route('tasks.status', $task) }}">
        @csrf @method('PATCH')
        <input type="hidden" name="from" value="{{ $from }}">
        <input type="hidden" name="status" value="{{ $task->status === 'open' ? 'done' : 'open' }}">
        <button class="ui-secondary" aria-label="{{ $task->title }} {{ $task->status === 'open' ? 'abhaken' : 'wieder öffnen' }}">{{ $task->status === 'open' ? 'Abhaken' : 'Wieder öffnen' }}</button>
    </form>
    <a class="text-link" href="{{ route('tasks.edit', $task) }}" aria-label="{{ $task->title }} bearbeiten">Bearbeiten</a>
</div>

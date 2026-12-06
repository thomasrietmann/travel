<section id="documents" tabindex="-1" class="surface">
    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-slate-200 p-5">
        <h2 class="text-lg font-semibold">Dokumente</h2>
        @if ($canEdit)
            <a href="{{ route('trips.documents.create', $trip) }}" class="ui-primary">Dokument hochladen</a>
        @endif
    </div>
    <div class="divide-y divide-slate-100">
        @forelse ($trip->documents as $document)
            <div class="flex flex-col gap-3 p-5 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <a href="{{ route('documents.download', $document) }}" class="font-medium text-slate-950 hover:underline">{{ $document->title }}</a>
                    <p class="mt-1 text-sm text-slate-500">{{ $document->document_type_label }}@if ($document->booking) - {{ $document->booking->title }} @endif</p>
                </div>
                @if ($canEdit)
                    <a href="{{ route('documents.edit', $document) }}" class="text-sm font-medium text-slate-700 hover:text-slate-950">Bearbeiten</a>
                @endif
            </div>
        @empty
            <p class="p-5 text-sm text-slate-500">Keine Dokumente vorhanden.</p>
        @endforelse
    </div>
</section>

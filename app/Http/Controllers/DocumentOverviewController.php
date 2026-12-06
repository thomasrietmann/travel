<?php

namespace App\Http\Controllers;

use App\Models\Document;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

class DocumentOverviewController extends Controller
{
    public function __invoke(Request $request): View
    {
        $query = is_string($request->query('q')) ? trim($request->query('q')) : '';
        $documentsByTrip = Document::query()
            ->with(['trip', 'booking'])
            ->whereHas('trip', fn ($query) => $query->visibleTo($request->user()))
            ->get()
            ->when($query !== '', fn ($documents) => $documents->filter(fn (Document $document) =>
                Str::contains($document->title, $query, ignoreCase: true)
                || Str::contains($document->trip->title, $query, ignoreCase: true)
                || Str::contains($document->booking?->title ?? '', $query, ignoreCase: true)
            ))
            ->groupBy('trip_id')
            ->sortBy(fn (Collection $documents) => $this->tripSortKey($documents->first()->trip))
            ->map(fn (Collection $documents) => $documents->sortByDesc('created_at')->values());

        return view('documents.index', [
            'documentsByTrip' => $documentsByTrip,
            'query' => $query,
        ]);
    }

    private function tripSortKey($trip): string
    {
        $startDate = $trip->start_date;

        if ($startDate && $startDate->isFuture()) {
            return '0-'.$startDate->format('Ymd').'-'.strtolower($trip->title);
        }

        if ($startDate && $trip->is_active) {
            return '0-'.$startDate->format('Ymd').'-'.strtolower($trip->title);
        }

        if ($startDate) {
            return '1-'.$startDate->format('Ymd').'-'.strtolower($trip->title);
        }

        return '2-99999999-'.strtolower($trip->title);
    }
}

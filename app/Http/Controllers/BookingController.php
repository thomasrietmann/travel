<?php

namespace App\Http\Controllers;

use App\Http\Requests\BookingRequest;
use App\Models\Booking;
use App\Models\Trip;
use App\Services\DocumentStorage;
use App\Services\TripSummaryGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use Throwable;

class BookingController extends Controller
{
    public function __construct(private readonly DocumentStorage $storage) {}

    public function create(Trip $trip): View
    {
        $this->authorize('update', $trip);

        return view('bookings.create', [
            'trip' => $trip,
            'booking' => new Booking([
                'start_date' => $trip->start_date,
            ]),
        ]);
    }

    public function store(BookingRequest $request, Trip $trip, TripSummaryGenerator $summaryGenerator): RedirectResponse
    {
        $this->authorize('update', $trip);

        $booking = $this->storage->transaction(function () use ($request, $trip): Booking {
            $booking = $trip->bookings()->create($this->bookingData($request));
            $this->storeDocument($request, $trip, $booking);

            return $booking;
        });
        $this->regenerateSummary($summaryGenerator, $trip);

        return redirect()->route('trips.show', $trip)->withFragment('booking-'.$booking->id)->with('status', 'Buchung wurde erstellt.');
    }

    public function edit(Booking $booking): View
    {
        $this->authorize('update', $booking);

        return view('bookings.edit', [
            'trip' => $booking->trip,
            'booking' => $booking->load(['documents', 'flightExtractions', 'stops' => fn ($query) => $query->orderBy('start_date')->orderBy('start_time')]),
        ]);
    }

    public function update(BookingRequest $request, Booking $booking): RedirectResponse
    {
        $this->authorize('update', $booking);

        $this->storage->transaction(function () use ($request, $booking): void {
            $booking = Booking::query()->lockForUpdate()->findOrFail($booking->id);
            $booking->updateWithItinerary($this->bookingData($request));
            $this->storeDocument($request, $booking->trip, $booking);
        });

        return redirect()->route('trips.show', $booking->trip)->withFragment('booking-'.$booking->id)->with('status', 'Buchung wurde aktualisiert.');
    }

    public function destroy(Booking $booking): RedirectResponse
    {
        $this->authorize('delete', $booking);

        $trip = $booking->trip;
        $booking->delete();

        return redirect()->route('trips.show', $trip)->withFragment('bookings')->with('status', 'Buchung wurde gelöscht.');
    }

    private function bookingData(BookingRequest $request): array
    {
        return collect($request->validated())
            ->except(['document_title', 'document_type', 'document_file', 'document_notes'])
            ->all();
    }

    private function storeDocument(BookingRequest $request, Trip $trip, Booking $booking): void
    {
        if (! $request->hasFile('document_file')) {
            return;
        }

        $trip->documents()->create([
            'booking_id' => $booking->id,
            'title' => $request->input('document_title') ?: $booking->title,
            'file_path' => $this->storage->upload($trip->id, $request->file('document_file')),
            'document_type' => $request->input('document_type', 'confirmation'),
            'notes' => $request->input('document_notes'),
        ]);
    }

    private function regenerateSummary(TripSummaryGenerator $summaryGenerator, Trip $trip): void
    {
        try {
            $summaryGenerator->regenerate($trip->refresh());
        } catch (Throwable) {
            // Eine Buchung soll nicht scheitern, nur weil die AI-Summary nicht erstellt werden konnte.
        }
    }
}

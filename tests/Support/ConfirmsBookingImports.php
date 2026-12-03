<?php

namespace Tests\Support;

use App\Models\BookingImport;
use App\Models\Trip;

trait ConfirmsBookingImports
{
    private function confirmDraft(Trip $trip, array $overrides = []): BookingImport
    {
        $draft = BookingImport::where('status', 'review')->sole();
        $data = $draft->extracted;
        $values = $overrides + [
            'mode' => 'new', 'trip_choice' => (string) $trip->id, 'category' => $data['category'] ?? 'ticket',
            'title' => $data['title'], 'amount' => '50.00', 'currency' => 'CHF',
            'payment_status' => 'unpaid', 'booking_status' => 'confirmed', 'apply_segments' => 1,
        ];
        $this->actingAs($trip->user)->post(route('imports.confirm', $draft), $values)->assertSessionHasNoErrors()->assertRedirect();

        return $draft->refresh();
    }
}

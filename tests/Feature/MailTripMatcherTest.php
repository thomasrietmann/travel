<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Models\User;
use App\Services\MailTripMatcher;
use Tests\TestCase;

class MailTripMatcherTest extends TestCase
{
    public function test_full_coverage_is_required_and_partial_or_read_only_matches_prevent_automatic_writes(): void
    {
        $user = User::factory()->create();
        $matcher = new MailTripMatcher;
        $booking = ['start_date' => '2027-05-19', 'end_date' => '2027-05-25'];
        $own = Trip::factory()->for($user)->create($booking);
        $other = Trip::factory()->create(['start_date' => '2027-05-25', 'end_date' => '2027-06-01']);
        $this->assertSame(['trip_choice' => (string) $own->id], $matcher->automaticChoice($user, $booking));

        $other->sharedUsers()->attach($user, ['role' => 'reader']);
        $this->assertNull($matcher->automaticChoice($user, $booking));
        $this->assertEquals([$own->id], $matcher->candidateTrips($user, $booking)->modelKeys());
        $own->delete();
        $this->assertNull($matcher->automaticChoice($user, $booking));
        $other->sharedUsers()->updateExistingPivot($user->id, ['role' => 'editor']);
        $this->assertNull($matcher->automaticChoice($user, $booking));
        $other->update($booking);
        $this->assertSame(['trip_choice' => (string) $other->id], $matcher->automaticChoice($user, $booking));
    }

    public function test_new_trip_uses_service_dates_including_dated_tickets_and_single_day_trips(): void
    {
        $user = User::factory()->create();
        $matcher = new MailTripMatcher;
        $choice = $matcher->automaticChoice($user, ['category' => 'ticket', 'start_date' => '2027-05-19',
            'trip_destination' => 'Madeira', 'due_date' => '2026-12-21']);
        $this->assertSame(['trip_choice' => 'new', 'new_trip_title' => 'Madeira', 'new_trip_type' => 'other',
            'new_trip_destination' => 'Madeira', 'new_trip_start' => '2027-05-19', 'new_trip_end' => '2027-05-19'], $choice);

        $daytrip = Trip::factory()->for($user)->create(['type' => 'daytrip', 'start_date' => null, 'end_date' => '2027-05-19']);
        $this->assertSame(['trip_choice' => (string) $daytrip->id], $matcher->automaticChoice($user, [
            'trip_type' => 'daytrip', 'trip_start_date' => '2027-05-19',
        ]));
    }

    public function test_legacy_id_fallback_and_uncertain_dates_remain_manual(): void
    {
        $user = User::factory()->create();
        $trip = Trip::factory()->for($user)->create();
        $matcher = new MailTripMatcher;
        $this->assertEquals([$trip->id], $matcher->candidateTrips($user, ['trip_id' => $trip->id])->modelKeys());
        foreach ([
            ['trip_id' => $trip->id, 'due_date' => '2027-05-19'],
            ['start_date' => '2027-02-30', 'end_date' => '2027-03-01'],
            ['start_date' => '2027-05-29', 'end_date' => '2027-05-26'],
            ['start_date' => '2027-05-19', 'category' => 'hotel'],
            ['trip_end_date' => '2027-05-21'],
            ['start_date' => '2027-05-19', 'end_date' => '2027-05-21', 'trip_start_date' => '2027-06-01'],
        ] as $data) {
            $this->assertNull($matcher->automaticChoice($user, $data));
        }

        $choice = $matcher->automaticChoice($user, ['trip_start_date' => '2032-06-01', 'trip_end_date' => '2032-06-03']);
        $this->assertSame('new', $choice['trip_choice']);
        $this->assertSame('2032-06-01', $choice['new_trip_start']);
        $this->assertSame('2032-06-03', $choice['new_trip_end']);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Trip;
use App\Services\TripPlanningConstraints;
use App\Services\TripPlanningContext;
use Tests\TestCase;

class TripPlanningConstraintsTest extends TestCase
{
    private function trip(): Trip
    {
        return Trip::factory()->create(['type' => 'roadtrip', 'start_date' => '2027-06-01', 'end_date' => '2027-06-30']);
    }

    private function idea(string $category, ?string $date, string $title, ?string $from = null, ?string $to = null): array
    {
        return ['category' => $category, 'date' => $date, 'title' => $title, 'from_location' => $from, 'to_location' => $to];
    }

    private function review(Trip $trip, array $ideas): array
    {
        return (new TripPlanningConstraints)->review((new TripPlanningContext)->forTrip($trip), [
            'suggestions' => $ideas, 'questions' => ['Wie viel Zeit möchtest du dafür einplanen?'],
        ]);
    }

    public function test_checkouts_camper_nights_and_individually_accepted_hotel_ideas_are_respected(): void
    {
        $trip = $this->trip();
        $trip->bookings()->create(['category' => 'hotel', 'title' => 'Parkhotel', 'start_date' => '2027-06-04', 'end_date' => '2027-06-06']);
        $trip->bookings()->create(['category' => 'camper', 'title' => 'Familiencamper', 'start_date' => '2027-06-09', 'end_date' => '2027-06-11']);
        $chosen = $trip->stops()->create(['kind' => 'stop', 'title' => 'Hafenhotel', 'start_date' => '2027-06-12']);
        $chosen->forceFill(['planning_category' => 'hotel'])->save();
        $days = ['04', '05', '06', '09', '10', '11', '12', '13'];
        $ideas = array_map(fn ($day) => $this->idea('hotel', '2027-06-'.$day, 'Andere Unterkunft'), $days);
        $result = $this->review($trip, $ideas);

        $this->assertSame(['2027-06-06', '2027-06-11', '2027-06-13'], array_column($result['suggestions'], 'date'));
        $this->assertStringContainsString('Parkhotel', implode(' ', $result['suggestions'][0]['anchors']));
        $this->assertStringContainsString('06.06.2027', implode(' ', $result['suggestions'][0]['anchors']));
    }

    public function test_specific_flight_legs_keep_local_days_and_zones_and_leave_other_days_available(): void
    {
        $trip = $this->trip();
        $flight = $trip->bookings()->create([
            'category' => 'flight', 'title' => 'Hin- und Rückflug', 'start_date' => '2027-06-02', 'end_date' => '2027-06-15',
        ]);
        $trip->stops()->create([
            'booking_id' => $flight->id, 'title' => 'LX 42', 'start_date' => '2027-06-02', 'start_time' => '18:10',
            'start_timezone' => 'America/Los_Angeles', 'start_location' => 'SFO',
            'end_date' => '2027-06-03', 'end_time' => '13:30', 'end_timezone' => 'Europe/Zurich', 'end_location' => 'ZRH',
        ]);
        $result = $this->review($trip, [
            $this->idea('flight', '2027-06-02', 'Anderer Hinflug'), $this->idea('flight', '2027-06-03', 'Flug am Landetag'),
            $this->idea('meal', '2027-06-03', 'Abendessen'), $this->idea('flight', '2027-06-08', 'Anschluss für eine weitere Etappe'),
            $this->idea('flight', '2027-06-15', 'Anderer Rückflug'),
        ]);

        $this->assertSame(['Abendessen', 'Anschluss für eine weitere Etappe'], array_column($result['suggestions'], 'title'));
        $anchor = implode(' ', $result['suggestions'][0]['anchors']);
        $this->assertStringContainsString('02.06.2027 18:10 America/Los_Angeles SFO', $anchor);
        $this->assertStringContainsString('03.06.2027 13:30 Europe/Zurich ZRH', $anchor);
        $this->assertSame([], $result['suggestions'][1]['anchors']);
        $this->assertStringContainsString('Abflug- und Ankunftszeiten', implode(' ', $result['questions']));
    }

    public function test_existing_drives_block_the_same_direction_and_fully_occupied_transit_days(): void
    {
        $trip = $this->trip();
        $trip->stops()->create([
            'kind' => 'drive', 'title' => 'Transfer', 'start_date' => '2027-06-02', 'start_time' => '20:00',
            'start_timezone' => 'Europe/Zurich', 'start_location' => 'Hotel', 'end_location' => 'Park', 'duration_minutes' => 1800,
        ]);
        $trip->stops()->create(['kind' => 'activity', 'title' => 'Fixes Mittagessen', 'start_date' => '2027-06-04']);
        $ideas = [
            $this->idea('drive', '2027-06-02', 'Hinfahrt', ' HOTEL ', 'Park'), $this->idea('activity', '2027-06-03', 'Parkbesuch'),
            $this->idea('meal', '2027-06-04', 'Fixes Mittagessen'), $this->idea('drive', '2027-06-04', 'Rückfahrt', 'Park', 'Hotel'),
            $this->idea('drive', '2027-06-04', 'Noch eine Rückfahrt', 'Park', 'Hotel'), $this->idea('meal', '2027-07-01', 'Zu spät'),
        ];
        $result = $this->review($trip, $ideas);

        $this->assertSame(['Rückfahrt'], array_column($result['suggestions'], 'title'));
        $this->assertStringContainsString('04.06.2027 02:00 Europe/Zurich', implode(' ', $result['suggestions'][0]['anchors']));
        $this->assertStringContainsString('Fixes Mittagessen', implode(' ', $result['suggestions'][0]['anchors']));
    }

    public function test_unplaced_and_range_tickets_raise_questions_and_leave_room_for_other_planning(): void
    {
        $trip = $this->trip();
        $ticket = $trip->bookings()->create(['category' => 'ticket', 'title' => 'Parkpass', 'booking_status' => 'requested']);
        $ideas = [$this->idea('activity', '2027-06-08', 'Zoobesuch'), $this->idea('meal', '2027-06-08', 'Familienrestaurant')];
        $result = $this->review($trip, $ideas);
        $this->assertSame(['Familienrestaurant'], array_column($result['suggestions'], 'title'));
        $this->assertContains('Wann ist «Parkpass» eingeplant?', $result['questions']);
        $this->assertContains('Wie viel Zeit möchtest du dafür einplanen?', $result['questions']);
        $this->assertStringContainsString('Datum offen', implode(' ', $result['suggestions'][0]['anchors']));

        $ticket->update(['start_date' => '2027-06-08', 'end_date' => '2027-06-10']);
        $ideas[] = $this->idea('activity', '2027-06-11', 'Museumsbesuch');
        $result = $this->review($trip, $ideas);
        $this->assertSame(['Familienrestaurant', 'Museumsbesuch'], array_column($result['suggestions'], 'title'));
        $this->assertContains('An welchem Tag des Gültigkeitszeitraums möchtest du «Parkpass» einplanen?', $result['questions']);

        $trip->stops()->create(['booking_id' => $ticket->id, 'title' => 'Parkbesuch', 'start_date' => '2027-06-09']);
        $result = $this->review($trip, $ideas);
        $this->assertSame(['Zoobesuch', 'Familienrestaurant', 'Museumsbesuch'], array_column($result['suggestions'], 'title'));
    }

    public function test_manual_all_day_visit_takes_priority_and_allows_meal_planning(): void
    {
        $trip = $this->trip();
        $trip->stops()->create([
            'kind' => 'activity', 'title' => 'Ganzer Tag im Park', 'start_date' => '2027-06-08',
            'start_time' => '00:00', 'end_date' => '2027-06-08', 'end_time' => '23:59',
        ]);
        $result = $this->review($trip, [
            $this->idea('activity', '2027-06-08', 'Museum'), $this->idea('meal', '2027-06-08', 'Essen im Park'),
        ]);
        $this->assertSame(['Essen im Park'], array_column($result['suggestions'], 'title'));
        $this->assertStringContainsString('Ganzer Tag im Park', implode(' ', $result['suggestions'][0]['anchors']));
    }

    public function test_a_single_daytrip_date_bounds_both_ends_but_an_explicit_range_is_retained(): void
    {
        $trip = $this->trip();
        $ideas = [
            $this->idea('meal', '2027-06-07', 'Vortag'), $this->idea('meal', '2027-06-08', 'Ausflugstag'),
            $this->idea('meal', '2027-06-09', 'Folgetag'),
        ];
        foreach (['start_date', 'end_date'] as $field) {
            $trip->update(['type' => 'daytrip', 'start_date' => null, 'end_date' => null, $field => '2027-06-08']);
            $context = (new TripPlanningContext)->forTrip($trip);
            $this->assertSame('2027-06-08', $context['trip']['start_date']);
            $this->assertSame('2027-06-08', $context['trip']['end_date']);
            $this->assertNull($trip->fresh()->getAttribute($field === 'start_date' ? 'end_date' : 'start_date'));
            $result = $this->review($trip, $ideas);
            $this->assertSame(['Ausflugstag'], array_column($result['suggestions'], 'title'));
        }
        $trip->update(['start_date' => '2027-06-08', 'end_date' => '2027-06-09']);
        $result = $this->review($trip, $ideas);
        $this->assertSame(['Ausflugstag', 'Folgetag'], array_column($result['suggestions'], 'title'));
        $this->assertStringContainsString('Tagestrip mit mehreren Reisetagen', implode(' ', $result['questions']));
    }
}

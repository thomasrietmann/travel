<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Document;
use App\Models\Task;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TripReviewTest extends TestCase
{
    public function test_overdue_today_and_future_only_include_actionable_items_in_local_time(): void
    {
        $this->travelTo(Carbon::parse('2027-06-10 17:00', 'Europe/Zurich'));
        $trip = Trip::factory()->create();
        $create = fn (string $title, array $values) => Booking::factory()->for($trip)->create($values + [
            'title' => $title, 'booking_status' => 'confirmed', 'payment_status' => 'unpaid',
            'due_date' => null, 'cancellation_deadline' => null, 'amount' => 800, 'currency' => 'CHF',
        ]);
        $create('Erledigtes Hotel', ['payment_status' => 'paid', 'due_date' => '2027-05-01', 'cancellation_deadline' => '2027-06-09']);
        $car = $create('Mietwagen', ['due_date' => '2027-06-11', 'payment_status' => 'partially_paid', 'deposit_amount' => 200]);
        $unknown = $create('Fähre', ['payment_status' => 'partially_paid', 'due_date' => '2027-06-10']);
        $create('Museum', ['payment_status' => 'paid', 'cancellation_deadline' => '2027-06-12', 'amount' => 0]);
        $create('Stornierte Tour', ['booking_status' => 'cancelled', 'due_date' => '2027-06-01', 'cancellation_fee' => 25, 'refund_amount' => 45]);
        $task = Task::factory()->for($trip)->create(['status' => 'open', 'due_date' => '2027-06-09']);
        Task::factory()->for($trip)->create(['status' => 'done', 'due_date' => '2027-06-01']);

        $this->assertSame(['Überfällig', 'Heute', 'Demnächst', 'Demnächst'], $trip->deadlines->pluck('group')->all());
        $this->assertSame(['task-'.$task->id, 'booking-'.$unknown->id, 'booking-'.$car->id], $trip->deadlines->take(3)->pluck('anchor')->all());
        $this->assertSame(600.0, $trip->open_amount_chf);
        $this->assertSame(1000.0, $trip->paid_amount_chf);
        $this->assertSame([$unknown->id], $trip->unclear_balances->values()->modelKeys());
        $this->actingAs($trip->user)->get(route('trips.show', $trip))->assertOk()->assertSeeText('2 von 4')
            ->assertSeeText('Stornogebühr')->assertSeeText('25.00 CHF')->assertSeeText('45.00 CHF')
            ->assertSeeText('Restbetrag klären')->assertSeeText('Mietwagen · bezahlen');
        $this->get(route('dashboard'))->assertSee(route('trips.show', [$trip, 'liste' => 1]).'#task-'.$task->id)
            ->assertSeeText('Heute · 10.06.2027')->assertSeeText('Demnächst · 11.06.2027');
        $task->update(['status' => 'done']);
        $this->assertSame('Heute fällig', $trip->fresh()->traffic_light_label);
    }

    public function test_reversed_dates_return_both_inputs_and_existing_dates_survive_rejection(): void
    {
        $trip = Trip::factory()->create(['start_date' => '2027-06-10', 'end_date' => '2027-06-17']);
        $booking = Booking::factory()->for($trip)->create(['start_date' => '2027-06-10', 'end_date' => '2027-06-17']);
        $this->actingAs($trip->user);
        foreach ([$trip, $booking] as $model) {
            $route = $model instanceof Trip ? 'trips.update' : 'bookings.update';
            $data = ['start_date' => '2027-06-18', 'end_date' => '2027-06-17'] + $model->getAttributes();
            $this->put(route($route, $model), $data)->assertSessionHasErrors('end_date')
                ->assertSessionHasInput('start_date', '2027-06-18')->assertSessionHasInput('end_date', '2027-06-17');
            $this->assertSame('2027-06-10', $model->fresh()->start_date->toDateString());
        }
    }

    public function test_reader_can_open_documents_but_only_an_owner_can_grant_or_change_edit_access(): void
    {
        $trip = Trip::factory()->create();
        $member = User::factory()->create();
        $booking = Booking::factory()->for($trip)->create(['category' => 'flight']);
        $task = Task::factory()->for($trip)->create();
        $file = Document::factory()->for($trip)->for($booking)->create();
        Storage::disk('local')->put($file->file_path, '%PDF-1.4');
        $this->actingAs($trip->user)->post(route('trips.shares.store', $trip), ['email' => strtoupper($member->email), 'role' => 'reader'])->assertSessionHasNoErrors();
        $this->actingAs($member)->get(route('trips.show', [$trip, 'liste' => 1]))->assertOk()->assertSeeText('Kann lesen')
            ->assertDontSee(route('trips.edit', $trip))->assertDontSee(route('bookings.edit', $booking))->assertDontSee(route('trips.stops.create', $trip));
        $this->get(route('documents.download', $file))->assertDownload();
        $this->post(route('trips.bookings.import', $trip))->assertForbidden();
        $this->post(route('trips.stops.store', $trip))->assertForbidden();
        $this->post(route('bookings.flights.import', $booking))->assertForbidden();
        $this->put(route('bookings.update', $booking))->assertForbidden();
        $this->put(route('tasks.update', $task))->assertForbidden();
        $this->delete(route('documents.destroy', $file))->assertForbidden();
        $this->patch(route('trips.shares.update', [$trip, $member]), ['role' => 'editor'])->assertForbidden();
        $this->actingAs($trip->user)->patch(route('trips.shares.update', [$trip, $member]), ['role' => 'editor'])->assertSessionHasNoErrors();
        $this->actingAs($member)->get(route('bookings.edit', $booking))->assertOk();
        $this->delete(route('trips.destroy', $trip))->assertForbidden();
    }

    public function test_countdown_preview_selection_and_live_permissions_match_the_public_page(): void
    {
        $user = User::factory()->create();
        $mine = Trip::factory()->for($user)->create(['title' => 'Meine gewählte Reise']);
        $other = Trip::factory()->for($user)->create(['title' => 'Meine private Reise']);
        $shared = Trip::factory()->create(['title' => 'Geteilte Reise']);
        $foreign = Trip::factory()->create(['title' => 'Fremde Reise']);
        $shared->sharedUsers()->attach($user, ['role' => 'reader']);
        $user->birthdays()->create(['name' => 'Geburtstag Nora', 'birth_date' => '1986-07-31']);
        $selection = ['trip_ids' => [$mine->id, $shared->id]];
        $this->actingAs($user)->post(route('settings.countdown.preview'), $selection)->assertOk()
            ->assertSeeText($mine->title)->assertSeeText($shared->title)->assertDontSeeText($other->title)->assertDontSeeText('Geburtstag Nora');
        $this->assertNull($user->fresh()->countdown_share_token);
        $this->put(route('settings.countdown.save'), ['trip_ids' => [$foreign->id]])->assertSessionHasErrors('trip_ids');
        $this->put(route('settings.countdown.save'), $selection)->assertSessionHasNoErrors();
        $token = $user->fresh()->countdown_share_token;
        $this->get(route('countdown.public', $token))->assertOk()->assertSeeText($shared->title)->assertDontSeeText($other->title)
            ->assertDontSeeText('Geburtstag Nora')->assertDontSeeText('Empfängervorschau');
        $shared->sharedUsers()->detach($user);
        $this->get(route('countdown.public', $token))->assertDontSeeText($shared->title);
        $this->put(route('settings.countdown.save'), ['trip_ids' => [$other->id], 'include_birthdays' => 1])->assertSessionHasNoErrors();
        $this->get(route('countdown.public', $token))->assertSeeText('Geburtstag Nora')->assertSeeText($other->title)->assertDontSeeText($mine->title);
        $this->delete(route('settings.countdown.revoke'))->assertRedirect();
        $this->get(route('countdown.public', $token))->assertNotFound();
    }
}

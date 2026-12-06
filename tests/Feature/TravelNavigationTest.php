<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Task;
use App\Models\Trip;
use App\Models\User;
use Tests\TestCase;

class TravelNavigationTest extends TestCase
{
    public function test_dashboard_prioritises_current_travel_and_scopes_search_and_deadlines_to_visible_trips(): void
    {
        $user = User::factory()->create();
        $active = Trip::factory()->for($user)->create(['start_date' => today()->subDay(), 'end_date' => today(), 'status' => 'booked']);
        $old = Trip::factory()->for($user)->create(['title' => 'Bahnreise', 'destination' => 'Zürich', 'start_date' => today()->subWeek(), 'end_date' => today()->subDays(4)]);
        $undated = Trip::factory()->for($user)->create(['start_date' => null, 'end_date' => null, 'status' => 'idea']);
        $shared = Trip::factory()->create(['title' => 'Gemeinsame Ferien', 'destination' => 'Zürich', 'status' => 'planned']);
        $shared->sharedUsers()->attach($user, ['role' => 'reader']);
        $hidden = Trip::factory()->create(['title' => 'Private Reise', 'destination' => 'Zürich']);
        Task::factory()->for($hidden)->create(['title' => 'Private Frist', 'due_date' => today(), 'status' => 'open']);

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertViewHas('featured', fn ($trip) => $active->is($trip))
            ->assertSeeText($undated->title)->assertSeeText($shared->title)
            ->assertDontSeeText($old->title)->assertDontSeeText('Private Frist');

        $this->get(route('dashboard', ['q' => 'ZÜRICH']))->assertOk()
            ->assertSeeText('Bahnreise')->assertSeeText('Gemeinsame Ferien')->assertDontSeeText('Private Reise')
            ->assertDontSeeText('Private Frist')->assertViewHas('featured', fn ($trip) => $trip === null);
        $this->get(route('dashboard', ['zeitraum' => 'vergangen', 'q' => 'unbekannt']))->assertOk()->assertSeeText('Keine Reise für');
    }

    public function test_quick_task_status_change_returns_to_the_origin_and_preserves_other_fields(): void
    {
        $trip = Trip::factory()->create();
        $task = Task::factory()->for($trip)->create(['status' => 'open', 'notes' => 'Mit der Bahn anreisen']);
        $url = route('tasks.status', $task);
        $reader = User::factory()->create();
        $trip->sharedUsers()->attach($reader, ['role' => 'reader']);
        $this->actingAs($reader)->patch($url, ['status' => 'done'])->assertForbidden();
        $this->assertSame('open', $task->refresh()->status);

        $this->actingAs($trip->user);
        foreach ([1, 2] as $attempt) {
            $this->patch($url, ['status' => 'done', 'from' => 'tasks', 'notes' => 'anderer Text'])
                ->assertRedirect(route('tasks.index'));
        }
        $this->assertSame('done', $task->refresh()->status);
        $this->assertSame('Mit der Bahn anreisen', $task->notes);
        $this->patch($url, ['status' => 'open', 'from' => 'trip'])
            ->assertRedirect(route('trips.show', $trip).'#task-'.$task->id);
        $this->assertSame('open', $task->refresh()->status);
    }

    public function test_document_search_includes_shared_trips_and_their_bookings(): void
    {
        $user = User::factory()->create();
        $shared = Trip::factory()->create();
        $shared->sharedUsers()->attach($user, ['role' => 'reader']);
        $booking = $shared->bookings()->create(['title' => 'Hotel Alpenblick', 'category' => 'hotel']);
        $document = Document::factory()->for($shared)->for($booking)->create(['title' => 'Anreiseinformation']);
        Document::factory()->for(Trip::factory()->create())->create(['title' => 'Vertraulich Alpenblick']);
        $this->actingAs($user)->get(route('documents.index', ['q' => 'alpenblick']))->assertOk()
            ->assertSeeText($document->title)->assertDontSeeText('Vertraulich Alpenblick');
    }
}

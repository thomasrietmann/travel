<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\TripPlanningDraft;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class TripPlanner
{
    public const FOCUS_OPTIONS = [
        'overview' => 'Gesamte Reise', 'flight' => 'Flüge', 'drive' => 'Fahrten und Transfers',
        'hotel' => 'Unterkünfte', 'activity' => 'Aktivitäten und Eintritte', 'meal' => 'Restaurants und Verpflegung',
    ];

    public function __construct(
        private TripPlanningContext $context,
        private TripPlanningConstraints $constraints,
    ) {}

    public function generate(Trip $trip, User $user, array $settings, TripPlanningAgent $agent, string $contextVersion): bool
    {
        // Release the snapshot locks before waiting for any external response.
        $context = DB::transaction(function () use ($trip, $user, $contextVersion) {
            $snapshot = $this->context->forTrip($trip, lock: true);
            Gate::forUser($user)->authorize('update', $trip->fresh());

            return TripPlanningDraft::fingerprint($snapshot) === $contextVersion ? $snapshot : null;
        }, attempts: 3);
        if ($context === null) {
            return false;
        }
        $brief = $this->brief($context, $settings);
        $result = $agent->generate($brief, $settings['research'], $user->id, function (array $ideas) use ($context) {
            foreach ($ideas as $index => $idea) {
                $ideas[$index]['candidate_index'] = $index;
            }
            $review = $this->constraints->review($context, ['suggestions' => $ideas, 'questions' => []]);
            $accepted = array_column($review['suggestions'], 'candidate_index');
            $checks = [];
            foreach (array_keys($ideas) as $index) {
                $checks[] = ['index' => $index, 'fits' => in_array($index, $accepted, true)];
            }

            return ['checks' => $checks];
        });
        $reviewed = $this->constraints->review($context, $result);

        DB::transaction(function () use ($trip, $user, $context, $settings, $reviewed) {
            $trip = Trip::query()->lockForUpdate()->findOrFail($trip->id);
            Gate::forUser($user)->authorize('update', $trip);
            TripPlanningDraft::forPlanner($trip, $user->id)->delete();
            TripPlanningDraft::create([
                'user_id' => $user->id, 'trip_id' => $trip->id,
                'fingerprint' => TripPlanningDraft::fingerprint($context),
                'content' => [...$settings, ...$reviewed, 'trip_destination' => $context['trip']['destination'], 'accepted' => []],
            ]);
        });

        return true;
    }

    /** Only fields disclosed in the form may cross the provider boundary. */
    private function brief(array $context, array $settings): array
    {
        $bookings = collect($context['bookings'])->keyBy('id');
        $bookingIndices = array_flip($bookings->keys()->all());
        $stops = [];
        foreach ($context['stops'] as $stop) {
            $booking = $bookings->get($stop['booking_id']);
            $stops[] = [
                ...Arr::only($stop, ['kind', 'planning_category', 'title', 'start_date', 'end_date', 'start_location', 'end_location',
                    'start_time', 'end_time', 'start_timezone', 'end_timezone', 'duration_minutes']),
                'booking_index' => $bookingIndices[$stop['booking_id']] ?? null,
                'booking_title' => $booking['title'] ?? null,
                'booking_category' => $booking['category'] ?? null,
            ];
        }
        $trip = $context['trip'];

        return [
            'destination' => $settings['destination'], 'type' => Trip::TYPE_LABELS[$trip['type']] ?? 'Sonstiges',
            'start_date' => $trip['start_date'], 'end_date' => $trip['end_date'],
            'focus' => self::FOCUS_OPTIONS[$settings['focus']], 'wishes' => $settings['wishes'],
            'bookings' => $bookings->map(fn ($booking) => Arr::only($booking, ['category', 'booking_status', 'title', 'start_date', 'end_date']))->values()->all(),
            'stops' => $stops,
        ];
    }

    public function apply(Trip $trip, User $user, int $draftId, int $index): string
    {
        return DB::transaction(function () use ($trip, $user, $draftId, $index) {
            $context = $this->context->forTrip($trip, lock: true);
            Gate::forUser($user)->authorize('update', $trip->fresh());
            $draft = TripPlanningDraft::forPlanner($trip, $user->id)->lockForUpdate()->findOrFail($draftId);
            $content = $draft->content;
            $idea = $content['suggestions'][$index] ?? null;
            abort_unless($idea, 404);
            if (in_array($index, $content['accepted'], true)) {
                return 'Dieser Vorschlag wurde bereits übernommen.';
            }
            if ($draft->fingerprint !== TripPlanningDraft::fingerprint($context)) {
                return 'Die Reisedaten haben sich geändert. Erstelle neue Vorschläge für den aktuellen Tagesplan.';
            }
            if ($idea['date'] === null || $this->reviewIdea($context, $idea) === null) {
                return 'Der Vorschlag lässt sich mit den aktuellen Fixpunkten keinem Reisetag zuordnen.';
            }

            $kind = match ($idea['category']) {
                'drive' => 'drive', 'activity', 'meal' => 'activity', default => 'stop',
            };
            $stop = $trip->stops()->make([
                'kind' => $kind, 'title' => $idea['title'], 'start_date' => $idea['date'],
                'start_location' => $kind === 'activity' ? ($idea['to_location'] ?? $idea['from_location']) : $idea['from_location'],
                'end_location' => $kind === 'activity' ? null : $idea['to_location'],
                'notes' => $idea['description'],
            ]);
            $stop->planning_category = $idea['category'];
            $stop->planning_sources = $idea['sources'];
            $stop->save();

            // Keep the other choices usable after this user's own confirmed addition.
            $context = $this->context->forTrip($trip, lock: true);
            $content['accepted'][] = $index;
            foreach ($content['suggestions'] as $key => $suggestion) {
                if (! in_array($key, $content['accepted'], true)) {
                    $reviewed = $this->reviewIdea($context, $suggestion);
                    if ($reviewed === null) {
                        unset($content['suggestions'][$key]);
                    } else {
                        $content['suggestions'][$key] = $reviewed;
                    }
                }
            }
            $draft->update(['content' => $content, 'fingerprint' => TripPlanningDraft::fingerprint($context)]);

            return '«'.$idea['title'].'» wurde zum Tagesplan hinzugefügt.';
        }, attempts: 3);
    }

    private function reviewIdea(array $context, array $idea): ?array
    {
        $result = $this->constraints->review($context, ['suggestions' => [$idea], 'questions' => []]);

        return $result['suggestions'][0] ?? null;
    }
}

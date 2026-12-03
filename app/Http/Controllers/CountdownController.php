<?php

namespace App\Http\Controllers;

use App\Http\Requests\CountdownSelectionRequest;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class CountdownController extends Controller
{
    public function __invoke(Request $request): View
    {
        return view('countdown.index', ['countdownItems' => $this->items($request->user()), 'public' => false]);
    }

    public function public(string $token): View
    {
        $user = User::where('countdown_share_token', $token)->firstOrFail();

        return view('countdown.index', [
            'countdownItems' => $this->items($user, $user->countdown_trip_ids ?? [], $user->countdown_birthdays),
            'public' => true,
        ]);
    }

    public function preview(CountdownSelectionRequest $request): View
    {
        $ids = $request->tripIds();
        $birthdays = $request->boolean('include_birthdays');
        $request->flashOnly(['countdown_selection', 'trip_ids', 'include_birthdays']);

        return view('countdown.index', [
            'countdownItems' => $this->items($request->user(), $ids, $birthdays),
            'public' => true, 'preview' => true, 'ids' => $ids, 'birthdays' => $birthdays,
        ]);
    }

    private function items(User $user, ?array $ids = null, bool $birthdays = true): Collection
    {
        $trips = Trip::upcomingFor($user)->when($ids !== null, fn ($q) => $q->whereKey($ids))->get()
            ->map(fn (Trip $trip) => ['type' => 'trip', 'date' => $trip->start_date, 'trip' => $trip]);
        $events = $birthdays ? $user->birthdays()->get()->map(fn ($birthday) => [
            'type' => 'birthday', 'date' => $birthday->nextBirthdayDate(), 'birthday' => $birthday,
        ]) : collect();

        return $trips->concat($events)->sortBy('date')->values();
    }
}

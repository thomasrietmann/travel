<?php

namespace App\Http\Controllers;

use App\Http\Requests\ShareTripRequest;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class TripShareController extends Controller
{
    public function store(ShareTripRequest $request, Trip $trip): RedirectResponse
    {
        $user = User::query()
            ->where('email', $request->validated('email'))->where('is_admin', false)
            ->firstOrFail();

        if ($trip->isOwnedBy($user)) {
            return back()->withErrors(['email' => 'Der Besitzer hat bereits Zugriff.']);
        }

        $trip->sharedUsers()->syncWithoutDetaching([$user->id => ['role' => $request->validated('role')]]);

        return redirect()
            ->route('trips.show', $trip)
            ->withFragment('sharing')
            ->with('status', 'Reise wurde geteilt.');
    }

    public function update(Request $request, Trip $trip, User $user): RedirectResponse
    {
        $this->authorize('share', $trip);
        $role = $request->validate(['role' => ['required', 'in:reader,editor']])['role'];
        abort_unless($trip->sharedUsers()->whereKey($user->id)->exists(), 404);
        $trip->sharedUsers()->updateExistingPivot($user->id, ['role' => $role]);

        return redirect()->route('trips.show', $trip)->withFragment('sharing')->with('status', 'Rolle aktualisiert.');
    }

    public function destroy(Trip $trip, User $user): RedirectResponse
    {
        $this->authorize('share', $trip);

        $trip->sharedUsers()->detach($user->id);

        return redirect()
            ->route('trips.show', $trip)
            ->withFragment('sharing')
            ->with('status', 'Freigabe wurde entfernt.');
    }
}

<?php

namespace App\Services;

use App\Models\Trip;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TripDriveSuggestions
{
    public function forTrip(Trip $trip, ?Collection $days = null): array
    {
        $bookings = $trip->active_bookings->sortBy('id');
        $stopsByBooking = $trip->stops->sortBy('id')->groupBy('booking_id');
        $hotels = [];
        foreach ($bookings->where('category', 'hotel') as $booking) {
            foreach ($stopsByBooking->get($booking->id, [null]) as $stop) {
                $stay = $stop ?? $booking;
                $hotels[] = [
                    'from' => $stay->start_date?->toDateString(),
                    'until' => $stay->end_date?->toDateString(),
                    'place' => TripPlaces::hotelLocation($booking, $stop),
                    'checkout_place' => $stop?->end_location,
                    'title' => $booking->title,
                    'timezone' => $stop?->start_timezone,
                    'checkout_timezone' => $stop?->end_timezone,
                ];
            }
        }

        $suggestions = [];
        [$departures, $arrivals] = $this->flightAirports($bookings->where('category', 'flight'), $stopsByBooking);
        foreach ($departures as $date => $departure) {
            $hotel = $this->checkoutHotel($hotels, $date);
            if (! $hotel || $trip->stops->contains(fn ($stop) => $stop->kind === 'drive' && $stop->start_date->toDateString() === $date
                && TripPlaces::placeKey($stop->end_location ?? '') === TripPlaces::placeKey($departure['place']))) {
                continue;
            }
            $suggestions[$date][] = $this->hotelRoute($departure['place'], $hotel, 'Vor dem Abflug um '.$departure['time'], $hotel['timezone'], fromHotel: true);
        }
        foreach ($arrivals as $date => $arrival) {
            $hotel = $this->hotelOn($hotels, $date);
            if ($hotel) {
                $reason = $arrival['time'] ? 'Nach der Landung um '.$arrival['time'] : 'Nach der Landung';
                $suggestions[$date][] = $this->hotelRoute($arrival['place'], $hotel, $reason, $arrival['timezone']);
            }
        }

        $activityBookings = $bookings->where('category', 'activity')->keyBy('id');
        $visits = $trip->stops->filter(fn ($stop) => $stop->kind === 'activity' || $activityBookings->has($stop->booking_id))
            ->groupBy(fn ($stop) => $stop->start_date->toDateString());
        foreach ($visits as $date => $activities) {
            $activity = $activities->first();
            $hotel = $this->hotelOn($hotels, $date);
            // A full day with one visit between two nights at the same hotel.
            if (! $hotel || $hotel['from'] === $date || $activities->count() !== 1 || blank($activity->start_location)) {
                continue;
            }
            $place = $activity->start_location;
            $suggestions[$date][] = $this->hotelRoute($place, $hotel, 'Vom Hotel zu «'.$activity->title.'»', $hotel['timezone'], fromHotel: true);
            $suggestions[$date][] = $this->hotelRoute($place, $hotel, 'Nach «'.$activity->title.'» zurück zum Hotel', $activity->start_timezone);
        }

        // A timed pair of visits can need a transfer even on a trip without a hotel.
        $days ??= app(TripItinerary::class)->forTrip($trip)['days'];
        foreach ($days as $date => $events) {
            foreach ($events->sliding(2) as $pair) {
                $first = $pair->first()['stop'];
                $next = $pair->last()['stop'];
                if ($first?->kind !== 'activity' || $next?->kind !== 'activity'
                    || ! $first->end_time || ! $next->start_time
                    || ! $first->start_location || ! $next->start_location) {
                    continue;
                }
                $from = $first->start_location;
                $to = $next->start_location;
                $availableMinutes = null;
                if (filled($first->start_timezone) === filled($next->start_timezone)) {
                    $departure = Carbon::parse($date.' '.$first->end_time, $first->start_timezone ?? 'UTC');
                    $arrival = Carbon::parse($date.' '.$next->start_time, $next->start_timezone ?? 'UTC');
                    $availableMinutes = (int) $departure->diffInMinutes($arrival, false);
                    if ($availableMinutes <= 0) {
                        continue;
                    }
                }
                $suggestions[$date][] = [
                    'key' => $this->key($from, $to), 'from' => $from, 'to' => $to,
                    'fromLabel' => $from, 'toLabel' => $to, 'timezone' => $first->start_timezone,
                    'start_time' => substr($first->end_time, 0, 5),
                    'available_minutes' => $availableMinutes,
                    'reason' => 'Zwischen «'.$first->title.'» und «'.$next->title.'»',
                ];
            }
        }

        $planned = [];
        foreach ($trip->stops->where('kind', 'drive') as $drive) {
            if (blank($drive->start_location) || blank($drive->end_location)) {
                continue;
            }
            $planned[$drive->start_date->toDateString()][$this->key($drive->start_location, $drive->end_location)] = true;
        }
        $result = [];
        foreach ($suggestions as $date => $routes) {
            foreach ($routes as $route) {
                // Earlier manual drives may use the hotel name instead of its address.
                $byName = $this->key($route['fromLabel'], $route['toLabel']);
                if (isset($planned[$date][$route['key']]) || isset($planned[$date][$byName])
                    || TripPlaces::placeKey($route['from']) === TripPlaces::placeKey($route['to'])) {
                    continue;
                }
                $result[$date][] = $route;
                $planned[$date][$route['key']] = true;
            }
        }

        return $result;
    }

    private function flightAirports(Collection $flights, Collection $stopsByBooking): array
    {
        $arrivals = [];
        $departures = [];
        $uncertainDepartureDays = [];
        foreach ($flights as $flight) {
            foreach ($stopsByBooking->get($flight->id, [null]) as $stop) {
                $leg = $stop ?? $flight;
                $start = $leg->start_date?->toDateString();
                $end = $leg->end_date?->toDateString();
                if (! $stop && $start && $end && $start !== $end) {
                    $uncertainDepartureDays[$start] = $uncertainDepartureDays[$end] = true;
                    continue; // The reservation can include multiple unassigned flight legs.
                }
                if ($start && $end && $start < $end) {
                    // A traveller arriving on an overnight flight may change airports after landing.
                    $uncertainDepartureDays[$end] = true;
                }
                $pair = TripPlaces::flightRoute($leg->title);
                $origin = $stop?->start_location ?: ($pair[0] ?? null);
                $destination = $stop?->end_location ?: ($pair[1] ?? null);
                if ($start) {
                    $departures[$start][] = [
                        'place' => $origin, 'time' => $stop?->start_time ? substr($stop->start_time, 0, 5) : null,
                        'has_location' => filled($stop?->start_location),
                    ];
                }
                $day = $end ?? $start;
                if ($day && filled($destination)) {
                    $arrivals[$day][] = [
                        'place' => $destination, 'time' => $stop?->end_time ? substr($stop->end_time, 0, 5) : null,
                        'timezone' => $stop?->end_timezone,
                    ];
                }
            }
        }

        $lastArrivals = [];
        foreach ($arrivals as $day => $candidates) {
            $destinations = [];
            foreach ($candidates as $arrival) {
                $key = TripPlaces::placeKey($arrival['place']);
                foreach ($departures[$day] ?? [] as $departure) {
                    if (TripPlaces::placeKey($departure['place'] ?? '') === $key
                        && (! $arrival['time'] || ! $departure['time'] || $departure['time'] >= $arrival['time'])) {
                        continue 2; // An onward flight could still leave this airport.
                    }
                }
                if (! isset($destinations[$key]) || ($arrival['time'] && ! $destinations[$key]['time'])) {
                    $destinations[$key] = $arrival;
                }
            }
            if (count($destinations) === 1) {
                $lastArrivals[$day] = reset($destinations);
            }
        }

        $firstDepartures = [];
        foreach (array_diff_key($departures, $uncertainDepartureDays) as $day => $legs) {
            $departure = $this->originatingDeparture($legs, $arrivals[$day] ?? []);
            if ($departure) {
                $firstDepartures[$day] = $departure;
            }
        }

        return [$firstDepartures, $lastArrivals];
    }

    private function originatingDeparture(array $departures, array $arrivals): ?array
    {
        $origins = [];
        foreach ($departures as $departure) {
            $key = TripPlaces::placeKey($departure['place'] ?? '');
            foreach ($arrivals as $arrival) {
                if (TripPlaces::placeKey($arrival['place']) === $key
                    && (! $arrival['time'] || ! $departure['time'] || $arrival['time'] <= $departure['time'])) {
                    continue 2; // A connection at this airport does not start at the hotel.
                }
            }
            if (! $departure['has_location'] || ! $departure['time']) {
                return null;
            }
            $origins[$key.'|'.$departure['time']] = $departure;
        }

        return count($origins) === 1 ? reset($origins) : null;
    }

    private function checkoutHotel(array $hotels, string $date): ?array
    {
        $priorNight = array_filter($hotels, fn ($hotel) => (! $hotel['from'] || $hotel['from'] < $date)
            && (! $hotel['until'] || $hotel['until'] >= $date));
        $hotel = reset($priorNight);
        if (count($priorNight) !== 1 || ! $hotel['from'] || $hotel['until'] !== $date) {
            return null;
        }
        $hotel['place'] = trim($hotel['checkout_place'] ?? '') ?: $hotel['place'];
        $hotel['timezone'] = $hotel['checkout_timezone'] ?? $hotel['timezone'];

        return $hotel;
    }

    private function hotelOn(array $hotels, string $date): ?array
    {
        $matches = [];
        foreach ($hotels as $hotel) {
            if ($hotel['from'] && ($hotel['from'] === $date || ($hotel['from'] < $date && $hotel['until'] !== null && $date < $hotel['until']))) {
                $matches[TripPlaces::placeKey($hotel['place'])] = $hotel;
            }
        }

        return count($matches) === 1 ? reset($matches) : null;
    }

    private function hotelRoute(string $place, array $hotel, string $reason, ?string $timezone, bool $fromHotel = false): array
    {
        $other = ['place' => trim($place), 'title' => trim($place)];
        [$origin, $destination] = $fromHotel ? [$hotel, $other] : [$other, $hotel];
        if (TripPlaces::placeKey($hotel['title']) !== TripPlaces::placeKey($hotel['place'])) {
            $reason .= ' · '.$hotel['place'];
        }
        return [
            'key' => $this->key($origin['place'], $destination['place']),
            'from' => $origin['place'], 'to' => $destination['place'],
            'fromLabel' => $origin['title'], 'toLabel' => $destination['title'],
            'reason' => $reason, 'timezone' => $timezone,
        ];
    }

    private function key(string $from, string $to): string
    {
        return substr(hash('sha256', TripPlaces::placeKey($from)."\0".TripPlaces::placeKey($to)), 0, 16);
    }
}

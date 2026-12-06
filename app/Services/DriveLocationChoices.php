<?php

namespace App\Services;

use App\Models\ItineraryStop;
use App\Models\Trip;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

class DriveLocationChoices
{
    private const SEARCH_VERSION = 2;

    /** Carry the provider's list through retries and separate browser tabs. */
    public static function token(array $choices, Trip $trip, ?ItineraryStop $stop = null): ?string
    {
        if (! $choices) {
            return null;
        }

        return Crypt::encryptString(json_encode([
            'version' => self::SEARCH_VERSION, 'trip' => $trip->id, 'stop' => $stop?->id, 'choices' => $choices,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    public static function read(mixed $token, Trip $trip, ?ItineraryStop $stop = null): array
    {
        if (! is_string($token) || $token === '' || strlen($token) > 64000) {
            return [];
        }
        try {
            $list = json_decode(Crypt::decryptString($token), true, flags: JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            return [];
        }

        return ($list['version'] ?? null) === self::SEARCH_VERSION && ($list['trip'] ?? null) === $trip->id && ($list['stop'] ?? null) === $stop?->id ? ($list['choices'] ?? []) : [];
    }

    public static function formData(Trip $trip, ?ItineraryStop $stop = null): array
    {
        $token = session('route_choices_token', old('route_choices_token'));
        $choices = self::read($token, $trip, $stop);

        return ['routingChoices' => $choices, 'routingChoicesToken' => $choices ? $token : null];
    }

    /** Only use a chosen point while the user still has its original search text in the field. */
    public static function selectedPoints(array $choices, array $locations, array $selection): array
    {
        $points = [];
        $errors = [];
        foreach ($choices as $field => $group) {
            if ($locations[$field] !== $group['query']) {
                continue;
            }
            if (isset($group['resolved'])) {
                $points[$field] = $group['resolved'];
                continue;
            }
            $option = collect($group['options'])->firstWhere('coordinates', '===', $selection[$field] ?? null);
            if ($option) {
                $points[$field] = $option['coordinates'];
            } else {
                $errors['route_choice.'.$field] = 'Wähle einen Treffer oder ändere den Ort im Eingabefeld.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $points;
    }
}

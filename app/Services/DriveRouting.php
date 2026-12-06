<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class DriveRouting
{
    public const SOURCE = ['title' => 'Fahrdaten © openrouteservice.org by HeiGIT · © OpenStreetMap contributors', 'url' => 'https://openrouteservice.org/'];

    private array $places = [];

    private array $routes = [];

    private array $failures = [];

    public string $failure = '';

    private float $remainingSeconds = 20;

    private float $deadline;

    /** Per planning run: look up a directed route once, including unsuccessful lookups. */
    public function measure(string $from, string $to): ?array
    {
        $key = json_encode([$from, $to], JSON_THROW_ON_ERROR);
        $this->failure = $this->failures[$key] ?? '';
        if (array_key_exists($key, $this->routes)) {
            return $this->routes[$key];
        }
        if (! filled(config('ai.routing_key'))) {
            $this->failure = 'OPENROUTESERVICE_API_KEY fehlt in der aktiven Konfiguration.';
            return null;
        }
        $this->failure = 'Das Zeit- oder Routenlimit dieser Planung wurde erreicht. Berechne die einzelne Fahrt erneut.';
        if (count($this->routes) >= 8 || $this->remainingSeconds <= 0) {
            return null;
        }
        $this->deadline = microtime(true) + $this->remainingSeconds;
        $this->routes[$key] = null;
        try {
            $origin = $this->place($from, 'Start');
            $destination = $origin ? $this->place($to, 'Ziel') : null;
            if ($destination && $origin['point'] === $destination['point']) {
                $this->failure = 'Start und Ziel ergeben denselben Kartenpunkt. Prüfe beide Orte.';
            }
            if (! $destination || $origin['point'] === $destination['point'] || microtime(true) >= $this->deadline) {
                return null;
            }
            $response = $this->client()->post('https://api.heigit.org/openrouteservice/v2/directions/driving-car/json', [
                'coordinates' => [$origin['point'], $destination['point']], 'instructions' => false, 'geometry' => false,
            ]);
            $this->failure = $response->successful() ? 'Der Routendienst lieferte keine verwertbare Fahrstrecke.' : $this->httpFailure('Fahrstrecke', $response->status());
            $summary = $response->json('routes.0.summary');
            if (! $response->successful() || ! is_numeric($summary['distance'] ?? null) || ! is_numeric($summary['duration'] ?? null)
                || $summary['distance'] <= 0 || $summary['distance'] > 999999990 || $summary['duration'] <= 0 || $summary['duration'] > 2592000) {
                return null;
            }

            $this->failure = '';
            return $this->routes[$key] = [
                'distance_km' => round($summary['distance'] / 1000, 2), 'duration_minutes' => (int) ceil($summary['duration'] / 60),
                'from' => $origin['label'], 'to' => $destination['label'],
                'from_coordinates' => $origin['point'], 'to_coordinates' => $destination['point'],
            ];
        } catch (ConnectionException) {
            $this->failure = 'Der Routendienst konnte nicht rechtzeitig erreicht werden.';
            return null;
        } finally {
            $this->failures[$key] = $this->failure;
            $this->remainingSeconds = $this->deadline - microtime(true);
        }
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders(['Authorization' => config('ai.routing_key')])->acceptJson()
            ->withoutRedirecting()->connectTimeout(3)->timeout(max(1, min(5, (int) ceil($this->deadline - microtime(true)))));
    }

    private function httpFailure(string $step, int $status): string
    {
        $reason = match ($status) {
            401, 403 => 'API-Schlüssel und Freigabe für diesen Dienst prüfen.',
            429 => 'Anfragelimit erreicht. Später erneut versuchen.',
            default => 'Der Dienst konnte die Anfrage nicht ausführen.',
        };
        return "$step (HTTP $status) · $reason";
    }

    private function place(string $text, string $side): ?array
    {
        if (array_key_exists($text, $this->places)) {
            return $this->places[$text];
        }
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/D', $text, $match)
            && abs((float) $match[1]) <= 90 && abs((float) $match[2]) <= 180) {
            return $this->places[$text] = ['point' => [(float) $match[2], (float) $match[1]], 'label' => $text];
        }
        if (microtime(true) >= $this->deadline) {
            return null;
        }
        $response = $this->client()->get('https://api.heigit.org/pelias/v1/search', ['text' => $text, 'size' => 2]);
        if (! $response->successful()) {
            $this->failure = $this->httpFailure("Ortssuche ($side)", $response->status());
            return null;
        }
        $first = $response->json('features.0');
        $confidence = $first['properties']['confidence'] ?? 0;
        $second = $response->json('features.1.properties.confidence');
        $point = $first['geometry']['coordinates'] ?? null;
        $label = $first['properties']['label'] ?? null;
        $otherPoint = $response->json('features.1.geometry.coordinates');
        $samePlace = $label === $response->json('features.1.properties.label')
            && $this->nearbyPoints($point, $otherPoint);
        if (! is_numeric($confidence) || $confidence < 0.8
            || (! $samePlace && $second !== null && $second >= $confidence - 0.05)
            || ! is_array($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
            || abs($point[0]) > 180 || abs($point[1]) > 90 || ! is_string($label) || blank($label)) {
            $reason = match (true) {
                $first === null => 'kein Treffer',
                ! is_numeric($confidence) || $confidence < 0.8 => 'Treffer zu ungenau',
                ! $samePlace && $second !== null && $second >= $confidence - 0.05 => 'mehrere ähnliche Treffer',
                default => 'ungültiger Kartenpunkt',
            };
            $this->failure = "$side konnte nicht eindeutig zugeordnet werden ($reason). Gib die genaue Adresse oder Koordinaten (Breitengrad, Längengrad) ein.";
            return null;
        }

        return $this->places[$text] = ['point' => $point, 'label' => $label];
    }

    private function nearbyPoints(mixed $first, mixed $second): bool
    {
        foreach ([$first, $second] as $point) {
            if (! is_array($point) || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
                || abs($point[0]) > 180 || abs($point[1]) > 90) {
                return false;
            }
        }

        // Separate map datasets can place the same address a few metres apart.
        $north = ($second[1] - $first[1]) * 111320;
        $east = ($second[0] - $first[0]) * 111320 * cos(deg2rad($first[1]));

        return hypot($north, $east) <= 30;
    }
}

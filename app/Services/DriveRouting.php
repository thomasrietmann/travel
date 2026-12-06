<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class DriveRouting
{
    private array $places = [];

    private array $routes = [];

    private float $remainingSeconds = 20;

    private float $deadline;

    /** Per planning run: look up a directed route once, including unsuccessful lookups. */
    public function measure(string $from, string $to): ?array
    {
        $key = json_encode([$from, $to], JSON_THROW_ON_ERROR);
        if (array_key_exists($key, $this->routes)) {
            return $this->routes[$key];
        }
        if (count($this->routes) >= 8 || $this->remainingSeconds <= 0 || ! filled(config('ai.routing_key'))) {
            return null;
        }
        $this->deadline = microtime(true) + $this->remainingSeconds;
        $this->routes[$key] = null;
        try {
            $origin = $this->place($from);
            $destination = $origin ? $this->place($to) : null;
            if (! $destination || $origin['point'] === $destination['point'] || microtime(true) >= $this->deadline) {
                return null;
            }
            $response = $this->client()->post('https://api.heigit.org/openrouteservice/v2/directions/driving-car/json', [
                'coordinates' => [$origin['point'], $destination['point']], 'instructions' => false, 'geometry' => false,
            ]);
            $summary = $response->json('routes.0.summary');
            if (! $response->successful() || ! is_numeric($summary['distance'] ?? null) || ! is_numeric($summary['duration'] ?? null)
                || $summary['distance'] <= 0 || $summary['distance'] > 999999990 || $summary['duration'] <= 0 || $summary['duration'] > 2592000) {
                return null;
            }

            return $this->routes[$key] = [
                'distance_km' => round($summary['distance'] / 1000, 2), 'duration_minutes' => (int) ceil($summary['duration'] / 60),
                'from' => $origin['label'], 'to' => $destination['label'],
            ];
        } catch (ConnectionException) {
            return null;
        } finally {
            $this->remainingSeconds = $this->deadline - microtime(true);
        }
    }

    private function client(): PendingRequest
    {
        return Http::withHeaders(['Authorization' => config('ai.routing_key')])->acceptJson()
            ->withoutRedirecting()->connectTimeout(3)->timeout(max(1, min(5, (int) ceil($this->deadline - microtime(true)))));
    }

    private function place(string $text): ?array
    {
        if (array_key_exists($text, $this->places)) {
            return $this->places[$text];
        }
        $this->places[$text] = null;
        if (microtime(true) >= $this->deadline) {
            return null;
        }
        $response = $this->client()->get('https://api.heigit.org/pelias/v1/search', ['text' => $text, 'size' => 2]);
        $first = $response->json('features.0');
        $confidence = $first['properties']['confidence'] ?? 0;
        $second = $response->json('features.1.properties.confidence');
        $point = $first['geometry']['coordinates'] ?? null;
        $label = $first['properties']['label'] ?? null;
        if (! $response->successful() || ! is_numeric($confidence) || $confidence < 0.8
            || ($second !== null && $second >= $confidence - 0.05)
            || ! is_array($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
            || abs($point[0]) > 180 || abs($point[1]) > 90 || ! is_string($label) || blank($label)) {
            return null;
        }

        return $this->places[$text] = ['point' => $point, 'label' => $label];
    }
}

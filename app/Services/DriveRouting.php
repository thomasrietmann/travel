<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;

class DriveRouting
{
    public const SOURCE = ['title' => 'Fahrdaten © openrouteservice.org by HeiGIT · © OpenStreetMap contributors', 'url' => 'https://openrouteservice.org/'];

    private const MAX_CHOICES = 5;

    private const LIMIT_MESSAGE = 'Das Zeit- oder Routenlimit dieser Planung wurde erreicht. Berechne die einzelne Fahrt erneut.';

    private array $places = [];

    private array $routes = [];

    public bool $interactive = false;

    public array $choices = [];

    public string $failure = '';

    private float $remainingSeconds = 20;

    private float $deadline;

    /** Per planning run: look up a directed route once, including unsuccessful lookups. */
    public function measure(string $from, string $to): ?array
    {
        $key = json_encode([$this->interactive, $from, $to], JSON_THROW_ON_ERROR);
        $this->choices = [];
        $this->failure = '';
        if (isset($this->routes[$key])) {
            $this->choices = $this->routes[$key]['choices'];
            $this->failure = $this->routes[$key]['failure'];

            return $this->routes[$key]['route'];
        }
        if (! filled(config('ai.routing_key'))) {
            $this->failure = 'OPENROUTESERVICE_API_KEY fehlt in der aktiven Konfiguration.';
            return null;
        }
        if (count($this->routes) >= 8 || $this->remainingSeconds <= 0) {
            return $this->fail(self::LIMIT_MESSAGE);
        }
        $this->deadline = microtime(true) + $this->remainingSeconds;
        $route = null;
        try {
            $origin = $this->place($from, 'start_location');
            if ($origin === null && ! $this->choices) {
                return null;
            }
            // Resolve both selectable endpoints during the same explicit request.
            $destination = $this->place($to, 'end_location');
            if ($origin === null || $destination === null) {
                if (! empty($this->choices['start_location']['options']) && ! empty($this->choices['end_location']['options'])) {
                    $this->failure = 'Wähle für Start und Ziel jeweils den passenden Kartenpunkt.';
                }
                if ($this->choices && $origin !== null) {
                    $this->choices['start_location'] = ['query' => $from, 'options' => [], 'resolved' => $this->coordinates($origin['point'])];
                }
                if ($this->choices && $destination !== null) {
                    $this->choices['end_location'] = ['query' => $to, 'options' => [], 'resolved' => $this->coordinates($destination['point'])];
                }

                return null;
            }
            if ($origin['point'] == $destination['point']) {
                return $this->fail('Start und Ziel ergeben denselben Kartenpunkt. Prüfe beide Orte.');
            }
            if (microtime(true) >= $this->deadline) {
                return $this->fail(self::LIMIT_MESSAGE);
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
            return $route = [
                'distance_km' => round($summary['distance'] / 1000, 2), 'duration_minutes' => (int) ceil($summary['duration'] / 60),
                'from' => $origin['label'], 'to' => $destination['label'],
                'from_coordinates' => $origin['point'], 'to_coordinates' => $destination['point'],
            ];
        } catch (ConnectionException) {
            return $this->fail('Der Routendienst konnte nicht rechtzeitig erreicht werden.');
        } finally {
            $this->routes[$key] = ['route' => $route, 'choices' => $this->choices, 'failure' => $this->failure];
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

    private function fail(string $message): null
    {
        $this->failure = trim($this->failure.' '.$message);

        return null;
    }

    private function place(string $text, string $field): ?array
    {
        $side = $field === 'start_location' ? 'Start' : 'Ziel';
        if (! isset($this->places[$text])) {
            if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\s*$/D', $text, $match)
                && abs((float) $match[1]) <= 90 && abs((float) $match[2]) <= 180) {
                $this->places[$text] = ['point' => [(float) $match[2], (float) $match[1]], 'label' => $text];
            } else {
                foreach (DrivePlaceSearch::queries($text) as $query => $terms) {
                    if (microtime(true) >= $this->deadline) {
                        return $this->fail(self::LIMIT_MESSAGE);
                    }
                    $size = $terms ? 15 : self::MAX_CHOICES;
                    $response = $this->client()->get('https://api.heigit.org/pelias/v1/search', ['text' => $query, 'size' => $size]);
                    if (! $response->successful()) {
                        return $this->fail($this->httpFailure("Ortssuche ($side)", $response->status()));
                    }
                    $features = $response->json('features');
                    $features = is_array($features) ? array_slice($features, 0, $size) : [];
                    $relevant = array_filter($features, fn ($hit) => is_array($hit['properties'] ?? null)
                        && DrivePlaceSearch::matches($terms, $hit['properties']));
                    $place = $this->matchPlace(array_values($relevant));
                    if (isset($place['point']) || $place['options']) {
                        break;
                    }
                }
                $this->places[$text] = $place;
            }
        }
        $place = $this->places[$text];
        if (isset($place['point'])) {
            return $place;
        }
        if ($this->interactive && $place['options']) {
            $this->choices[$field] = ['query' => $text, 'options' => $place['options']];
            return $this->fail("$side konnte nicht eindeutig zugeordnet werden ({$place['reason']}). Wähle den passenden Kartenpunkt oder ändere die Adresse.");
        }

        if ($place['reason'] === 'kein Treffer') {
            return $this->fail("$side: kein Treffer für «{$text}». Ergänze Strasse und Ort.");
        }

        return $this->fail("$side konnte nicht eindeutig zugeordnet werden ({$place['reason']}). Gib die genaue Adresse oder Koordinaten (Breitengrad, Längengrad) ein.");
    }

    private function matchPlace(array $features): array
    {
        $candidates = [];
        $unusableScores = [];
        foreach ($features as $index => $feature) {
            $properties = $feature['properties'] ?? [];
            $point = $feature['geometry']['coordinates'] ?? null;
            $score = $properties['confidence'] ?? null;
            $label = $properties['label'] ?? null;
            if (! is_numeric($score) || $score < 0.6 || $score > 1
                || ! is_array($point) || count($point) !== 2 || ! is_numeric($point[0] ?? null) || ! is_numeric($point[1] ?? null)
                || abs($point[0]) > 180 || abs($point[1]) > 90 || ! is_string($label) || blank($label)
                || ($feature['geometry']['type'] ?? 'Point') !== 'Point') {
                // An unusable competing hit is still evidence of ambiguity, never a selectable point.
                if (is_numeric($score) && $score >= 0.6 && $score <= 1) {
                    $unusableScores[] = (float) $score;
                }
                continue;
            }
            $point = [$point[0] + 0, $point[1] + 0];
            foreach ($candidates as $previous) {
                if ($label === $previous['label'] && $this->nearbyPoints($point, $previous['point'])) {
                    continue 2;
                }
            }
            $candidates[$index] = ['point' => $point, 'label' => $label, 'score' => (float) $score, 'properties' => $properties];
        }
        // Keep the provider's first-ranked hit; never promote a weak fallback to an automatic match.
        $first = $candidates[0] ?? null;
        $otherScores = [...$unusableScores, ...array_column(array_slice($candidates, 1), 'score')];
        if ($first && $first['score'] >= 0.8 && (! $otherScores || max($otherScores) < $first['score'] - 0.05)) {
            return ['point' => $first['point'], 'label' => $first['label']];
        }

        $options = [];
        foreach (array_slice($candidates, 0, self::MAX_CHOICES) as $candidate) {
            $options[] = ['label' => $this->optionLabel($candidate['properties']), 'coordinates' => $this->coordinates($candidate['point'])];
        }
        $counts = array_count_values(array_column($options, 'label'));
        foreach ($options as $index => $option) {
            if ($counts[$option['label']] > 1) {
                $options[$index]['label'] .= ' ('.$option['coordinates'].')';
            }
        }
        $reason = match (true) {
            ! $features => 'kein Treffer',
            $first && $first['score'] >= 0.8 => 'mehrere ähnliche Treffer',
            default => 'Treffer zu ungenau',
        };

        return ['reason' => $reason, 'options' => $options];
    }

    private function coordinates(array $point): string
    {
        return sprintf('%.7F, %.7F', $point[1], $point[0]);
    }

    private function optionLabel(array $properties): string
    {
        $label = trim($properties['label']);
        $street = is_string($properties['street'] ?? null) ? $properties['street'] : '';
        if ($street !== '' && is_scalar($properties['housenumber'] ?? null)) {
            $street .= ' '.$properties['housenumber'];
        }
        $details = [$street, $properties['locality'] ?? null];
        $components = array_map('trim', explode(',', mb_strtolower($label)));
        foreach (['region', 'country'] as $field) {
            $code = $properties[$field.'_a'] ?? null;
            if (! is_string($code) || ! in_array(mb_strtolower($code), $components, true)) {
                $details[] = $properties[$field] ?? null;
            }
        }
        foreach ($details as $detail) {
            if (is_string($detail) && filled($detail) && mb_stripos($label, $detail) === false) {
                $label .= ', '.$detail;
            }
        }

        return mb_substr($label, 0, 220);
    }

    private function nearbyPoints(array $first, array $second): bool
    {
        // Separate map datasets can place the same address a few metres apart.
        $north = ($second[1] - $first[1]) * 111320;
        $east = ($second[0] - $first[0]) * 111320 * cos(deg2rad($first[1]));

        return hypot($north, $east) <= 30;
    }
}

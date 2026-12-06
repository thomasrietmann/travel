<?php

namespace App\Services;

use Illuminate\Support\Str;

final class DrivePlaceSearch
{
    // Public street addresses for venues whose trading names are ambiguous in the map index.
    private const ADDRESSES = [
        // https://www.ihg.com/holidayinnexpress/hotels/us/en/linden/ldjnj/hoteldetail/directions
        'holiday inn express suites linden newark south' => '750 West Edgar Road, Linden, NJ, USA',
        // https://www.aa.com/pubcontent/en_US/travelInformation/destinationInformation/ewr-airport.html
        'ewr terminal a' => '6 Earhart Drive, Newark, NJ, USA',
    ];

    public static function queries(string $input): array
    {
        $address = self::ADDRESSES[self::normalize($input)] ?? null;

        if ($address) {
            return [$address => self::terms($address), $input => self::terms($input)];
        }

        $terms = self::terms($input);
        $queries = [$input => $terms];
        // Hotels often append a marketing area after the property name. Try the shorter
        // search as well, but validate its hits against the traveller's full input.
        $primary = preg_split('/\s+[-–—]\s+/u', $input, 2)[0];
        if ($primary !== $input && self::terms($primary)) {
            $queries[$primary] = $terms;
        }

        return $queries;
    }

    /** Terms that must agree before a compound place name or address can be offered. */
    private static function terms(string $text): array
    {
        $words = explode(' ', self::normalize($text));
        $terms = array_values(array_diff($words, ['and', 'und', 'the', 'am', 'im', 'ein', 'eine', 'of']));

        return count($terms) >= 2 || in_array('terminal', $terms, true) ? $terms : [];
    }

    public static function matches(array $terms, array $properties): bool
    {
        if (! $terms) {
            return true;
        }
        $parts = [];
        foreach (['name', 'label', 'street', 'housenumber', 'locality', 'borough', 'region', 'region_a', 'postalcode', 'country', 'country_a'] as $field) {
            if (is_scalar($properties[$field] ?? null)) {
                $parts[] = $properties[$field];
            }
        }
        $description = self::normalize(implode(' ', $parts));
        // Airport codes can be present in the venue's supplementary data but absent from its label.
        $iata = data_get($properties, 'addendum.wof.concordances.iata:code');
        if (is_string($iata)) {
            $description .= ' '.self::normalize($iata);
        }
        if (str_contains($description, 'newark liberty international airport')) {
            $description .= ' ewr';
        }
        $terminal = array_search('terminal', $terms, true);
        if ($terminal !== false && isset($terms[$terminal + 1]) && preg_match('/^[a-z0-9]{1,2}$/D', $terms[$terminal + 1])
            && ! str_contains(' '.$description.' ', ' terminal '.$terms[$terminal + 1].' ')) {
            return false;
        }

        return array_diff($terms, explode(' ', $description)) === [];
    }

    private static function normalize(string $text): string
    {
        $text = mb_strtolower($text);
        if (! preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $text)) {
            $text = Str::ascii($text);
        }
        $text = trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));

        $aliases = [
            'united states of america' => 'usa', 'united states' => 'usa', 'new jersey' => 'nj',
            'flughafen' => 'airport', 'aeroport' => 'airport', 'road' => 'rd', 'drive' => 'dr', 'west' => 'w', 'east' => 'e', 'and' => '',
        ];
        $text = preg_replace_callback('/\b(?:'.implode('|', array_keys($aliases)).')\b/u', fn ($word) => $aliases[$word[0]], $text);

        return Str::squish($text);
    }
}

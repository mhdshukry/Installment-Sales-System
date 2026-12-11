<?php

namespace App\Support;

use App\Models\DeliveryRoute;

class RouteCityMatcher
{
    private const STREET_WORD_PATTERN = '/\b(road|rd|street|st|lane|ln|mawatha|ave|avenue|drive|dr|place|pl|cross|gardens?)\b/i';

    private const IGNORED_TAIL_SEGMENT_PATTERN = '/^(sri\s*lanka|sl|district|province|\d{4,6})$|\b(district|province)$/i';

    /**
     * Extract the probable city or town name from a customer's address string.
     */
    public static function extractCity(?string $address): ?string
    {
        if (! is_string($address) || trim($address) === '') {
            return null;
        }

        $segments = self::cleanAddressSegments($address);
        if ($segments === []) {
            return null;
        }

        // Walk backwards so "No 12, Katuwana Road, Middeniya" resolves to "Middeniya".
        for ($i = count($segments) - 1; $i >= 0; $i--) {
            $seg = $segments[$i];
            if (preg_match(self::IGNORED_TAIL_SEGMENT_PATTERN, $seg)) {
                continue;
            }

            return $seg;
        }

        return $segments[count($segments) - 1] ?? null;
    }

    /**
     * Normalize a city/town string for case-insensitive comparison.
     */
    public static function normalizeCity(?string $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $clean = strtolower(trim($value));
        $clean = preg_replace('/[.,;:]+$/', '', $clean) ?? $clean;
        $clean = preg_replace('/\s+/', ' ', $clean) ?? $clean;
        $clean = preg_replace('/\s+(town|city|junction|jn)$/i', '', $clean) ?? $clean;

        return trim($clean);
    }

    /**
     * Extract ordered route stops and their normalized cities from a DeliveryRoute.
     *
     * @return array<int, array{sequence:int, name:string, city:string, city_key:string}>
     */
    public static function extractRouteStops(DeliveryRoute $route): array
    {
        $planning = is_array($route->planning) ? $route->planning : [];
        $stops = [];
        $seenCities = [];

        $plannedStops = is_array($planning['stops'] ?? null) ? $planning['stops'] : [];
        foreach ($plannedStops as $idx => $stop) {
            if (! is_array($stop)) {
                continue;
            }
            $city = trim((string) ($stop['city'] ?? ''));
            $name = trim((string) ($stop['name'] ?? ''));
            $cityCandidate = $city !== '' ? $city : (self::extractCity($name) ?? $name);
            $cityKey = self::normalizeCity($cityCandidate);
            if ($cityKey === '') {
                continue;
            }
            $seq = (int) ($stop['sequence'] ?? ($idx + 1));
            $stops[] = [
                'sequence' => $seq,
                'name' => $name !== '' ? $name : $cityCandidate,
                'city' => $city !== '' ? $city : $cityCandidate,
                'city_key' => $cityKey,
            ];
            $seenCities[$cityKey] = true;
        }

        $nextSeq = count($stops) + 1;

        // Include towns listed in selling_corridor (covers routes without detailed stops, e.g. RT-KAH-01).
        $corridor = trim((string) ($planning['selling_corridor'] ?? ''));
        if ($corridor !== '') {
            $corridorParts = preg_split('/\s*(?:→|->|—|–|,)\s*/u', $corridor) ?: [];
            foreach ($corridorParts as $part) {
                $town = trim((string) $part);
                $key = self::normalizeCity($town);
                if ($key === '' || isset($seenCities[$key])) {
                    continue;
                }
                $stops[] = [
                    'sequence' => $nextSeq++,
                    'name' => $town,
                    'city' => $town,
                    'city_key' => $key,
                ];
                $seenCities[$key] = true;
            }
        }

        // Fallback to start/end location names or route name only when neither stops nor corridor produced cities.
        if ($stops === []) {
            foreach (['start_location_name', 'end_location_name'] as $locField) {
                $loc = trim((string) ($planning[$locField] ?? ''));
                if ($loc === '') {
                    continue;
                }
                $town = self::extractCity($loc) ?? $loc;
                $key = self::normalizeCity($town);
                if ($key !== '' && ! isset($seenCities[$key])) {
                    $stops[] = [
                        'sequence' => $nextSeq++,
                        'name' => $loc,
                        'city' => $town,
                        'city_key' => $key,
                    ];
                    $seenCities[$key] = true;
                }
            }

            if ($stops === [] && trim((string) $route->name) !== '') {
                $routeNameClean = preg_replace('/\b(corridor|route|loop|line|sector)\b/i', '', (string) $route->name) ?? (string) $route->name;
                $nameParts = preg_split('/\s*(?:→|->|—|–|-|,)\s*/u', $routeNameClean) ?: [];
                foreach ($nameParts as $part) {
                    $town = trim((string) $part);
                    $key = self::normalizeCity($town);
                    if ($key === '' || isset($seenCities[$key])) {
                        continue;
                    }
                    $stops[] = [
                        'sequence' => $nextSeq++,
                        'name' => $town,
                        'city' => $town,
                        'city_key' => $key,
                    ];
                    $seenCities[$key] = true;
                }
            }
        }

        usort($stops, fn (array $a, array $b) => $a['sequence'] <=> $b['sequence']);

        return $stops;
    }

    /**
     * Match a customer's address (and optional explicit route_stops sequence) against extracted route stops.
     *
     * @param array<int, array{sequence:int, name:string, city:string, city_key:string}> $routeStops
     * @param array<int, int> $pinnedCustomerSequences Map of customer_id => sequence from route_stops
     * @return array{matched_by:string, stop_sequence:int, stop_name:string, stop_city:string}|null
     */
    public static function matchCustomer(
        array $routeStops,
        ?string $address,
        array $pinnedCustomerSequences = [],
        ?int $customerId = null
    ): ?array {
        $extractedCity = self::extractCity($address);

        if ($customerId !== null && isset($pinnedCustomerSequences[$customerId])) {
            $seq = (int) $pinnedCustomerSequences[$customerId];
            $matchingStop = collect($routeStops)->firstWhere('sequence', $seq);

            return [
                'matched_by' => 'route_stop',
                'stop_sequence' => $seq,
                'stop_name' => $matchingStop['name'] ?? 'Assigned Route Stop',
                'stop_city' => $matchingStop['city'] ?? ($extractedCity ?? ''),
            ];
        }

        if ($routeStops === [] || ! is_string($address) || trim($address) === '') {
            return null;
        }

        $primaryCityKey = self::normalizeCity($extractedCity);
        if ($primaryCityKey !== '') {
            foreach ($routeStops as $stop) {
                if ($primaryCityKey === $stop['city_key']) {
                    return [
                        'matched_by' => 'city',
                        'stop_sequence' => $stop['sequence'],
                        'stop_name' => $stop['name'],
                        'stop_city' => $stop['city'],
                    ];
                }
            }
        }

        $segments = self::cleanAddressSegments($address);

        // Secondary exact segment match for non-street area/town segments (e.g. "Pallegama, Embilipitiya").
        if (count($segments) > 1) {
            foreach ($segments as $segment) {
                if (preg_match(self::STREET_WORD_PATTERN, $segment) || preg_match(self::IGNORED_TAIL_SEGMENT_PATTERN, $segment)) {
                    continue;
                }
                $segKey = self::normalizeCity($segment);
                if ($segKey === '') {
                    continue;
                }
                foreach ($routeStops as $stop) {
                    if ($segKey === $stop['city_key']) {
                        return [
                            'matched_by' => 'city',
                            'stop_sequence' => $stop['sequence'],
                            'stop_name' => $stop['name'],
                            'stop_city' => $stop['city'],
                        ];
                    }
                }
            }

            return null;
        }

        // Single-segment fallback (address without commas, e.g., "No 45 Walasmulla"):
        // match town word unless it is immediately followed by a street suffix like "Katuwana Road".
        $single = $segments[0] ?? '';
        if ($single !== '') {
            foreach ($routeStops as $stop) {
                $quoted = preg_quote($stop['city_key'], '/');
                $pattern = '/\b' . $quoted . '\b(?!\s+(?:road|rd|street|st|lane|ln|mawatha|ave|avenue|drive|dr|place|pl)\b)/i';
                if (preg_match($pattern, strtolower($single))) {
                    return [
                        'matched_by' => 'address',
                        'stop_sequence' => $stop['sequence'],
                        'stop_name' => $stop['name'],
                        'stop_city' => $stop['city'],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private static function cleanAddressSegments(string $address): array
    {
        $rawSegments = preg_split('/[,;\r\n]+/', $address) ?: [];
        $segments = [];
        foreach ($rawSegments as $part) {
            $clean = trim((string) $part);
            $clean = preg_replace('/[.]+$/', '', $clean) ?? $clean;
            $clean = trim($clean);
            if ($clean !== '') {
                $segments[] = $clean;
            }
        }

        return $segments;
    }
}

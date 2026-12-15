<?php

namespace App\Services;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Service for geocoding place names using OpenStreetMap's Nominatim API.
 * Uses the public instance so local Docker and production behave the same.
 */
class OSMGeocodingService
{
    private const DEFAULT_NOMINATIM_BASE_URL = 'https://nominatim.openstreetmap.org';
    private const CACHE_TTL = 86400; // 24 hours
    private const MAX_RETRIES = 3;
    private const RETRY_DELAY = 1; // seconds

    public function __construct(
        private ?PlaceGeocodeQueryBuilder $queryBuilder = null,
        private ?PlaceGeocodeCandidateScorer $candidateScorer = null,
    ) {
        $this->queryBuilder ??= new PlaceGeocodeQueryBuilder();
        $this->candidateScorer ??= new PlaceGeocodeCandidateScorer();
    }

    /** Max coordinate count for boundary_geojson we store (avoids memory exhaustion for huge polygons e.g. USA) */
    private const MAX_BOUNDARY_POINTS = 8000;

    private function getPolygonThreshold(): float
    {
        return (float) Config::get('services.nominatim_polygon_threshold', 0.0005);
    }

    private function getNominatimBaseUrl(): string
    {
        return rtrim(
            Config::get('services.nominatim_base_url', self::DEFAULT_NOMINATIM_BASE_URL),
            '/'
        );
    }

    /**
     * Geocode a place name and return OSM data
     */
    public function geocode(string $placeName, ?float $latitude = null, ?float $longitude = null, ?string $subtype = null): ?array
    {
        $match = $this->findBestMatch($this->queryBuilder->fromName($placeName, $latitude, $longitude, $subtype));

        return $match['osm_data'] ?? null;
    }

    /**
     * Geocode using hints from a place span (subtype, coordinates, cleaned name).
     *
     * @return array{osm_data: array, score: float, auto_accepted: bool}|null
     */
    public function findBestMatchForSpan(\App\Models\Span $span): ?array
    {
        return $this->findBestMatch($this->queryBuilder->fromSpan($span));
    }

    /**
     * Search and score candidates for a place span (for disambiguation UIs).
     *
     * @return array{query: PlaceGeocodeQuery, candidates: list<array<string, mixed>>}
     */
    public function searchForSpan(\App\Models\Span $span, ?string $overrideName = null, int $limit = 10): array
    {
        $query = $this->queryBuilder->fromSpan($span, $overrideName);

        return [
            'query' => $query,
            'candidates' => $this->searchScored($query, $limit),
        ];
    }

    /**
     * Classify a place query: auto-accept, needs a human, skip, or no match.
     *
     * @return array{
     *     decision: 'auto_accept'|'needs_disambiguation'|'no_match'|'skip'|'error',
     *     reason: string,
     *     match: array{osm_data: array, score: float, auto_accepted: bool}|null,
     *     candidate_count: int,
     *     choices?: list<array<string, mixed>>,
     *     raw_choices?: list<array{raw: array<string, mixed>, score: float, reasons: list<string>}>
     * }
     */
    public function evaluateQuery(PlaceGeocodeQuery $query, bool $keepChoices = false): array
    {
        if ($query->shouldSkip) {
            Log::info('Skipping geocoding', [
                'place_name' => $query->originalName,
                'reason' => $query->skipReason,
            ]);

            return [
                'decision' => 'skip',
                'reason' => $query->skipReason,
                'match' => null,
                'candidate_count' => 0,
            ];
        }

        $cacheKey = $this->matchCacheKey($query);
        if (Cache::has($cacheKey)) {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['osm_data'])) {
                return [
                    'decision' => 'auto_accept',
                    'reason' => 'Unambiguous match',
                    'match' => $cached,
                    'candidate_count' => 1,
                ];
            }
        }

        try {
            $scored = $this->fetchScoredCandidates($query, 10);
            if ($scored === []) {
                return [
                    'decision' => 'no_match',
                    'reason' => 'No Nominatim results',
                    'match' => null,
                    'candidate_count' => 0,
                ];
            }

            $accepted = $this->candidateScorer->pickAutoAccept($scored, $query);
            if (!$accepted) {
                $reason = count($scored) > 1
                    ? 'Multiple plausible matches'
                    : 'Best match is below auto-accept confidence';

                Log::info('OSM geocode did not auto-accept a result', [
                    'place_name' => $query->originalName,
                    'cleaned' => $query->cleanedName,
                    'candidate_count' => count($scored),
                    'top_score' => $scored[0]['score'] ?? null,
                    'top_type' => $scored[0]['raw']['type'] ?? null,
                    'reason' => $reason,
                ]);

                $result = [
                    'decision' => 'needs_disambiguation',
                    'reason' => $reason,
                    'match' => null,
                    'candidate_count' => count($scored),
                    'choices' => $this->lightweightChoices($scored),
                ];
                if ($keepChoices) {
                    $result['raw_choices'] = $scored;
                }

                return $result;
            }

            $osmData = $this->formatOsmData($accepted['raw']);
            if (($osmData['place_type'] ?? null) === 'continent') {
                return [
                    'decision' => 'skip',
                    'reason' => 'Continents and oceans are too broad to geocode usefully',
                    'match' => null,
                    'candidate_count' => count($scored),
                ];
            }

            $match = [
                'osm_data' => $osmData,
                'score' => $accepted['score'],
                'auto_accepted' => true,
            ];
            Cache::put($cacheKey, $match, self::CACHE_TTL);

            return [
                'decision' => 'auto_accept',
                'reason' => 'Unambiguous match',
                'match' => $match,
                'candidate_count' => count($scored),
            ];
        } catch (\Exception $e) {
            Log::error('OSM geocoding failed for: ' . $query->originalName, [
                'error' => $e->getMessage(),
                'place_name' => $query->originalName,
            ]);

            return [
                'decision' => 'error',
                'reason' => $e->getMessage(),
                'match' => null,
                'candidate_count' => 0,
            ];
        }
    }

    /**
     * @return array{osm_data: array, score: float, auto_accepted: bool}|null
     */
    public function findBestMatch(PlaceGeocodeQuery $query): ?array
    {
        $evaluation = $this->evaluateQuery($query);

        return $evaluation['decision'] === 'auto_accept' ? $evaluation['match'] : null;
    }

    /**
     * @return array{
     *     decision: 'auto_accept'|'needs_disambiguation'|'no_match'|'skip'|'error',
     *     reason: string,
     *     match: array{osm_data: array, score: float, auto_accepted: bool}|null,
     *     candidate_count: int
     * }
     */
    public function evaluateSpan(\App\Models\Span $span, bool $keepChoices = false): array
    {
        return $this->evaluateQuery($this->queryBuilder->fromSpan($span), $keepChoices);
    }

    /**
     * Scored Nominatim choices for a place, including the raw rows so one can be saved later.
     *
     * @return array{choices: list<array<string, mixed>>, raw_choices: list<array{raw: array<string, mixed>, score: float, reasons: list<string>}>}
     */
    public function choicesForSpan(\App\Models\Span $span, ?string $overrideName = null, int $limit = 8): array
    {
        $query = $this->queryBuilder->fromSpan($span, $overrideName);
        $scored = $query->shouldSkip ? [] : $this->fetchScoredCandidates($query, $limit);

        return [
            'choices' => $this->lightweightChoices($scored),
            'raw_choices' => $scored,
        ];
    }

    /**
     * @param  array{raw: array<string, mixed>, score: float, reasons: list<string>}  $scoredItem
     * @return array<string, mixed>
     */
    public function osmDataFromScored(array $scoredItem): array
    {
        return $this->formatOsmData($scoredItem['raw']);
    }

    /**
     * @param  list<array{raw: array<string, mixed>, score: float, reasons: list<string>}>  $scored
     * @return list<array<string, mixed>>
     */
    private function lightweightChoices(array $scored): array
    {
        $choices = [];
        foreach ($scored as $item) {
            $raw = $item['raw'];
            $choices[] = [
                'display_name' => $raw['display_name'] ?? ($raw['name'] ?? 'Unknown'),
                'name' => $raw['name'] ?? null,
                'type' => $raw['type'] ?? ($raw['class'] ?? 'location'),
                'score' => round((float) ($item['score'] ?? 0), 3),
                'latitude' => isset($raw['lat']) ? (float) $raw['lat'] : null,
                'longitude' => isset($raw['lon']) ? (float) $raw['lon'] : null,
            ];
        }

        return $choices;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function searchScored(PlaceGeocodeQuery $query, int $limit = 10): array
    {
        if ($query->shouldSkip) {
            return [];
        }

        $scored = $this->fetchScoredCandidates($query, $limit);
        $candidates = [];
        foreach (array_slice($scored, 0, $limit) as $item) {
            $raw = $item['raw'];
            $candidates[] = [
                'lat' => $raw['lat'] ?? null,
                'lon' => $raw['lon'] ?? null,
                'osm_type' => $raw['osm_type'] ?? 'node',
                'osm_id' => $raw['osm_id'] ?? null,
                'display_name' => $raw['display_name'] ?? ($raw['name'] ?? 'Unknown'),
                'name' => $raw['name'] ?? null,
                'type' => $raw['type'] ?? ($raw['class'] ?? 'location'),
                'class' => $raw['class'] ?? null,
                'addresstype' => $raw['addresstype'] ?? null,
                'geojson' => $raw['geojson'] ?? null,
                'score' => round($item['score'], 3),
                'reasons' => $item['reasons'],
            ];
        }

        return $candidates;
    }

    /**
     * Reverse geocode coordinates to get place information.
     * Tries zoom 18 first (building level), then progressively lower until we get
     * a useful result (town/city or more specific). Avoids returning just "United States"
     * when no building exists at the point.
     *
     * @param float $latitude
     * @param float $longitude
     * @return array|null Returns null on failure, otherwise array with location info
     */
    public function reverseGeocode(float $latitude, float $longitude): ?array
    {
        // Bump version to bust stale cache from previous implementations
        $cacheKey = 'osm_reverse_progressive_v2_' . round($latitude, 6) . '_' . round($longitude, 6);

        // Check cache first
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            // Try from most detailed (18=building) down to least (3=country)
            // Stop when we get a result with locality info (town, city, suburb, etc.)
            $zoomLevels = [18, 14, 12, 10, 8, 5, 3];
            $result = null;

            foreach ($zoomLevels as $index => $zoom) {
                // Nominatim rate limit: 1 req/sec - wait between attempts
                if ($index > 0) {
                    usleep(1100000); // 1.1 seconds
                }

                $response = Http::withHeaders([
                    'Accept-Language' => 'en',
                    'User-Agent' => config('app.user_agent')
                ])->get($this->getNominatimBaseUrl() . '/reverse', [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'format' => 'json',
                    'addressdetails' => 1,
                    'extratags' => 1,
                    'namedetails' => 1,
                    'zoom' => $zoom,
                ]);

                if (!$response->successful()) {
                    continue;
                }

                $data = $response->json();
                if (!$data || isset($data['error'])) {
                    continue;
                }

                $result = [
                    'display_name' => $data['display_name'] ?? null,
                    'name' => $data['name'] ?? $data['namedetails']['name'] ?? null,
                    'place_id' => $data['place_id'] ?? null,
                    'osm_type' => $data['osm_type'] ?? null,
                    'osm_id' => $data['osm_id'] ?? null,
                    'type' => $data['type'] ?? null,
                    'class' => $data['class'] ?? null,
                    'address' => $data['address'] ?? [],
                ];

                if ($this->reverseGeocodeResultIsUseful($result)) {
                    break;
                }
            }

            if ($result) {
                Cache::put($cacheKey, $result, self::CACHE_TTL);
            }

            return $result;

        } catch (\Exception $e) {
            Log::error('Reverse geocoding failed', [
                'coordinates' => [$latitude, $longitude],
                'error' => $e->getMessage()
            ]);

            return null;
        }
    }

    /**
     * Check if a reverse geocode result has useful locality detail (town, city, suburb, etc.)
     * rather than just country-level.
     */
    private function reverseGeocodeResultIsUseful(array $result): bool
    {
        $address = $result['address'] ?? [];
        $displayName = $result['display_name'] ?? '';

        $localityKeys = ['city', 'town', 'village', 'suburb', 'neighbourhood', 'municipality', 'county', 'state', 'state_district'];
        foreach ($localityKeys as $key) {
            if (!empty($address[$key])) {
                return true;
            }
        }

        // Also accept if we have road/building (address-level detail)
        if (!empty($address['road']) || !empty($address['building'])) {
            return true;
        }

        // If display_name has multiple comma-separated parts, it's likely more than just country
        $parts = array_map('trim', explode(',', $displayName));
        if (count($parts) >= 2) {
            return true;
        }

        return false;
    }

    /**
     * Search for multiple matches (for disambiguation)
     */
    public function search(string $placeName, int $limit = 5, ?float $latitude = null, ?float $longitude = null, ?string $subtype = null): array
    {
        $query = $this->queryBuilder->fromName($placeName, $latitude, $longitude, $subtype);
        $results = [];
        foreach (array_slice($this->fetchScoredCandidates($query, $limit), 0, $limit) as $item) {
            try {
                $formatted = $this->formatOsmData($item['raw']);
                if (($formatted['place_type'] ?? null) !== 'continent') {
                    $results[] = $formatted;
                }
            } catch (\Exception $e) {
                continue;
            }
        }

        return $results;
    }

    /**
     * @return list<array{raw: array<string, mixed>, score: float, reasons: list<string>}>
     */
    private function fetchScoredCandidates(PlaceGeocodeQuery $query, int $limit): array
    {
        $rawResults = [];
        $baseUrl = $this->getNominatimBaseUrl();

        $structured = $query->structuredParams();
        if ($structured !== []) {
            $rawResults = $this->mergeNominatimResults(
                $rawResults,
                $this->searchNominatim($structured, $limit, $baseUrl)
            );
        }

        if ($query->looksLikeLondon() && $query->street && !$this->resultsMentionStreet($rawResults, $query)) {
            $streetLine = trim(($query->houseNumber ? $query->houseNumber.' ' : '').$query->street);
            $rawResults = $this->mergeNominatimResults(
                $rawResults,
                $this->searchNominatim([
                    'street' => $streetLine,
                    'city' => 'London',
                    'country' => 'United Kingdom',
                ], $limit, $baseUrl)
            );
        }

        if ($query->houseName && !$this->hasPreferredAddressHit($rawResults)) {
            $houseQuery = $this->houseNameSearchStrings($query)[0] ?? null;
            if ($houseQuery !== null) {
                $rawResults = $this->mergeNominatimResults(
                    $rawResults,
                    $this->searchNominatim(['q' => $houseQuery], $limit, $baseUrl)
                );
            }
        }

        $needsFreeText = $query->street
            ? !$this->resultsMentionStreet($rawResults, $query)
            : $rawResults === [];
        if ($needsFreeText) {
            foreach ($query->searchStrings() as $searchString) {
                $rawResults = $this->mergeNominatimResults(
                    $rawResults,
                    $this->searchNominatim(['q' => $searchString], $limit, $baseUrl)
                );
                $found = $query->street
                    ? $this->resultsMentionStreet($rawResults, $query)
                    : $rawResults !== [];
                if ($found) {
                    break;
                }
            }
        }

        if ($query->street && $this->resultsMentionStreet($rawResults, $query)) {
            $rawResults = array_values(array_filter(
                $rawResults,
                fn ($raw) => is_array($raw) && $this->resultsMentionStreet([$raw], $query)
            ));
        } elseif ($query->street) {
            $rawResults = [];
        }

        if ($rawResults === [] && $query->latitude !== null && $query->longitude !== null) {
            $zoom = $query->looksLikeAddress() ? 18 : 10;
            $reverse = $this->reverseAt($query->latitude, $query->longitude, $zoom);
            if (is_array($reverse) && !isset($reverse['error'])
                && (!$query->street || $this->resultsMentionStreet([$reverse], $query))) {
                $rawResults[] = $reverse;
            }
        }

        return $this->candidateScorer->score($rawResults, $query);
    }

    /**
     * @return list<string>
     */
    private function houseNameSearchStrings(PlaceGeocodeQuery $query): array
    {
        if (!$query->houseName) {
            return [];
        }

        $houseName = strtolower($query->houseName);

        return array_values(array_filter(
            $query->searchStrings(),
            fn (string $searchString) => str_contains(strtolower($searchString), $houseName)
        ));
    }

    /**
     * @param list<array<string, mixed>> $rawResults
     */
    /**
     * A borough or suburb is not a match for a street we asked for.
     *
     * @param list<array<string, mixed>> $rawResults
     */
    private function resultsMentionStreet(array $rawResults, PlaceGeocodeQuery $query): bool
    {
        if ($query->street === null || $query->street === '') {
            return $rawResults !== [];
        }

        $street = strtolower($query->street);
        foreach ($rawResults as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $address = is_array($raw['address'] ?? null) ? $raw['address'] : [];
            $haystack = strtolower(implode(' ', array_filter([
                (string) ($raw['display_name'] ?? ''),
                (string) ($raw['name'] ?? ''),
                (string) ($address['road'] ?? ''),
                (string) ($address['pedestrian'] ?? ''),
                (string) ($address['footway'] ?? ''),
            ])));
            if ($haystack !== '' && str_contains($haystack, $street)) {
                return true;
            }
        }

        return false;
    }

    private function hasPreferredAddressHit(array $rawResults): bool
    {
        foreach ($rawResults as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $type = strtolower((string) ($raw['type'] ?? ''));
            $class = strtolower((string) ($raw['class'] ?? ''));
            if ($class === 'building' || in_array($type, [
                'house', 'building', 'residential', 'yes', 'apartments', 'detached',
                'terrace', 'semidetached_house', 'office', 'address',
            ], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $existing
     * @param list<array<string, mixed>> $incoming
     * @return list<array<string, mixed>>
     */
    private function mergeNominatimResults(array $existing, array $incoming): array
    {
        $merged = [];
        foreach (array_merge($existing, $incoming) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $key = strtolower((string) ($row['osm_type'] ?? '') . ':' . (string) ($row['osm_id'] ?? ''));
            if ($key === ':' || isset($merged[$key])) {
                continue;
            }
            $merged[$key] = $row;
        }

        return array_values($merged);
    }

    /**
     * @param array<string, scalar> $searchParams
     * @return list<array<string, mixed>>
     */
    private function searchNominatim(array $searchParams, int $limit, string $baseUrl): array
    {
        $params = array_merge([
            'format' => 'json',
            'limit' => $limit,
            'addressdetails' => 1,
            'extratags' => 1,
            'namedetails' => 1,
            'polygon_geojson' => 1,
            'polygon_threshold' => $this->getPolygonThreshold(),
        ], $searchParams);

        $attempts = 0;
        while ($attempts < self::MAX_RETRIES) {
            try {
                $response = Http::timeout(10)
                    ->withHeaders([
                        'User-Agent' => config('app.user_agent'),
                        'Accept-Language' => 'en',
                    ])
                    ->get(rtrim($baseUrl, '/') . '/search', $params);

                if ($response->successful()) {
                    $json = $response->json();

                    return is_array($json) ? $json : [];
                }

                if ($response->status() === 429) {
                    sleep((self::RETRY_DELAY * 2) ** $attempts);
                }
            } catch (\Exception $e) {
                Log::warning('OSM request failed, attempt ' . ($attempts + 1), [
                    'error' => $e->getMessage(),
                    'params' => $searchParams,
                    'base_url' => $baseUrl,
                ]);
            }

            $attempts++;
            if ($attempts < self::MAX_RETRIES) {
                sleep(self::RETRY_DELAY);
            }
        }

        return [];
    }

    private function matchCacheKey(PlaceGeocodeQuery $query): string
    {
        return 'osm_geocode_v2_' . md5(json_encode([
            $query->cleanedName,
            $query->subtype,
            $query->latitude !== null ? round($query->latitude, 4) : null,
            $query->longitude !== null ? round($query->longitude, 4) : null,
        ]));
    }

    /**
     * Make a request to Nominatim API with retry logic
     */
    private function makeNominatimRequest(string $placeName, int $limit = 1, ?float $latitude = null, ?float $longitude = null): array
    {
        $attempts = 0;
        
        while ($attempts < self::MAX_RETRIES) {
            try {
                $params = [
                    'q' => $placeName,
                    'format' => 'json',
                    'limit' => $limit,
                    'addressdetails' => 1,
                    'extratags' => 1,
                    'namedetails' => 1,
                    'polygon_geojson' => 1,
                    'polygon_threshold' => $this->getPolygonThreshold(),
                ];
                
                // Add coordinate context if available
                if ($latitude !== null && $longitude !== null) {
                    $params['lat'] = $latitude;
                    $params['lon'] = $longitude;
                    $params['bounded'] = 1; // Restrict results to within a reasonable area
                }
                
                $response = Http::timeout(10)
                    ->withHeaders([
                        'User-Agent' => config('app.user_agent'),
                        'Accept-Language' => 'en'
                    ])
                    ->get($this->getNominatimBaseUrl() . '/search', $params);

                if ($response->successful()) {
                    return $response->json();
                }

                // If we get a 429 (rate limit), wait longer
                if ($response->status() === 429) {
                    $waitTime = (self::RETRY_DELAY * 2) ** $attempts;
                    Log::warning('OSM rate limit hit, waiting ' . $waitTime . ' seconds');
                    sleep($waitTime);
                }

            } catch (\Exception $e) {
                Log::warning('OSM request failed, attempt ' . ($attempts + 1), [
                    'error' => $e->getMessage(),
                    'place_name' => $placeName
                ]);
            }

            $attempts++;
            
            if ($attempts < self::MAX_RETRIES) {
                sleep(self::RETRY_DELAY);
            }
        }

        throw new \Exception('Failed to geocode place after ' . self::MAX_RETRIES . ' attempts: ' . $placeName);
    }

    /**
     * Get administrative hierarchy using OSM admin_level system
     */
    public function getAdministrativeHierarchyByCoordinates(float $latitude, float $longitude): array
    {
        $cacheKey = "osm_admin_hierarchy_coords_{$latitude}_{$longitude}";
        
        // Check cache first
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            // Use Nominatim reverse geocoding to get the base location
            $response = Http::withHeaders([
                'Accept-Language' => 'en',
                'User-Agent' => config('app.user_agent')
            ])->get($this->getNominatimBaseUrl() . '/reverse', [
                'lat' => $latitude,
                'lon' => $longitude,
                'format' => 'json',
                'addressdetails' => 1,
                'extratags' => 1,
                'namedetails' => 1
            ]);

            if (!$response->successful()) {
                Log::warning('Nominatim reverse geocoding failed', [
                    'coordinates' => [$latitude, $longitude],
                    'status' => $response->status()
                ]);
                return [];
            }

            $nominatimData = $response->json();
            
            // Get admin hierarchy using Overpass API to fetch admin_level data
            $hierarchy = $this->buildAdminHierarchyFromOverpass($latitude, $longitude, $nominatimData);
            
            // Cache the result
            Cache::put($cacheKey, $hierarchy, self::CACHE_TTL);
            
            return $hierarchy;
            
        } catch (\Exception $e) {
            Log::error('Failed to get administrative hierarchy', [
                'coordinates' => [$latitude, $longitude],
                'error' => $e->getMessage()
            ]);
            
            return [];
        }
    }

    /**
     * Build admin hierarchy using Overpass API to get admin_level data
     */
    private function buildAdminHierarchyFromOverpass(float $latitude, float $longitude, array $nominatimData): array
    {
        try {
            // Build Overpass query to get all administrative boundaries containing this point
            // Use a large radius to capture all nested administrative boundaries
            // This captures all parent boundaries at all admin levels (2-16), including intermediate levels like 11, 13, 15
            // Using a large radius (50km) to ensure we capture all nested boundaries, not just those near the point
            $query = "
                [out:json][timeout:25];
                (
                    way[\"admin_level\"][\"boundary\"=\"administrative\"](around:50000,{$latitude},{$longitude});
                    relation[\"admin_level\"][\"boundary\"=\"administrative\"](around:50000,{$latitude},{$longitude});
                );
                out body;
                >;
                out skel qt;
            ";

            $response = Http::withHeaders([
                'User-Agent' => config('app.user_agent')
            ])->post('https://overpass-api.de/api/interpreter', $query);

            if (!$response->successful()) {
                Log::warning('Overpass API request failed', [
                    'coordinates' => [$latitude, $longitude],
                    'status' => $response->status()
                ]);
                return $this->buildAdminHierarchyFromNominatim($nominatimData);
            }

            $overpassData = $response->json();
            
            // Extract admin_level data from Overpass response
            $adminLevels = $this->extractAdminLevelsFromOverpass($overpassData, $nominatimData);
            
            // Sort by admin_level (even numbers only, ascending)
            usort($adminLevels, function($a, $b) {
                return $a['admin_level'] <=> $b['admin_level'];
            });
            
            return $adminLevels;
            
        } catch (\Exception $e) {
            Log::error('Overpass API failed, falling back to Nominatim', [
                'coordinates' => [$latitude, $longitude],
                'error' => $e->getMessage()
            ]);
            
            return $this->buildAdminHierarchyFromNominatim($nominatimData);
        }
    }

    /**
     * Extract admin_level data from Overpass response
     */
    private function extractAdminLevelsFromOverpass(array $overpassData, array $nominatimData): array
    {
        $adminLevels = [];
        $elements = $overpassData['elements'] ?? [];
        $seenLevels = []; // Track seen admin_level + name combinations to avoid exact duplicates
        
        foreach ($elements as $element) {
            if (isset($element['tags']['admin_level']) && isset($element['tags']['name'])) {
                $adminLevel = (int) $element['tags']['admin_level'];
                
                // Include admin_levels 2-16 (including odd numbers like 9 for London boroughs)
                if ($adminLevel >= 2 && $adminLevel <= 16) {
                    $name = $element['tags']['name'];
                    
                    // Try to get English name if available
                    if (isset($element['tags']['name:en'])) {
                        $name = $element['tags']['name:en'];
                    }
                    
                    // Avoid exact duplicates (same admin_level and name)
                    $key = $adminLevel . '|' . $name;
                    if (isset($seenLevels[$key])) {
                        continue;
                    }
                    $seenLevels[$key] = true;
                    
                    $adminLevels[] = [
                        'name' => $name,
                        'admin_level' => $adminLevel,
                        'type' => $this->getAdminLevelType($adminLevel),
                        'osm_id' => $element['id'],
                        'osm_type' => $element['type']
                    ];
                }
            }
        }
        
        // If no admin_level data found, fall back to Nominatim
        if (empty($adminLevels)) {
            return $this->buildAdminHierarchyFromNominatim($nominatimData);
        }
        
        return $adminLevels;
    }

    /**
     * Get type name for admin_level
     */
    private function getAdminLevelType(int $adminLevel): string
    {
        $types = [
            2 => 'country',
            3 => 'state', // Some countries use level 3 for states
            4 => 'state',
            5 => 'state', // Some regions use level 5
            6 => 'county',
            7 => 'county', // Some counties use level 7
            8 => 'city',
            9 => 'borough', // London boroughs, metropolitan boroughs
            10 => 'district',
            11 => 'district', // Some districts use level 11
            12 => 'neighbourhood',
            13 => 'neighbourhood', // Some neighbourhoods use level 13
            14 => 'sub-neighbourhood',
            15 => 'sub-neighbourhood', // Some sub-neighbourhoods use level 15
            16 => 'building'
        ];
        
        return $types[$adminLevel] ?? 'administrative';
    }

    /**
     * Fallback: Build hierarchy from Nominatim data when Overpass fails
     */
    private function buildAdminHierarchyFromNominatim(array $nominatimData): array
    {
        $address = $nominatimData['address'] ?? [];
        $hierarchy = [];
        
        // Map Nominatim address keys to admin_level equivalents
        $addressMapping = [
            'country' => ['admin_level' => 2, 'type' => 'country'],
            'state' => ['admin_level' => 4, 'type' => 'state'],
            'county' => ['admin_level' => 6, 'type' => 'county'],
            'city' => ['admin_level' => 8, 'type' => 'city'],
            'city_district' => ['admin_level' => 9, 'type' => 'borough'], // London boroughs often appear as city_district
            'town' => ['admin_level' => 10, 'type' => 'town'],
            'suburb' => ['admin_level' => 10, 'type' => 'district'],
            'neighbourhood' => ['admin_level' => 12, 'type' => 'neighbourhood'],
            'quarter' => ['admin_level' => 12, 'type' => 'neighbourhood'],
            'district' => ['admin_level' => 10, 'type' => 'district']
        ];
        
        $placeType = $nominatimData['type'] ?? null;
        $maxLevel = $this->getMaxLevelForPlaceType($placeType);

        foreach ($addressMapping as $nominatimKey => $mapping) {
            if (isset($address[$nominatimKey])) {
                // Include all administrative levels up to the place's level
                // But don't include levels below the place's level (e.g., if place is a city, don't include town/suburb levels)
                if ($mapping['admin_level'] <= $maxLevel) {
                    $hierarchy[] = [
                        'name' => $address[$nominatimKey],
                        'admin_level' => $mapping['admin_level'],
                        'type' => $mapping['type'],
                        'nominatim_key' => $nominatimKey
                    ];
                }
            }
        }
        
        // Add the place itself at its appropriate level
        $placeName = $nominatimData['name'] ?? '';
        if ($placeName && $maxLevel > 0) {
            $hierarchy[] = [
                'name' => $placeName,
                'admin_level' => $maxLevel,
                'type' => $placeType ?? 'unknown',
                'nominatim_key' => 'place_itself'
            ];
        }
        
        return $hierarchy;
    }

    /**
     * Resolve this place's admin_level: explicit (lookup/extratags) > OSM identity in hierarchy > most specific containing boundary > name match > place_type map.
     * When the place is a node/way (e.g. place:suburb "Hackney") search returns that, not the boundary relation; use the most specific boundary in the hierarchy (max admin_level).
     */
    private function resolveAdminLevelFromOsmData(?int $explicitFromExtratags, string $placeName, string $placeType, array $hierarchy, ?string $placeOsmId = null, ?string $placeOsmType = null): ?int
    {
        if ($explicitFromExtratags !== null && $explicitFromExtratags >= 2 && $explicitFromExtratags <= 16) {
            return $explicitFromExtratags;
        }
        // This place's own boundary is in the hierarchy (same OSM entity)
        if ($placeOsmId !== null && $placeOsmType !== null) {
            foreach ($hierarchy as $level) {
                if (!isset($level['admin_level'])) {
                    continue;
                }
                $levelOsmId = isset($level['osm_id']) ? (string) $level['osm_id'] : null;
                $levelOsmType = isset($level['osm_type']) ? $this->normaliseOsmType($level['osm_type']) : null;
                if ($levelOsmId === $placeOsmId && $levelOsmType === $placeOsmType) {
                    return (int) $level['admin_level'];
                }
            }
        }
        // Place is a node/way (e.g. place:suburb "Hackney"); use most specific containing boundary from hierarchy (max admin_level)
        $levels = array_filter(array_map(function ($level) {
            return isset($level['admin_level']) ? (int) $level['admin_level'] : null;
        }, $hierarchy));
        if (!empty($levels)) {
            return max($levels);
        }
        foreach ($hierarchy as $level) {
            $levelName = $level['name'] ?? '';
            if ($levelName !== '' && isset($level['admin_level']) && strtolower($levelName) === strtolower($placeName)) {
                return (int) $level['admin_level'];
            }
        }
        $level = $this->getMaxLevelForPlaceType($placeType);
        return $level;
    }

    /**
     * Normalise OSM type to 'relation' or 'way' for consistent comparison with Overpass output.
     */
    private function normaliseOsmType($osmType): string
    {
        $t = strtolower((string) $osmType);
        if ($t === 'r' || $t === 'relation') {
            return 'relation';
        }
        if ($t === 'w' || $t === 'way') {
            return 'way';
        }
        return $t;
    }

    /**
     * OSM-consistent mapping: place_type from Nominatim/Overpass -> admin_level (2–16).
     * No hardcoded place names; same type always maps to same level.
     */
    private function getMaxLevelForPlaceType(?string $placeType): int
    {
        $typeToLevel = [
            'country' => 2,
            'state' => 4,
            'administrative' => 6,
            'city' => 8,
            'borough' => 9,
            'city_district' => 9,
            'town' => 10,
            'suburb' => 10,
            'neighbourhood' => 12,
            'district' => 10,
            'village' => 10,
            'hamlet' => 12,
            'quarter' => 12,
            'building' => 16,
            'house' => 16,
            'museum' => 16,
            'landmark' => 16,
            'attraction' => 16,
            'historic' => 16,
            'memorial' => 16,
            'monument' => 16,
        ];

        return $typeToLevel[$placeType] ?? 10;
    }

    /**
     * Build admin hierarchy from Nominatim address components (legacy method)
     */
    private function buildAdminHierarchy(array $address): array
    {
        // This is now a legacy method - use getAdministrativeHierarchyByCoordinates instead
        return $this->buildAdminHierarchyFromNominatim(['address' => $address]);
    }

    /**
     * Single Nominatim reverse call at (lat, lon). Returns raw response or null.
     */
    private function reverseAt(float $latitude, float $longitude, int $zoom = 10): ?array
    {
        $cacheKey = 'osm_reverse_at_' . round($latitude, 5) . '_' . round($longitude, 5) . '_' . $zoom;
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }
        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Accept-Language' => 'en',
                    'User-Agent' => config('app.user_agent'),
                ])
                ->get($this->getNominatimBaseUrl() . '/reverse', [
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'format' => 'json',
                    'addressdetails' => 1,
                    'extratags' => 1,
                    'zoom' => $zoom,
                ]);
            if (!$response->successful()) {
                return null;
            }
            $data = $response->json();
            if (!$data || isset($data['error'])) {
                return null;
            }
            Cache::put($cacheKey, $data, self::CACHE_TTL);
            return $data;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Build hierarchy from Nominatim address keys only (parents for display).
     */
    private function buildHierarchyFromAddress(array $address): array
    {
        $mapping = [
            'country' => ['admin_level' => 2, 'type' => 'country'],
            'state' => ['admin_level' => 4, 'type' => 'state'],
            'county' => ['admin_level' => 6, 'type' => 'county'],
            'city' => ['admin_level' => 8, 'type' => 'city'],
            'city_district' => ['admin_level' => 9, 'type' => 'borough'],
            'town' => ['admin_level' => 10, 'type' => 'town'],
            'suburb' => ['admin_level' => 10, 'type' => 'district'],
            'neighbourhood' => ['admin_level' => 12, 'type' => 'neighbourhood'],
            'district' => ['admin_level' => 10, 'type' => 'district'],
        ];
        $hierarchy = [];
        foreach ($mapping as $key => $m) {
            if (!empty($address[$key])) {
                $hierarchy[] = [
                    'name' => $address[$key],
                    'admin_level' => $m['admin_level'],
                    'type' => $m['type'],
                ];
            }
        }
        return $hierarchy;
    }

    /**
     * Format Nominatim response into our OSM data structure.
     * Hierarchy from one Nominatim reverse at (lat,lon). admin_level from result extratags only.
     */
    private function formatOsmData(array $nominatimResult): array
    {
        $address = $nominatimResult['address'] ?? [];
        $hierarchy = [];
        if (isset($nominatimResult['lat'], $nominatimResult['lon'])) {
            $reverse = $this->reverseAt((float) $nominatimResult['lat'], (float) $nominatimResult['lon']);
            if ($reverse !== null && !empty($reverse['address'])) {
                $hierarchy = $this->buildHierarchyFromAddress($reverse['address']);
            }
        }
        if (empty($hierarchy) && !empty($address)) {
            $hierarchy = $this->buildHierarchyFromAddress($address);
        }

        // Determine if this is a building address that needs special handling
        $placeType = $nominatimResult['type'] ?? '';
        $isBuildingAddress = in_array($placeType, ['house', 'building', 'address', 'office']) || 
                            isset($address['house_number']) || 
                            isset($address['road']);
        
        // For building addresses, always use our custom extraction method
        if ($isBuildingAddress) {
            $canonicalName = $nominatimResult['display_name'] ?? $nominatimResult['name'] ?? '';
            $placeName = $this->extractMeaningfulPlaceName($canonicalName, $nominatimResult);

        } else {
            // For non-building places, try to get English name from namedetails first
            if (isset($nominatimResult['namedetails']['name:en'])) {
                $placeName = $nominatimResult['namedetails']['name:en'];
            } else {
                // Fall back to display_name or name
                $canonicalName = $nominatimResult['display_name'] ?? $nominatimResult['name'] ?? '';
                $placeName = $this->extractMeaningfulPlaceName($canonicalName, $nominatimResult);
            }
            
            // Convert Italian city names to English (fallback for cases without namedetails)
            $italianToEnglish = [
                'Roma' => 'Rome',
                'Milano' => 'Milan',
                'Firenze' => 'Florence',
                'Venezia' => 'Venice',
                'Napoli' => 'Naples',
                'Torino' => 'Turin',
                'Genova' => 'Genoa',
                'Bologna' => 'Bologna',
                'Palermo' => 'Palermo',
                'Catania' => 'Catania'
            ];
            
            if (isset($italianToEnglish[$placeName])) {
                $placeName = $italianToEnglish[$placeName];
            }
        }

        $placeName = trim($placeName);
        if ($placeName === '') {
            $placeName = $nominatimResult['display_name'] ?? $nominatimResult['name'] ?? 'Unknown';
        }

        $lat = isset($nominatimResult['lat']) ? (float) $nominatimResult['lat'] : null;
        $lon = isset($nominatimResult['lon']) ? (float) $nominatimResult['lon'] : null;
        if ($lat === null || $lon === null) {
            $bbox = $nominatimResult['boundingbox'] ?? null;
            if (is_array($bbox) && count($bbox) >= 4) {
                $lat = ((float) $bbox[0] + (float) $bbox[1]) / 2;
                $lon = ((float) $bbox[2] + (float) $bbox[3]) / 2;
            }
        }
        if ($lat === null || $lon === null) {
            Log::warning('Nominatim result missing lat/lon and boundingbox', [
                'place_id' => $nominatimResult['place_id'] ?? null,
                'osm_type' => $nominatimResult['osm_type'] ?? null,
            ]);
            throw new \InvalidArgumentException('Nominatim result must have lat/lon or boundingbox');
        }

        $placeType = $nominatimResult['type'] ?? $nominatimResult['class'] ?? 'unknown';
        // admin_level only from Nominatim result (we already prefer a boundary in geocode())
        $adminLevel = isset($nominatimResult['extratags']['admin_level'])
            ? (int) $nominatimResult['extratags']['admin_level']
            : null;

        $osmData = [
            'place_id' => $nominatimResult['place_id'] ?? 0,
            'osm_type' => $nominatimResult['osm_type'] ?? 'way',
            'osm_id' => $nominatimResult['osm_id'] ?? 0,
            'wikidata_id' => $nominatimResult['extratags']['wikidata'] ?? null,
            'canonical_name' => $placeName,
            'display_name' => $nominatimResult['display_name'] ?? $nominatimResult['name'] ?? '',
            'coordinates' => [
                'latitude' => $lat,
                'longitude' => $lon
            ],
            'hierarchy' => $hierarchy,
            'place_type' => $placeType,
            'admin_level' => $adminLevel,
            'importance' => $nominatimResult['importance'] ?? 0
        ];
        
        // Store address components for later use (e.g., road name extraction)
        if (isset($nominatimResult['address']) && is_array($nominatimResult['address'])) {
            $osmData['address'] = $nominatimResult['address'];
        }

        // Store boundary geometry when Nominatim returns it (polygon_geojson=1)
        // Skip very large polygons (e.g. USA) to avoid memory exhaustion and huge DB payloads
        $boundaryGeo = $nominatimResult['geojson'] ?? $nominatimResult['geometry'] ?? null;
        if ($boundaryGeo !== null && (is_array($boundaryGeo) || is_object($boundaryGeo))) {
            $geoArray = is_array($boundaryGeo) ? $boundaryGeo : json_decode(json_encode($boundaryGeo), true);
            if ($geoArray !== null && $this->isAreaGeoJson($geoArray)) {
                if ($this->countBoundaryPoints($geoArray) > self::MAX_BOUNDARY_POINTS) {
                    $geoArray = $this->boundaryThatFits(
                        $geoArray,
                        (string) ($nominatimResult['osm_type'] ?? ''),
                        (int) ($nominatimResult['osm_id'] ?? 0)
                    );
                }
                if (is_array($geoArray)) {
                    $osmData['boundary_geojson'] = $geoArray;
                } else {
                    Log::info('Skipping boundary_geojson (polygon too large)', [
                        'place' => $placeName ?? ($nominatimResult['display_name'] ?? null),
                        'osm_type' => $nominatimResult['osm_type'] ?? null,
                        'osm_id' => $nominatimResult['osm_id'] ?? null,
                    ]);
                }
            }
        }

        return $osmData;
    }

    /**
     * Count coordinate points in a GeoJSON-like array (Polygon/MultiPolygon coordinates).
     * Stops at MAX_BOUNDARY_POINTS+1 to avoid iterating huge polygons.
     */
    private function countBoundaryPoints(array $geo, int $limit = 0): int
    {
        $limit = $limit > 0 ? $limit : self::MAX_BOUNDARY_POINTS + 1;
        $count = 0;
        $this->countBoundaryPointsRecurse($geo, $limit, $count);

        return $count;
    }

    /**
     * @param array $arr GeoJSON coordinates structure (nested arrays)
     * @param int $limit Stop counting when count would exceed this
     * @param int $count Accumulator (by reference)
     */
    private function countBoundaryPointsRecurse(array $arr, int $limit, int &$count): void
    {
        if ($count >= $limit) {
            return;
        }
        // Coordinate: array of 2 or 3 numbers
        if (count($arr) >= 2 && count($arr) <= 3 && isset($arr[0], $arr[1]) && is_numeric($arr[0]) && is_numeric($arr[1])) {
            $count++;

            return;
        }
        foreach ($arr as $child) {
            if (is_array($child)) {
                $this->countBoundaryPointsRecurse($child, $limit, $count);
                if ($count >= $limit) {
                    return;
                }
            }
        }
    }

    /**
     * Keep an area outline that fits the storage cap.
     * A country coastline from Nominatim can be far larger than that cap; a coarser
     * threshold still draws the country instead of leaving only its centre point.
     *
     * @param  array<string, mixed>|null  $geo
     * @return array<string, mixed>|null
     */
    private function boundaryThatFits(?array $geo, string $osmType, int $osmId): ?array
    {
        if (is_array($geo) && $this->isAreaGeoJson($geo) && $this->countBoundaryPoints($geo) <= self::MAX_BOUNDARY_POINTS) {
            return $geo;
        }

        if ($osmType === '' || $osmId === 0 || !is_array($geo) || !$this->isAreaGeoJson($geo)) {
            return null;
        }

        foreach ($this->coarserPolygonThresholds() as $threshold) {
            if (!app()->runningUnitTests()) {
                usleep(1100000);
            }

            $coarser = $this->fetchNominatimLookup($osmType, $osmId, $threshold);
            $candidate = is_array($coarser) ? ($coarser['geojson'] ?? null) : null;
            if (!is_array($candidate)) {
                continue;
            }
            if ($this->isAreaGeoJson($candidate) && $this->countBoundaryPoints($candidate) <= self::MAX_BOUNDARY_POINTS) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * @return list<float>
     */
    private function coarserPolygonThresholds(): array
    {
        $current = $this->getPolygonThreshold();

        return array_values(array_filter(
            [0.002, 0.005, 0.01, 0.02, 0.05, 0.1],
            fn (float $threshold) => $threshold > $current
        ));
    }

    /**
     * @param  array<string, mixed>  $geo
     */
    private function isAreaGeoJson(array $geo): bool
    {
        $type = $geo['type'] ?? null;
        if (in_array($type, ['Polygon', 'MultiPolygon'], true)) {
            return true;
        }
        if ($type === 'Feature') {
            $geometry = $geo['geometry'] ?? null;

            return is_array($geometry) && $this->isAreaGeoJson($geometry);
        }
        if ($type === 'FeatureCollection') {
            foreach ($geo['features'] ?? [] as $feature) {
                if (is_array($feature) && $this->isAreaGeoJson($feature)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Generate a hierarchical slug from OSM data
     */
    public function generateHierarchicalSlug(array $osmData): string
    {
        $parts = [];
        
        // Start with the canonical name
        $parts[] = $this->slugify($osmData['canonical_name']);
        
        // Add hierarchy levels (city, state, country)
        // Include city (admin_level 8), state (admin_level 4), and country (admin_level 2)
        foreach ($osmData['hierarchy'] as $level) {
            $levelType = $level['type'] ?? '';
            $adminLevel = $level['admin_level'] ?? null;
            
            // Include city if it exists (admin_level 8, type 'city')
            if ($adminLevel === 8 && $levelType === 'city') {
                $parts[] = $this->slugify($level['name']);
            }
            // Include state (admin_level 4, type 'state')
            elseif ($levelType === 'state') {
                $parts[] = $this->slugify($level['name']);
            }
            // Include country (admin_level 2, type 'country')
            elseif ($levelType === 'country') {
                $parts[] = $this->slugify($level['name']);
            }
        }
        
        return implode('-', array_unique($parts));
    }

    /**
     * Extract a meaningful place name from the canonical name, handling building addresses properly
     */
    private function extractMeaningfulPlaceName(string $canonicalName, array $nominatimResult): string
    {
        $address = $nominatimResult['address'] ?? [];
        $placeType = $nominatimResult['type'] ?? '';
        
        // Split the canonical name by commas
        $parts = array_map('trim', explode(',', $canonicalName));
        
        // For buildings, houses, and addresses, we need to preserve more context
        if (in_array($placeType, ['house', 'building', 'address']) || 
            isset($address['house_number']) || 
            isset($address['road'])) {
            
            // Check if the first part starts with a number (house number + road)
            $firstPart = $parts[0];
            if (preg_match('/^\d+[A-Za-z]?(\s|,)/', $firstPart)) {
                // This is a house number with road name
                $placeName = $firstPart;
                
                // If the first part ends with a comma, we need to get the road name from the second part
                if (substr($firstPart, -1) === ',') {
                    $placeName = rtrim($firstPart, ',');
                    if (count($parts) >= 2) {
                        $placeName .= ' ' . $parts[1];
                    }
                }
                
                // If the first part is just a number (like "103,"), we need to get the road from the second part
                if (preg_match('/^\d+[A-Za-z]?$/', rtrim($firstPart, ','))) {
                    if (count($parts) >= 2) {
                        $placeName = rtrim($firstPart, ',') . ' ' . $parts[1];
                    }
                }
                
                // If the first part is just a number followed by a comma, get the road from the second part
                if (preg_match('/^\d+[A-Za-z]?,$/', $firstPart)) {
                    $houseNumber = rtrim($firstPart, ',');
                    if (count($parts) >= 2) {
                        $placeName = $houseNumber . ' ' . $parts[1];
                    }
                }
            } else if (preg_match('/^\d+[A-Za-z]?$/', $firstPart)) {
                // The first part is just a number (was originally "103,")
                // This means we need to get the road from the second part
                if (count($parts) >= 2) {
                    $placeName = $firstPart . ' ' . $parts[1];
                } else {
                    $placeName = $firstPart;
                }
            } else {
                // First part doesn't start with a number, use it as is
                $placeName = $firstPart;
            }
            
            // For buildings, also include the city/area for context
            if (count($parts) >= 2) {
                // Find the city or area name
                $cityPart = null;
                
                // Start looking for city from index 2 (after house number + road)
                // This ensures we skip postal codes and find the actual neighborhood
                $startIndex = 2;
                
                for ($i = $startIndex; $i < min(6, count($parts)); $i++) {
                    $part = $parts[$i];
                    
                    // Skip very short parts (like "W8", "UK", "DC")
                    if (strlen($part) <= 3) {
                        continue;
                    }
                    
                    // Skip specific postal code patterns
                    // UK postal codes: W8, SW1A 2AA, EC1A 1BB, etc.
                    // US ZIP codes: 10001, 90210, etc.
                    $isPostalCode = false;
                    if (preg_match('/^[A-Z]\d+$/', $part) || // UK single part: W8
                        preg_match('/^[A-Z]\d+[A-Z]\s?\d+[A-Z]\d+$/', $part) || // UK full: SW1A 2AA
                        preg_match('/^\d{5}(-\d{4})?$/', $part) || // US ZIP: 10001 or 10001-1234
                        (strlen($part) <= 4 && preg_match('/^[A-Z0-9]+$/', $part))) { // Short alphanumeric codes
                        $isPostalCode = true;
                    }
                    
                    if ($isPostalCode) {
                        continue;
                    }
                    
                    // Check if it's a borough name (to skip)
                    $boroughPatterns = [
                        '/^Kensington and Chelsea$/i',
                        '/^Wandsworth$/i',
                        '/^Westminster$/i',
                        '/^Camden$/i',
                        '/^Islington$/i',
                        '/^Hackney$/i',
                        '/^Tower Hamlets$/i',
                        '/^Southwark$/i',
                        '/^Lambeth$/i',
                        '/^Hammersmith and Fulham$/i',
                        '/^Fulham$/i',
                        '/^Chelsea$/i',
                        '/^Kensington$/i'
                    ];
                    
                    $isBorough = false;
                    foreach ($boroughPatterns as $pattern) {
                        if (preg_match($pattern, $part)) {
                            $isBorough = true;
                            break;
                        }
                    }
                    
                    if (!$isBorough) {
                        $cityPart = $part;
                        break;
                    }
                }
                
                if ($cityPart) {
                    $placeName .= ', ' . $cityPart;
                }
            }
            
            return $placeName;
        }
        
        // For non-building places, use the first part (original behavior)
        return $parts[0];
    }

    /**
     * Convert string to URL-friendly slug
     */
    private function slugify(string $text): string
    {
        // Convert to lowercase
        $text = strtolower($text);
        
        // Replace spaces and special characters with hyphens
        $text = preg_replace('/[^a-z0-9\s-]/', '', $text);
        $text = preg_replace('/[\s-]+/', '-', $text);
        
        // Remove leading/trailing hyphens
        return trim($text, '-');
    }

    /**
     * Try progressive fallback searches when the full address fails
     */
    private function tryFallbackSearches(string $placeName, ?float $latitude = null, ?float $longitude = null): ?array
    {
        // Parse the address into components
        $parts = array_map('trim', explode(',', $placeName));
        
        // Strategy 1: Try without postal code (last part if it looks like a postal code)
        $lastPart = end($parts);
        if (preg_match('/^[A-Z]\d+$/', $lastPart) || preg_match('/^[A-Z]\d+[A-Z]\s?\d+[A-Z]\d+$/', $lastPart)) {
            $withoutPostalCode = implode(', ', array_slice($parts, 0, -1));
            Log::info('Trying fallback search without postal code', [
                'original' => $placeName,
                'fallback' => $withoutPostalCode
            ]);
            
            $response = $this->makeNominatimRequest($withoutPostalCode, 1, $latitude, $longitude);
            if (!empty($response)) {
                $result = $response[0];
                $osmData = $this->formatOsmData($result);
                
                // Skip continents
                if (isset($osmData['place_type']) && $osmData['place_type'] === 'continent') {
                    return null;
                }
                
                Log::info('Fallback search succeeded without postal code', [
                    'original' => $placeName,
                    'fallback' => $withoutPostalCode,
                    'result' => $osmData['canonical_name'] ?? 'N/A'
                ]);
                
                return $osmData;
            }
        }
        
        // Strategy 2: Try just the street address (first two parts)
        if (count($parts) >= 2) {
            $streetAddress = $parts[0] . ', ' . $parts[1];
            Log::info('Trying fallback search with street address only', [
                'original' => $placeName,
                'fallback' => $streetAddress
            ]);
            
            $response = $this->makeNominatimRequest($streetAddress, 1, $latitude, $longitude);
            if (!empty($response)) {
                $result = $response[0];
                $osmData = $this->formatOsmData($result);
                
                // Skip continents
                if (isset($osmData['place_type']) && $osmData['place_type'] === 'continent') {
                    return null;
                }
                
                Log::info('Fallback search succeeded with street address only', [
                    'original' => $placeName,
                    'fallback' => $streetAddress,
                    'result' => $osmData['canonical_name'] ?? 'N/A'
                ]);
                
                return $osmData;
            }
        }
        
        // Strategy 3: Try just the street name (second part if first is a house number)
        if (count($parts) >= 2 && preg_match('/^\d+[A-Za-z]?/', $parts[0])) {
            $streetName = $parts[1];
            Log::info('Trying fallback search with street name only', [
                'original' => $placeName,
                'fallback' => $streetName
            ]);
            
            $response = $this->makeNominatimRequest($streetName, 1, $latitude, $longitude);
            if (!empty($response)) {
                $result = $response[0];
                $osmData = $this->formatOsmData($result);
                
                // Skip continents
                if (isset($osmData['place_type']) && $osmData['place_type'] === 'continent') {
                    return null;
                }
                
                Log::info('Fallback search succeeded with street name only', [
                    'original' => $placeName,
                    'fallback' => $streetName,
                    'result' => $osmData['canonical_name'] ?? 'N/A'
                ]);
                
                return $osmData;
            }
        }
        
        Log::info('All fallback searches failed', ['place_name' => $placeName]);
        return null;
    }

    /**
     * Lookup OSM entity by type and ID using Nominatim lookup API.
     */
    public function lookupByOsmId(string $osmType, int $osmId): ?array
    {
        $threshold = $this->getPolygonThreshold();
        $cacheKey = 'osm_lookup_v2_' . $osmType . '_' . $osmId . '_polygon_t' . $threshold;

        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        try {
            $result = $this->fetchNominatimLookup($osmType, $osmId, $threshold);
            if ($result === null) {
                return null;
            }

            $geo = $result['geojson'] ?? $result['geometry'] ?? null;
            $geoArray = is_array($geo) ? $geo : (is_object($geo) ? json_decode(json_encode($geo), true) : null);
            $fitted = $this->boundaryThatFits(is_array($geoArray) ? $geoArray : null, $osmType, $osmId);
            if ($fitted !== null) {
                $result['geojson'] = $fitted;
            } else {
                unset($result['geojson'], $result['geometry']);
            }

            Cache::put($cacheKey, $result, self::CACHE_TTL);

            return $result;
        } catch (\Exception $e) {
            Log::error('OSM lookup failed', [
                'error' => $e->getMessage(),
                'osm_type' => $osmType,
                'osm_id' => $osmId,
            ]);

            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchNominatimLookup(string $osmType, int $osmId, float $threshold): ?array
    {
        $response = Http::timeout(30)
            ->withHeaders([
                'User-Agent' => config('app.user_agent'),
                'Accept-Language' => 'en',
            ])
            ->get(rtrim($this->getNominatimBaseUrl(), '/') . '/lookup', [
                'osm_ids' => strtoupper($osmType[0]) . $osmId,
                'format' => 'json',
                'addressdetails' => 1,
                'extratags' => 1,
                'namedetails' => 1,
                'polygon_geojson' => 1,
                'polygon_threshold' => $threshold,
            ]);

        if (!$response->successful() || empty($response->json())) {
            Log::warning('Nominatim lookup failed', [
                'osm_type' => $osmType,
                'osm_id' => $osmId,
                'polygon_threshold' => $threshold,
                'status' => $response->status(),
            ]);

            return null;
        }

        $results = $response->json();
        if (!is_array($results) || $results === [] || !is_array($results[0] ?? null)) {
            return null;
        }

        return $results[0];
    }

    /**
     * Resolve a Nominatim selection (lat/lng + optional osm_type/osm_id) to the same OSM data
     * structure used by create-from-nominatim and update-from-nominatim. Use this for preview
     * so the preview matches what would be saved.
     *
     * @param float $lat
     * @param float $lng
     * @param string $osmType e.g. 'relation', 'way', 'node'
     * @param int $osmId
     * @param string $displayName Fallback display name if lookup fails
     * @param string $placeType Fallback place type if lookup fails
     * @return array OSM data (canonical_name, hierarchy, admin_level, place_type, etc.)
     */
    public function resolveNominatimToOsmData(
        float $lat,
        float $lng,
        string $osmType,
        int $osmId,
        string $displayName = '',
        string $placeType = ''
    ): array {
        $nominatimResult = $this->lookupByOsmId($osmType, $osmId);

        if ($nominatimResult === null) {
            $reverseResult = Http::withHeaders([
                'User-Agent' => config('app.user_agent'),
                'Accept-Language' => 'en'
            ])->get('https://nominatim.openstreetmap.org/reverse', [
                'lat' => $lat,
                'lon' => $lng,
                'format' => 'json',
                'addressdetails' => 1,
                'extratags' => 1,
                'namedetails' => 1,
                'polygon_geojson' => 1,
                'polygon_threshold' => $this->getPolygonThreshold(),
            ]);

            if ($reverseResult->successful()) {
                $reverseData = $reverseResult->json();
                if (($reverseData['osm_type'] ?? '') === $osmType
                    && (string) ($reverseData['osm_id'] ?? '') === (string) $osmId) {
                    $nominatimResult = $reverseData;
                }
            }
        }

        if ($nominatimResult === null) {
            $nominatimResult = [
                'place_id' => null,
                'osm_type' => $osmType,
                'osm_id' => $osmId,
                'lat' => (string) $lat,
                'lon' => (string) $lng,
                'display_name' => $displayName,
                'type' => $placeType,
                'name' => $displayName !== '' ? explode(',', $displayName)[0] : 'Unknown',
                'address' => [],
            ];
        }

        return $this->formatOsmData($nominatimResult);
    }

    /**
     * Clear cache for a specific place name
     */
    public function clearCache(string $placeName, ?float $latitude = null, ?float $longitude = null): void
    {
        $cacheKey = 'osm_geocode_' . md5(strtolower(trim($placeName)));
        if ($latitude !== null && $longitude !== null) {
            $cacheKey .= '_' . round($latitude, 4) . '_' . round($longitude, 4);
        }
        Cache::forget($cacheKey);

        $searchCacheKey = 'osm_search_' . md5(strtolower(trim($placeName)) . '_5');
        if ($latitude !== null && $longitude !== null) {
            $searchCacheKey .= '_' . round($latitude, 4) . '_' . round($longitude, 4);
        }
        Cache::forget($searchCacheKey);
    }
}

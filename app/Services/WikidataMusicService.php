<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WikidataMusicService
{
    private const SEARCH_LIMIT = 20;

    private const SPARQL_URL = 'https://query.wikidata.org/sparql';

    public function __construct(
        private readonly WikimediaService $wikimedia,
        private readonly WikidataSpanTypeResolver $spanTypes,
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveArtist(string $artistName): ?array
    {
        $artistName = trim($artistName);
        if ($artistName === '') {
            return null;
        }

        return $this->uniqueArtistFromEntities($this->searchEntities($artistName), $artistName);
    }

    /**
     * @param  list<array<string, mixed>>  $entities
     * @return array<string, mixed>|null
     */
    private function uniqueArtistFromEntities(array $entities, string $artistName): ?array
    {
        $matches = [];
        foreach ($entities as $entity) {
            $resolved = $this->spanTypes->resolve($entity);
            if (($resolved['status'] ?? '') !== 'matched') {
                continue;
            }
            if (!in_array($resolved['type_id'] ?? '', ['person', 'band'], true)) {
                continue;
            }
            if (!$this->labelMatches($entity, $artistName)) {
                continue;
            }

            $matches[] = $this->artistPayload($entity, $resolved);
        }

        $unique = $this->uniqueMatch($matches);
        if ($unique) {
            return $unique;
        }

        $withMusicBrainz = array_values(array_filter(
            $matches,
            fn (array $match) => !empty($match['musicbrainz_id'])
        ));
        $unique = $this->uniqueMatch($withMusicBrainz);
        if ($unique) {
            return $unique;
        }

        $musical = array_values(array_filter(
            $withMusicBrainz !== [] ? $withMusicBrainz : $matches,
            fn (array $match) => $this->descriptionLooksMusical((string) ($match['description'] ?? ''))
        ));

        return $this->uniqueMatch($musical);
    }

    private function descriptionLooksMusical(string $description): bool
    {
        return (bool) preg_match('/\b(musician|singer|band|rapper|composer|songwriter|dj|orchestra|duo|trio)\b/i', $description);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveSong(string $title, string $artistName, ?string $artistWikidataId = null): ?array
    {
        $title = trim($title);
        $artistName = trim($artistName);
        if ($title === '' || $artistName === '') {
            return null;
        }

        $sparqlMatch = $this->uniquePerformedItem($title, $artistWikidataId, 'track');
        if ($sparqlMatch) {
            return $this->songPayload($sparqlMatch);
        }

        $matches = [];
        foreach ($this->searchEntities($title) as $entity) {
            if (!$this->isTrack($entity)) {
                continue;
            }
            if (!$this->labelMatches($entity, $title)) {
                continue;
            }
            if (!$this->performedBy($entity, $artistName, $artistWikidataId)) {
                continue;
            }

            $matches[$entity['id']] = $this->songPayload($entity);
        }

        return $this->uniqueMatch(array_values($matches));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function resolveAlbum(string $albumName, string $artistName, ?string $artistWikidataId = null): ?array
    {
        $albumName = trim($albumName);
        $artistName = trim($artistName);
        if ($albumName === '' || $artistName === '') {
            return null;
        }

        $sparqlMatch = $this->uniquePerformedItem($albumName, $artistWikidataId, 'album');
        if ($sparqlMatch) {
            return $this->albumPayload($sparqlMatch);
        }

        $matches = [];
        foreach ($this->searchEntities($albumName) as $entity) {
            $resolved = $this->spanTypes->resolve($entity);
            if (($resolved['status'] ?? '') !== 'matched' || ($resolved['subtype'] ?? '') !== 'album') {
                continue;
            }
            if (!$this->labelMatches($entity, $albumName)) {
                continue;
            }
            if (!$this->performedBy($entity, $artistName, $artistWikidataId)) {
                continue;
            }

            $matches[] = $this->albumPayload($entity);
        }

        return $this->uniqueMatch($matches);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function albumForSong(array $song, string $artistName, ?string $artistWikidataId = null): ?array
    {
        $albumIds = array_values(array_filter($song['album_ids'] ?? [], 'is_string'));
        $fromClaims = $this->firstAlbumFromIds($albumIds, $artistName, $artistWikidataId);
        if ($fromClaims) {
            return $fromClaims;
        }

        $songId = $song['wikidata_id'] ?? null;
        if (!is_string($songId) || !preg_match('/^Q\d+$/', $songId)) {
            return null;
        }

        return $this->preferredAlbumFromIds(
            $this->sparqlAlbumIdsForSong($songId),
            $artistName,
            $artistWikidataId
        );
    }

    /**
     * @param  list<string>  $albumIds
     * @return array<string, mixed>|null
     */
    private function firstAlbumFromIds(array $albumIds, string $artistName, ?string $artistWikidataId): ?array
    {
        foreach ($this->albumEntitiesFromIds($albumIds, $artistName, $artistWikidataId) as $entity) {
            return $this->albumPayload($entity);
        }

        return null;
    }

    /**
     * @param  list<string>  $albumIds
     * @return array<string, mixed>|null
     */
    private function preferredAlbumFromIds(array $albumIds, string $artistName, ?string $artistWikidataId): ?array
    {
        $entities = $this->albumEntitiesFromIds($albumIds, $artistName, $artistWikidataId);
        if (count($entities) === 1) {
            return $this->albumPayload($entities[0]);
        }

        $studioAlbums = array_values(array_filter(
            $entities,
            fn (array $entity) => in_array('Q482994', $this->claimIds($entity, 'P31'), true)
        ));
        if (count($studioAlbums) === 1) {
            return $this->albumPayload($studioAlbums[0]);
        }

        return null;
    }

    /**
     * @param  list<string>  $albumIds
     * @return list<array<string, mixed>>
     */
    private function albumEntitiesFromIds(array $albumIds, string $artistName, ?string $artistWikidataId): array
    {
        $entities = $this->wikimedia->getWikidataEntities($albumIds);
        $albums = [];

        foreach ($albumIds as $albumId) {
            $entity = $entities[$albumId] ?? null;
            if (!is_array($entity)) {
                continue;
            }

            $resolved = $this->spanTypes->resolve($entity);
            if (($resolved['status'] ?? '') !== 'matched' || ($resolved['subtype'] ?? '') !== 'album') {
                continue;
            }
            if (!$this->performedBy($entity, $artistName, $artistWikidataId) && ($entity['claims']['P175'] ?? []) !== []) {
                continue;
            }

            $albums[] = $entity;
        }

        return $albums;
    }

    /**
     * @return list<string>
     */
    private function sparqlAlbumIdsForSong(string $songWikidataId): array
    {
        $query = "SELECT DISTINCT ?album WHERE {\n"
            . "  ?album wdt:P658 wd:{$songWikidataId} .\n"
            . "}\n"
            . "LIMIT 10";

        return $this->sparqlIds($query, 'album');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function uniquePerformedItem(string $name, ?string $artistWikidataId, string $subtype): ?array
    {
        if (!$artistWikidataId || !preg_match('/^Q\d+$/', $artistWikidataId)) {
            return null;
        }

        $ids = $this->sparqlIdsByPerformerAndName($artistWikidataId, $name);
        if ($ids === []) {
            return null;
        }

        $matches = [];
        foreach ($this->wikimedia->getWikidataEntities($ids) as $entity) {
            if ($subtype === 'track' && !$this->isTrack($entity)) {
                continue;
            }
            if ($subtype === 'album') {
                $resolved = $this->spanTypes->resolve($entity);
                if (($resolved['status'] ?? '') !== 'matched' || ($resolved['subtype'] ?? '') !== 'album') {
                    continue;
                }
            }
            if (!$this->labelMatches($entity, $name)) {
                continue;
            }

            $matches[] = $entity;
        }

        return $this->uniqueMatch($matches);
    }

    /**
     * @return list<string>
     */
    private function sparqlIdsByPerformerAndName(string $artistWikidataId, string $name): array
    {
        $escaped = $this->escapeSparql(mb_strtolower($name));
        $query = "SELECT DISTINCT ?item WHERE {\n"
            . "  ?item wdt:P175 wd:{$artistWikidataId} .\n"
            . "  ?item rdfs:label|skos:altLabel ?name .\n"
            . "  FILTER(LANG(?name) = \"en\")\n"
            . "  FILTER(LCASE(STR(?name)) = \"{$escaped}\")\n"
            . "}\n"
            . "LIMIT 5";

        return $this->sparqlIds($query, 'item');
    }

    /**
     * @return list<string>
     */
    private function sparqlIds(string $query, string $variable): array
    {
        $this->respectRateLimit();

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('app.user_agent'),
                'Accept' => 'application/sparql-results+json',
            ])->timeout(15)->get(self::SPARQL_URL, [
                'query' => $query,
                'format' => 'json',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Wikidata music SPARQL lookup failed', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (!$response->successful()) {
            Log::warning('Wikidata music SPARQL lookup returned an error', [
                'status' => $response->status(),
            ]);

            return [];
        }

        $ids = [];
        foreach ($response->json('results.bindings') ?? [] as $binding) {
            $uri = $binding[$variable]['value'] ?? '';
            if (!is_string($uri) || !preg_match('/(Q\d+)$/', $uri, $matches)) {
                continue;
            }
            $ids[] = $matches[1];
        }

        return array_values(array_unique($ids));
    }

    private function escapeSparql(string $value): string
    {
        return str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchEntities(string $query): array
    {
        $this->respectRateLimit();

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('app.user_agent'),
            ])->timeout(12)->get('https://www.wikidata.org/w/api.php', [
                'action' => 'wbsearchentities',
                'format' => 'json',
                'language' => 'en',
                'uselang' => 'en',
                'type' => 'item',
                'search' => $query,
                'limit' => self::SEARCH_LIMIT,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Wikidata music search failed', [
                'query' => $query,
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        if (!$response->successful()) {
            Log::warning('Wikidata music search returned an error', [
                'query' => $query,
                'status' => $response->status(),
            ]);

            return [];
        }

        $ids = [];
        foreach ($response->json('search') ?? [] as $result) {
            $id = $result['id'] ?? null;
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        $entities = [];
        foreach ($this->wikimedia->getWikidataEntities($ids) as $entity) {
            $entities[] = $entity;
        }

        return $entities;
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function isTrack(array $entity): bool
    {
        $resolved = $this->spanTypes->resolve($entity);

        return ($resolved['status'] ?? '') === 'matched' && ($resolved['subtype'] ?? '') === 'track';
    }

    /**
     * @param  array<string, mixed>  $entity
     * @param  array<string, mixed>  $resolved
     * @return array<string, mixed>
     */
    private function artistPayload(array $entity, array $resolved): array
    {
        $typeId = $resolved['type_id'];
        $start = $typeId === 'person'
            ? $this->claimDate($entity, 'P569')
            : $this->claimDate($entity, 'P571');
        $end = $typeId === 'person'
            ? $this->claimDate($entity, 'P570')
            : $this->claimDate($entity, 'P576');

        return [
            'wikidata_id' => $entity['id'],
            'name' => $this->label($entity),
            'type_id' => $typeId,
            'subtype' => $resolved['subtype'] ?? null,
            'musicbrainz_id' => $this->claimString($entity, 'P434'),
            'start' => $start,
            'end' => $end,
            'description' => $entity['descriptions']['en']['value'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function songPayload(array $entity): array
    {
        return [
            'wikidata_id' => $entity['id'],
            'name' => $this->label($entity),
            'musicbrainz_id' => $this->claimString($entity, 'P4404'),
            'album_ids' => array_values(array_unique(array_merge(
                $this->claimIds($entity, 'P1433'),
                $this->claimIds($entity, 'P361'),
            ))),
            'start' => $this->claimDate($entity, 'P577'),
            'description' => $entity['descriptions']['en']['value'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function albumPayload(array $entity): array
    {
        return [
            'wikidata_id' => $entity['id'],
            'name' => $this->label($entity),
            'musicbrainz_id' => $this->claimString($entity, 'P436'),
            'start' => $this->claimDate($entity, 'P577'),
            'description' => $entity['descriptions']['en']['value'] ?? null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $matches
     * @return array<string, mixed>|null
     */
    private function uniqueMatch(array $matches): ?array
    {
        if (count($matches) === 1) {
            return $matches[0];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function performedBy(array $entity, string $artistName, ?string $artistWikidataId): bool
    {
        $performerIds = $this->claimIds($entity, 'P175');
        if ($artistWikidataId && in_array($artistWikidataId, $performerIds, true)) {
            return true;
        }

        $performers = $this->wikimedia->getWikidataEntities($performerIds);
        foreach ($performerIds as $performerId) {
            $performer = $performers[$performerId] ?? null;
            if (is_array($performer) && $this->labelMatches($performer, $artistName)) {
                return true;
            }
        }

        return $performerIds === [] && $artistWikidataId === null;
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function labelMatches(array $entity, string $expected): bool
    {
        $expected = mb_strtolower(trim($expected));
        foreach ($this->names($entity) as $name) {
            if (mb_strtolower($name) === $expected) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function names(array $entity): array
    {
        $names = [];
        $label = $this->label($entity);
        if ($label !== '') {
            $names[] = $label;
        }

        foreach ($entity['aliases']['en'] ?? [] as $alias) {
            $value = trim((string) ($alias['value'] ?? ''));
            if ($value !== '') {
                $names[] = $value;
            }
        }

        return $names;
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function label(array $entity): string
    {
        return trim((string) ($entity['labels']['en']['value'] ?? ''));
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function claimIds(array $entity, string $property): array
    {
        $ids = [];
        foreach ($this->activeClaims($entity, $property) as $claim) {
            $id = $claim['mainsnak']['datavalue']['value']['id'] ?? null;
            if (is_string($id) && $id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function claimString(array $entity, string $property): ?string
    {
        foreach ($this->activeClaims($entity, $property) as $claim) {
            $value = $claim['mainsnak']['datavalue']['value'] ?? null;
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array{year: int, month: ?int, day: ?int}|null
     */
    private function claimDate(array $entity, string $property): ?array
    {
        foreach ($this->activeClaims($entity, $property) as $claim) {
            $value = $claim['mainsnak']['datavalue']['value'] ?? null;
            if (!is_array($value)) {
                continue;
            }

            $parsed = $this->wikimedia->parseWikidataDate($value);
            if ($parsed && !empty($parsed['year'])) {
                return [
                    'year' => (int) $parsed['year'],
                    'month' => $parsed['month'] ?? null,
                    'day' => $parsed['day'] ?? null,
                ];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<array<string, mixed>>
     */
    private function activeClaims(array $entity, string $property): array
    {
        $claims = $entity['claims'][$property] ?? [];
        if (!is_array($claims)) {
            return [];
        }

        return array_values(array_filter(
            $claims,
            fn ($claim) => is_array($claim) && ($claim['rank'] ?? 'normal') !== 'deprecated'
        ));
    }

    private function respectRateLimit(): void
    {
        $key = 'wikidata_music_rate_limit';
        $lastRequestTime = Cache::get($key);
        $currentTime = microtime(true);

        if ($lastRequestTime && !app()->environment('testing')) {
            $requiredDelay = 0.2 - ($currentTime - $lastRequestTime);
            if ($requiredDelay > 0) {
                usleep((int) ($requiredDelay * 1000000));
            }
        }

        Cache::put($key, microtime(true), 60);
    }
}

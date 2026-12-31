<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class WikidataSpaceflightService
{
    public const NASA_ID = 'Q23548';

    public const MOON_ID = 'Q405';

    /**
     * Curated NASA crewed programmes. SPARQL class intersection is incomplete
     * (Gemini is missing; Mercury Seven is a false positive).
     *
     * @var list<array{id: string, name: string}>
     */
    public const PROGRAMMES = [
        ['id' => 'Q52162', 'name' => 'Project Mercury'],
        ['id' => 'Q214996', 'name' => 'Project Gemini'],
        ['id' => 'Q46611', 'name' => 'Apollo program'],
        ['id' => 'Q110158339', 'name' => 'Skylab program'],
        ['id' => 'Q208759', 'name' => 'Apollo–Soyuz'],
        ['id' => 'Q1775296', 'name' => 'Space Shuttle program'],
        ['id' => 'Q63819987', 'name' => 'Artemis program'],
    ];

    /** @var list<string> */
    private const CELESTIAL_BODY_IDS = [
        'Q405', // Moon
        'Q2', // Earth
        'Q111', // Mars
        'Q313', // Venus
        'Q319', // Jupiter
        'Q193', // Saturn
        'Q324', // Uranus
        'Q332', // Neptune
        'Q339', // Pluto
        'Q525', // Sun
    ];

    /** @var list<string> */
    private const CELESTIAL_BODY_CLASSES = [
        'Q634', // planet
        'Q2537', // natural satellite
        'Q3863', // asteroid
        'Q523', // star
        'Q6999', // astronomical object
        'Q17362350', // dwarf planet
    ];

    protected string $wikidataUrl = 'https://www.wikidata.org/w/api.php';

    protected string $sparqlUrl = 'https://query.wikidata.org/sparql';

    protected string $rateLimitKey = 'wikidata_rate_limit';

    protected float $minRequestInterval = 0.5;

    public function __construct(
        private readonly WikimediaService $wikimediaService,
    ) {}

    /**
     * @return list<array{id: string, name: string}>
     */
    public function curatedProgrammes(): array
    {
        return self::PROGRAMMES;
    }

    public function isCuratedProgramme(string $wikidataId): bool
    {
        foreach (self::PROGRAMMES as $programme) {
            if ($programme['id'] === $wikidataId) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public function getNasa(): array
    {
        return $this->mapOrganisation($this->requireEntity(self::NASA_ID));
    }

    /**
     * @return array<string, mixed>
     */
    public function getProgramme(string $wikidataId): array
    {
        $wikidataId = $this->normaliseId($wikidataId);
        if (! $this->isCuratedProgramme($wikidataId)) {
            throw new \InvalidArgumentException('That Wikidata item is not in the curated NASA crewed programme list.');
        }

        $entity = $this->requireEntity($wikidataId);
        $start = $this->claimDate($entity, 'P580') ?? $this->claimDate($entity, 'P571');
        $end = $this->claimDate($entity, 'P582');
        $goalIds = $this->claimIds($entity, 'P3712');
        $goalLabels = $this->wikimediaService->getLabelsForEntities($goalIds);
        $goals = array_values(array_filter(array_map(
            fn (string $id) => $goalLabels[$id] ?? null,
            $goalIds
        )));

        $wikipedia = $this->wikipediaPayload($wikidataId, $entity);

        return [
            'wikidata_id' => $wikidataId,
            'name' => $this->entityLabel($entity) ?? $this->curatedName($wikidataId),
            'description' => $wikipedia['extract'] ?? ($entity['descriptions']['en']['value'] ?? null),
            'from_wikipedia' => $wikipedia['extract'] !== null,
            'wikipedia_url' => $wikipedia['url'],
            'start' => $start,
            'end' => $end,
            'goal' => $goals[0] ?? null,
            'outcome' => $end ? 'completed' : 'ongoing',
            'operator_id' => $this->claimIds($entity, 'P137')[0] ?? self::NASA_ID,
        ];
    }

    /**
     * @return list<array{id: string, name: string, launch_date: ?string}>
     */
    public function listMissions(string $programmeId): array
    {
        $programmeId = $this->normaliseId($programmeId);
        $this->respectRateLimit();

        $sparqlQuery = <<<SPARQL
SELECT DISTINCT ?mission ?missionLabel ?launchDate WHERE {
  {
    wd:{$programmeId} wdt:P527 ?mission .
  } UNION {
    ?mission wdt:P361 wd:{$programmeId} .
  }
  {
    ?mission wdt:P31/wdt:P279* wd:Q2133344 .
  } UNION {
    ?mission wdt:P31/wdt:P279* wd:Q5916 .
  } UNION {
    ?mission wdt:P31 wd:Q752783 .
  }
  FILTER NOT EXISTS { ?mission wdt:P31 wd:Q30108381 . }
  OPTIONAL { ?mission wdt:P619 ?launchDate . }
  SERVICE wikibase:label { bd:serviceParam wikibase:language "en" . }
}
ORDER BY ?launchDate ?missionLabel
SPARQL;

        $response = Http::withHeaders([
            'User-Agent' => config('app.user_agent'),
            'Accept' => 'application/sparql-results+json',
        ])->timeout(20)->get($this->sparqlUrl, [
            'query' => $sparqlQuery,
            'format' => 'json',
        ]);

        if (! $response->successful()) {
            Log::error('Wikidata SPARQL mission list failed', [
                'programme_id' => $programmeId,
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new \RuntimeException('Failed to list missions from Wikidata.');
        }

        $missions = [];
        foreach ($response->json('results.bindings') ?? [] as $row) {
            $uri = $row['mission']['value'] ?? null;
            if (! is_string($uri) || ! preg_match('/(Q\d+)$/', $uri, $matches)) {
                continue;
            }
            $id = $matches[1];
            $missions[$id] = [
                'id' => $id,
                'name' => $row['missionLabel']['value'] ?? $id,
                'launch_date' => isset($row['launchDate']['value'])
                    ? substr((string) $row['launchDate']['value'], 0, 10)
                    : null,
            ];
        }

        return array_values($missions);
    }

    /**
     * @return array<string, mixed>
     */
    public function getMission(string $wikidataId): array
    {
        $wikidataId = $this->normaliseId($wikidataId);
        $entity = $this->requireEntity($wikidataId);
        $wikipedia = $this->wikipediaPayload($wikidataId, $entity);
        $description = $wikipedia['extract'] ?? ($entity['descriptions']['en']['value'] ?? null);

        $crew = $this->relatedItems($entity, 'P1029');
        $vessels = $this->relatedItems($entity, 'P1876');
        $places = $this->missionPlaces($entity);
        $programmeIds = $this->claimIds($entity, 'P361');
        $programmeId = null;
        foreach ($programmeIds as $candidate) {
            if ($this->isCuratedProgramme($candidate)) {
                $programmeId = $candidate;
                break;
            }
        }

        $start = $this->claimDate($entity, 'P619') ?? $this->claimDate($entity, 'P580');
        $end = $this->claimDate($entity, 'P620') ?? $this->claimDate($entity, 'P582');

        return [
            'wikidata_id' => $wikidataId,
            'name' => $this->entityLabel($entity) ?? $wikidataId,
            'description' => $description,
            'from_wikipedia' => $wikipedia['extract'] !== null,
            'wikipedia_url' => $wikipedia['url'],
            'start' => $start,
            'end' => $end,
            'outcome' => $this->missionOutcome($entity, $description, $end),
            'programme_id' => $programmeId,
            'crew' => $crew,
            'vessels' => $vessels,
            'places' => $places,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPerson(string $wikidataId): array
    {
        $entity = $this->requireEntity($this->normaliseId($wikidataId));
        $wikipedia = $this->wikipediaPayload($wikidataId, $entity);

        return [
            'wikidata_id' => $wikidataId,
            'name' => $this->entityLabel($entity) ?? $wikidataId,
            'description' => $wikipedia['extract'] ?? ($entity['descriptions']['en']['value'] ?? null),
            'from_wikipedia' => $wikipedia['extract'] !== null,
            'wikipedia_url' => $wikipedia['url'],
            'start' => $this->claimDate($entity, 'P569'),
            'end' => $this->claimDate($entity, 'P570'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getVehicle(string $wikidataId): array
    {
        $entity = $this->requireEntity($this->normaliseId($wikidataId));
        $wikipedia = $this->wikipediaPayload($wikidataId, $entity);

        return [
            'wikidata_id' => $wikidataId,
            'name' => $this->entityLabel($entity) ?? $wikidataId,
            'description' => $wikipedia['extract'] ?? ($entity['descriptions']['en']['value'] ?? null),
            'from_wikipedia' => $wikipedia['extract'] !== null,
            'wikipedia_url' => $wikipedia['url'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getPlace(string $wikidataId): array
    {
        $wikidataId = $this->normaliseId($wikidataId);
        $entity = $this->requireEntity($wikidataId);
        $wikipedia = $this->wikipediaPayload($wikidataId, $entity);

        return [
            'wikidata_id' => $wikidataId,
            'name' => $this->entityLabel($entity) ?? $wikidataId,
            'description' => $wikipedia['extract'] ?? ($entity['descriptions']['en']['value'] ?? null),
            'from_wikipedia' => $wikipedia['extract'] !== null,
            'wikipedia_url' => $wikipedia['url'],
            'subtype' => $this->placeSubtype($wikidataId, $entity),
            'coordinates' => $this->claimCoordinates($entity),
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array<string, mixed>
     */
    private function mapOrganisation(array $entity): array
    {
        $wikidataId = (string) ($entity['id'] ?? self::NASA_ID);
        $wikipedia = $this->wikipediaPayload($wikidataId, $entity);

        return [
            'wikidata_id' => $wikidataId,
            'name' => $this->entityLabel($entity) ?? 'NASA',
            'description' => $wikipedia['extract'] ?? ($entity['descriptions']['en']['value'] ?? null),
            'from_wikipedia' => $wikipedia['extract'] !== null,
            'wikipedia_url' => $wikipedia['url'],
            'start' => $this->claimDate($entity, 'P571'),
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<array{id: string, name: string}>
     */
    private function relatedItems(array $entity, string $property): array
    {
        $ids = $this->claimIds($entity, $property);
        $labels = $this->wikimediaService->getLabelsForEntities($ids);
        $items = [];
        foreach ($ids as $id) {
            $items[] = [
                'id' => $id,
                'name' => $labels[$id] ?? $id,
            ];
        }

        return $items;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<array{id: string, name: string, subtype: string}>
     */
    private function missionPlaces(array $entity): array
    {
        $ids = [];
        foreach ($this->claimIds($entity, 'P1427') as $id) {
            $ids[] = $id;
        }
        foreach ($this->claimIds($entity, 'P1444') as $id) {
            $ids[] = $id;
        }
        foreach ($this->significantEventLocationIds($entity) as $id) {
            $ids[] = $id;
        }

        $orbitIds = $this->claimIds($entity, 'P522');
        $orbitLabels = $this->wikimediaService->getLabelsForEntities($orbitIds);
        $lunar = false;
        foreach ($orbitLabels as $label) {
            if (is_string($label) && str_contains(mb_strtolower($label), 'lunar')) {
                $lunar = true;
            }
        }

        $ids = array_values(array_unique($ids));
        $labels = $this->wikimediaService->getLabelsForEntities($ids);
        foreach ($labels as $label) {
            if (is_string($label) && preg_match('/\b(moon|lunar|mare tranquillitatis)\b/i', $label)) {
                $lunar = true;
            }
        }
        if ($lunar) {
            $ids[] = self::MOON_ID;
            $ids = array_values(array_unique($ids));
            $labels = $this->wikimediaService->getLabelsForEntities($ids);
        }

        $places = [];
        foreach ($ids as $id) {
            $places[] = [
                'id' => $id,
                'name' => $labels[$id] ?? $id,
                'subtype' => in_array($id, self::CELESTIAL_BODY_IDS, true) ? 'celestial_body' : 'building_property',
            ];
        }

        return $places;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function significantEventLocationIds(array $entity): array
    {
        $ids = [];
        foreach ($entity['claims']['P793'] ?? [] as $claim) {
            foreach ($claim['qualifiers']['P276'] ?? [] as $qualifier) {
                $id = $qualifier['datavalue']['value']['id'] ?? null;
                if (is_string($id) && preg_match('/^Q\d+$/', $id)) {
                    $ids[] = $id;
                }
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @param  array{year: int, month: int|null, day: int|null, precision: string}|null  $end
     */
    private function missionOutcome(array $entity, ?string $description, ?array $end): ?string
    {
        $haystack = mb_strtolower(trim(($this->entityLabel($entity) ?? '').' '.($description ?? '').' '.($entity['descriptions']['en']['value'] ?? '')));

        if (preg_match('/\b(disaster|killed|fatal|died|lost with all)\b/', $haystack)) {
            return 'lost';
        }
        if (preg_match('/\b(abort|aborted|failed moon landing|unsuccessful)\b/', $haystack)) {
            return 'aborted';
        }
        if ($end !== null) {
            return 'completed';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function placeSubtype(string $wikidataId, array $entity): string
    {
        if (in_array($wikidataId, self::CELESTIAL_BODY_IDS, true)) {
            return 'celestial_body';
        }

        foreach ($this->claimIds($entity, 'P31') as $classId) {
            if (in_array($classId, self::CELESTIAL_BODY_CLASSES, true)) {
                return 'celestial_body';
            }
        }

        return 'building_property';
    }

    /**
     * @return array<string, mixed>
     */
    private function requireEntity(string $wikidataId): array
    {
        $this->respectRateLimit();
        $entity = $this->wikimediaService->getWikidataEntity($wikidataId);
        if (! is_array($entity)) {
            throw new \RuntimeException('Wikidata item '.$wikidataId.' could not be loaded.');
        }
        $entity['id'] = $entity['id'] ?? $wikidataId;

        return $entity;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array{url: ?string, extract: ?string}
     */
    private function wikipediaPayload(string $wikidataId, array $entity): array
    {
        $title = $entity['sitelinks']['enwiki']['title'] ?? null;
        $url = is_string($title) && $title !== ''
            ? 'https://en.wikipedia.org/wiki/'.str_replace(' ', '_', $title)
            : null;
        $extract = $url ? $this->wikimediaService->getWikipediaExtract($wikidataId) : null;

        return [
            'url' => $url,
            'extract' => is_string($extract) && trim($extract) !== '' ? $extract : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $entity
     */
    private function entityLabel(array $entity): ?string
    {
        $label = $entity['labels']['en']['value'] ?? null;
        if (is_string($label) && $label !== '') {
            return $label;
        }
        foreach ($entity['labels'] ?? [] as $row) {
            if (! empty($row['value']) && is_string($row['value'])) {
                return $row['value'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return list<string>
     */
    private function claimIds(array $entity, string $property): array
    {
        $ids = [];
        foreach ($entity['claims'][$property] ?? [] as $claim) {
            $id = $claim['mainsnak']['datavalue']['value']['id'] ?? null;
            if (is_string($id) && preg_match('/^Q\d+$/', $id)) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array{year: int, month: int|null, day: int|null, precision: string}|null
     */
    private function claimDate(array $entity, string $property): ?array
    {
        $value = $entity['claims'][$property][0]['mainsnak']['datavalue']['value'] ?? null;
        if (! is_array($value)) {
            return null;
        }

        return $this->wikimediaService->parseWikidataDate($value);
    }

    /**
     * @param  array<string, mixed>  $entity
     * @return array{latitude: float, longitude: float}|null
     */
    private function claimCoordinates(array $entity): ?array
    {
        $value = $entity['claims']['P625'][0]['mainsnak']['datavalue']['value'] ?? null;
        if (! is_array($value) || ! isset($value['latitude'], $value['longitude'])) {
            return null;
        }

        return [
            'latitude' => (float) $value['latitude'],
            'longitude' => (float) $value['longitude'],
        ];
    }

    private function curatedName(string $wikidataId): string
    {
        foreach (self::PROGRAMMES as $programme) {
            if ($programme['id'] === $wikidataId) {
                return $programme['name'];
            }
        }

        return $wikidataId;
    }

    private function normaliseId(string $wikidataId): string
    {
        $wikidataId = preg_replace('/^wd:/', '', trim($wikidataId)) ?? '';
        if (! preg_match('/^Q\d+$/', $wikidataId)) {
            throw new \InvalidArgumentException('A Wikidata ID such as Q43653 is required.');
        }

        return $wikidataId;
    }

    protected function respectRateLimit(): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $lastRequestTime = Cache::get($this->rateLimitKey);
        $currentTime = microtime(true);

        if ($lastRequestTime) {
            $requiredDelay = $this->minRequestInterval - ($currentTime - $lastRequestTime);
            if ($requiredDelay > 0) {
                usleep((int) ($requiredDelay * 1000000));
            }
        }

        Cache::put($this->rateLimitKey, microtime(true), 60);
    }
}

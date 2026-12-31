<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\Import\Connections\ConnectionImporter;
use Illuminate\Support\Facades\Log;

class NasaSpaceflightImportService
{
    public function __construct(
        private readonly WikidataSpaceflightService $wikidata,
        private readonly PlaceLocationService $placeLocationService,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function catalogue(): array
    {
        $items = [];
        foreach ($this->wikidata->curatedProgrammes() as $programme) {
            $existing = $this->findByWikidataId('project', $programme['id'])
                ?? $this->findByName('project', $programme['name']);
            $items[] = [
                'id' => $programme['id'],
                'name' => $programme['name'],
                'imported' => $existing !== null,
                'span_id' => $existing?->id,
                'span_url' => $existing ? route('spans.show', $existing) : null,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    public function previewProgramme(string $programmeId): array
    {
        $programme = $this->wikidata->getProgramme($programmeId);
        $nasa = $this->wikidata->getNasa();
        $missions = $this->wikidata->listMissions($programmeId);

        $programmeSpan = $this->findByWikidataId('project', $programme['wikidata_id'])
            ?? $this->findByName('project', $programme['name']);
        $nasaSpan = $this->findByWikidataId('organisation', $nasa['wikidata_id'])
            ?? $this->findByName('organisation', 'NASA')
            ?? $this->findByName('organisation', $nasa['name']);

        $missionRows = [];
        foreach ($missions as $mission) {
            $existing = $this->findByWikidataId('journey', $mission['id'])
                ?? $this->findByName('journey', $mission['name']);
            $missionRows[] = [
                'id' => $mission['id'],
                'name' => $mission['name'],
                'launch_date' => $mission['launch_date'],
                'imported' => $existing !== null,
                'span_id' => $existing?->id,
                'span_url' => $existing ? route('spans.show', $existing) : null,
            ];
        }

        return [
            'programme' => $programme,
            'nasa' => $nasa,
            'programme_span' => $this->spanSummary($programmeSpan),
            'nasa_span' => $this->spanSummary($nasaSpan),
            'run_by_exists' => $programmeSpan && $nasaSpan
                ? $this->connectionExists($programmeSpan, $nasaSpan, 'run_by')
                : false,
            'missions' => $missionRows,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function previewMission(string $missionId): array
    {
        $mission = $this->wikidata->getMission($missionId);
        $existing = $this->findByWikidataId('journey', $mission['wikidata_id'])
            ?? $this->findByName('journey', $mission['name']);

        return [
            'mission' => $mission,
            'mission_span' => $this->spanSummary($existing),
            'crew' => array_map(function (array $person) {
                $span = $this->findByWikidataId('person', $person['id'])
                    ?? $this->findByName('person', $person['name']);

                return $person + ['span' => $this->spanSummary($span)];
            }, $mission['crew']),
            'vessels' => array_map(function (array $vessel) {
                $span = $this->findByWikidataId('thing', $vessel['id'])
                    ?? $this->findByName('thing', $vessel['name']);

                return $vessel + ['span' => $this->spanSummary($span)];
            }, $mission['vessels']),
            'places' => array_map(function (array $place) {
                $span = $this->findPlace($place['id'], $place['name']);

                return $place + ['span' => $this->spanSummary($span)];
            }, $mission['places']),
        ];
    }

    /**
     * Import the programme record, NASA, and the run_by connection.
     *
     * @return array<string, mixed>
     */
    public function importProgramme(User $user, string $programmeId): array
    {
        $programme = $this->wikidata->getProgramme($programmeId);
        $nasaData = $this->wikidata->getNasa();

        $nasa = $this->upsertSpan($user, 'organisation', $nasaData, [
            'subtype' => 'agency',
        ]);
        $programmeSpan = $this->upsertSpan($user, 'project', $programme, [
            'subtype' => 'programme',
            'goal' => $programme['goal'],
            'outcome' => $programme['outcome'],
        ]);

        $importer = new ConnectionImporter($user);
        $importer->createConnection($programmeSpan, $nasa, 'run_by');

        return [
            'nasa' => $nasa,
            'programme' => $programmeSpan,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function importMission(User $user, string $missionId, ?string $programmeId = null): array
    {
        $mission = $this->wikidata->getMission($missionId);
        $programmeId = $programmeId ?: ($mission['programme_id'] ?? null);
        if (! is_string($programmeId) || $programmeId === '') {
            throw new \InvalidArgumentException('This mission is not linked to a curated NASA programme.');
        }

        $importedProgramme = $this->importProgramme($user, $programmeId);
        $programmeSpan = $importedProgramme['programme'];

        $journey = $this->upsertSpan($user, 'journey', $mission, [
            'subtype' => 'spaceflight',
            'outcome' => $mission['outcome'],
        ]);

        $importer = new ConnectionImporter($user);
        $importer->createConnection($journey, $programmeSpan, 'part_of');

        $crewSpans = [];
        foreach ($mission['crew'] as $crewMember) {
            $personData = $this->wikidata->getPerson($crewMember['id']);
            $person = $this->upsertSpan($user, 'person', $personData, [
                'subtype' => 'public_figure',
            ]);
            $importer->createConnection($person, $journey, 'participation', $this->connectionDates($mission));
            $crewSpans[] = $person;
        }

        $vehicleSpans = [];
        foreach ($mission['vessels'] as $vessel) {
            $vehicleData = $this->wikidata->getVehicle($vessel['id']);
            $vehicle = $this->upsertSpan($user, 'thing', $vehicleData, [
                'subtype' => 'vehicle',
            ]);
            $importer->createConnection($journey, $vehicle, 'aboard');
            $vehicleSpans[] = $vehicle;
        }

        $placeSpans = [];
        foreach ($mission['places'] as $place) {
            $placeData = $this->wikidata->getPlace($place['id']);
            $placeSpan = $this->upsertPlace($user, $placeData);
            $importer->createConnection($journey, $placeSpan, 'travel', $this->connectionDates($mission));
            $placeSpans[] = $placeSpan;
        }

        return [
            'programme' => $programmeSpan,
            'nasa' => $importedProgramme['nasa'],
            'journey' => $journey,
            'crew' => $crewSpans,
            'vehicles' => $vehicleSpans,
            'places' => $placeSpans,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $metadata
     */
    private function upsertSpan(User $user, string $typeId, array $data, array $metadata): Span
    {
        $wikidataId = (string) $data['wikidata_id'];
        $span = $this->findByWikidataId($typeId, $wikidataId)
            ?? $this->findCompatibleNameMatch($typeId, (string) $data['name'], $wikidataId);

        if (! $span && $typeId === 'organisation' && $wikidataId === WikidataSpaceflightService::NASA_ID) {
            $span = $this->findCompatibleNameMatch('organisation', 'NASA', $wikidataId);
        }

        $existingMeta = is_array($span?->metadata) ? $span->metadata : [];
        if ($typeId === 'organisation' && empty($metadata['subtype']) && ! empty($existingMeta['subtype'])) {
            $metadata['subtype'] = $existingMeta['subtype'];
        }

        $mergedMeta = array_merge($existingMeta, array_filter(
            $metadata,
            fn ($value) => $value !== null && $value !== ''
        ));
        $mergedMeta['wikidata_id'] = $wikidataId;
        if (! empty($data['wikipedia_url'])) {
            $mergedMeta['wikipedia_url'] = $data['wikipedia_url'];
        }

        $attributes = [
            'name' => $data['name'],
            'type_id' => $typeId,
            'metadata' => $mergedMeta,
            'access_level' => 'public',
            'updater_id' => $user->id,
            'sources' => $this->mergeSources($span?->sources ?? [], $data['wikipedia_url'] ?? null),
        ];

        $this->applyDates($attributes, $data);
        $attributes['state'] = ! empty($attributes['start_year']) || $typeId === 'organisation' || $typeId === 'place'
            ? 'complete'
            : ($span?->state ?? 'placeholder');
        if ($typeId === 'organisation' || $typeId === 'place') {
            $attributes['state'] = 'complete';
        }

        if (! empty($data['description']) && (! $span || blank($span->description))) {
            $attributes['description'] = $data['description'];
            $attributes['description_from_wikipedia'] = (bool) ($data['from_wikipedia'] ?? false);
        }

        if ($span) {
            $attributes['name'] = $span->name ?: $data['name'];
            $span->update($attributes);

            return $span->fresh();
        }

        $attributes['owner_id'] = $user->id;
        $created = Span::create($attributes);
        Log::info('Created span from NASA spaceflight import', [
            'span_id' => $created->id,
            'type_id' => $typeId,
            'wikidata_id' => $wikidataId,
        ]);

        return $created;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function upsertPlace(User $user, array $data): Span
    {
        $existing = $this->findPlace((string) $data['wikidata_id'], (string) $data['name']);
        $metadata = [
            'subtype' => $data['subtype'] ?? 'building_property',
        ];
        if (! empty($data['coordinates'])) {
            $metadata['coordinates'] = $data['coordinates'];
        }

        if ($existing) {
            $data['name'] = $existing->name ?: $data['name'];
            $existingMeta = is_array($existing->metadata) ? $existing->metadata : [];
            $existingMeta['wikidata_id'] = $data['wikidata_id'];
            $existing->update(['metadata' => $existingMeta]);
            $span = $this->upsertSpan($user, 'place', $data, $metadata);
            $meta = $span->metadata ?? [];
            $meta['subtype'] = $meta['subtype'] ?? $metadata['subtype'];
            if (($metadata['subtype'] ?? null) === 'celestial_body') {
                $meta['subtype'] = 'celestial_body';
            }
            if (! empty($metadata['coordinates']) && empty($meta['coordinates'])) {
                $meta['coordinates'] = $metadata['coordinates'];
            }
            $meta['wikidata_id'] = $data['wikidata_id'];
            $span->update(['metadata' => $meta, 'state' => 'complete']);

            return $span->fresh();
        }

        return $this->upsertSpan($user, 'place', $data, $metadata);
    }

    private function findPlace(string $wikidataId, string $name): ?Span
    {
        $byMeta = $this->findByWikidataId('place', $wikidataId);
        if ($byMeta) {
            return $byMeta;
        }

        $fromOsm = $this->placeLocationService->findPlacesByWikidataIds([$wikidataId]);
        if ($fromOsm !== []) {
            return $fromOsm[0];
        }

        return $this->findCompatibleNameMatch('place', $name, $wikidataId);
    }

    private function findByWikidataId(string $typeId, string $wikidataId): ?Span
    {
        return Span::query()
            ->where('type_id', $typeId)
            ->whereRaw("metadata->>'wikidata_id' = ?", [$wikidataId])
            ->first();
    }

    private function findByName(string $typeId, string $name): ?Span
    {
        return Span::query()
            ->where('type_id', $typeId)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();
    }

    private function findCompatibleNameMatch(string $typeId, string $name, string $wikidataId): ?Span
    {
        $span = $this->findByName($typeId, $name);
        if (! $span) {
            return null;
        }

        $existingId = $span->metadata['wikidata_id'] ?? null;
        if (is_string($existingId) && $existingId !== '' && $existingId !== $wikidataId) {
            return null;
        }

        return $span;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $data
     */
    private function applyDates(array &$attributes, array $data): void
    {
        if (! empty($data['start']['year'])) {
            $attributes['start_year'] = $data['start']['year'];
            $attributes['start_month'] = $data['start']['month'];
            $attributes['start_day'] = $data['start']['day'];
            $attributes['start_precision'] = $data['start']['precision'] ?? 'year';
        }
        if (! empty($data['end']['year'])) {
            $attributes['end_year'] = $data['end']['year'];
            $attributes['end_month'] = $data['end']['month'];
            $attributes['end_day'] = $data['end']['day'];
            $attributes['end_precision'] = $data['end']['precision'] ?? 'year';
        }
    }

    /**
     * @param  array<int, mixed>  $sources
     * @return array<int, mixed>
     */
    private function mergeSources(array $sources, mixed $wikipediaUrl): array
    {
        if (! is_string($wikipediaUrl) || $wikipediaUrl === '') {
            return $sources;
        }

        foreach ($sources as $source) {
            $url = is_array($source) ? ($source['url'] ?? null) : $source;
            if ($url === $wikipediaUrl) {
                return $sources;
            }
        }

        $sources[] = [
            'title' => 'Wikipedia',
            'url' => $wikipediaUrl,
            'type' => 'web',
            'added_by' => 'nasa_spaceflight_import',
        ];

        return $sources;
    }

    /**
     * @param  array<string, mixed>  $mission
     * @return array<string, mixed>|null
     */
    private function connectionDates(array $mission): ?array
    {
        if (empty($mission['start']['year'])) {
            return null;
        }

        $dates = [
            'start_year' => $mission['start']['year'],
            'start_month' => $mission['start']['month'] ?? null,
            'start_day' => $mission['start']['day'] ?? null,
        ];
        if (! empty($mission['end']['year'])) {
            $dates['end_year'] = $mission['end']['year'];
            $dates['end_month'] = $mission['end']['month'] ?? null;
            $dates['end_day'] = $mission['end']['day'] ?? null;
        }

        return $dates;
    }

    private function connectionExists(Span $parent, Span $child, string $type): bool
    {
        return Connection::query()
            ->where('parent_id', $parent->id)
            ->where('child_id', $child->id)
            ->where('type_id', $type)
            ->exists();
    }

    /**
     * @return array{id: string, name: string, url: string}|null
     */
    private function spanSummary(?Span $span): ?array
    {
        if (! $span) {
            return null;
        }

        return [
            'id' => $span->id,
            'name' => $span->name,
            'url' => route('spans.show', $span),
        ];
    }
}

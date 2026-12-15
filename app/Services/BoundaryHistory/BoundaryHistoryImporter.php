<?php

namespace App\Services\BoundaryHistory;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class BoundaryHistoryImporter
{
    public function __construct(
        private BoundaryHistoryCatalogue $catalogue,
        private OnsCountyBoundaryClient $ons,
    ) {}

    /**
     * Store the prepared snapshots for this place.
     * Versions with no outline are reported and left unstored.
     * OpenHistoricalMap and the ordinary boundary copy are not used.
     *
     * @return array{place: string, imported: list<array<string, mixed>>, already_present: list<string>, gaps: list<array<string, mixed>>, notes: list<string>}
     */
    public function import(Span $place): array
    {
        $plan = $this->catalogue->forPlace($place);
        $snapshots = $plan->snapshots();
        $existingKeys = $this->existingKeys($place);
        $missing = array_values(array_filter($snapshots, function (array $snapshot) use ($existingKeys) {
            return !in_array($snapshot['key'], $existingKeys, true);
        }));

        $outlines = [];
        foreach ($missing as $snapshot) {
            if (($snapshot['kind'] ?? null) === 'imported') {
                $outlines[$snapshot['key']] = $this->importedOutline($place, $snapshot);
            }
        }
        foreach ($missing as $snapshot) {
            if (($snapshot['kind'] ?? null) === 'ons') {
                $outlines[$snapshot['key']] = $this->onsOutline($snapshot);
            }
        }

        $created = DB::transaction(function () use ($place, $missing, $outlines) {
            $existing = $this->geometryConnections($place);
            $present = $existing->map(fn (Connection $connection) => $connection->child->metadata['boundary_history']['key'] ?? null)->all();
            $stillMissing = array_values(array_filter($missing, function (array $snapshot) use ($present) {
                return !in_array($snapshot['key'], $present, true);
            }));

            $this->assertNoOverlap($existing, $stillMissing);

            $rows = [];
            foreach ($stillMissing as $snapshot) {
                $rows[] = $this->createSnapshot($place, $snapshot, $outlines[$snapshot['key']]);
            }

            $this->assertCoversToday($place);

            return $rows;
        });

        return [
            'place' => $place->name,
            'imported' => $created,
            'already_present' => array_values(array_intersect(array_column($snapshots, 'key'), $existingKeys)),
            'gaps' => $plan->gaps(),
            'notes' => $plan->notes(),
        ];
    }

    private function onsOutline(array $snapshot): array
    {
        foreach (['service', 'name_field', 'county_name'] as $field) {
            if (!is_string($snapshot[$field] ?? null) || $snapshot[$field] === '') {
                throw new InvalidArgumentException('An Office for National Statistics snapshot is missing '.$field.'.');
            }
        }

        return $this->ons->county($snapshot['service'], $snapshot['name_field'], $snapshot['county_name']);
    }

    private function importedOutline(Span $place, array $snapshot): array
    {
        $boundary = $place->getImportedBoundary();
        if (!is_array($boundary)) {
            throw new InvalidArgumentException('This place has no imported boundary to date.');
        }

        $osm = $place->getOsmData();
        $osmId = is_array($osm) ? ($osm['osm_id'] ?? null) : null;
        $osmType = is_array($osm) ? ($osm['osm_type'] ?? null) : null;
        if (!$osmId || !in_array($osmType, ['relation', 'way'], true)) {
            throw new InvalidArgumentException('This place has no OpenStreetMap relation to cite for the current outline.');
        }

        return [
            'geojson' => BoundaryOutline::inEnglandAndWales($boundary, $place->name.' imported outline'),
            'source_url' => 'https://www.openstreetmap.org/'.$osmType.'/'.$osmId,
        ];
    }

    private function createSnapshot(Span $place, array $snapshot, array $outline): array
    {
        foreach (['key', 'start', 'source', 'licence', 'border_type', 'method', 'start_event'] as $field) {
            if (!isset($snapshot[$field]) || $snapshot[$field] === '') {
                throw new InvalidArgumentException('A boundary snapshot is missing '.$field.'.');
            }
        }

        $geojson = $outline['geojson'] ?? $outline;
        $sourceUrl = $outline['source_url'] ?? ($snapshot['source_url'] ?? null);
        if (!is_array($geojson) || !is_string($sourceUrl) || $sourceUrl === '') {
            throw new InvalidArgumentException('A boundary snapshot has no outline or source address.');
        }

        $ownerId = $place->owner_id ?: User::where('email', 'system@lifespan.app')->value('id');
        if (!$ownerId) {
            throw new InvalidArgumentException('No owner is available for the geometry span');
        }

        $start = $this->date($snapshot['start']);
        $end = isset($snapshot['end']) && $snapshot['end'] !== null ? $this->date($snapshot['end']) : null;
        $name = $place->name.' boundary, '.$start->year.'–'.($end ? $end->year : 'present');

        ConnectionType::where('type', 'has_geometry')->firstOrFail();

        $geometry = Span::create([
            'name' => $name,
            'type_id' => 'geometry',
            'owner_id' => $ownerId,
            'updater_id' => $ownerId,
            'access_level' => $place->access_level ?: 'public',
            'state' => 'complete',
            'metadata' => [
                'subtype' => 'polygon',
                'geojson' => $geojson,
                'boundary_history' => [
                    'key' => $snapshot['key'],
                    'source' => $snapshot['source'],
                    'source_url' => $sourceUrl,
                    'source_date' => $snapshot['source_date'] ?? null,
                    'licence' => $snapshot['licence'],
                    'border_type' => $snapshot['border_type'],
                    'method' => $snapshot['method'],
                    'flags' => array_values($snapshot['flags'] ?? []),
                ],
            ],
        ]);

        $connectionType = ConnectionType::where('type', 'has_geometry')->firstOrFail();
        $connectionSpan = Span::create([
            'name' => $place->name.' '.$connectionType->forward_predicate.' '.$geometry->name,
            'type_id' => 'connection',
            'start_year' => $start->year,
            'start_month' => $start->month,
            'start_day' => $start->day,
            'end_year' => $end?->year,
            'end_month' => $end?->month,
            'end_day' => $end?->day,
            'owner_id' => $ownerId,
            'updater_id' => $ownerId,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => [
                'boundary_history' => [
                    'key' => $snapshot['key'],
                    'start_event' => $snapshot['start_event'],
                    'end_event' => $snapshot['end_event'] ?? null,
                    'date_precision' => 'day',
                ],
            ],
        ]);

        Connection::create([
            'parent_id' => $place->id,
            'child_id' => $geometry->id,
            'type_id' => 'has_geometry',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return [
            'key' => $snapshot['key'],
            'name' => $name,
            'start' => $start->toDateString(),
            'end' => $end?->toDateString(),
            'source' => $snapshot['source'],
            'licence' => $snapshot['licence'],
            'flags' => array_values($snapshot['flags'] ?? []),
        ];
    }

    private function assertNoOverlap($existing, array $incoming): void
    {
        $ranges = [];
        foreach ($existing as $connection) {
            $span = $connection->connectionSpan;
            $ranges[] = [
                $span?->getStartDateRange()[0],
                $span?->getEndDateRange()[1],
            ];
        }
        foreach ($incoming as $snapshot) {
            $start = $this->date($snapshot['start'])->startOfDay();
            $end = isset($snapshot['end']) && $snapshot['end'] !== null
                ? $this->date($snapshot['end'])->endOfDay()
                : null;
            $ranges[] = [$start, $end];
        }

        foreach ($ranges as $index => $range) {
            foreach ($ranges as $otherIndex => $other) {
                if ($otherIndex <= $index) {
                    continue;
                }
                if ($this->rangesOverlap($range[0], $range[1], $other[0], $other[1])) {
                    throw new InvalidArgumentException('A boundary snapshot overlaps a boundary already on this place. Nothing was saved.');
                }
            }
        }
    }

    private function rangesOverlap(?Carbon $start, ?Carbon $end, ?Carbon $otherStart, ?Carbon $otherEnd): bool
    {
        if ($end && $otherStart && $end->lt($otherStart)) {
            return false;
        }
        if ($otherEnd && $start && $otherEnd->lt($start)) {
            return false;
        }

        return true;
    }

    private function assertCoversToday(Span $place): void
    {
        $boundary = $place->getImportedBoundary();
        if (!is_array($boundary)) {
            return;
        }

        $today = Carbon::now()->startOfDay();
        $coversToday = $this->geometryConnections($place)->contains(function (Connection $connection) use ($place, $today) {
            return $place->isConnectionActiveOn($connection, $today);
        });

        if (!$coversToday) {
            throw new RuntimeException('The import would leave today without the outline already stored on the place. Nothing was saved.');
        }
    }

    private function existingKeys(Span $place): array
    {
        return $this->geometryConnections($place)
            ->map(fn (Connection $connection) => $connection->child->metadata['boundary_history']['key'] ?? null)
            ->filter()
            ->values()
            ->all();
    }

    private function geometryConnections(Span $place)
    {
        return $place->connectionsAsSubject()
            ->where('type_id', 'has_geometry')
            ->with(['connectionSpan', 'child'])
            ->get();
    }

    private function date(string $value): Carbon
    {
        $parsed = Carbon::createFromFormat('!Y-m-d', $value);
        if (!$parsed || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('A boundary date is not a full day: '.$value);
        }

        return $parsed;
    }
}

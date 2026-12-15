<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class PlaceGeometryService
{
    public function __construct(private OpenHistoricalMapBoundaryService $openHistoricalMap) {}
    /**
     * Copy the place's imported boundary onto a timeless geometry span and
     * connect it with has_geometry from the given start date.
     * Repeating the same start date returns the existing connection.
     */
    public function attachImportedBoundary(Span $place, int $startYear, int $startMonth, int $startDay): Connection
    {
        if ($place->type_id !== 'place') {
            throw new InvalidArgumentException('Span is not a place');
        }

        $existing = $this->connectionStartingOn($place, $startYear, $startMonth, $startDay);
        if ($existing) {
            return $existing;
        }

        $boundary = $place->getImportedBoundary();
        if (!$boundary) {
            throw new InvalidArgumentException('This place has no imported boundary to copy');
        }

        $ownerId = $place->owner_id ?: User::where('email', 'system@lifespan.app')->value('id');
        if (!$ownerId) {
            throw new InvalidArgumentException('No owner is available for the geometry span');
        }

        ConnectionType::where('type', 'has_geometry')->firstOrFail();

        return DB::transaction(function () use ($place, $boundary, $ownerId, $startYear, $startMonth, $startDay) {
            $again = $this->connectionStartingOn($place, $startYear, $startMonth, $startDay);
            if ($again) {
                return $again;
            }

            $geometry = Span::create([
                'name' => $place->name.' boundary',
                'type_id' => 'geometry',
                'owner_id' => $ownerId,
                'updater_id' => $ownerId,
                'access_level' => $place->access_level ?: 'public',
                'state' => 'complete',
                'metadata' => [
                    'subtype' => 'polygon',
                    'geojson' => $boundary,
                ],
            ]);

            $connectionType = ConnectionType::where('type', 'has_geometry')->firstOrFail();
            $connectionSpan = Span::create([
                'name' => $place->name.' '.$connectionType->forward_predicate.' '.$geometry->name,
                'type_id' => 'connection',
                'start_year' => $startYear,
                'start_month' => $startMonth,
                'start_day' => $startDay,
                'owner_id' => $ownerId,
                'updater_id' => $ownerId,
                'access_level' => 'public',
                'state' => 'complete',
            ]);

            return Connection::create([
                'parent_id' => $place->id,
                'child_id' => $geometry->id,
                'type_id' => 'has_geometry',
                'connection_span_id' => $connectionSpan->id,
            ]);
        });
    }

    /**
     * OpenHistoricalMap boundaries for this place, with what confirming each one would do.
     *
     * @return array{boundaries: array<int, array<string, mixed>>, skipped: int}
     */
    public function earlierBoundaryChoices(Span $place): array
    {
        $this->assertPlace($place);
        $found = $this->openHistoricalMap->findForPlace($place->name, $this->canonicalName($place));
        $openConnections = $this->openImportedBoundaries($place);
        $hasImportedBoundary = $place->getImportedBoundary() !== null;

        $boundaries = [];
        foreach ($found['boundaries'] as $boundary) {
            $relationId = $boundary['relation_id'];
            $startLabel = $this->displayDate($place, $boundary['start_date']);
            $url = 'https://www.openhistoricalmap.org/relation/'.$relationId;

            if ($boundary['end_date']) {
                $inclusiveEnd = Carbon::createFromFormat('Y-m-d', $boundary['end_date'])->startOfDay()->subDay();
                $already = $this->ohmConnection($place, $relationId) !== null;
                $boundaries[] = [
                    'relation_id' => $relationId,
                    'action' => 'import',
                    'start_date' => $boundary['start_date'],
                    'end_date' => $boundary['end_date'],
                    'period' => $startLabel.' — '.$this->displayDate($place, $inclusiveEnd->toDateString()),
                    'url' => $url,
                    'summary' => $already ? 'Already imported.' : 'Import this outline.',
                    'enabled' => !$already,
                    'selected' => !$already,
                ];
                continue;
            }

            $needsMove = $openConnections->contains(function (Connection $connection) use ($boundary) {
                return $this->startsBefore($connection, $boundary['start_date']);
            });
            $needsAttach = $openConnections->isEmpty() && $hasImportedBoundary;
            $boundaries[] = [
                'relation_id' => $relationId,
                'action' => 'align_current',
                'start_date' => $boundary['start_date'],
                'end_date' => null,
                'period' => $startLabel.' — present',
                'url' => $url,
                'summary' => $this->alignSummary($place, $openConnections, $boundary['start_date'], $needsMove, $needsAttach),
                'enabled' => $needsMove || $needsAttach,
                'selected' => $needsMove || $needsAttach,
            ];
        }

        return ['boundaries' => $boundaries, 'skipped' => $found['skipped']];
    }

    /**
     * Import the selected earlier outlines, and move an open imported outline
     * forward when a still-current OpenHistoricalMap boundary says so.
     *
     * @param  array<int, int|string>  $relationIds
     * @return array{message: string}
     */
    public function importEarlierBoundaries(Span $place, array $relationIds): array
    {
        $this->assertPlace($place);
        $wanted = array_values(array_unique(array_map('intval', $relationIds)));
        $choices = $this->earlierBoundaryChoices($place);
        $byId = collect($choices['boundaries'])->keyBy('relation_id');

        $selected = [];
        foreach ($wanted as $relationId) {
            $choice = $byId->get($relationId);
            if (!$choice) {
                throw new InvalidArgumentException('That boundary is not one of this place\'s OpenHistoricalMap matches.');
            }
            if (!$choice['enabled']) {
                continue;
            }
            $selected[] = $choice;
        }

        if ($selected === []) {
            return ['message' => 'Those boundaries are already in place.'];
        }

        $geometries = [];
        foreach ($selected as $choice) {
            if ($choice['action'] !== 'import') {
                continue;
            }
            $geometry = $this->openHistoricalMap->fetchGeometry($choice['relation_id']);
            if (!$geometry) {
                throw new InvalidArgumentException('OpenHistoricalMap did not return a closed outline for that boundary.');
            }
            $geometries[$choice['relation_id']] = $geometry;
        }

        $imported = 0;
        $alignedTo = null;

        DB::transaction(function () use ($place, $selected, $geometries, &$imported, &$alignedTo) {
            foreach ($selected as $choice) {
                if ($choice['action'] !== 'import') {
                    continue;
                }
                if ($this->ohmConnection($place, $choice['relation_id'])) {
                    continue;
                }
                $this->importClosedBoundary($place, $choice, $geometries[$choice['relation_id']]);
                $imported++;
            }

            $align = collect($selected)
                ->where('action', 'align_current')
                ->sortByDesc(fn ($choice) => $choice['start_date'])
                ->first();
            if ($align) {
                $alignedTo = $this->alignOpenBoundary($place, $align['start_date']);
            }

            $this->assertNoOverlap($place);
            $this->assertImportedOutlineStaysOnTheMap($place);
        });

        return ['message' => $this->importMessage($imported, $alignedTo)];
    }

    private function assertPlace(Span $place): void
    {
        if ($place->type_id !== 'place') {
            throw new InvalidArgumentException('Span is not a place');
        }
    }

    private function canonicalName(Span $place): ?string
    {
        $osm = $place->getOsmData();

        return is_array($osm) ? ($osm['canonical_name'] ?? null) : null;
    }

    private function importClosedBoundary(Span $place, array $boundary, array $geometry): Connection
    {
        $ownerId = $place->owner_id ?: User::where('email', 'system@lifespan.app')->value('id');
        if (!$ownerId) {
            throw new InvalidArgumentException('No owner is available for the geometry span');
        }

        $start = Carbon::createFromFormat('Y-m-d', $boundary['start_date'])->startOfDay();
        $end = Carbon::createFromFormat('Y-m-d', $boundary['end_date'])->startOfDay()->subDay();
        $name = $place->name.' boundary, '.$start->year.'–'.$end->year;
        if ($start->year === $end->year) {
            $name = $place->name.' boundary, '.$this->displayDate($place, $start->toDateString()).' – '.$this->displayDate($place, $end->toDateString());
        }

        ConnectionType::where('type', 'has_geometry')->firstOrFail();

        $geometrySpan = Span::create([
            'name' => $name,
            'type_id' => 'geometry',
            'owner_id' => $ownerId,
            'updater_id' => $ownerId,
            'access_level' => $place->access_level ?: 'public',
            'state' => 'complete',
            'metadata' => [
                'subtype' => 'polygon',
                'geojson' => $geometry,
                'ohm' => [
                    'relation_id' => $boundary['relation_id'],
                    'start_date' => $boundary['start_date'],
                    'end_date' => $boundary['end_date'],
                ],
            ],
        ]);

        $connectionType = ConnectionType::where('type', 'has_geometry')->firstOrFail();
        $connectionSpan = Span::create([
            'name' => $place->name.' '.$connectionType->forward_predicate.' '.$geometrySpan->name,
            'type_id' => 'connection',
            'start_year' => $start->year,
            'start_month' => $start->month,
            'start_day' => $start->day,
            'end_year' => $end->year,
            'end_month' => $end->month,
            'end_day' => $end->day,
            'owner_id' => $ownerId,
            'updater_id' => $ownerId,
            'access_level' => 'public',
            'state' => 'complete',
        ]);

        return Connection::create([
            'parent_id' => $place->id,
            'child_id' => $geometrySpan->id,
            'type_id' => 'has_geometry',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function alignOpenBoundary(Span $place, string $startDate): ?string
    {
        $start = Carbon::createFromFormat('Y-m-d', $startDate)->startOfDay();
        $open = $this->openImportedBoundaries($place);

        if ($open->isEmpty()) {
            if (!$place->getImportedBoundary()) {
                return null;
            }
            $this->attachImportedBoundary($place, $start->year, $start->month, $start->day);

            return $this->displayDate($place, $startDate);
        }

        $moved = false;
        foreach ($open as $connection) {
            if (!$this->startsBefore($connection, $startDate)) {
                continue;
            }
            $connectionSpan = $connection->connectionSpan;
            $connectionSpan->start_year = $start->year;
            $connectionSpan->start_month = $start->month;
            $connectionSpan->start_day = $start->day;
            $connectionSpan->save();
            $moved = true;
        }

        return $moved ? $this->displayDate($place, $startDate) : null;
    }

    private function importMessage(int $imported, ?string $alignedTo): string
    {
        if ($imported === 0 && !$alignedTo) {
            return 'Those boundaries are already in place.';
        }

        $parts = [];
        if ($imported === 1) {
            $parts[] = 'Imported the earlier outline';
        } elseif ($imported > 1) {
            $parts[] = 'Imported '.$imported.' earlier outlines';
        }
        if ($alignedTo) {
            $parts[] = 'started the current outline on '.$alignedTo;
        }

        return ucfirst(implode(' and ', $parts)).'.';
    }

    private function alignSummary(Span $place, $openConnections, string $startDate, bool $needsMove, bool $needsAttach): string
    {
        $startLabel = $this->displayDate($place, $startDate);
        if ($needsAttach) {
            return 'Keep the imported outline, and start it on '.$startLabel.'.';
        }
        if ($openConnections->isEmpty()) {
            return 'This is the current outline on OpenHistoricalMap. There is no boundary on the map to move.';
        }
        if ($needsMove) {
            return 'Keep the outline already on the map, and start it on '.$startLabel.'.';
        }

        return 'The outline already on the map starts on this date.';
    }

    private function displayDate(Span $place, string $date): string
    {
        $parsed = Carbon::createFromFormat('Y-m-d', $date);

        return $place->formatDateForDisplay($parsed->year, $parsed->month, $parsed->day);
    }

    private function ohmConnection(Span $place, int $relationId): ?Connection
    {
        return $this->geometryConnections($place)->first(function (Connection $connection) use ($relationId) {
            return (int) ($connection->child->metadata['ohm']['relation_id'] ?? 0) === $relationId;
        });
    }

    private function openImportedBoundaries(Span $place)
    {
        return $this->geometryConnections($place)->filter(function (Connection $connection) {
            $connectionSpan = $connection->connectionSpan;
            $ohmId = $connection->child->metadata['ohm']['relation_id'] ?? null;

            return $connectionSpan && !$connectionSpan->end_year && !$ohmId;
        })->values();
    }

    private function geometryConnections(Span $place)
    {
        return $place->connectionsAsSubject()
            ->where('type_id', 'has_geometry')
            ->with(['connectionSpan', 'child'])
            ->get();
    }

    private function startsBefore(Connection $connection, string $startDate): bool
    {
        $start = $connection->connectionSpan?->getStartDateRange()[0] ?? null;
        if (!$start) {
            return false;
        }

        return $start->lt(Carbon::createFromFormat('Y-m-d', $startDate)->startOfDay());
    }

    private function assertImportedOutlineStaysOnTheMap(Span $place): void
    {
        if (!$place->getImportedBoundary()) {
            return;
        }

        $today = Carbon::now()->startOfDay();
        $coversToday = $this->geometryConnections($place)->contains(function (Connection $connection) use ($place, $today) {
            return $place->isConnectionActiveOn($connection, $today);
        });

        if (!$coversToday) {
            throw new InvalidArgumentException('Include the current boundary as well, so the imported outline stays on the map.');
        }
    }

    private function assertNoOverlap(Span $place): void
    {
        $ranges = $this->geometryConnections($place)->map(function (Connection $connection) {
            $span = $connection->connectionSpan;

            return [
                $span?->getStartDateRange()[0],
                $span?->getEndDateRange()[1],
            ];
        })->values();

        foreach ($ranges as $index => $range) {
            foreach ($ranges as $otherIndex => $other) {
                if ($otherIndex <= $index) {
                    continue;
                }
                if ($this->rangesOverlap($range[0], $range[1], $other[0], $other[1])) {
                    throw new InvalidArgumentException('Importing that earlier outline would overlap the boundary already on the map. Include the later boundary so the current outline starts when the earlier one ends.');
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

    private function connectionStartingOn(Span $place, int $startYear, int $startMonth, int $startDay): ?Connection
    {
        return $place->connectionsAsSubject()
            ->where('type_id', 'has_geometry')
            ->whereHas('connectionSpan', function ($query) use ($startYear, $startMonth, $startDay) {
                $query->where('start_year', $startYear)
                    ->where('start_month', $startMonth)
                    ->where('start_day', $startDay);
            })
            ->first();
    }
}

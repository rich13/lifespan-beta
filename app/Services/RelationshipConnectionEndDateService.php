<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

class RelationshipConnectionEndDateService
{
    /**
     * End every relationship involving this person at the first death.
     */
    public function endConnectionsForPerson(Span $person): int
    {
        $updated = 0;

        foreach ($this->relationshipsForPerson($person) as $connection) {
            if ($this->endConnectionIfNeeded($connection)) {
                $updated++;
            }
        }

        return $updated;
    }

    /**
     * End one relationship if either person has died.
     *
     * Start dates stay as recorded. An earlier recorded end date is kept.
     */
    public function endConnectionIfNeeded(Connection $connection): bool
    {
        $change = $this->proposedEndDate($connection);
        if ($change === null) {
            return false;
        }

        $connectionSpan = $connection->connectionSpan;
        $connectionSpan->end_year = $change['end_year'];
        $connectionSpan->end_month = $change['end_month'];
        $connectionSpan->end_day = $change['end_day'];
        $connectionSpan->end_precision = $change['end_precision'];
        $connectionSpan->saveQuietly();
        $connectionSpan->clearAllTimelineCaches();

        Log::info('Ended relationship connection on death', [
            'connection_id' => $connection->id,
            'connection_span_id' => $connectionSpan->id,
            'end_year' => $change['end_year'],
            'end_month' => $change['end_month'],
            'end_day' => $change['end_day'],
        ]);

        return true;
    }

    /**
     * @return array{updated: int, issues: array<int, array<string, mixed>>}
     */
    public function syncAll(bool $dryRun = false): array
    {
        $updated = 0;
        $issues = [];

        $connections = Connection::query()
            ->where('type_id', 'relationship')
            ->with(['subject', 'object', 'connectionSpan'])
            ->get();

        foreach ($connections as $connection) {
            $change = $this->proposedEndDate($connection);
            if ($change === null) {
                continue;
            }

            $issues[] = [
                'connection_id' => $connection->id,
                'person' => $connection->subject?->name,
                'partner' => $connection->object?->name,
                'end_year' => $change['end_year'],
                'end_month' => $change['end_month'],
                'end_day' => $change['end_day'],
            ];

            if (! $dryRun && $this->endConnectionIfNeeded($connection)) {
                $updated++;
            }
        }

        return [
            'updated' => $updated,
            'issues' => $issues,
        ];
    }

    /**
     * @return array{end_year: int, end_month: int|null, end_day: int|null, end_precision: string}|null
     */
    public function proposedEndDate(Connection $connection): ?array
    {
        if ($connection->type_id !== 'relationship') {
            return null;
        }

        $connection->loadMissing(['subject', 'object', 'connectionSpan']);

        $person = $connection->subject;
        $partner = $connection->object;
        $connectionSpan = $connection->connectionSpan;

        if (! $person || ! $partner || ! $connectionSpan) {
            return null;
        }

        if (($connectionSpan->metadata['timeless'] ?? false) === true) {
            return null;
        }

        $endedBy = $this->firstDeath($person, $partner);
        if ($endedBy === null) {
            return null;
        }

        $deathDate = $endedBy->getExpandedEndDate();
        $startDate = $this->expandedStartDate($connectionSpan);

        if ($startDate && $deathDate && $deathDate->lt($startDate)) {
            Log::warning('Skipping relationship end date - death is before the relationship start', [
                'connection_id' => $connection->id,
                'connection_span_id' => $connectionSpan->id,
                'death_date' => $deathDate->format('Y-m-d'),
                'connection_start_date' => $startDate->format('Y-m-d'),
            ]);

            return null;
        }

        $currentEnd = $connectionSpan->getExpandedEndDate();
        if ($currentEnd && $deathDate && $currentEnd->lte($deathDate)) {
            return null;
        }

        return [
            'end_year' => (int) $endedBy->end_year,
            'end_month' => $endedBy->end_month !== null ? (int) $endedBy->end_month : null,
            'end_day' => $endedBy->end_day !== null ? (int) $endedBy->end_day : null,
            'end_precision' => $endedBy->end_precision ?: $endedBy->inferPrecisionLevel(
                $endedBy->end_year,
                $endedBy->end_month,
                $endedBy->end_day
            ),
        ];
    }

    /**
     * @return Collection<int, Connection>
     */
    private function relationshipsForPerson(Span $person): Collection
    {
        return Connection::query()
            ->where('type_id', 'relationship')
            ->where(function ($query) use ($person) {
                $query->where('parent_id', $person->id)
                    ->orWhere('child_id', $person->id);
            })
            ->with(['subject', 'object', 'connectionSpan'])
            ->get();
    }

    private function firstDeath(Span $person, Span $partner): ?Span
    {
        $candidates = collect([$person, $partner])
            ->filter(fn (Span $span) => $span->end_year !== null)
            ->sortBy(fn (Span $span) => $span->getExpandedEndDate()?->timestamp ?? PHP_INT_MAX)
            ->values();

        return $candidates->first();
    }

    private function expandedStartDate(Span $span): ?Carbon
    {
        if (! $span->start_year) {
            return null;
        }

        return Carbon::createFromDate(
            $span->start_year,
            $span->start_month ?: 1,
            $span->start_day ?: 1
        );
    }
}

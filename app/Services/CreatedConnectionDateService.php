<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Support\Facades\Log;

class CreatedConnectionDateService
{
    /**
     * Close an open-ended created connection by copying its start date onto the end.
     * A created connection may last a period, but it may not stay open-ended.
     */
    public function closeConnectionIfNeeded(Connection $connection): bool
    {
        if ($connection->type_id !== 'created') {
            return false;
        }

        $connection->loadMissing('connectionSpan');
        $connectionSpan = $connection->connectionSpan;
        if (! $connectionSpan || ! $this->needsClosing($connectionSpan)) {
            return false;
        }

        $this->applyClosedEndDate($connectionSpan);
        $connectionSpan->save();

        Log::info('Closed open-ended created connection', [
            'connection_id' => $connection->id,
            'connection_span_id' => $connectionSpan->id,
            'end_year' => $connectionSpan->end_year,
            'end_month' => $connectionSpan->end_month,
            'end_day' => $connectionSpan->end_day,
        ]);

        return true;
    }

    /**
     * Apply the closed end date in memory when a created connection span is being saved.
     */
    public function closeSpanIfCreatedConnection(Span $span): bool
    {
        if ($span->type_id !== 'connection' || ! $span->id || ! $this->needsClosing($span)) {
            return false;
        }

        $isCreated = Connection::query()
            ->where('connection_span_id', $span->id)
            ->where('type_id', 'created')
            ->exists();

        if (! $isCreated) {
            return false;
        }

        return $this->applyClosedEndDate($span);
    }

    /**
     * @return array{updated: int, issues: array<int, array<string, mixed>>}
     */
    public function syncAll(bool $dryRun = false): array
    {
        $updated = 0;
        $issues = [];

        $connections = Connection::query()
            ->where('type_id', 'created')
            ->whereHas('connectionSpan', function ($query) {
                $query->whereNotNull('start_year')->whereNull('end_year');
            })
            ->with(['parent', 'child', 'connectionSpan'])
            ->get();

        foreach ($connections as $connection) {
            $connectionSpan = $connection->connectionSpan;
            if (! $connectionSpan || ! $this->needsClosing($connectionSpan)) {
                continue;
            }

            $issues[] = [
                'connection_id' => $connection->id,
                'parent' => $connection->parent?->name,
                'child' => $connection->child?->name,
                'start_year' => $connectionSpan->start_year,
                'start_month' => $connectionSpan->start_month,
                'start_day' => $connectionSpan->start_day,
            ];

            if (! $dryRun && $this->closeConnectionIfNeeded($connection)) {
                $updated++;
            }
        }

        return [
            'updated' => $updated,
            'issues' => $issues,
        ];
    }

    public function needsClosing(Span $connectionSpan): bool
    {
        return $connectionSpan->start_year !== null && $connectionSpan->end_year === null;
    }

    public function applyClosedEndDate(Span $connectionSpan): bool
    {
        if (! $this->needsClosing($connectionSpan)) {
            return false;
        }

        $connectionSpan->end_year = $connectionSpan->start_year;
        $connectionSpan->end_month = $connectionSpan->start_month;
        $connectionSpan->end_day = $connectionSpan->start_day;
        $connectionSpan->end_precision = $connectionSpan->inferPrecisionLevel(
            $connectionSpan->end_year,
            $connectionSpan->end_month,
            $connectionSpan->end_day
        );

        return true;
    }
}

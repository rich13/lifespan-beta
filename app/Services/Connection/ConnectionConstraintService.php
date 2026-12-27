<?php

namespace App\Services\Connection;

use App\Models\Connection;
use App\Models\Span;
use App\Services\Temporal\TemporalRange;
use App\Services\Temporal\TemporalService;
use App\Services\Temporal\PrecisionValidator;

class ConnectionConstraintService
{
    public function __construct(
        private readonly TemporalService $temporalService,
        private readonly PrecisionValidator $precisionValidator
    ) {}

    /**
     * Validate a connection against its temporal constraint
     */
    public function validateConstraint(
        Connection $connection,
        string $constraintType
    ): ConnectionConstraintResult {
        if (!in_array($constraintType, ['single', 'non_overlapping', 'timeless'])) {
            throw new \InvalidArgumentException("Unknown constraint type: {$constraintType}");
        }

        return match($constraintType) {
            'single' => $this->validateSingleConstraint($connection),
            'non_overlapping' => $this->validateNonOverlappingConstraint($connection),
            'timeless' => $this->validateTimelessConstraint($connection),
            default => throw new \InvalidArgumentException("Unknown constraint type: {$constraintType}")
        };
    }

    /**
     * Validate single constraint - only one connection of this type is allowed between
     * the same (parent, child) pair. Used for types like family, created, etc.
     */
    private function validateSingleConstraint(
        Connection $connection
    ): ConnectionConstraintResult {
        $query = Connection::where('parent_id', $connection->parent_id)
            ->where('child_id', $connection->child_id)
            ->where('type_id', $connection->type_id);

        if ($connection->id !== null) {
            $query->where('id', '!=', $connection->id);
        }

        if ($query->exists()) {
            return ConnectionConstraintResult::failure(
                'Only one connection of this type is allowed between these spans'
            );
        }

        return ConnectionConstraintResult::success();
    }

    /**
     * Validate that the connection doesn't overlap with existing connections
     */
    private function validateNonOverlappingConstraint(
        Connection $connection
    ): ConnectionConstraintResult {
        $existingConnections = Connection::where([
            'parent_id' => $connection->parent_id,
            'child_id' => $connection->child_id,
            'type_id' => $connection->type_id,
        ])
        ->where('id', '!=', $connection->id)
        ->get();

        if ($existingConnections->isEmpty()) {
            return ConnectionConstraintResult::success();
        }

        // Ensure connectionSpan is loaded
        if (!$connection->relationLoaded('connectionSpan')) {
            $connection->load('connectionSpan');
        }
        
        // Skip temporal validation for placeholder connections or connections with no dates
        $connectionSpan = $connection->connectionSpan;
        if (!$connectionSpan) {
            // If connection span doesn't exist, allow it (shouldn't happen, but be defensive)
            return ConnectionConstraintResult::success();
        }
        
        if ($connectionSpan->state === 'placeholder' || 
            ($connectionSpan->start_year === null && $connectionSpan->end_year === null)) {
            return ConnectionConstraintResult::success();
        }

        $newRange = TemporalRange::fromSpan($connectionSpan);

        foreach ($existingConnections as $existing) {
            // Ensure existing connectionSpan is loaded
            if (!$existing->relationLoaded('connectionSpan')) {
                $existing->load('connectionSpan');
            }
            
            $existingSpan = $existing->connectionSpan;
            if (!$existingSpan) {
                continue;
            }
            
            // Skip temporal validation for existing placeholder connections
            if ($existingSpan->state === 'placeholder' || 
                ($existingSpan->start_year === null && $existingSpan->end_year === null)) {
                continue;
            }

            $existingRange = TemporalRange::fromSpan($existingSpan);
            
            if ($this->temporalService->overlaps($newRange, $existingRange)) {
                // Check if they're just adjacent
                if ($this->temporalService->areAdjacent($connectionSpan, $existingSpan)) {
                    continue;
                }
                return ConnectionConstraintResult::failure('Connection dates overlap with an existing connection');
            }
        }

        return ConnectionConstraintResult::success();
    }

    /**
     * Whether these dates overlap another part-of period between the same organisations.
     *
     * YAML imports store the connection span as a placeholder, and the shared database
     * check skips placeholders. A missing timeless flag also makes that check skip
     * every other connection type. Part-of still rejects a second period over the
     * same dates, including those placeholders. Touching periods (one ends as the
     * next begins) are allowed, so an organisation can leave and later rejoin.
     *
     * @param  array<string, int|null>  $dates
     */
    public function partOfPeriodConflicts(
        string $parentId,
        string $childId,
        array $dates,
        ?string $ignoreConnectionId = null
    ): bool {
        if (! isset($dates['start_year'])) {
            return false;
        }

        try {
            $candidate = TemporalRange::fromSpan(new Span([
                'start_year' => $dates['start_year'],
                'start_month' => $dates['start_month'] ?? null,
                'start_day' => $dates['start_day'] ?? null,
                'end_year' => $dates['end_year'] ?? null,
                'end_month' => $dates['end_month'] ?? null,
                'end_day' => $dates['end_day'] ?? null,
            ]));
        } catch (\InvalidArgumentException) {
            return false;
        }

        $query = Connection::where('parent_id', $parentId)
            ->where('child_id', $childId)
            ->where('type_id', 'part_of');

        if ($ignoreConnectionId !== null) {
            $query->where('id', '!=', $ignoreConnectionId);
        }

        foreach ($query->with('connectionSpan')->get() as $existing) {
            $span = $existing->connectionSpan;
            if (! $span || $span->start_year === null) {
                continue;
            }

            try {
                $existingRange = TemporalRange::fromSpan($span);
            } catch (\InvalidArgumentException) {
                continue;
            }

            $overlaps = $candidate->overlaps($existingRange);
            if ($candidate->isOpenEnded() && $existingRange->isOpenEnded()) {
                $overlaps = true;
            }

            if ($overlaps && ! $candidate->isAdjacent($existingRange)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate timeless constraint - multiple connections of same type between same spans are allowed.
     * Timeless connections have no temporal overlap to check.
     */
    private function validateTimelessConstraint(
        Connection $connection
    ): ConnectionConstraintResult {
        return ConnectionConstraintResult::success();
    }
}
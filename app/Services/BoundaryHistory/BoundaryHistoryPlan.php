<?php

namespace App\Services\BoundaryHistory;

use App\Models\Span;

interface BoundaryHistoryPlan
{
    public function appliesTo(Span $place): bool;

    /**
     * Versions that have a direct outline. Dates are inclusive.
     *
     * @return list<array<string, mixed>>
     */
    public function snapshots(): array;

    /**
     * Versions with no outline. These are reported and not stored.
     *
     * @return list<array{start: ?string, end: ?string, reason: string}>
     */
    public function gaps(): array;

    /**
     * @return list<string>
     */
    public function notes(): array;
}

<?php

namespace App\Services\BoundaryHistory;

use App\Models\Span;
use InvalidArgumentException;

class BoundaryHistoryCatalogue
{
    public function __construct(private HertfordshireBoundaryHistory $hertfordshire) {}

    public function forPlace(Span $place): BoundaryHistoryPlan
    {
        if ($this->hertfordshire->appliesTo($place)) {
            return $this->hertfordshire;
        }

        throw new InvalidArgumentException('No boundary history is prepared for this place. This import is only for the modern county of Hertfordshire (Wikidata Q3410) in England.');
    }
}

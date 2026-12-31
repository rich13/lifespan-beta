<?php

namespace App\Services;

use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Collection;

class CelestialPlacePageService
{
    /**
     * Journeys that travelled to this body, and the crew on those journeys.
     *
     * @return array{
     *     visits: Collection<int, array{journey: Span, crew: Collection<int, Span>}>,
     *     crew: Collection<int, array{person: Span, journeys: Collection<int, Span>}>
     * }
     */
    public function present(Span $place, ?User $user = null): array
    {
        $user = $user ?? auth()->user();
        $visits = $this->visits($place, $user);

        return [
            'visits' => $visits,
            'crew' => $this->crewFromVisits($visits),
        ];
    }

    /**
     * @return Collection<int, array{journey: Span, crew: Collection<int, Span>}>
     */
    private function visits(Span $place, ?User $user): Collection
    {
        $journeys = $place->connectionsAsObjectWithAccess($user)
            ->where('type_id', 'travel')
            ->with('parent')
            ->get()
            ->map(fn ($connection) => $connection->parent)
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'journey')
            ->unique('id')
            ->sortBy(fn (Span $journey) => $this->journeySortKey($journey))
            ->values();

        return $journeys->map(function (Span $journey) use ($user) {
            $crew = $journey->connectionsAsObjectWithAccess($user)
                ->where('type_id', 'participation')
                ->with('parent')
                ->get()
                ->map(fn ($connection) => $connection->parent)
                ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
                ->unique('id')
                ->sortBy(fn (Span $person) => mb_strtolower((string) $person->name))
                ->values();

            return [
                'journey' => $journey,
                'crew' => $crew,
            ];
        })->values();
    }

    /**
     * @param  Collection<int, array{journey: Span, crew: Collection<int, Span>}>  $visits
     * @return Collection<int, array{person: Span, journeys: Collection<int, Span>}>
     */
    private function crewFromVisits(Collection $visits): Collection
    {
        $crew = [];

        foreach ($visits as $visit) {
            foreach ($visit['crew'] as $person) {
                if (! isset($crew[$person->id])) {
                    $crew[$person->id] = [
                        'person' => $person,
                        'journeys' => collect(),
                    ];
                }

                $crew[$person->id]['journeys']->push($visit['journey']);
            }
        }

        return collect($crew)
            ->sortBy(fn (array $member) => mb_strtolower((string) $member['person']->name))
            ->values();
    }

    private function journeySortKey(Span $journey): string
    {
        return sprintf(
            '%08d-%02d-%02d-%s',
            $journey->start_year ?? PHP_INT_MAX,
            $journey->start_month ?? 0,
            $journey->start_day ?? 0,
            $journey->name ?? ''
        );
    }
}

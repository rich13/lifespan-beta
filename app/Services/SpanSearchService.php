<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use App\Support\ViewerCloseness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Span lookup for autocomplete and the nav search panel.
 *
 * Basic mode keeps the existing name match and connection-count order.
 * Advanced mode also matches descriptions and ranks closer name matches first.
 * Among equally close name matches, spans nearer the signed-in user rank first.
 * After a strong name match, advanced mode can add spans linked by created or membership,
 * and photos that feature a matched span.
 * A plus joins advanced terms and keeps only the spans every term can reach,
 * including spans linked by any connection.
 */
class SpanSearchService
{
    public const MODE_BASIC = 'basic';

    public const MODE_ADVANCED = 'advanced';

    /** @var list<string> */
    private const CONNECTION_MATCH_TYPES = ['created', 'membership'];

    /** @var list<string> */
    private const ACCESS_LEVELS = ['public', 'shared', 'private'];

    /**
     * @return Collection<int, Span>
     */
    public function search(Request $request, ?User $user, int $limit): Collection
    {
        $query = $request->get('q');
        $mode = $request->get('mode') === self::MODE_ADVANCED
            ? self::MODE_ADVANCED
            : self::MODE_BASIC;

        if ($mode === self::MODE_ADVANCED && is_string($query)) {
            $terms = $this->overlapTerms($query);
            if (count($terms) > 1) {
                return $this->searchOverlap($request, $user, $terms, $limit);
            }
            if (count($terms) === 1) {
                $query = $terms[0];
            } elseif (str_contains($query, '+')) {
                return collect();
            }
        }

        $spans = $this->baseQuery($request, $user);

        if ($query) {
            if ($mode === self::MODE_ADVANCED) {
                $this->applyAdvancedMatch($spans, (string) $query);
            } else {
                $spans->where('name', 'ilike', '%'.$query.'%');
            }
        }

        if ($mode === self::MODE_ADVANCED && $query) {
            $this->applyAdvancedOrder($spans, (string) $query, ViewerCloseness::ranks($user));
        } else {
            $this->applyConnectionCountOrder($spans);
        }

        $matches = $spans->with('type')
            ->limit($limit)
            ->get();

        if ($mode === self::MODE_ADVANCED && $query) {
            $matches = $this->appendConnectionMatches($matches, $request, $user, (string) $query, $limit);

            return $this->appendFeaturedPhotos($matches, $request, $user, (string) $query, $limit);
        }

        return $matches;
    }

    /**
     * @return array{match_field: string|null, match_snippet: string|null}
     */
    public function explain(Span $span, string $query): array
    {
        if ($span->getAttribute('search_explained')) {
            return [
                'match_field' => $span->getAttribute('search_match_field'),
                'match_snippet' => $span->getAttribute('search_match_snippet'),
            ];
        }

        if ($query !== '' && $this->contains((string) $span->name, $query)) {
            return [
                'match_field' => 'name',
                'match_snippet' => null,
            ];
        }

        $description = is_string($span->description) ? $span->description : '';
        if ($query !== '' && $description !== '' && $this->contains($description, $query)) {
            return [
                'match_field' => 'description',
                'match_snippet' => $this->snippet($description, $query),
            ];
        }

        if ($span->getAttribute('search_match_field') === 'connection') {
            return [
                'match_field' => 'connection',
                'match_snippet' => $span->getAttribute('search_match_snippet'),
            ];
        }

        return [
            'match_field' => null,
            'match_snippet' => null,
        ];
    }

    /**
     * @return list<string>
     */
    private function overlapTerms(string $query): array
    {
        if (! str_contains($query, '+')) {
            $term = trim($query);

            return $term === '' ? [] : [$term];
        }

        return array_values(array_filter(
            array_map('trim', explode('+', $query)),
            fn (string $term) => $term !== ''
        ));
    }

    /**
     * @param  list<string>  $terms
     * @return Collection<int, Span>
     */
    private function searchOverlap(Request $request, ?User $user, array $terms, int $limit): Collection
    {
        $reachableByTerm = [];
        foreach ($terms as $term) {
            $reachableByTerm[] = $this->reachableForTerm($request, $user, $term);
        }

        $overlapIds = array_keys($reachableByTerm[0]);
        foreach (array_slice($reachableByTerm, 1) as $reachable) {
            $overlapIds = array_values(array_intersect($overlapIds, array_keys($reachable)));
        }

        if ($overlapIds === []) {
            return collect();
        }

        $spans = $this->baseQuery($request, $user)->with('type');
        ViewerCloseness::whereAnyId($spans, 'id', $overlapIds);
        $this->applyConnectionCountOrder($spans);
        $spans->orderBy('name');

        $closeness = ViewerCloseness::ranks($user);
        $ranked = $spans->get()
            ->sortBy(function (Span $span) use ($reachableByTerm, $closeness) {
                $worstRank = 0;
                $weak = 0;
                foreach ($reachableByTerm as $reachable) {
                    $rank = $reachable[$span->id]['rank'];
                    $worstRank = max($worstRank, $rank);
                    if ($rank === 3 || $rank === 4) {
                        $weak = 1;
                    }
                }

                return [$weak, $worstRank, $closeness[$span->id] ?? 3];
            })
            ->values()
            ->take($limit);

        foreach ($ranked as $span) {
            $this->explainOverlap($span, $terms, $reachableByTerm);
        }

        return $ranked;
    }

    /**
     * @return array<string, array{rank: int, field: string, snippet: string|null}>
     */
    private function reachableForTerm(Request $request, ?User $user, string $term): array
    {
        $direct = $this->baseQuery($request, $user);
        $this->applyAdvancedMatch($direct, $term);
        $this->applyAdvancedOrder($direct, $term, ViewerCloseness::ranks($user));

        $reachable = [];
        $sources = collect();
        foreach ($direct->get() as $span) {
            $reachable[$span->id] = $this->directReach($span, $term);
            if ($this->isStrongNameMatch($span, $term)) {
                $sources->push($span);
            }
        }

        if ($sources->isEmpty()) {
            return $reachable;
        }

        $sourceIds = $sources->pluck('id')->all();
        $sourceNames = $sources->mapWithKeys(fn (Span $span) => [$span->id => (string) $span->name]);
        $sourceRanks = [];
        foreach ($sources->values() as $index => $source) {
            $sourceRanks[$source->id] = $index;
        }

        $connections = Connection::query()
            ->without('connectionSpan')
            ->where(function (Builder $match) use ($sourceIds) {
                ViewerCloseness::whereAnyId($match, 'parent_id', $sourceIds);
                ViewerCloseness::whereAnyId($match, 'child_id', $sourceIds, 'or');
            })
            ->get(['parent_id', 'child_id', 'type_id']);

        $candidates = [];
        foreach ($connections as $connection) {
            if (in_array($connection->parent_id, $sourceIds, true)
                && ! isset($reachable[$connection->child_id])) {
                $this->rememberOverlapCandidate(
                    $candidates,
                    $connection->child_id,
                    $connection->parent_id,
                    $connection->type_id,
                    false,
                    $sourceRanks
                );
            }

            if (in_array($connection->child_id, $sourceIds, true)
                && ! isset($reachable[$connection->parent_id])) {
                $this->rememberOverlapCandidate(
                    $candidates,
                    $connection->parent_id,
                    $connection->child_id,
                    $connection->type_id,
                    true,
                    $sourceRanks
                );
            }
        }

        if ($candidates === []) {
            return $reachable;
        }

        $relatedQuery = $this->baseQuery($request, $user);
        ViewerCloseness::whereAnyId($relatedQuery, 'id', array_keys($candidates));
        $related = $relatedQuery->get();

        $types = ConnectionType::query()
            ->whereIn('type', $connections->pluck('type_id')->unique()->all())
            ->get()
            ->keyBy('type');

        foreach ($related as $span) {
            $candidate = $candidates[$span->id];
            $type = $types->get($candidate['type_id']);
            $predicate = $candidate['result_is_parent']
                ? ($type?->forward_predicate ?? $candidate['type_id'])
                : ($type?->inverse_predicate ?? $candidate['type_id']);

            $reachable[$span->id] = [
                'rank' => 5,
                'field' => 'connection',
                'snippet' => trim($predicate.' '.$sourceNames[$candidate['source_id']]),
            ];
        }

        return $reachable;
    }

    /**
     * @return array{rank: int, field: string, snippet: string|null}
     */
    private function directReach(Span $span, string $term): array
    {
        $name = (string) $span->name;
        if (mb_strtolower($name) === mb_strtolower($term)) {
            return ['rank' => 1, 'field' => 'name', 'snippet' => null];
        }
        if ($this->isStrongNameMatch($span, $term)) {
            return ['rank' => 2, 'field' => 'name', 'snippet' => null];
        }
        if ($this->contains($name, $term)) {
            return ['rank' => 3, 'field' => 'name', 'snippet' => null];
        }

        $description = is_string($span->description) ? $span->description : '';

        return [
            'rank' => 4,
            'field' => 'description',
            'snippet' => $this->snippet($description, $term),
        ];
    }

    /**
     * @param  list<string>  $terms
     * @param  list<array<string, array{rank: int, field: string, snippet: string|null}>>  $reachableByTerm
     */
    private function explainOverlap(Span $span, array $terms, array $reachableByTerm): void
    {
        $snippets = [];
        $field = 'name';

        foreach ($terms as $index => $term) {
            $reach = $reachableByTerm[$index][$span->id];
            if ($reach['field'] === 'name') {
                continue;
            }

            $field = $reach['field'] === 'connection' || $field === 'connection'
                ? 'connection'
                : 'description';
            if (is_string($reach['snippet']) && $reach['snippet'] !== '') {
                $snippets[] = $reach['snippet'];
            }
        }

        $span->setAttribute('search_explained', true);
        $span->setAttribute('search_match_field', $snippets === [] ? 'name' : $field);
        $span->setAttribute(
            'search_match_snippet',
            $snippets === [] ? null : implode(' · ', array_values(array_unique($snippets)))
        );
    }

    private function baseQuery(Request $request, ?User $user): Builder
    {
        $spans = Span::query()->whereNot('type_id', 'connection');
        $spans->viewableBy($user);

        $type = $request->get('type');
        if ($type) {
            $spans->where('type_id', $type);
        }

        $types = $request->get('types');
        if ($types) {
            $spans->whereIn('type_id', explode(',', $types));
        }

        $this->applyStateFilter($spans, $request);
        $this->applyAccessFilter($spans, $request);

        return $spans;
    }

    /**
     * @param  Collection<int, Span>  $direct
     * @return Collection<int, Span>
     */
    private function appendConnectionMatches(
        Collection $direct,
        Request $request,
        ?User $user,
        string $query,
        int $limit
    ): Collection {
        $remaining = $limit - $direct->count();
        if ($remaining <= 0) {
            return $direct;
        }

        $sources = $direct
            ->filter(fn (Span $span) => $this->isStrongNameMatch($span, $query))
            ->values();
        if ($sources->isEmpty()) {
            return $direct;
        }

        $sourceIds = $sources->pluck('id')->all();
        $existingIds = $direct->pluck('id')->all();
        $sourceNames = $sources->mapWithKeys(fn (Span $span) => [$span->id => (string) $span->name]);
        $sourceRanks = [];
        foreach ($sources as $index => $source) {
            $sourceRanks[$source->id] = $index;
        }

        $connections = Connection::query()
            ->without('connectionSpan')
            ->whereIn('type_id', self::CONNECTION_MATCH_TYPES)
            ->where(function (Builder $match) use ($sourceIds) {
                $match->whereIn('parent_id', $sourceIds)
                    ->orWhereIn('child_id', $sourceIds);
            })
            ->get(['parent_id', 'child_id', 'type_id']);

        $candidates = [];
        foreach ($connections as $connection) {
            if (in_array($connection->parent_id, $sourceIds, true)
                && ! in_array($connection->child_id, $existingIds, true)) {
                $this->rememberConnectionCandidate(
                    $candidates,
                    $connection->child_id,
                    $connection->parent_id,
                    $connection->type_id,
                    false,
                    $sourceRanks
                );
            }

            if (in_array($connection->child_id, $sourceIds, true)
                && ! in_array($connection->parent_id, $existingIds, true)) {
                $this->rememberConnectionCandidate(
                    $candidates,
                    $connection->parent_id,
                    $connection->child_id,
                    $connection->type_id,
                    true,
                    $sourceRanks
                );
            }
        }

        if ($candidates === []) {
            return $direct;
        }

        $related = $this->baseQuery($request, $user)
            ->whereIn('id', array_keys($candidates))
            ->with('type');
        $this->applyConnectionCountOrder($related);
        $related->orderBy('name');

        $types = ConnectionType::query()
            ->whereIn('type', self::CONNECTION_MATCH_TYPES)
            ->get()
            ->keyBy('type');

        $ordered = $related->get()
            ->sortBy(function (Span $span) use ($candidates) {
                return $candidates[$span->id]['source_rank'];
            })
            ->values()
            ->take($remaining);

        foreach ($ordered as $span) {
            $candidate = $candidates[$span->id];
            $type = $types->get($candidate['type_id']);
            $predicate = $candidate['result_is_parent']
                ? ($type?->forward_predicate ?? $candidate['type_id'])
                : ($type?->inverse_predicate ?? $candidate['type_id']);

            $span->setAttribute('search_match_field', 'connection');
            $span->setAttribute(
                'search_match_snippet',
                trim($predicate.' '.$sourceNames[$candidate['source_id']])
            );
        }

        return $direct->concat($ordered)->values();
    }

    /**
     * Prefer a features link when a span is reached through more than one connection.
     *
     * @param  array<string, array{source_id: string, source_rank: int, type_id: string, result_is_parent: bool}>  $candidates
     * @param  array<string, int>  $sourceRanks
     */
    private function rememberOverlapCandidate(
        array &$candidates,
        string $relatedId,
        string $sourceId,
        string $typeId,
        bool $resultIsParent,
        array $sourceRanks
    ): void {
        $sourceRank = $sourceRanks[$sourceId] ?? PHP_INT_MAX;
        if (isset($candidates[$relatedId])) {
            $existing = $candidates[$relatedId];
            $existingFeatures = $existing['type_id'] === 'features';
            $candidateFeatures = $typeId === 'features';
            if ($existingFeatures && ! $candidateFeatures) {
                return;
            }
            if ($existingFeatures === $candidateFeatures && $existing['source_rank'] <= $sourceRank) {
                return;
            }
        }

        $candidates[$relatedId] = [
            'source_id' => $sourceId,
            'source_rank' => $sourceRank,
            'type_id' => $typeId,
            'result_is_parent' => $resultIsParent,
        ];
    }

    /**
     * @param  array<string, array{source_id: string, source_rank: int, type_id: string, result_is_parent: bool}>  $candidates
     * @param  array<string, int>  $sourceRanks
     */
    private function rememberConnectionCandidate(
        array &$candidates,
        string $relatedId,
        string $sourceId,
        string $typeId,
        bool $resultIsParent,
        array $sourceRanks
    ): void {
        $sourceRank = $sourceRanks[$sourceId] ?? PHP_INT_MAX;
        if (isset($candidates[$relatedId]) && $candidates[$relatedId]['source_rank'] <= $sourceRank) {
            return;
        }

        $candidates[$relatedId] = [
            'source_id' => $sourceId,
            'source_rank' => $sourceRank,
            'type_id' => $typeId,
            'result_is_parent' => $resultIsParent,
        ];
    }

    /**
     * Photos often have a generic name, so a span match can miss the photo that shows it.
     *
     * @param  Collection<int, Span>  $direct
     * @return Collection<int, Span>
     */
    private function appendFeaturedPhotos(
        Collection $direct,
        Request $request,
        ?User $user,
        string $query,
        int $limit
    ): Collection {
        $sources = $direct
            ->filter(fn (Span $span) => $this->isPhotoSubject($span) && $this->isStrongNameMatch($span, $query))
            ->values();
        if ($sources->isEmpty()) {
            return $direct;
        }

        $sourceIds = $sources->pluck('id')->all();
        $existingIds = $direct->pluck('id')->all();
        $sourceNames = $sources->mapWithKeys(fn (Span $span) => [$span->id => (string) $span->name]);
        $sourceRanks = [];
        foreach ($sources as $index => $source) {
            $sourceRanks[$source->id] = $index;
        }

        $connections = Connection::query()
            ->without('connectionSpan')
            ->where('type_id', 'features')
            ->whereIn('child_id', $sourceIds)
            ->get(['parent_id', 'child_id', 'type_id']);

        $candidates = [];
        foreach ($connections as $connection) {
            if (in_array($connection->parent_id, $existingIds, true)) {
                continue;
            }

            $this->rememberConnectionCandidate(
                $candidates,
                $connection->parent_id,
                $connection->child_id,
                $connection->type_id,
                true,
                $sourceRanks
            );
        }

        if ($candidates === []) {
            return $direct;
        }

        $photos = $this->baseQuery($request, $user)
            ->whereIn('id', array_keys($candidates))
            ->where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'photo')
            ->with('type');
        $this->applyConnectionCountOrder($photos);
        $photos->orderBy('name');

        $features = ConnectionType::query()->where('type', 'features')->first();
        $predicate = $features?->forward_predicate ?? 'features';

        $orderedPhotos = $photos->get()
            ->sortBy(function (Span $span) use ($candidates) {
                return $candidates[$span->id]['source_rank'];
            })
            ->values();

        $results = $direct;
        while ($results->count() + min($orderedPhotos->count(), $limit) > $limit) {
            $dropIndex = $this->lastDescriptionMatchIndex($results, $query);
            if ($dropIndex === null) {
                break;
            }
            $results = $results->forget($dropIndex)->values();
        }

        $remaining = $limit - $results->count();
        if ($remaining <= 0) {
            return $results;
        }

        $ordered = $orderedPhotos->take($remaining);

        foreach ($ordered as $span) {
            $candidate = $candidates[$span->id];
            $span->setAttribute('search_match_field', 'connection');
            $span->setAttribute(
                'search_match_snippet',
                trim($predicate.' '.$sourceNames[$candidate['source_id']])
            );
        }

        return $results->concat($ordered)->values();
    }

    /**
     * @param  Collection<int, Span>  $results
     */
    private function lastDescriptionMatchIndex(Collection $results, string $query): ?int
    {
        for ($index = $results->count() - 1; $index >= 0; $index--) {
            $span = $results[$index];
            if ($span->getAttribute('search_match_field') === 'connection') {
                continue;
            }
            if (! $this->contains((string) $span->name, $query)) {
                return $index;
            }
        }

        return null;
    }

    private function isPhotoSubject(Span $span): bool
    {
        return ! ($span->type_id === 'thing' && $span->subtype === 'photo');
    }

    private function isStrongNameMatch(Span $span, string $query): bool
    {
        return $query !== '' && mb_stripos((string) $span->name, $query) === 0;
    }

    private function applyStateFilter(Builder $spans, Request $request): void
    {
        if (! $request->has('states')) {
            return;
        }

        $requestedStates = $request->get('states');
        $stateList = is_array($requestedStates)
            ? $requestedStates
            : explode(',', (string) $requestedStates);
        $states = array_values(array_intersect(
            array_map('trim', $stateList),
            ['placeholder', 'draft', 'complete']
        ));

        if ($states === []) {
            $spans->whereRaw('1 = 0');

            return;
        }

        $spans->whereIn('state', $states);
    }

    private function applyAccessFilter(Builder $spans, Request $request): void
    {
        if (! $request->has('access')) {
            return;
        }

        $requestedAccess = $request->get('access');
        $accessList = is_array($requestedAccess)
            ? $requestedAccess
            : explode(',', (string) $requestedAccess);
        $accessLevels = array_values(array_intersect(
            array_map('trim', $accessList),
            self::ACCESS_LEVELS
        ));

        if ($accessLevels === []) {
            $spans->whereRaw('1 = 0');

            return;
        }

        $spans->whereIn('access_level', $accessLevels);
    }

    private function applyAdvancedMatch(Builder $spans, string $query): void
    {
        $contains = '%'.$this->escapeLike($query).'%';

        $spans->where(function (Builder $match) use ($contains) {
            $match->where('name', 'ilike', $contains)
                ->orWhere('description', 'ilike', $contains);
        });
    }

    /**
     * @param  array<string, int>  $closeness
     */
    private function applyAdvancedOrder(Builder $spans, string $query, array $closeness = []): void
    {
        $escaped = $this->escapeLike($query);
        $contains = '%'.$escaped.'%';
        $prefix = $escaped.'%';

        $spans->orderByRaw(
            'CASE
                WHEN lower(name) = lower(?) THEN 1
                WHEN name ILIKE ? THEN 2
                WHEN name ILIKE ? THEN 3
                WHEN description ILIKE ? THEN 4
                ELSE 5
            END',
            [$query, $prefix, $contains, $contains]
        );

        ViewerCloseness::orderBy($spans, 'id', $closeness);
        $this->applyConnectionCountOrder($spans);
        $spans->orderBy('name');
    }

    private function applyConnectionCountOrder(Builder $spans): void
    {
        $spans->orderByRaw(
            '(SELECT COUNT(*) FROM connections WHERE connections.parent_id = spans.id) + '.
            '(SELECT COUNT(*) FROM connections WHERE connections.child_id = spans.id) DESC'
        );
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function contains(string $haystack, string $needle): bool
    {
        return mb_stripos($haystack, $needle) !== false;
    }

    private function snippet(string $text, string $query): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        $position = mb_stripos($text, $query);
        if ($position === false) {
            return mb_substr($text, 0, 140);
        }

        $start = max(0, $position - 40);
        if ($start > 0) {
            $space = mb_strpos($text, ' ', $start);
            if ($space !== false && $space < $position) {
                $start = $space + 1;
            }
        }

        $snippet = mb_substr($text, $start, 140);
        $hasMore = ($start + mb_strlen($snippet)) < mb_strlen($text);
        if ($hasMore) {
            $lastSpace = mb_strrpos($snippet, ' ');
            if ($lastSpace !== false && $lastSpace > 0) {
                $snippet = mb_substr($snippet, 0, $lastSpace);
            }
        }

        if ($start > 0) {
            $snippet = '…'.$snippet;
        }
        if ($hasMore) {
            $snippet .= '…';
        }

        return $snippet;
    }
}

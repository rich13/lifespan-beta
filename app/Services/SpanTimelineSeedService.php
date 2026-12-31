<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Support\PrecomputedSpanConnections;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Build the Konva timeline's current-span payloads from a connections dump
 * so the span page does not re-query subject/object/during connections on first hit.
 */
class SpanTimelineSeedService
{
    /**
     * @param  Collection<int, Connection>|null  $duringRows  During connections already loaded for connection-spans in the dump
     * @return array{span: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, subject_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, object_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, during_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, band_suggestions: list<array{id: string, name: string}>}
     */
    public function seed(Span $span, PrecomputedSpanConnections $connections, ?Collection $duringRows = null): array
    {
        $duringRows ??= $this->duringConnectionsForSpans($this->connectionSpanIds($connections));
        $spanPayload = [
            'id' => $span->id,
            'name' => $span->name,
            'type_id' => $span->type_id,
            'start_year' => $span->start_year,
            'start_month' => $span->start_month,
            'start_day' => $span->start_day,
            'end_year' => $span->end_year,
            'end_month' => $span->end_month,
            'end_day' => $span->end_day,
        ];

        $subjectConnections = $connections->parentByType
            ->flatten()
            ->filter(fn ($connection) => $connection instanceof Connection && $connection->type_id !== 'during')
            ->map(fn ($connection) => $this->mapSubjectConnection($connection))
            ->filter()
            ->sortBy('start_year')
            ->values();

        $objectConnections = $connections->childByType
            ->flatten()
            ->filter(fn ($connection) => $connection instanceof Connection && $connection->type_id !== 'during')
            ->map(fn ($connection) => $this->mapObjectConnection($connection))
            ->filter()
            ->sortBy('start_year')
            ->values();

        $duringConnections = $connections->getChildByType('during')
            ->map(fn ($connection) => $this->mapObjectConnection($connection))
            ->filter()
            ->sortBy('start_year')
            ->values();

        $nestedBySpanId = $this->nestedDuringByConnectionSpanId($duringRows);

        $timelineConnections = $subjectConnections->map(function (array $row) use ($nestedBySpanId) {
            $connectionSpanId = $row['connection_span_id'] ?? null;
            unset($row['connection_span_id']);
            $row['nested_connections'] = $connectionSpanId
                ? ($nestedBySpanId[$connectionSpanId] ?? [])
                : [];

            return $row;
        })->concat($this->filmAppearances($connections))
            ->sortBy('start_year')
            ->values()
            ->all();

        $subjectWithoutNested = $subjectConnections->map(function (array $row) {
            unset($row['connection_span_id']);

            return $row;
        })->all();

        return [
            'span' => [
                'span' => $spanPayload,
                'connections' => $timelineConnections,
            ],
            'subject_connections' => [
                'span' => $spanPayload,
                'connections' => $subjectWithoutNested,
            ],
            'object_connections' => [
                'span' => $spanPayload,
                'connections' => $objectConnections->all(),
            ],
            'during_connections' => [
                'span' => $spanPayload,
                'connections' => $duringConnections->all(),
            ],
            'band_suggestions' => $this->bandSuggestions($connections),
        ];
    }

    /**
     * Bands this span was a member of, including memberships with no start year.
     *
     * @return list<array{id: string, name: string}>
     */
    private function bandSuggestions(PrecomputedSpanConnections $connections): array
    {
        $suggestions = [];
        $seen = [];

        foreach ($connections->getParentByType('membership') as $connection) {
            if (! $connection instanceof Connection) {
                continue;
            }

            $band = $connection->child;
            if (! $band || $band->type_id !== 'band' || isset($seen[$band->id])) {
                continue;
            }

            $seen[$band->id] = true;
            $suggestions[] = [
                'id' => (string) $band->id,
                'name' => $band->name,
            ];
        }

        usort($suggestions, fn (array $left, array $right) => strcasecmp($left['name'], $right['name']));

        return $suggestions;
    }

    /**
     * Connection-span ids already present on a dump, used to batch-load during/phase rows.
     *
     * @return list<string>
     */
    public function connectionSpanIds(PrecomputedSpanConnections $connections): array
    {
        return $connections->parentByType->flatten()
            ->merge($connections->childByType->flatten())
            ->map(fn ($connection) => $connection->connection_span_id ?? $connection->connectionSpan?->id)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * During connections that touch the given span ids (as parent or child).
     *
     * @param  list<string>  $spanIds
     * @return Collection<int, Connection>
     */
    public function duringConnectionsForSpans(array $spanIds): Collection
    {
        $query = $this->duringConnectionsQuery($spanIds);

        return $query ? $query->get() : collect();
    }

    /**
     * @param  list<string>  $spanIds
     */
    public function duringConnectionsQuery(array $spanIds): ?Builder
    {
        $spanIds = array_values(array_filter(array_unique($spanIds)));
        if ($spanIds === []) {
            return null;
        }

        return Connection::where('type_id', 'during')
            ->where(function ($query) use ($spanIds) {
                $query->whereIn('parent_id', $spanIds)->orWhereIn('child_id', $spanIds);
            })
            ->with(['parent', 'child', 'connectionSpan', 'type']);
    }

    /**
     * Nested during rows that hang off connection-spans (child_id).
     *
     * @param  list<string>  $connectionSpanIds
     */
    public function nestedDuringQueryForConnectionSpans(array $connectionSpanIds): ?Builder
    {
        $connectionSpanIds = array_values(array_filter(array_unique($connectionSpanIds)));
        if ($connectionSpanIds === []) {
            return null;
        }

        return Connection::where('type_id', 'during')
            ->whereIn('child_id', $connectionSpanIds)
            ->whereHas('connectionSpan', fn ($query) => $query->whereNotNull('start_year'))
            ->with(['parent', 'child', 'connectionSpan', 'type']);
    }

    /**
     * Light eager-loads for timeline bars. Card dumps still use dumpEagerLoads().
     *
     * @return list<string>
     */
    public function timelineEagerLoads(): array
    {
        return [
            'child',
            'parent',
            'type',
            'connectionSpan',
            'connectionSpan.type',
        ];
    }

    /**
     * Load a span’s connections dump and build a timeline seed (no as-of filter).
     *
     * @return array{span: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, subject_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, object_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, during_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, band_suggestions: list<array{id: string, name: string}>}
     */
    public function dumpAndSeed(Span $span): array
    {
        $with = PrecomputedSpanConnections::dumpEagerLoads();
        $connections = new PrecomputedSpanConnections(
            $span->connectionsAsSubjectWithAccess()->with($with)->get(),
            $span->connectionsAsObjectWithAccess()->with($with)->get(),
        );
        $duringRows = $this->duringConnectionsForSpans($this->connectionSpanIds($connections));

        return $this->seed($span, $connections, $duringRows);
    }

    /**
     * Timeline seeds for several already-authorised spans, with one connections
     * dump and one nested-during load for the whole set.
     *
     * @param  iterable<int, Span>  $spans
     * @return array<string, array{span: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, subject_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, object_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, during_connections: array{span: array<string, mixed>, connections: array<int, array<string, mixed>>}, band_suggestions: list<array{id: string, name: string}>}>
     */
    public function seedsForSpans(iterable $spans): array
    {
        $spans = collect($spans)->filter()->unique('id')->keyBy('id');
        if ($spans->isEmpty()) {
            return [];
        }

        $spanIds = $spans->keys()->all();
        $user = Auth::user();
        $with = $this->timelineEagerLoads();

        $parentConnections = $this->constrainRelatedSpanAccess(
            $this->constrainToTimelineConnections(
                Connection::whereIn('parent_id', $spanIds)->with($with)
            ),
            'child',
            $user
        )->get()->groupBy('parent_id');

        $childConnections = $this->constrainRelatedSpanAccess(
            $this->constrainToTimelineConnections(
                Connection::whereIn('child_id', $spanIds)->with($with)
            ),
            'parent',
            $user
        )->get()->groupBy('child_id');

        $dumps = [];
        $connectionSpanIds = [];
        foreach ($spans as $spanId => $span) {
            $dump = new PrecomputedSpanConnections(
                $parentConnections->get($spanId, collect()),
                $childConnections->get($spanId, collect()),
            );
            $dumps[$spanId] = $dump;
            $connectionSpanIds = array_merge($connectionSpanIds, $this->connectionSpanIds($dump));
        }

        $nestedQuery = $this->nestedDuringQueryForConnectionSpans($connectionSpanIds);
        $duringRows = collect();
        if ($nestedQuery !== null) {
            $this->constrainNestedDuringToAccessibleParents($nestedQuery, $user);
            $duringRows = $nestedQuery->get();
        }

        $seeds = [];
        foreach ($spans as $spanId => $span) {
            $seeds[$spanId] = $this->seed($span, $dumps[$spanId], $duringRows);
        }

        return $seeds;
    }

    /**
     * JSON shape used by POST /api/spans/batch-timeline.
     *
     * @param  iterable<int, Span>  $spans
     * @return array<string, array{span: array<string, mixed>, connections: array<int, array<string, mixed>>, during_connections: array<int, array<string, mixed>>}>
     */
    public function batchPayloads(iterable $spans): array
    {
        $payloads = [];
        foreach ($this->seedsForSpans($spans) as $spanId => $seed) {
            $payloads[$spanId] = [
                'span' => $seed['span']['span'],
                'connections' => $seed['span']['connections'],
                'during_connections' => $seed['during_connections']['connections'],
            ];
        }

        return $payloads;
    }

    /**
     * Timeline seed for the viewer’s personal span, when the You swimlane is eligible.
     *
     * @return array<string, mixed>|null
     */
    public function personalSeedForViewer(Span $viewedSpan, ?Span $personalSpan): ?array
    {
        if (! $personalSpan || $personalSpan->id === $viewedSpan->id) {
            return null;
        }

        $userId = Auth::id() ?? 'guest';

        return Cache::remember(
            'personal_timeline_seed_'.$userId.'_'.$personalSpan->id,
            300,
            fn () => $this->seedsForSpans([$personalSpan])[$personalSpan->id] ?? null
        );
    }

    /**
     * Current-span plus You seeds in one dump, for pages that embed both
     * without the card eager-loads.
     *
     * @return array{timelineSeed: array<string, mixed>|null, personalTimelineSeed: array<string, mixed>|null}
     */
    public function seedsForSpanAndViewer(Span $span, ?Span $personalSpan): array
    {
        $spans = collect([$span]);
        if ($personalSpan && $personalSpan->id !== $span->id) {
            $spans->push($personalSpan);
        }

        $seeds = $this->seedsForSpans($spans);

        return [
            'timelineSeed' => $seeds[$span->id] ?? null,
            'personalTimelineSeed' => ($personalSpan && $personalSpan->id !== $span->id)
                ? ($seeds[$personalSpan->id] ?? null)
                : null,
        ];
    }

    /**
     * Nested during rows keyed by the connection-span they hang off (child_id).
     *
     * @param  Collection<int, Connection>  $duringRows
     * @return array<string, list<array<string, mixed>>>
     */
    public function nestedDuringByConnectionSpanId(Collection $duringRows): array
    {
        $grouped = [];
        foreach ($duringRows as $connection) {
            if ($connection->type_id !== 'during' || ! $connection->child_id) {
                continue;
            }
            $mapped = $this->mapObjectConnection($connection);
            if ($mapped === null) {
                continue;
            }
            $mapped['is_nested'] = true;
            $mapped['parent_connection_id'] = $connection->parent_id;
            $grouped[$connection->child_id][] = $mapped;
        }

        return $grouped;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapSubjectConnection(Connection $connection): ?array
    {
        $connectionSpan = $connection->connectionSpan;
        $target = $connection->child;
        $dates = $this->timelineDatesForConnection($connection);
        if (! $connectionSpan || $dates === null || ! $target) {
            return null;
        }

        if ($this->shouldOmitCreatedSetOrPhoto($connection->type_id, $target)) {
            return null;
        }

        return [
            'id' => $connection->id,
            'type_id' => $connection->type_id,
            'type_name' => $connection->type->forward_predicate ?? $connection->type_id,
            'target_name' => $target->name,
            'target_id' => $target->id,
            'target_type' => $target->type_id,
            'target_metadata' => $target->metadata ?? [],
            'target_accessible' => true,
            'start_year' => $dates['start_year'],
            'start_month' => $dates['start_month'],
            'start_day' => $dates['start_day'],
            'end_year' => $dates['end_year'],
            'end_month' => $dates['end_month'],
            'end_day' => $dates['end_day'],
            'metadata' => $connection->metadata ?? [],
            'connection_span_id' => $connectionSpan->id,
            ...$this->unfinishedStayFields($connection),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapObjectConnection(Connection $connection): ?array
    {
        $connectionSpan = $connection->connectionSpan;
        $target = $connection->parent;
        $dates = $this->timelineDatesForConnection($connection);
        if (! $connectionSpan || $dates === null || ! $target) {
            return null;
        }

        return [
            'id' => $connection->id,
            'type_id' => $connection->type_id,
            'type_name' => $connection->type->inverse_predicate ?? $connection->type_id,
            'target_name' => $target->name,
            'target_id' => $target->id,
            'target_type' => $target->type_id,
            'target_metadata' => $target->metadata ?? [],
            'start_year' => $dates['start_year'],
            'start_month' => $dates['start_month'],
            'start_day' => $dates['start_day'],
            'end_year' => $dates['end_year'],
            'end_month' => $dates['end_month'],
            'end_day' => $dates['end_day'],
            'metadata' => $connection->metadata ?? [],
            ...$this->unfinishedStayFields($connection),
        ];
    }

    /**
     * @return array{unfinished?: true, known_year?: int, known_month?: int, known_day?: int}
     */
    private function unfinishedStayFields(Connection $connection): array
    {
        $window = $connection->echolocationTimelineWindow();
        if (! $window) {
            return [];
        }

        return [
            'unfinished' => true,
            'known_year' => $window['known']->year,
            'known_month' => $window['known']->month,
            'known_day' => $window['known']->day,
        ];
    }

    /**
     * Timeline connections usually need their own start year. Ended and started
     * links can inherit the event's dates when the connection span is undated.
     */
    private function constrainToTimelineConnections(Builder $query): Builder
    {
        return $query
            ->whereNotNull('connection_span_id')
            ->where(function ($query) {
                $query->whereHas('connectionSpan', fn ($connectionSpan) => $connectionSpan->whereNotNull('start_year'))
                    ->orWhere(function ($eventDated) {
                        $eventDated->whereIn('type_id', ['ended', 'started'])
                            ->whereHas('parent', fn ($parent) => $parent->whereNotNull('start_year'));
                    })
                    ->orWhere(function ($unfinishedStay) {
                        $unfinishedStay->where('type_id', 'residence')
                            ->whereHas('connectionSpan', function ($connectionSpan) {
                                $connectionSpan->whereNull('start_year')
                                    ->whereNotNull('metadata->echolocation');
                            });
                    });
            });
    }

    /**
     * @return array{start_year: mixed, start_month: mixed, start_day: mixed, end_year: mixed, end_month: mixed, end_day: mixed}|null
     */
    private function timelineDatesForConnection(Connection $connection): ?array
    {
        $connectionSpan = $connection->connectionSpan;
        if ($connectionSpan && $connectionSpan->start_year !== null) {
            return [
                'start_year' => $connectionSpan->start_year,
                'start_month' => $connectionSpan->start_month,
                'start_day' => $connectionSpan->start_day,
                'end_year' => $connectionSpan->end_year,
                'end_month' => $connectionSpan->end_month,
                'end_day' => $connectionSpan->end_day,
            ];
        }

        $window = $connection->echolocationTimelineWindow();
        if ($window) {
            return [
                'start_year' => $window['from']->year,
                'start_month' => $window['from']->month,
                'start_day' => $window['from']->day,
                'end_year' => $window['to']->year,
                'end_month' => $window['to']->month,
                'end_day' => $window['to']->day,
            ];
        }

        if (! in_array($connection->type_id, ['ended', 'started'], true)) {
            return null;
        }

        $event = $connection->parent;
        if (! $event || $event->start_year === null) {
            return null;
        }

        return [
            'start_year' => $event->start_year,
            'start_month' => $event->start_month,
            'start_day' => $event->start_day,
            'end_year' => $event->end_year,
            'end_month' => $event->end_month,
            'end_day' => $event->end_day,
        ];
    }

    /**
     * Same target-span visibility as connectionsAsSubjectWithAccess / ObjectWithAccess.
     */
    private function constrainRelatedSpanAccess(Builder $query, string $relation, ?User $user): Builder
    {
        if ($user && $user->is_admin) {
            return $query;
        }

        if (! $user) {
            return $query->whereHas($relation, function ($related) {
                $related->where('access_level', 'public');
            });
        }

        return $query->whereHas($relation, function ($related) use ($user) {
            $related->where(function ($subQuery) use ($user) {
                $subQuery->where('access_level', 'public')
                    ->orWhere('owner_id', $user->id)
                    ->orWhereHas('spanPermissions', function ($permQuery) use ($user) {
                        $permQuery->where('user_id', $user->id)
                            ->whereIn('permission_type', ['view', 'edit']);
                    })
                    ->orWhereHas('spanPermissions', function ($permQuery) use ($user) {
                        $permQuery->whereNotNull('group_id')
                            ->whereIn('permission_type', ['view', 'edit'])
                            ->whereHas('group', function ($groupQuery) use ($user) {
                                $groupQuery->whereHas('users', function ($userQuery) use ($user) {
                                    $userQuery->where('user_id', $user->id);
                                });
                            });
                    });
            });
        });
    }

    /**
     * Nested during parents must be visible to the viewer.
     */
    public function constrainNestedDuringToAccessibleParents(Builder $query, ?User $user): void
    {
        if (! $user) {
            $query->whereHas('parent', function ($parentQuery) {
                $parentQuery->where('access_level', 'public');
            });

            return;
        }

        if ($user->is_admin) {
            return;
        }

        $query->whereHas('parent', function ($parentQuery) use ($user) {
            $parentQuery->where(function ($subQuery) use ($user) {
                $subQuery->where('access_level', 'public')
                    ->orWhere('owner_id', $user->id)
                    ->orWhereHas('spanPermissions', function ($permQuery) use ($user) {
                        $permQuery->where('user_id', $user->id)
                            ->whereIn('permission_type', ['view', 'edit']);
                    })
                    ->orWhereHas('spanPermissions', function ($permQuery) use ($user) {
                        $permQuery->whereNotNull('group_id')
                            ->whereIn('permission_type', ['view', 'edit'])
                            ->whereHas('group', function ($groupQuery) use ($user) {
                                $groupQuery->whereHas('users', function ($userQuery) use ($user) {
                                    $userQuery->where('user_id', $user->id);
                                });
                            });
                    });
            });
        });
    }

    /**
     * Films this span appears in. The features connection is often undated, so the
     * film's own release date is used, the same way a created work uses its date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function filmAppearances(PrecomputedSpanConnections $connections): Collection
    {
        return $connections->getChildByType('features')
            ->filter(fn ($connection) => $connection instanceof Connection)
            ->map(fn (Connection $connection) => $this->mapFilmAppearance($connection))
            ->filter()
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function mapFilmAppearance(Connection $connection): ?array
    {
        $film = $connection->parent;
        if (! $film || $film->type_id !== 'thing' || ($film->metadata['subtype'] ?? null) !== 'film') {
            return null;
        }

        $connectionSpan = $connection->connectionSpan;
        $datedConnection = $connectionSpan && $connectionSpan->start_year !== null;
        $year = $datedConnection ? $connectionSpan->start_year : $film->start_year;
        if ($year === null) {
            return null;
        }

        $month = $datedConnection ? $connectionSpan->start_month : $film->start_month;
        $day = $datedConnection ? $connectionSpan->start_day : $film->start_day;

        return [
            'id' => $connection->id,
            'type_id' => 'features',
            'type_name' => 'appeared in',
            'target_name' => $film->name,
            'target_id' => $film->id,
            'target_type' => $film->type_id,
            'target_metadata' => $film->metadata ?? [],
            'target_accessible' => true,
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'end_year' => $year,
            'end_month' => $month,
            'end_day' => $day,
            'metadata' => $connection->metadata ?? [],
            'nested_connections' => [],
        ];
    }

    private function shouldOmitCreatedSetOrPhoto(string $typeId, Span $target): bool
    {
        if ($typeId !== 'created') {
            return false;
        }

        if ($target->type_id === 'set') {
            return true;
        }

        $subtype = $target->metadata['subtype'] ?? null;

        return $target->type_id === 'thing' && in_array($subtype, ['photo', 'set'], true);
    }
}

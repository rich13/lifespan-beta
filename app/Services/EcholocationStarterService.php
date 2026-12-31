<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\LengthAwarePaginator as Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EcholocationStarterService
{
    public const LIFE_RELATIONS = ['education', 'employment', 'membership', 'has_role', 'participation', 'residence'];

    private ?Collection $candidateCache = null;

    public function __construct(private EcholocationService $echolocation)
    {
    }

    public function collection(?User $owner = null): Span
    {
        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', config('echolocation.starter_collection'))
            ->first();

        if ($collection) {
            return $collection;
        }

        $owner ??= $this->systemOwner();

        return Span::create([
            'name' => config('echolocation.starter_collection'),
            'type_id' => 'collection',
            'description' => 'Moments used to bounce into a life that has only a birth date.',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);
    }

    /**
     * @param  array{q?: string, kind?: string, status?: string, page?: int}  $filters
     */
    public function paginatedCandidates(array $filters = [], int $perPage = 50): LengthAwarePaginator
    {
        $candidates = $this->filteredCandidates($filters);
        $page = max(1, (int) ($filters['page'] ?? 1));

        return new Paginator(
            $candidates->forPage($page, $perPage)->values(),
            $candidates->count(),
            $perPage,
            $page,
            [
                'path' => Paginator::resolveCurrentPath(),
                'query' => request()->query(),
            ]
        );
    }

    /**
     * @param  array{q?: string, kind?: string, status?: string}  $filters
     * @return array{candidates: int, selected: int, matching: int}
     */
    public function counts(array $filters = []): array
    {
        $all = $this->candidates();
        $matching = $this->filteredCandidates($filters, $all);
        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', config('echolocation.starter_collection'))
            ->first();

        return [
            'candidates' => $all->count(),
            'selected' => $collection
                ? Connection::query()->where('parent_id', $collection->id)->where('type_id', 'contains')->count()
                : 0,
            'matching' => $matching->count(),
        ];
    }

    /**
     * @param  list<string>  $keys
     */
    public function addKeys(array $keys, User $owner): int
    {
        $collection = $this->collection($owner);
        $added = 0;

        $selected = $this->selectedConnections($collection);

        foreach (collect($keys)->filter()->unique() as $key) {
            $candidate = $this->candidateForKey((string) $key, $selected);
            if ($candidate && $this->addCandidate($collection, $candidate, $owner)) {
                $added++;
            }
        }

        $collection->clearCollectionContentsCaches();
        $this->candidateCache = null;

        return $added;
    }

    /**
     * @param  list<string>  $keys
     */
    public function removeKeys(array $keys): int
    {
        $collection = $this->collection();
        $removed = 0;
        $selected = $this->selectedConnections($collection);

        foreach ($keys as $key) {
            $parsed = $this->parseKey($key);
            if (! $parsed) {
                continue;
            }

            $connection = $selected[$parsed['span_id'].'|'.$parsed['edge']] ?? null;
            if ($connection && $collection->removeContainsConnection($connection)) {
                $removed++;
            }
        }

        $collection->clearCollectionContentsCaches();
        $this->candidateCache = null;

        return $removed;
    }

    public function addCandidate(Span $collection, array $candidate, User $owner): bool
    {
        $edge = $candidate['edge'];
        $kind = $candidate['kind'];
        $item = Span::query()->find($candidate['span_id']);
        if (! $item) {
            return false;
        }

        $exists = Connection::query()
            ->where('parent_id', $collection->id)
            ->where('child_id', $item->id)
            ->where('type_id', 'contains')
            ->with('connectionSpan')
            ->get()
            ->contains(function (Connection $connection) use ($edge) {
                $stored = $connection->connectionSpan?->metadata['echolocation_edge'] ?? 'start';

                return $stored === $edge;
            });

        if ($exists) {
            return false;
        }

        $connectionSpan = Span::create([
            'name' => $collection->name.' contains '.$item->name,
            'type_id' => 'connection',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
            'metadata' => [
                'timeless' => true,
                'echolocation_edge' => $edge,
                'echolocation_kind' => $kind,
            ],
        ]);

        Connection::create([
            'parent_id' => $collection->id,
            'child_id' => $item->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return true;
    }

    public function makeKey(string $spanId, string $edge, string $kind): string
    {
        return $spanId.':'.$edge.':'.$kind;
    }

    /**
     * @return array{span_id: string, edge: string, kind: string}|null
     */
    public function parseKey(string $key): ?array
    {
        $parts = explode(':', $key);
        if (count($parts) !== 3) {
            return null;
        }

        [$spanId, $edge, $kind] = $parts;
        if (! Str::isUuid($spanId) || ! in_array($edge, ['start', 'end'], true) || ! in_array($kind, ['same_date', 'same_age'], true)) {
            return null;
        }

        return [
            'span_id' => $spanId,
            'edge' => $edge,
            'kind' => $kind,
        ];
    }

    private function candidates(): Collection
    {
        if ($this->candidateCache) {
            return $this->candidateCache;
        }

        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', config('echolocation.starter_collection'))
            ->first();
        $selected = $collection ? $this->selectedConnections($collection) : [];

        return $this->candidateCache = $this->sameDateCandidates($selected)
            ->merge($this->createdCandidates($selected))
            ->merge($this->lifeCandidates($selected))
            ->sortBy([
                ['year', 'desc'],
                ['label', 'asc'],
            ])
            ->values();
    }

    /**
     * @param  array{q?: string, kind?: string, status?: string}  $filters
     */
    private function filteredCandidates(array $filters, ?Collection $candidates = null): Collection
    {
        $candidates ??= $this->candidates();
        $query = trim((string) ($filters['q'] ?? ''));
        $kind = (string) ($filters['kind'] ?? '');
        $status = (string) ($filters['status'] ?? '');

        return $candidates
            ->when($query !== '', function (Collection $items) use ($query) {
                $needle = mb_strtolower($query);

                return $items->filter(function (array $candidate) use ($needle) {
                    return str_contains(mb_strtolower($candidate['label']), $needle)
                        || str_contains(mb_strtolower($candidate['sentence']), $needle)
                        || str_contains(mb_strtolower((string) ($candidate['person_name'] ?? '')), $needle);
                });
            })
            ->when(in_array($kind, ['same_date', 'same_age', 'life'], true), function (Collection $items) use ($kind) {
                return $items->where('group', $kind);
            })
            ->when($status === 'selected', fn (Collection $items) => $items->where('in_collection', true))
            ->when($status === 'available', fn (Collection $items) => $items->where('in_collection', false))
            ->values();
    }

    /**
     * @param  array<string, Connection>  $selected
     */
    private function candidateForKey(string $key, array $selected): ?array
    {
        $parsed = $this->parseKey($key);
        if (! $parsed) {
            return null;
        }

        $span = Span::query()->find($parsed['span_id']);
        if (! $span || $span->access_level !== 'public') {
            return null;
        }

        if ($parsed['kind'] === 'same_date') {
            if (! in_array($span->type_id, ['event', 'thing'], true)) {
                return null;
            }
            if ($span->type_id === 'thing' && in_array($span->metadata['subtype'] ?? null, ['photo', 'set'], true)) {
                return null;
            }

            $moment = $this->echolocation->momentFromSpan($span, 'start', 'same_date');
            if (! $moment) {
                return null;
            }

            return $this->candidateFromMoment($moment, $span, 'start', 'same_date', 'same_date', $selected);
        }

        if ($span->type_id !== 'connection') {
            return null;
        }

        $connection = Connection::query()
            ->where('connection_span_id', $span->id)
            ->with(['parent', 'child', 'connectionSpan'])
            ->first();
        if (! $connection || $connection->parent?->access_level !== 'public' || $connection->child?->access_level !== 'public') {
            return null;
        }

        $moment = $this->echolocation->momentFromConnection($connection, $parsed['edge'], 'same_age');
        if (! $moment) {
            return null;
        }

        $group = $connection->type_id === 'created' ? 'same_age' : 'life';

        return $this->candidateFromMoment($moment, $span, $parsed['edge'], 'same_age', $group, $selected);
    }

    /**
     * @param  array<string, Connection>  $selected
     */
    private function sameDateCandidates(array $selected): Collection
    {
        return Span::query()
            ->where('access_level', 'public')
            ->whereNotNull('start_year')
            ->whereNotNull('start_month')
            ->whereNotNull('start_day')
            ->where(function ($query) {
                $query->where('type_id', 'event')
                    ->orWhere(function ($thing) {
                        $thing->where('type_id', 'thing')
                            ->where(function ($subtype) {
                                $subtype->whereNull('metadata->subtype')
                                    ->orWhereNotIn('metadata->subtype', ['photo', 'set']);
                            });
                    });
            })
            ->orderBy('name')
            ->get()
            ->map(function (Span $span) use ($selected) {
                $moment = $this->echolocation->momentFromSpan($span, 'start', 'same_date');
                if (! $moment) {
                    return null;
                }

                return $this->candidateFromMoment($moment, $span, 'start', 'same_date', 'same_date', $selected);
            })
            ->filter()
            ->values();
    }

    /**
     * @param  array<string, Connection>  $selected
     */
    private function createdCandidates(array $selected): Collection
    {
        return Connection::query()
            ->where('type_id', 'created')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'person')
                    ->where('access_level', 'public')
                    ->whereNotNull('start_year')
                    ->whereNotNull('start_month')
                    ->whereNotNull('start_day');
            })
            ->whereHas('child', fn ($query) => $query->where('access_level', 'public'))
            ->whereHas('connectionSpan', fn ($query) => $query->where('access_level', 'public'))
            ->with(['parent', 'child', 'connectionSpan'])
            ->get()
            ->map(function (Connection $connection) use ($selected) {
                $span = $connection->connectionSpan;
                if (! $span) {
                    return null;
                }

                $moment = $this->echolocation->momentFromConnection($connection, 'start', 'same_age');
                if (! $moment) {
                    return null;
                }

                return $this->candidateFromMoment($moment, $span, 'start', 'same_age', 'same_age', $selected);
            })
            ->filter()
            ->values();
    }

    /**
     * @param  array<string, Connection>  $selected
     */
    private function lifeCandidates(array $selected): Collection
    {
        return Connection::query()
            ->whereIn('type_id', self::LIFE_RELATIONS)
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'person')
                    ->where('access_level', 'public')
                    ->whereNotNull('start_year')
                    ->whereNotNull('start_month')
                    ->whereNotNull('start_day');
            })
            ->whereHas('child', fn ($query) => $query->where('access_level', 'public'))
            ->whereHas('connectionSpan', fn ($query) => $query->where('access_level', 'public'))
            ->with(['parent', 'child', 'connectionSpan'])
            ->get()
            ->flatMap(function (Connection $connection) use ($selected) {
                $span = $connection->connectionSpan;
                if (! $span) {
                    return [];
                }

                $candidates = [];
                foreach (['start', 'end'] as $edge) {
                    $moment = $this->echolocation->momentFromConnection($connection, $edge, 'same_age');
                    if (! $moment) {
                        continue;
                    }

                    $candidates[] = $this->candidateFromMoment($moment, $span, $edge, 'same_age', 'life', $selected);
                }

                return $candidates;
            })
            ->values();
    }

    /**
     * @param  array<string, Connection>  $selected
     */
    private function candidateFromMoment(array $moment, Span $span, string $edge, string $kind, string $group, array $selected): array
    {
        $connection = $selected[$span->id.'|'.$edge] ?? null;

        return [
            'key' => $this->makeKey($span->id, $edge, $kind),
            'span_id' => $span->id,
            'edge' => $edge,
            'kind' => $kind,
            'group' => $group,
            'label' => $moment['label'],
            'sentence' => $moment['sentence'],
            'person_name' => $moment['person_name'] ?? null,
            'year' => $moment['year'] ?? null,
            'date_label' => $moment['window_from'] === ($moment['window_to'] ?? null)
                ? ($moment['window_from'] ?? '')
                : (($moment['window_from'] ?? '').' to '.($moment['window_to'] ?? '')),
            'in_collection' => $connection !== null,
            'connection_id' => $connection?->id,
        ];
    }

    /**
     * @return array<string, Connection>
     */
    private function selectedConnections(Span $collection): array
    {
        $selected = [];

        Connection::query()
            ->where('parent_id', $collection->id)
            ->where('type_id', 'contains')
            ->with('connectionSpan')
            ->get()
            ->each(function (Connection $connection) use (&$selected) {
                $edge = $connection->connectionSpan?->metadata['echolocation_edge'] ?? 'start';
                $selected[$connection->child_id.'|'.$edge] = $connection;
            });

        return $selected;
    }

    private function systemOwner(): User
    {
        return User::firstOrCreate(
            ['email' => 'system@lifespan.app'],
            [
                'password' => bcrypt(Str::random(32)),
                'is_admin' => true,
                'email_verified_at' => now(),
            ]
        );
    }
}

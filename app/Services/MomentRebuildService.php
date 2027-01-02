<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Moment;
use App\Models\MomentRebuild;
use App\Models\Span;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class MomentRebuildService
{
    public static bool $rebuilding = false;

    /**
     * Bump when stored moments gain a new kind of event, so deploy rebuilds stale rows.
     */
    public const VERSION = 2;

    /**
     * Rebuild moments for every person who has a start date, and for groups that created works.
     */
    public function rebuildAll(): int
    {
        $count = 0;

        Span::query()
            ->where('type_id', 'person')
            ->whereNotNull('start_min')
            ->orderBy('id')
            ->chunkById(100, function (Collection $people) use (&$count) {
                foreach ($people as $person) {
                    $this->rebuildPerson($person);
                    $count++;
                }
            });

        $this->groupsToRebuild()
            ->each(function (Span $group) use (&$count) {
                $this->rebuildGroup($group);
                $count++;
            });

        return $count;
    }

    /**
     * Rebuild subjects whose stored moments are missing or from an older version.
     */
    public function rebuildMissing(): int
    {
        if (! Schema::hasTable('moments') || ! Schema::hasTable('moment_rebuilds')) {
            return 0;
        }

        $count = 0;
        $staleIds = $this->staleRebuildIds();

        Span::query()
            ->where('type_id', 'person')
            ->whereNotNull('start_min')
            ->where(function ($query) use ($staleIds) {
                $query->whereNotIn('id', MomentRebuild::query()->select('subject_id'))
                    ->orWhereIn('id', $staleIds);
            })
            ->orderBy('id')
            ->chunkById(100, function (Collection $people) use (&$count) {
                foreach ($people as $person) {
                    $this->rebuildPerson($person);
                    $count++;
                }
            });

        $this->groupsToRebuild()
            ->filter(function (Span $group) use ($staleIds) {
                return $staleIds->contains($group->id)
                    || ! MomentRebuild::query()->where('subject_id', $group->id)->exists();
            })
            ->each(function (Span $group) use (&$count) {
                $this->rebuildGroup($group);
                $count++;
            });

        return $count;
    }

    /**
     * Rebuild any of these people who have not been rebuilt yet.
     *
     * @param  Collection<int, Span>|Collection<string, Span>  $people
     */
    public function ensurePeople(Collection $people): void
    {
        $ids = $people
            ->filter(fn ($person) => $person instanceof Span && $person->type_id === 'person')
            ->pluck('id')
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return;
        }

        $rebuilt = MomentRebuild::query()
            ->whereIn('subject_id', $ids)
            ->pluck('subject_id');

        $missing = $ids->diff($rebuilt);
        if ($missing->isEmpty()) {
            return;
        }

        Span::query()
            ->whereIn('id', $missing)
            ->get()
            ->each(fn (Span $person) => $this->rebuildPerson($person));
    }

    /**
     * Rebuild one person whose moments are missing or from an older version.
     *
     * ensurePeople only fills gaps, because Echo pages pass it many people at
     * once and refreshing them all would be too slow for a page request.
     */
    public function ensurePerson(Span $person): void
    {
        if ($person->type_id !== 'person' || $this->isCurrent($person)) {
            return;
        }

        $this->rebuildPerson($person);
    }

    public function ensureGroup(Span $group): void
    {
        if (! in_array($group->type_id, ['band', 'organisation'], true) || $this->isCurrent($group)) {
            return;
        }

        $this->rebuildGroup($group);
    }

    private function isCurrent(Span $subject): bool
    {
        return MomentRebuild::query()
            ->where('subject_id', $subject->id)
            ->where('version', '>=', self::VERSION)
            ->exists();
    }

    public function rebuildPerson(Span $person): void
    {
        if ($person->type_id !== 'person' || ! Schema::hasTable('moments')) {
            return;
        }

        $person = $person->fresh() ?? $person;
        if (! $person->start_min) {
            Moment::query()->where('subject_id', $person->id)->delete();
            MomentRebuild::query()->where('subject_id', $person->id)->delete();

            return;
        }

        $wasRebuilding = self::$rebuilding;
        self::$rebuilding = true;

        try {
            $events = app(EchoService::class)->liveEventsFor(collect([$person->id => $person]));
            $rows = $this->rowsFor($person, $events);

            $this->storeRows($person, $rows);
        } finally {
            self::$rebuilding = $wasRebuilding;
        }
    }

    public function rebuildGroup(Span $group): void
    {
        if (! in_array($group->type_id, ['band', 'organisation'], true) || ! Schema::hasTable('moments')) {
            return;
        }

        $group = $group->fresh() ?? $group;
        $wasRebuilding = self::$rebuilding;
        self::$rebuilding = true;

        try {
            $rows = $this->rowsFor($group, $this->groupCreatedEvents($group));
            $this->storeRows($group, $rows);
        } finally {
            self::$rebuilding = $wasRebuilding;
        }
    }

    public function rebuildAffectedBySpan(Span $span): void
    {
        if (self::$rebuilding || Connection::$skipCacheClearingDuringImport) {
            return;
        }

        $this->peopleAffectedBySpan($span)
            ->each(fn (Span $person) => $this->rebuildPerson($person));

        $this->groupsAffectedBySpan($span)
            ->each(fn (Span $group) => $this->rebuildGroup($group));
    }

    public function rebuildAffectedByConnection(Connection $connection): void
    {
        if (self::$rebuilding || Connection::$skipCacheClearingDuringImport) {
            return;
        }

        $this->peopleAffectedByConnection($connection)
            ->each(fn (Span $person) => $this->rebuildPerson($person));

        $this->groupsAffectedByConnection($connection)
            ->each(fn (Span $group) => $this->rebuildGroup($group));
    }

    /**
     * @return Collection<int, Span>
     */
    public function peopleAffectedBySpan(Span $span): Collection
    {
        $people = collect();

        if ($span->type_id === 'person') {
            $people->push($span);
            $people = $people->merge($this->familyParentsOf($span));
            $people = $people->merge($this->siblingsOf($span));
            $people = $people->merge($this->bandMembersForPerson($span));
        }

        if ($span->type_id === 'connection') {
            $connection = Connection::query()->where('connection_span_id', $span->id)->first();
            if ($connection) {
                $people = $people->merge($this->peopleAffectedByConnection($connection));
            }
        }

        $people = $people->merge($this->connectedPeople($span));

        if (in_array($span->type_id, ['band', 'organisation'], true)) {
            $people = $people->merge($this->membersOf($span));
        }

        return $people
            ->filter(fn ($person) => $person instanceof Span && $person->type_id === 'person')
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    public function peopleAffectedByConnection(Connection $connection): Collection
    {
        $connection->loadMissing(['parent', 'child']);
        $people = collect([$connection->parent, $connection->child]);

        foreach ([$connection->parent, $connection->child] as $related) {
            if (! $related instanceof Span) {
                continue;
            }
            if ($related->type_id === 'person') {
                $people = $people->merge($this->familyParentsOf($related));
                $people = $people->merge($this->siblingsOf($related));
            }
            if (in_array($related->type_id, ['band', 'organisation'], true)) {
                $people = $people->merge($this->membersOf($related));
            }
            if ($related->type_id === 'thing') {
                $people = $people->merge($this->connectedPeople($related));
            }
        }

        return $people
            ->filter(fn ($person) => $person instanceof Span && $person->type_id === 'person')
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    public function groupsAffectedBySpan(Span $span): Collection
    {
        $groups = collect();

        if (in_array($span->type_id, ['band', 'organisation'], true)) {
            $groups->push($span);
        }

        if ($span->type_id === 'thing') {
            $groups = $groups->merge($this->creatorGroupsOf($span));
        }

        if ($span->type_id === 'connection') {
            $connection = Connection::query()->where('connection_span_id', $span->id)->first();
            if ($connection) {
                $groups = $groups->merge($this->groupsAffectedByConnection($connection));
            }
        }

        return $groups
            ->filter(fn ($group) => $group instanceof Span && in_array($group->type_id, ['band', 'organisation'], true))
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    public function groupsAffectedByConnection(Connection $connection): Collection
    {
        $connection->loadMissing(['parent', 'child']);
        $groups = collect();

        foreach ([$connection->parent, $connection->child] as $related) {
            if ($related instanceof Span && in_array($related->type_id, ['band', 'organisation'], true)) {
                $groups->push($related);
            }
        }

        if ($connection->type_id === 'created' && $connection->child) {
            $groups = $groups->merge($this->creatorGroupsOf($connection->child));
        }

        return $groups
            ->filter(fn ($group) => $group instanceof Span && in_array($group->type_id, ['band', 'organisation'], true))
            ->unique('id')
            ->values();
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function storeRows(Span $subject, array $rows): void
    {
        DB::transaction(function () use ($subject, $rows) {
            Moment::query()->where('subject_id', $subject->id)->delete();
            foreach (array_chunk($rows, 100) as $chunk) {
                Moment::query()->insert($chunk);
            }
            MomentRebuild::query()->updateOrInsert(
                ['subject_id' => $subject->id],
                ['rebuilt_at' => now(), 'version' => self::VERSION]
            );
        });
    }

    /**
     * @return Collection<int, string>
     */
    private function staleRebuildIds(): Collection
    {
        if (! Schema::hasColumn('moment_rebuilds', 'version')) {
            return MomentRebuild::query()->pluck('subject_id');
        }

        return MomentRebuild::query()
            ->where('version', '<', self::VERSION)
            ->pluck('subject_id');
    }

    /**
     * @return Collection<int, Span>
     */
    private function groupsToRebuild(): Collection
    {
        $creatorIds = Connection::query()
            ->where('type_id', 'created')
            ->whereHas('parent', function ($query) {
                $query->whereIn('type_id', ['band', 'organisation']);
            })
            ->pluck('parent_id');

        $rebuiltGroupIds = MomentRebuild::query()
            ->whereIn('subject_id', Span::query()->whereIn('type_id', ['band', 'organisation'])->select('id'))
            ->pluck('subject_id');

        $ids = $creatorIds->merge($rebuiltGroupIds)->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        return Span::query()
            ->whereIn('id', $ids)
            ->whereIn('type_id', ['band', 'organisation'])
            ->orderBy('id')
            ->get();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function groupCreatedEvents(Span $group): Collection
    {
        return Connection::query()
            ->where('parent_id', $group->id)
            ->where('type_id', 'created')
            ->with(['child', 'connectionSpan'])
            ->get()
            ->map(function (Connection $connection) use ($group) {
                $work = $connection->child;
                $subtype = $work?->metadata['subtype'] ?? null;
                if (! $work || $work->type_id !== 'thing' || ! in_array($subtype, EchoService::WORK_SUBTYPES, true)) {
                    return null;
                }
                if (! $work->start_min || ! $work->start_max) {
                    return null;
                }

                return [
                    'person_id' => $group->id,
                    'relation' => 'band_created',
                    'edge' => 'start',
                    'event_span' => $work,
                    'other_span' => $group,
                    'phrase_span' => $work,
                    'via_span' => $group,
                    'connection_id' => $connection->id,
                    'connection_span' => $connection->connectionSpan,
                    'd_min' => $work->start_min,
                    'd_max' => $work->start_max,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    private function creatorGroupsOf(Span $work): Collection
    {
        return Connection::query()
            ->where('type_id', 'created')
            ->where('child_id', $work->id)
            ->with('parent')
            ->get()
            ->pluck('parent')
            ->filter(fn ($parent) => $parent instanceof Span && in_array($parent->type_id, ['band', 'organisation'], true))
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function rowsFor(Span $person, Collection $events): array
    {
        $now = now();
        $rows = $events->map(function (array $event) use ($person, $now) {
            $dMin = $this->dateString($event['d_min'] ?? null);
            $dMax = $this->dateString($event['d_max'] ?? null);
            if (! $dMin || ! $dMax) {
                return null;
            }

            $eventSpan = $event['event_span'] ?? null;
            $otherSpan = $event['other_span'] ?? null;
            $phraseSpan = $event['phrase_span'] ?? null;
            $viaSpan = $event['via_span'] ?? null;
            $connectionSpan = $event['connection_span'] ?? null;
            [$ageDays, $ageMargin] = $this->ageFor($person, $dMin, $dMax);

            return [
                'id' => (string) Str::uuid(),
                'fingerprint' => $this->fingerprint($event),
                'subject_id' => $person->id,
                'relation' => $event['relation'],
                'edge' => $event['edge'],
                'event_span_id' => $eventSpan?->id,
                'other_span_id' => $otherSpan?->id,
                'phrase_span_id' => $phraseSpan?->id,
                'via_span_id' => $viaSpan?->id,
                'connection_id' => $event['connection_id'] ?? null,
                'connection_span_id' => $connectionSpan?->id,
                'd_min' => $dMin,
                'd_max' => $dMax,
                'age_days' => $ageDays,
                'age_margin' => $ageMargin,
                'is_public' => $this->eventIsPublic($person, $eventSpan, $otherSpan, $viaSpan, $connectionSpan),
                'is_first' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        })->filter()->values();

        $firstKeys = $rows
            ->groupBy(fn (array $row) => $row['relation'].'|'.$row['edge'])
            ->map(fn (Collection $group) => $group->sortBy('d_min')->first()['fingerprint']);

        return $rows->map(function (array $row) use ($firstKeys) {
            $row['is_first'] = $firstKeys->contains($row['fingerprint']);

            return $row;
        })->all();
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function fingerprint(array $event): string
    {
        return sha1(implode('|', [
            $event['person_id'],
            $event['relation'],
            $event['edge'],
            $event['event_span']?->id ?? '',
            $event['other_span']?->id ?? '',
            $event['via_span']?->id ?? '',
            $event['connection_id'] ?? '',
        ]));
    }

    /**
     * @return array{0: int|null, 1: int|null}
     */
    private function ageFor(Span $person, string $dMin, string $dMax): array
    {
        $startMin = $this->dateString($person->start_min);
        $startMax = $this->dateString($person->start_max);
        if (! $startMin || ! $startMax) {
            return [null, null];
        }

        $youngest = Carbon::parse($startMax)->diffInDays(Carbon::parse($dMin), false);
        $oldest = Carbon::parse($startMin)->diffInDays(Carbon::parse($dMax), false);

        return [
            (int) floor(($youngest + $oldest) / 2),
            (int) floor((($oldest - $youngest) + 1) / 2),
        ];
    }

    private function eventIsPublic(Span $person, mixed ...$spans): bool
    {
        if ($person->access_level !== 'public') {
            return false;
        }

        foreach ($spans as $span) {
            if ($span instanceof Span && $span->access_level !== 'public') {
                return false;
            }
        }

        return true;
    }

    private function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;
        if ($value === 'infinity' || $value === '-infinity') {
            return null;
        }

        return Carbon::parse($value)->toDateString();
    }

    /**
     * @return Collection<int, Span>
     */
    private function familyParentsOf(Span $person): Collection
    {
        return Connection::query()
            ->where('type_id', 'family')
            ->where('child_id', $person->id)
            ->with('parent')
            ->get()
            ->pluck('parent')
            ->filter();
    }

    /**
     * @return Collection<int, Span>
     */
    private function siblingsOf(Span $person): Collection
    {
        $parentIds = Connection::query()
            ->where('type_id', 'family')
            ->where('child_id', $person->id)
            ->pluck('parent_id');

        if ($parentIds->isEmpty()) {
            return collect();
        }

        return Connection::query()
            ->where('type_id', 'family')
            ->whereIn('parent_id', $parentIds)
            ->where('child_id', '!=', $person->id)
            ->with('child')
            ->get()
            ->pluck('child')
            ->filter(fn ($sibling) => $sibling instanceof Span && $sibling->type_id === 'person')
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    private function bandMembersForPerson(Span $person): Collection
    {
        $bandIds = Connection::query()
            ->where('type_id', 'membership')
            ->where('parent_id', $person->id)
            ->pluck('child_id');

        if ($bandIds->isEmpty()) {
            return collect();
        }

        return Span::query()
            ->whereIn('id', $bandIds)
            ->where('type_id', 'band')
            ->get()
            ->flatMap(fn (Span $band) => $this->membersOf($band));
    }

    /**
     * @return Collection<int, Span>
     */
    private function membersOf(Span $group): Collection
    {
        return Connection::query()
            ->where('type_id', 'membership')
            ->where('child_id', $group->id)
            ->with('parent')
            ->get()
            ->pluck('parent')
            ->filter(fn ($person) => $person instanceof Span && $person->type_id === 'person');
    }

    /**
     * @return Collection<int, Span>
     */
    private function connectedPeople(Span $span): Collection
    {
        $connections = Connection::query()
            ->where(function ($query) use ($span) {
                $query->where('parent_id', $span->id)->orWhere('child_id', $span->id);
            })
            ->with(['parent', 'child'])
            ->get();

        $people = $connections
            ->flatMap(fn (Connection $connection) => [$connection->parent, $connection->child])
            ->filter(fn ($related) => $related instanceof Span && $related->type_id === 'person');

        $groups = $connections
            ->flatMap(fn (Connection $connection) => [$connection->parent, $connection->child])
            ->filter(fn ($related) => $related instanceof Span && in_array($related->type_id, ['band', 'organisation'], true))
            ->unique('id');

        foreach ($groups as $group) {
            $people = $people->merge($this->membersOf($group));
        }

        return $people->unique('id')->values();
    }
}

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
     * Rebuild moments for every person who has a start date.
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

        return $count;
    }

    /**
     * Rebuild people who have a start date and no stored rebuild yet.
     */
    public function rebuildMissing(): int
    {
        if (! Schema::hasTable('moments') || ! Schema::hasTable('moment_rebuilds')) {
            return 0;
        }

        $count = 0;

        Span::query()
            ->where('type_id', 'person')
            ->whereNotNull('start_min')
            ->whereNotIn('id', MomentRebuild::query()->select('subject_id'))
            ->orderBy('id')
            ->chunkById(100, function (Collection $people) use (&$count) {
                foreach ($people as $person) {
                    $this->rebuildPerson($person);
                    $count++;
                }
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

            DB::transaction(function () use ($person, $rows) {
                Moment::query()->where('subject_id', $person->id)->delete();
                foreach (array_chunk($rows, 100) as $chunk) {
                    Moment::query()->insert($chunk);
                }
                MomentRebuild::query()->updateOrInsert(
                    ['subject_id' => $person->id],
                    ['rebuilt_at' => now()]
                );
            });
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
    }

    public function rebuildAffectedByConnection(Connection $connection): void
    {
        if (self::$rebuilding || Connection::$skipCacheClearingDuringImport) {
            return;
        }

        $this->peopleAffectedByConnection($connection)
            ->each(fn (Span $person) => $this->rebuildPerson($person));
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

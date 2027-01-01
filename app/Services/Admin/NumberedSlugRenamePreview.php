<?php

namespace App\Services\Admin;

use App\Models\Connection;
use App\Models\Span;
use App\Services\RouteReservationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class NumberedSlugRenamePreview
{
    private const ARTIST_TYPES = ['person', 'band', 'organisation'];

    private const MUSIC_SUBTYPES = ['track', 'album'];

    public function __construct(private RouteReservationService $routeReservation)
    {
    }

    /**
     * @return array{
     *     groups: Collection<int, array<string, mixed>>,
     *     duplicates: Collection<int, array<string, mixed>>,
     *     counts: array{groups: int, proposed: int, duplicates: int, left_numbered: int}
     * }
     */
    public function preview(?string $search = null, ?string $typeId = null): array
    {
        $groups = $this->buildGroups();
        $filtered = $groups
            ->filter(fn (array $group) => $this->groupMatchesFilters($group, $search, $typeId))
            ->values();
        $duplicates = $filtered
            ->flatMap(fn (array $group) => $group['duplicates'])
            ->values();

        return [
            'groups' => $filtered,
            'duplicates' => $duplicates,
            'counts' => [
                'groups' => $filtered->count(),
                'proposed' => $filtered->sum(fn (array $group) => collect($group['rows'])->where('action', 'rename')->count()),
                'duplicates' => $duplicates->count(),
                'left_numbered' => $filtered->sum(fn (array $group) => collect($group['rows'])->where('action', 'leave')->count()),
            ],
        ];
    }

    /**
     * @param  list<string>  $groupKeys
     * @return array{groups: int, renamed: int, skipped: int}
     */
    public function apply(array $groupKeys, bool $dryRun, ?string $updaterId): array
    {
        $groupKeys = array_values(array_unique(array_filter($groupKeys)));
        $groups = $this->buildGroups()->keyBy('key');
        $renamed = 0;
        $skipped = 0;
        $appliedGroups = 0;

        $run = function () use ($groupKeys, $groups, $dryRun, $updaterId, &$renamed, &$skipped, &$appliedGroups) {
            foreach ($groupKeys as $key) {
                $group = $groups->get($key);
                if (! $group) {
                    $skipped++;
                    continue;
                }

                $groupRenames = 0;
                foreach ($group['rows'] as $row) {
                    if ($row['action'] !== 'rename' || ! $row['proposed_slug']) {
                        continue;
                    }

                    $span = Span::query()->find($row['id']);
                    if (! $span || $span->slug !== $row['current_slug']) {
                        $skipped++;
                        continue;
                    }

                    if (! $dryRun) {
                        $span->slug = $row['proposed_slug'];
                        if ($updaterId) {
                            $span->updater_id = $updaterId;
                        }
                        $span->save();

                        Log::info('Renamed numbered slug', [
                            'span_id' => $span->id,
                            'old_slug' => $row['current_slug'],
                            'new_slug' => $row['proposed_slug'],
                            'updated_by' => $updaterId,
                        ]);
                    }

                    $renamed++;
                    $groupRenames++;
                }

                if ($groupRenames > 0) {
                    $appliedGroups++;
                }
            }
        };

        if ($dryRun) {
            $run();
        } else {
            DB::transaction($run);
        }

        return [
            'groups' => $appliedGroups,
            'renamed' => $renamed,
            'skipped' => $skipped,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function buildGroups(): Collection
    {
        $numbered = Span::query()
            ->where('type_id', '!=', 'connection')
            ->whereRaw("slug ~ '-[0-9]+$'")
            ->orderBy('slug')
            ->get();

        $candidates = $numbered->filter(fn (Span $span) => $this->isCollisionSuffix($span))->values();
        if ($candidates->isEmpty()) {
            return collect();
        }

        $baseSlugs = $candidates
            ->map(fn (Span $span) => $this->collisionBase($span->slug))
            ->unique()
            ->values();

        $canonicals = Span::query()
            ->whereIn('slug', $baseSlugs)
            ->get()
            ->keyBy('slug');

        $taken = $this->takenSlugs();
        $artistsBySpanId = $this->artistsForWorks($candidates);
        $groups = collect();

        foreach ($baseSlugs as $baseSlug) {
            $canonical = $canonicals->get($baseSlug);
            if (! $canonical) {
                continue;
            }

            $members = $candidates
                ->filter(fn (Span $span) => $this->collisionBase($span->slug) === $baseSlug)
                ->values();

            $groupSpans = collect([$canonical])->concat($members);
            $duplicatePeople = $this->duplicatePeople($groupSpans);
            $duplicateIds = $duplicatePeople->pluck('id')->all();
            $rows = [];

            foreach ($members as $span) {
                if (in_array($span->id, $duplicateIds, true)) {
                    $rows[] = $this->row($span, 'flag_duplicate', null, 'Likely duplicate person');
                    continue;
                }

                $proposal = $this->proposeSlug($span, $groupSpans, $taken, $artistsBySpanId);
                if ($proposal === null || $proposal === $span->slug) {
                    $rows[] = $this->row($span, 'leave', null, 'No clearer suffix available');
                    continue;
                }

                $taken[$proposal] = true;
                unset($taken[$span->slug]);
                $rows[] = $this->row($span, 'rename', $proposal, $this->reasonFor($span, $canonical, $groupSpans));
            }

            $groups->push([
                'key' => $baseSlug,
                'canonical' => $this->spanSummary($canonical),
                'rows' => $rows,
                'duplicates' => $duplicatePeople->map(fn (Span $span) => $this->spanSummary($span) + [
                    'group' => $baseSlug,
                ])->values()->all(),
                'can_apply' => collect($rows)->contains(fn (array $row) => $row['action'] === 'rename'),
            ]);
        }

        return $groups->sortBy('key')->values();
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private function groupMatchesFilters(array $group, ?string $search, ?string $typeId): bool
    {
        if ($typeId) {
            $types = collect([$group['canonical']['type_id']])
                ->concat(collect($group['rows'])->pluck('type_id'));
            if (! $types->contains($typeId)) {
                return false;
            }
        }

        if ($search === null || $search === '') {
            return true;
        }

        $haystack = Str::lower(implode(' ', [
            $group['key'],
            $group['canonical']['name'],
            $group['canonical']['slug'],
            ...collect($group['rows'])->flatMap(fn (array $row) => [
                $row['name'],
                $row['current_slug'],
                $row['proposed_slug'],
            ])->all(),
        ]));

        return str_contains($haystack, Str::lower($search));
    }

    private function isCollisionSuffix(Span $span): bool
    {
        $base = $this->collisionBase($span->slug);
        if ($base === null) {
            return false;
        }

        return Str::slug($span->name) === $base;
    }

    private function collisionBase(?string $slug): ?string
    {
        if (! is_string($slug) || ! preg_match('/^(.*)-([0-9]+)$/', $slug, $matches)) {
            return null;
        }

        return $matches[1] !== '' ? $matches[1] : null;
    }

    /**
     * @param  Collection<int, Span>  $groupSpans
     * @return Collection<int, Span>
     */
    private function duplicatePeople(Collection $groupSpans): Collection
    {
        $people = $groupSpans->where('type_id', 'person')->values();
        if ($people->count() < 2) {
            return collect();
        }

        return $people
            ->groupBy(fn (Span $span) => $this->normalisedName($span->name))
            ->filter(fn (Collection $matches) => $matches->count() > 1)
            ->flatten(1)
            ->values();
    }

    private function normalisedName(string $name): string
    {
        $ascii = Str::lower(Str::ascii($name));

        return preg_replace('/[^a-z0-9]+/', '', $ascii) ?? $ascii;
    }

    /**
     * @param  Collection<int, Span>  $groupSpans
     * @param  array<string, true>  $taken
     * @param  array<string, list<Span>>  $artistsBySpanId
     */
    private function proposeSlug(
        Span $span,
        Collection $groupSpans,
        array $taken,
        array $artistsBySpanId
    ): ?string {
        $base = $this->collisionBase($span->slug);
        if ($base === null) {
            return null;
        }

        $sameKind = $groupSpans->contains(function (Span $other) use ($span) {
            return $other->id !== $span->id
                && $other->type_id === $span->type_id
                && (string) ($other->subtype ?? '') === (string) ($span->subtype ?? '');
        });

        $candidates = [];
        if ($sameKind) {
            if (in_array($span->subtype, self::MUSIC_SUBTYPES, true)) {
                $artists = $artistsBySpanId[$span->id] ?? [];
                if (count($artists) === 1) {
                    $artistSlug = Str::slug($artists[0]->name);
                    if ($artistSlug !== '') {
                        $candidates[] = $base.'-'.$artistSlug;
                    }
                }
            }

            if ($span->start_year) {
                $candidates[] = $base.'-'.$span->start_year;
            }
        } else {
            $candidates[] = $base.'-'.$this->suffixFor($span);
            if ($span->start_year) {
                $candidates[] = $base.'-'.$this->suffixFor($span).'-'.$span->start_year;
            }
        }

        foreach ($candidates as $candidate) {
            if ($this->slugIsAvailable($candidate, $span->slug, $taken)) {
                return $candidate;
            }
        }

        if ($sameKind) {
            return null;
        }

        return $this->numberedFallback($base.'-'.$this->suffixFor($span), $span->slug, $taken);
    }

    private function suffixFor(Span $span): string
    {
        if ($span->type_id === 'thing') {
            return $span->subtype ?: 'thing';
        }

        if ($span->type_id === 'person') {
            return 'person';
        }

        return $span->type_id ?: 'span';
    }

    /**
     * @param  Collection<int, Span>  $groupSpans
     */
    private function reasonFor(Span $span, Span $canonical, Collection $groupSpans): string
    {
        $sameKind = $groupSpans->contains(function (Span $other) use ($span) {
            return $other->id !== $span->id
                && $other->type_id === $span->type_id
                && (string) ($other->subtype ?? '') === (string) ($span->subtype ?? '');
        });

        if ($sameKind) {
            return 'Same type as another span in this group';
        }

        if ($span->type_id !== $canonical->type_id) {
            return 'Different type from '.$canonical->slug;
        }

        return 'Different subtype from '.$canonical->slug;
    }

    /**
     * @param  array<string, true>  $taken
     */
    private function numberedFallback(string $base, string $currentSlug, array $taken): string
    {
        $counter = 2;
        $candidate = $base.'-'.$counter;
        while (! $this->slugIsAvailable($candidate, $currentSlug, $taken)) {
            $counter++;
            $candidate = $base.'-'.$counter;
        }

        return $candidate;
    }

    /**
     * @param  array<string, true>  $taken
     */
    private function slugIsAvailable(string $candidate, string $currentSlug, array $taken): bool
    {
        if ($candidate === '' || $candidate === $currentSlug) {
            return false;
        }

        if (isset($taken[$candidate])) {
            return false;
        }

        $reserved = array_map('strtolower', $this->routeReservation->getReservedRouteNames());

        return ! in_array(strtolower($candidate), $reserved, true);
    }

    /**
     * @return array<string, true>
     */
    private function takenSlugs(): array
    {
        return Span::query()
            ->whereNotNull('slug')
            ->pluck('slug')
            ->mapWithKeys(fn (string $slug) => [$slug => true])
            ->all();
    }

    /**
     * @param  Collection<int, Span>  $spans
     * @return array<string, list<Span>>
     */
    private function artistsForWorks(Collection $spans): array
    {
        $works = $spans->filter(fn (Span $span) => in_array($span->subtype, self::MUSIC_SUBTYPES, true));
        if ($works->isEmpty()) {
            return [];
        }

        $workIds = $works->pluck('id')->all();
        $artistsBySpanId = [];

        $created = Connection::query()
            ->where('type_id', 'created')
            ->where(function ($query) use ($workIds) {
                $query->whereIn('child_id', $workIds)->orWhereIn('parent_id', $workIds);
            })
            ->with(['subject:id,name,type_id', 'object:id,name,type_id'])
            ->get();

        foreach ($created as $connection) {
            $work = $works->firstWhere('id', $connection->child_id) ?? $works->firstWhere('id', $connection->parent_id);
            $artist = $connection->child_id === $work?->id ? $connection->subject : $connection->object;
            if (! $work || ! $artist || ! in_array($artist->type_id, self::ARTIST_TYPES, true)) {
                continue;
            }

            $artistsBySpanId[$work->id] ??= [];
            if (! collect($artistsBySpanId[$work->id])->contains(fn (Span $existing) => $existing->id === $artist->id)) {
                $artistsBySpanId[$work->id][] = $artist;
            }
        }

        $tracksWithoutArtist = $works
            ->filter(fn (Span $span) => $span->subtype === 'track' && empty($artistsBySpanId[$span->id]))
            ->pluck('id')
            ->all();

        if ($tracksWithoutArtist === []) {
            return $artistsBySpanId;
        }

        $albumLinks = Connection::query()
            ->where('type_id', 'contains')
            ->whereIn('child_id', $tracksWithoutArtist)
            ->get(['parent_id', 'child_id']);

        $albumIds = $albumLinks->pluck('parent_id')->unique()->values()->all();
        if ($albumIds === []) {
            return $artistsBySpanId;
        }

        $albumArtists = $this->artistsForWorks(
            Span::query()->whereIn('id', $albumIds)->get()
        );

        foreach ($albumLinks as $link) {
            if (! empty($artistsBySpanId[$link->child_id])) {
                continue;
            }
            if (! empty($albumArtists[$link->parent_id])) {
                $artistsBySpanId[$link->child_id] = $albumArtists[$link->parent_id];
            }
        }

        return $artistsBySpanId;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Span $span, string $action, ?string $proposedSlug, string $reason): array
    {
        return $this->spanSummary($span) + [
            'current_slug' => $span->slug,
            'proposed_slug' => $proposedSlug,
            'action' => $action,
            'reason' => $reason,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function spanSummary(Span $span): array
    {
        return [
            'id' => $span->id,
            'name' => $span->name,
            'slug' => $span->slug,
            'type_id' => $span->type_id,
            'subtype' => $span->subtype,
            'access_level' => $span->access_level,
            'start_year' => $span->start_year,
            'state' => $span->state,
        ];
    }
}

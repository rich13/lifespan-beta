<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProgrammeImportService
{
    public function __construct(
        private readonly TvmazeProgrammeSource $tvmaze,
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function search(string $query, string $source = TvmazeProgrammeSource::KEY): array
    {
        $this->assertSupportedSource($source);

        $shows = $this->tvmaze->searchShows($query);

        return array_map(function (array $show) {
            $show['local_matches'] = $this->findLocalMatches($show['name']);
            $show['imported_episode_count'] = $this->importedEpisodeCount($show['source_id']);

            return $show;
        }, $shows);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(string $sourceId, string $source = TvmazeProgrammeSource::KEY): array
    {
        $this->assertSupportedSource($source);

        $showId = (int) $sourceId;
        $show = $this->tvmaze->getShow($showId);
        $episodes = $this->tvmaze->getEpisodes($showId);
        $imported = $this->importedEpisodesByExternalId($show['source_id']);

        $previewEpisodes = array_map(function (array $episode) use ($imported, $show) {
            $existing = $imported[$episode['source_id']] ?? null;

            return [
                ...$episode,
                'span_name' => $this->episodeSpanName($show['name'], $episode),
                'already_imported' => $existing !== null,
                'existing_span_id' => $existing?->id,
                'existing_span_url' => $existing ? route('spans.show', $existing) : null,
            ];
        }, $episodes);

        $localMatches = $this->findLocalMatches($show['name']);
        $matchedBySource = $this->findParentBySourceId($show['source_id']);
        if ($matchedBySource) {
            $alreadyListed = collect($localMatches)->contains(fn (array $match) => $match['id'] === $matchedBySource->id);
            if (!$alreadyListed) {
                array_unshift($localMatches, $this->localMatchPayload($matchedBySource));
            }
        }

        return [
            'source' => TvmazeProgrammeSource::KEY,
            'source_label' => 'TVmaze',
            'show' => $show,
            'episodes' => $previewEpisodes,
            'episode_count' => count($previewEpisodes),
            'imported_episode_count' => count($imported),
            'local_matches' => $localMatches,
            'default_parent_span_id' => $matchedBySource?->id ?? ($localMatches[0]['id'] ?? null),
            'default_parent_subtype' => 'programme',
        ];
    }

    /**
     * @param  array<int, string>|null  $episodeIds
     * @return array<string, mixed>
     */
    public function import(
        string $sourceId,
        User $user,
        ?array $episodeIds = null,
        ?string $parentSpanId = null,
        string $parentSubtype = 'programme',
        string $source = TvmazeProgrammeSource::KEY,
    ): array {
        $this->assertSupportedSource($source);

        if (!in_array($parentSubtype, ['programme', 'series'], true)) {
            throw new \InvalidArgumentException('Parent subtype must be programme or series.');
        }

        $showId = (int) $sourceId;
        $show = $this->tvmaze->getShow($showId);
        $episodes = $this->tvmaze->getEpisodes($showId);

        if ($episodeIds !== null) {
            $wanted = array_fill_keys(array_map('strval', $episodeIds), true);
            $episodes = array_values(array_filter(
                $episodes,
                fn (array $episode) => isset($wanted[$episode['source_id']])
            ));
        }

        if ($episodes === []) {
            throw new \InvalidArgumentException('No matching episodes were selected.');
        }

        $parent = $this->resolveParentSpan($show, $user, $parentSpanId, $parentSubtype);

        $created = 0;
        $skipped = 0;
        $imported = [];

        DB::transaction(function () use ($episodes, $show, $parent, $user, &$created, &$skipped, &$imported) {
            foreach ($episodes as $episode) {
                $result = $this->importEpisode($show, $episode, $parent, $user);
                if ($result['skipped']) {
                    $skipped++;
                } else {
                    $created++;
                }
                $imported[] = $result;
            }
        });

        return [
            'parent' => [
                'id' => $parent->id,
                'name' => $parent->name,
                'url' => route('spans.show', $parent),
                'subtype' => $parent->metadata['subtype'] ?? null,
            ],
            'created' => $created,
            'skipped' => $skipped,
            'episodes' => $imported,
        ];
    }

    /**
     * @param  array<string, mixed>  $show
     */
    private function resolveParentSpan(array $show, User $user, ?string $parentSpanId, string $parentSubtype): Span
    {
        if ($parentSpanId) {
            $parent = Span::query()->find($parentSpanId);
            if (!$parent || $parent->type_id !== 'thing') {
                throw new \InvalidArgumentException('The chosen parent span could not be found.');
            }

            $this->rememberParentSource($parent, $show);

            return $parent;
        }

        $existing = $this->findParentBySourceId($show['source_id']);
        if ($existing) {
            return $existing;
        }

        return $this->createParentSpan($show, $user, $parentSubtype);
    }

    /**
     * @param  array<string, mixed>  $show
     */
    private function createParentSpan(array $show, User $user, string $parentSubtype): Span
    {
        [$startYear, $startMonth, $startDay] = $this->splitDate($show['premiered'] ?? null);
        [$endYear, $endMonth, $endDay] = $this->splitDate($show['ended'] ?? null);

        $descriptionParts = array_filter([
            $show['summary'] ?? null,
            $show['network'] ? 'Network: ' . $show['network'] : null,
        ]);

        return Span::create([
            'name' => $show['name'],
            'short_id' => Span::generateUniqueShortId(),
            'type_id' => 'thing',
            'description' => implode("\n\n", $descriptionParts),
            'start_year' => $startYear,
            'start_month' => $startMonth,
            'start_day' => $startDay,
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'end_day' => $endDay,
            'metadata' => [
                'subtype' => $parentSubtype,
                'data_source' => TvmazeProgrammeSource::DATA_SOURCE,
                'tvmaze_id' => $show['source_id'],
                'url' => $show['url'],
            ],
            'sources' => [[
                'type' => 'open_data',
                'name' => 'TVmaze',
                'url' => $show['url'],
                'identifier' => $show['source_id'],
            ]],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => $startYear ? 'complete' : 'placeholder',
        ]);
    }

    /**
     * @param  array<string, mixed>  $show
     */
    private function rememberParentSource(Span $parent, array $show): void
    {
        $metadata = $parent->metadata ?? [];
        $metadata['tvmaze_id'] = $metadata['tvmaze_id'] ?? $show['source_id'];
        $parent->metadata = $metadata;

        $sources = $parent->sources ?? [];
        $alreadyLinked = collect($sources)->contains(function ($source) use ($show) {
            return is_array($source) && ($source['url'] ?? null) === $show['url'];
        });
        if (!$alreadyLinked) {
            $sources[] = [
                'type' => 'open_data',
                'name' => 'TVmaze',
                'url' => $show['url'],
                'identifier' => $show['source_id'],
            ];
            $parent->sources = $sources;
        }

        $parent->updater_id = $parent->updater_id ?: $parent->owner_id;
        $parent->save();
    }

    /**
     * @param  array<string, mixed>  $show
     * @param  array<string, mixed>  $episode
     * @return array<string, mixed>
     */
    private function importEpisode(array $show, array $episode, Span $parent, User $user): array
    {
        $existing = $this->findEpisodeByExternalId($episode['source_id']);
        $skipped = $existing !== null;
        $episodeSpan = $existing ?: $this->createEpisodeSpan($show, $episode, $user);

        $this->ensureContainsConnection($parent, $episodeSpan, $user);

        return [
            'id' => $episodeSpan->id,
            'name' => $episodeSpan->name,
            'url' => route('spans.show', $episodeSpan),
            'external_id' => $episode['source_id'],
            'skipped' => $skipped,
        ];
    }

    /**
     * @param  array<string, mixed>  $show
     * @param  array<string, mixed>  $episode
     */
    private function createEpisodeSpan(array $show, array $episode, User $user): Span
    {
        [$startYear, $startMonth, $startDay] = $this->splitDate($episode['airdate'] ?? null);
        $description = $episode['summary'] ?: $episode['name'];

        return Span::create([
            'name' => $this->episodeSpanName($show['name'], $episode),
            'short_id' => Span::generateUniqueShortId(),
            'type_id' => 'thing',
            'description' => $description,
            'start_year' => $startYear,
            'start_month' => $startMonth,
            'start_day' => $startDay,
            'metadata' => [
                'subtype' => 'episode',
                'data_source' => TvmazeProgrammeSource::DATA_SOURCE,
                'external_id' => $episode['source_id'],
                'tvmaze_show_id' => $show['source_id'],
                'season' => $episode['season'],
                'episode_number' => $episode['number'],
                'url' => $episode['url'],
                'source_name' => 'TVmaze',
            ],
            'sources' => [[
                'type' => 'open_data',
                'name' => 'TVmaze',
                'url' => $episode['url'],
                'identifier' => $episode['source_id'],
            ]],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => $startYear ? 'complete' : 'placeholder',
        ]);
    }

    private function ensureContainsConnection(Span $parent, Span $episode, User $user): void
    {
        $existing = Connection::query()
            ->where('parent_id', $parent->id)
            ->where('child_id', $episode->id)
            ->where('type_id', 'contains')
            ->first();

        if ($existing) {
            return;
        }

        $connectionName = "Connection: {$parent->name} → {$episode->name}";
        $connectionSpan = Span::create([
            'name' => $connectionName,
            'short_id' => Span::generateUniqueShortId(),
            'type_id' => 'connection',
            'description' => "Connection of type 'contains' between {$parent->name} and {$episode->name}",
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => [
                'connection_type' => 'contains',
                'parent_span_id' => $parent->id,
                'child_span_id' => $episode->id,
                'data_source' => TvmazeProgrammeSource::DATA_SOURCE,
            ],
        ]);

        Connection::create([
            'parent_id' => $parent->id,
            'child_id' => $episode->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $episode
     */
    public function episodeSpanName(string $showName, array $episode): string
    {
        $title = trim((string) ($episode['name'] ?? 'Untitled episode'));
        $name = $showName . ': ' . $title;

        if (!empty($episode['airdate'])) {
            try {
                $name .= ' (' . Carbon::parse($episode['airdate'])->format('j F Y') . ')';
            } catch (\Throwable) {
                $name .= ' (' . $episode['airdate'] . ')';
            }
        }

        return $name;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function findLocalMatches(string $name): array
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->whereRaw('LOWER(name) = ?', [Str::lower($name)])
            ->where(function ($query) {
                $query->whereRaw("metadata->>'subtype' = ?", ['programme'])
                    ->orWhereRaw("metadata->>'subtype' = ?", ['series']);
            })
            ->orderBy('name')
            ->get()
            ->map(fn (Span $span) => $this->localMatchPayload($span))
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function localMatchPayload(Span $span): array
    {
        return [
            'id' => $span->id,
            'name' => $span->name,
            'slug' => $span->slug,
            'subtype' => $span->metadata['subtype'] ?? null,
            'url' => route('spans.show', $span),
        ];
    }

    private function findParentBySourceId(string $sourceId): ?Span
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->whereRaw("metadata->>'tvmaze_id' = ?", [$sourceId])
            ->where(function ($query) {
                $query->whereRaw("metadata->>'subtype' = ?", ['programme'])
                    ->orWhereRaw("metadata->>'subtype' = ?", ['series']);
            })
            ->first();
    }

    private function findEpisodeByExternalId(string $externalId): ?Span
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->whereRaw("metadata->>'data_source' = ?", [TvmazeProgrammeSource::DATA_SOURCE])
            ->whereRaw("metadata->>'external_id' = ?", [$externalId])
            ->first();
    }

    /**
     * @return array<string, Span>
     */
    private function importedEpisodesByExternalId(string $showId): array
    {
        $spans = Span::query()
            ->where('type_id', 'thing')
            ->whereRaw("metadata->>'data_source' = ?", [TvmazeProgrammeSource::DATA_SOURCE])
            ->whereRaw("metadata->>'tvmaze_show_id' = ?", [$showId])
            ->get();

        $map = [];
        foreach ($spans as $span) {
            $externalId = $span->metadata['external_id'] ?? null;
            if ($externalId !== null) {
                $map[(string) $externalId] = $span;
            }
        }

        return $map;
    }

    private function importedEpisodeCount(string $showId): int
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->whereRaw("metadata->>'data_source' = ?", [TvmazeProgrammeSource::DATA_SOURCE])
            ->whereRaw("metadata->>'tvmaze_show_id' = ?", [$showId])
            ->count();
    }

    /**
     * @return array{0:?int,1:?int,2:?int}
     */
    private function splitDate(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '') {
            return [null, null, null];
        }

        try {
            $date = Carbon::parse($value);

            return [(int) $date->year, (int) $date->month, (int) $date->day];
        } catch (\Throwable) {
            return [null, null, null];
        }
    }

    private function assertSupportedSource(string $source): void
    {
        if ($source !== TvmazeProgrammeSource::KEY) {
            throw new \InvalidArgumentException('Unsupported programme source.');
        }
    }
}

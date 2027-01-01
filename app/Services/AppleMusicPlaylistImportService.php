<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class AppleMusicPlaylistImportService
{
    public function __construct(
        private readonly WikidataMusicService $wikidata,
        private readonly SpotifyPlaylistService $spotify,
    ) {
    }

    /**
     * @return list<array{id: string, name: string}>
     */
    public function editableSets(User $user): array
    {
        return Span::getUserSets($user)
            ->filter(fn (Span $set) => $set->isEditableBy($user))
            ->sortBy('name')
            ->map(fn (Span $set) => [
                'id' => $set->id,
                'name' => $set->name,
            ])
            ->values()
            ->all();
    }

    public function resolveTargetSet(User $user, string $mode, ?string $setId, ?string $setName): ?Span
    {
        if ($mode === 'none') {
            return null;
        }

        if ($mode === 'existing') {
            $set = Span::query()->where('id', $setId)->where('type_id', 'set')->first();
            if (!$set || !$set->isEditableBy($user)) {
                throw new InvalidArgumentException('Choose a set you can edit.');
            }

            return $set;
        }

        if ($mode === 'new') {
            $name = trim((string) $setName);
            if ($name === '') {
                throw new InvalidArgumentException('Give the new set a name.');
            }

            return Span::create([
                'name' => $name,
                'type_id' => 'set',
                'description' => 'Imported from a playlist',
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'state' => 'complete',
                'access_level' => 'private',
            ]);
        }

        throw new InvalidArgumentException('Choose whether to add the tracks to a set.');
    }

    /**
     * Import one playlist track from Wikidata where possible, reusing catalogue spans.
     *
     * @param  array<string, mixed>  $track
     * @return array<string, mixed>
     */
    public function importTrack(array $track, User $user, ?Span $set = null): array
    {
        $title = trim((string) ($track['title'] ?? ''));
        $artistName = trim((string) ($track['artist_name'] ?? ''));
        $albumName = trim((string) ($track['album_name'] ?? ''));
        $primaryArtist = $this->primaryArtist($artistName) ?: $artistName;
        $cleanTitle = $this->cleanTrackTitle($title) ?: $title;
        $albumName = $this->cleanAlbumName($albumName) ?: $albumName;
        if ($albumName === '') {
            $albumName = $this->cleanAlbumName((string) ($this->spotify->albumNameForTrack($track['spotify_id'] ?? null) ?? ''));
        }

        if ($title === '' || $artistName === '') {
            return $this->failure($track, 'Track title and artist are required.');
        }

        try {
            $wikidataArtist = $this->wikidata->resolveArtist($artistName)
                ?? ($primaryArtist !== $artistName ? $this->wikidata->resolveArtist($primaryArtist) : null);
            $artist = $this->findOrCreateArtist($primaryArtist, $wikidataArtist, $user);

            $wikidataSong = $this->wikidata->resolveSong($title, $primaryArtist, $wikidataArtist['wikidata_id'] ?? null);
            if (!$wikidataSong && $cleanTitle !== $title) {
                $wikidataSong = $this->wikidata->resolveSong($cleanTitle, $primaryArtist, $wikidataArtist['wikidata_id'] ?? null);
            }

            if ($albumName === '' && $wikidataSong) {
                $wikidataAlbumFromSong = $this->wikidata->albumForSong(
                    $wikidataSong,
                    $primaryArtist,
                    $wikidataArtist['wikidata_id'] ?? null
                );
                $albumName = trim((string) ($wikidataAlbumFromSong['name'] ?? ''));
            } else {
                $wikidataAlbumFromSong = null;
            }

            $wikidataAlbum = $albumName !== ''
                ? ($this->wikidata->resolveAlbum($albumName, $primaryArtist, $wikidataArtist['wikidata_id'] ?? null) ?? $wikidataAlbumFromSong)
                : $wikidataAlbumFromSong;

            $albumLookupName = $wikidataAlbum['name'] ?? $albumName;
            $album = $albumLookupName !== ''
                ? $this->findExistingAlbum($albumLookupName, $artist, $wikidataAlbum)
                : null;

            $existingTrack = $this->findExistingTrack(
                $wikidataSong['name'] ?? $cleanTitle,
                $artist,
                $album,
                $wikidataSong,
                $user
            );
            if (!$album && $existingTrack) {
                $album = $this->albumForTrack($existingTrack);
                if ($album && !$this->albumBelongsToArtist($album, $artist)) {
                    $album = null;
                }
            }

            if (!$album && ($albumLookupName !== '' || $wikidataAlbum)) {
                $album = $this->findOrCreateAlbum(
                    $albumLookupName,
                    $artist,
                    $wikidataAlbum,
                    $user
                );
            } elseif ($album) {
                $this->stampMusicIdentifiers($album, $wikidataAlbum, 'album');
            }

            $trackSpan = $this->findOrCreateTrack(
                $wikidataSong['name'] ?? $cleanTitle,
                $artist,
                $album,
                $wikidataSong,
                $user
            );

            if ($album) {
                $this->ensureCreated($artist, $album, $user, $wikidataAlbum['start'] ?? null);
                $this->ensureContains($album, $trackSpan, $artist, $user, $wikidataSong['start'] ?? $wikidataAlbum['start'] ?? null);
                $this->removeDirectCreated($artist, $trackSpan);
            }

            $addedToSet = false;
            if ($set) {
                $addedToSet = $set->addToSet($trackSpan) || $set->containsItem($trackSpan);
            }

            return [
                'success' => true,
                'skipped' => !$artist->wasRecentlyCreated && !($album?->wasRecentlyCreated) && !$trackSpan->wasRecentlyCreated,
                'title' => $title,
                'artist_name' => $artistName,
                'album_name' => $album?->name ?? ($albumName !== '' ? $albumName : null),
                'artist' => $this->spanPayload($artist),
                'album' => $album ? $this->spanPayload($album) : null,
                'track' => $this->spanPayload($trackSpan),
                'created' => [
                    'artist' => $artist->wasRecentlyCreated,
                    'album' => (bool) $album?->wasRecentlyCreated,
                    'track' => $trackSpan->wasRecentlyCreated,
                ],
                'added_to_set' => $addedToSet,
                'source' => $wikidataSong || $wikidataArtist || $wikidataAlbum ? 'wikidata' : 'playlist',
            ];
        } catch (\Throwable $e) {
            Log::error('Playlist track import failed', [
                'title' => $title,
                'artist' => $artistName,
                'error' => $e->getMessage(),
            ]);

            return $this->failure($track, $e->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>|null  $wikidataArtist
     */
    private function findOrCreateArtist(string $artistName, ?array $wikidataArtist, User $user): Span
    {
        $existing = $this->findExistingArtist($artistName, $wikidataArtist);
        if ($existing) {
            $this->stampMusicIdentifiers($existing, $wikidataArtist, 'artist');

            return $existing;
        }

        $typeId = $wikidataArtist['type_id'] ?? $this->guessArtistType($artistName);
        $metadata = [];
        if ($typeId === 'person') {
            $metadata['subtype'] = 'public_figure';
        }
        $this->applyIdentifierMetadata($metadata, $wikidataArtist, 'artist');

        $data = [
            'name' => $wikidataArtist['name'] ?? $artistName,
            'type_id' => $typeId,
            'state' => !empty($wikidataArtist['start']['year']) ? 'complete' : 'placeholder',
            'access_level' => 'private',
            'metadata' => $metadata,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'description' => $wikidataArtist['description'] ?? null,
        ];
        $this->applyDates($data, $wikidataArtist['start'] ?? null, $wikidataArtist['end'] ?? null);

        return Span::create($data);
    }

    /**
     * @param  array<string, mixed>|null  $wikidataAlbum
     */
    private function findOrCreateAlbum(string $albumName, Span $artist, ?array $wikidataAlbum, User $user): Span
    {
        $existing = $this->findExistingAlbum($albumName, $artist, $wikidataAlbum);
        if ($existing) {
            $this->stampMusicIdentifiers($existing, $wikidataAlbum, 'album');

            return $existing;
        }

        $metadata = ['subtype' => 'album'];
        $this->applyIdentifierMetadata($metadata, $wikidataAlbum, 'album');

        $data = [
            'name' => $wikidataAlbum['name'] ?? $albumName,
            'type_id' => 'thing',
            'state' => !empty($wikidataAlbum['start']['year']) ? 'complete' : 'placeholder',
            'access_level' => 'public',
            'metadata' => $metadata,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'description' => $wikidataAlbum['description'] ?? null,
        ];
        $this->applyDates($data, $wikidataAlbum['start'] ?? null, null);

        return Span::create($data);
    }

    /**
     * @param  array<string, mixed>|null  $wikidataSong
     */
    private function findOrCreateTrack(
        string $title,
        Span $artist,
        ?Span $album,
        ?array $wikidataSong,
        User $user
    ): Span {
        $existing = $this->findExistingTrack($title, $artist, $album, $wikidataSong, $user);
        if ($existing) {
            $this->stampMusicIdentifiers($existing, $wikidataSong, 'track');

            return $existing;
        }

        $metadata = ['subtype' => 'track'];
        $this->applyIdentifierMetadata($metadata, $wikidataSong, 'track');

        $data = [
            'name' => $wikidataSong['name'] ?? $title,
            'type_id' => 'thing',
            'state' => !empty($wikidataSong['start']['year']) ? 'complete' : 'placeholder',
            'access_level' => 'public',
            'metadata' => $metadata,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'description' => $wikidataSong['description'] ?? null,
        ];
        $this->applyDates($data, $wikidataSong['start'] ?? null, null);

        return Span::create($data);
    }

    /**
     * @param  array<string, mixed>|null  $wikidataArtist
     */
    private function findExistingArtist(string $artistName, ?array $wikidataArtist): ?Span
    {
        if (!empty($wikidataArtist['wikidata_id'])) {
            $byWikidata = Span::query()
                ->whereIn('type_id', ['band', 'person'])
                ->where('metadata->wikidata_id', $wikidataArtist['wikidata_id'])
                ->first();
            if ($byWikidata) {
                return $byWikidata;
            }
        }

        if (!empty($wikidataArtist['musicbrainz_id'])) {
            $byMusicBrainz = Span::query()
                ->whereIn('type_id', ['band', 'person'])
                ->where(function ($query) use ($wikidataArtist) {
                    $query->where('metadata->musicbrainz->id', $wikidataArtist['musicbrainz_id'])
                        ->orWhereJsonContains('metadata->musicbrainz->id', $wikidataArtist['musicbrainz_id']);
                })
                ->first();
            if ($byMusicBrainz) {
                return $byMusicBrainz;
            }
        }

        $matches = Span::query()
            ->whereIn('type_id', ['band', 'person'])
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($artistName)])
            ->get();

        if ($matches->count() === 1) {
            return $matches->first();
        }

        if ($matches->count() > 1) {
            $preferredType = $wikidataArtist['type_id'] ?? null;
            $typed = $preferredType ? $matches->where('type_id', $preferredType) : $matches;
            if ($typed->count() === 1) {
                return $typed->first();
            }

            return $typed->sortByDesc(fn (Span $span) => $this->musicConnectionCount($span))->first();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $wikidataAlbum
     */
    private function findExistingAlbum(string $albumName, Span $artist, ?array $wikidataAlbum): ?Span
    {
        if (!empty($wikidataAlbum['wikidata_id'])) {
            $byWikidata = $this->albumQuery()
                ->where('metadata->wikidata_id', $wikidataAlbum['wikidata_id'])
                ->first();
            if ($byWikidata) {
                return $byWikidata;
            }
        }

        if (!empty($wikidataAlbum['musicbrainz_id'])) {
            $byMusicBrainz = $this->albumQuery()
                ->where(function ($query) use ($wikidataAlbum) {
                    $query->where('metadata->musicbrainz_id', $wikidataAlbum['musicbrainz_id'])
                        ->orWhereJsonContains('metadata->musicbrainz_id', $wikidataAlbum['musicbrainz_id']);
                })
                ->first();
            if ($byMusicBrainz) {
                return $byMusicBrainz;
            }
        }

        $albumIds = Connection::query()
            ->where('parent_id', $artist->id)
            ->where('type_id', 'created')
            ->pluck('child_id');

        return $this->albumQuery()
            ->whereIn('id', $albumIds)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($albumName)])
            ->first();
    }

    /**
     * @param  array<string, mixed>|null  $wikidataSong
     */
    private function findExistingTrack(string $title, Span $artist, ?Span $album, ?array $wikidataSong, User $user): ?Span
    {
        if (!empty($wikidataSong['wikidata_id'])) {
            $byWikidata = $this->trackQuery()
                ->where('metadata->wikidata_id', $wikidataSong['wikidata_id'])
                ->first();
            if ($byWikidata) {
                return $byWikidata;
            }
        }

        if (!empty($wikidataSong['musicbrainz_id'])) {
            $byMusicBrainz = $this->trackQuery()
                ->where(function ($query) use ($wikidataSong) {
                    $query->where('metadata->musicbrainz_id', $wikidataSong['musicbrainz_id'])
                        ->orWhereJsonContains('metadata->musicbrainz_id', $wikidataSong['musicbrainz_id']);
                })
                ->first();
            if ($byMusicBrainz) {
                return $byMusicBrainz;
            }
        }

        $candidates = $this->trackQuery()
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($title)])
            ->get()
            ->filter(fn (Span $track) => $this->trackBelongsToArtist($track, $artist, $user));

        if ($album) {
            $onAlbum = $candidates->first(fn (Span $track) => $this->albumForTrack($track)?->id === $album->id);
            if ($onAlbum) {
                return $onAlbum;
            }
        }

        if ($candidates->count() === 1) {
            return $candidates->first();
        }

        if ($candidates->count() > 1) {
            return $candidates->sortByDesc(fn (Span $span) => $this->musicBrainzId($span) ? 1 : 0)->first();
        }

        return null;
    }

    private function trackBelongsToArtist(Span $track, Span $artist, User $user): bool
    {
        $createdByArtist = Connection::query()
            ->where('parent_id', $artist->id)
            ->where('child_id', $track->id)
            ->where('type_id', 'created')
            ->exists();
        if ($createdByArtist) {
            return true;
        }

        $album = $this->albumForTrack($track);
        if ($album) {
            return $this->albumBelongsToArtist($album, $artist);
        }

        $createdByAnyone = Connection::query()
            ->where('child_id', $track->id)
            ->where('type_id', 'created')
            ->exists();

        return !$createdByAnyone && $track->owner_id === $user->id;
    }

    private function albumBelongsToArtist(Span $album, Span $artist): bool
    {
        return Connection::query()
            ->where('parent_id', $artist->id)
            ->where('child_id', $album->id)
            ->where('type_id', 'created')
            ->exists();
    }

    /**
     * @param  array{year?: int, month?: ?int, day?: ?int}|null  $start
     */
    private function ensureCreated(Span $parent, Span $child, User $user, ?array $start): void
    {
        if (Connection::query()
            ->where('parent_id', $parent->id)
            ->where('child_id', $child->id)
            ->where('type_id', 'created')
            ->exists()) {
            return;
        }

        $this->createConnection($parent, $child, 'created', $user, $start);
    }

    /**
     * @param  array{year?: int, month?: ?int, day?: ?int}|null  $start
     */
    private function ensureContains(Span $album, Span $track, Span $artist, User $user, ?array $start): void
    {
        if (Connection::query()
            ->where('parent_id', $album->id)
            ->where('child_id', $track->id)
            ->where('type_id', 'contains')
            ->exists()) {
            return;
        }

        $this->createConnection($album, $track, 'contains', $user, $start);
    }

    private function removeDirectCreated(Span $artist, Span $track): void
    {
        $connection = Connection::query()
            ->where('parent_id', $artist->id)
            ->where('child_id', $track->id)
            ->where('type_id', 'created')
            ->first();
        if (!$connection) {
            return;
        }

        $connectionSpan = $connection->connectionSpan;
        $connection->delete();
        $connectionSpan?->delete();
    }

    /**
     * @param  array{year?: int, month?: ?int, day?: ?int}|null  $start
     */
    private function createConnection(Span $parent, Span $child, string $typeId, User $user, ?array $start): void
    {
        $verb = $typeId === 'contains' ? 'contains' : 'created';
        $data = [
            'name' => "{$parent->name} {$verb} {$child->name}",
            'type_id' => 'connection',
            'state' => !empty($start['year']) ? 'complete' : 'placeholder',
            'access_level' => 'private',
            'metadata' => [
                'connection_type' => $typeId,
            ],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
        ];
        $this->applyDates($data, $start, null);

        $connectionSpan = Span::create($data);

        Connection::create([
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $typeId,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  array<string, mixed>|null  $wikidata
     */
    private function applyIdentifierMetadata(array &$metadata, ?array $wikidata, string $kind): void
    {
        if (!$wikidata) {
            return;
        }

        if (!empty($wikidata['wikidata_id'])) {
            $metadata['wikidata_id'] = $wikidata['wikidata_id'];
        }

        if (empty($wikidata['musicbrainz_id'])) {
            return;
        }

        if ($kind === 'artist') {
            $metadata['musicbrainz'] = ['id' => $wikidata['musicbrainz_id']];
        } else {
            $metadata['musicbrainz_id'] = $wikidata['musicbrainz_id'];
        }
    }

    /**
     * @param  array<string, mixed>|null  $wikidata
     */
    private function stampMusicIdentifiers(Span $span, ?array $wikidata, string $kind): void
    {
        if (!$wikidata) {
            return;
        }

        $metadata = $span->metadata ?? [];
        $changed = false;

        if (!empty($wikidata['wikidata_id']) && empty($metadata['wikidata_id'])) {
            $metadata['wikidata_id'] = $wikidata['wikidata_id'];
            $changed = true;
        }

        if (!empty($wikidata['musicbrainz_id']) && !$this->musicBrainzId($span)) {
            if ($kind === 'artist') {
                $metadata['musicbrainz'] = array_merge($metadata['musicbrainz'] ?? [], [
                    'id' => $wikidata['musicbrainz_id'],
                ]);
            } else {
                $metadata['musicbrainz_id'] = $wikidata['musicbrainz_id'];
            }
            $changed = true;
        }

        if ($changed) {
            $span->update(['metadata' => $metadata]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{year?: int, month?: ?int, day?: ?int}|null  $start
     * @param  array{year?: int, month?: ?int, day?: ?int}|null  $end
     */
    private function applyDates(array &$data, ?array $start, ?array $end): void
    {
        if (!empty($start['year'])) {
            $data['start_year'] = $start['year'];
            if (!empty($start['month'])) {
                $data['start_month'] = $start['month'];
            }
            if (!empty($start['day'])) {
                $data['start_day'] = $start['day'];
            }
        }

        if (!empty($end['year'])) {
            $data['end_year'] = $end['year'];
            if (!empty($end['month'])) {
                $data['end_month'] = $end['month'];
            }
            if (!empty($end['day'])) {
                $data['end_day'] = $end['day'];
            }
        }
    }

    private function albumQuery()
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->where(function ($query) {
                $query->where('metadata->subtype', 'album')
                    ->orWhereJsonContains('metadata->subtype', 'album');
            });
    }

    private function trackQuery()
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->where(function ($query) {
                $query->where('metadata->subtype', 'track')
                    ->orWhereJsonContains('metadata->subtype', 'track');
            });
    }

    private function albumForTrack(Span $track): ?Span
    {
        $connection = $track->connectionsAsObject()
            ->where('type_id', 'contains')
            ->with('parent')
            ->get()
            ->first(function ($connection) {
                $parent = $connection->parent;

                return $parent
                    && $parent->type_id === 'thing'
                    && (($parent->metadata['subtype'] ?? null) === 'album');
            });

        return $connection?->parent;
    }

    private function musicBrainzId(Span $span): ?string
    {
        $id = $span->metadata['musicbrainz']['id']
            ?? $span->metadata['musicbrainz_id']
            ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    private function musicConnectionCount(Span $span): int
    {
        return Connection::query()
            ->where('parent_id', $span->id)
            ->where('type_id', 'created')
            ->count();
    }

    private function guessArtistType(string $artistName): string
    {
        if (preg_match('/\b(the|band|orchestra|ensemble|choir)\b/i', $artistName) || str_contains($artistName, '&')) {
            return 'band';
        }

        return count(preg_split('/\s+/', trim($artistName)) ?: []) <= 2 ? 'person' : 'band';
    }

    private function primaryArtist(string $artistName): string
    {
        $parts = preg_split('/\s*(?:,|&|feat\.|featuring|ft\.)\s*/i', trim($artistName)) ?: [];
        $primary = trim((string) ($parts[0] ?? ''));

        return $primary !== '' ? $primary : trim($artistName);
    }

    private function cleanTrackTitle(string $title): string
    {
        $cleaned = preg_replace('/\s*[\(\[][^\)\]]*(feat\.|featuring|ft\.|remaster)[^\)\]]*[\)\]]/i', '', $title) ?? $title;
        $cleaned = preg_replace('/\s+-\s+.*remaster.*$/i', '', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    private function cleanAlbumName(string $albumName): string
    {
        $cleaned = $this->cleanTrackTitle($albumName);
        $cleaned = preg_replace('/\s+-\s+(EP|Single)$/i', '', $cleaned) ?? $cleaned;

        return trim($cleaned);
    }

    /**
     * @return array{id: string, name: string, url: string}
     */
    private function spanPayload(Span $span): array
    {
        return [
            'id' => $span->id,
            'name' => $span->name,
            'url' => route('spans.show', $span),
        ];
    }

    /**
     * @param  array<string, mixed>  $track
     * @return array<string, mixed>
     */
    private function failure(array $track, string $message): array
    {
        return [
            'success' => false,
            'title' => $track['title'] ?? null,
            'artist_name' => $track['artist_name'] ?? null,
            'album_name' => $track['album_name'] ?? null,
            'error' => $message,
        ];
    }
}

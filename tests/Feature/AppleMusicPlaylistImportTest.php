<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\AppleMusicPlaylistImportService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AppleMusicPlaylistImportTest extends TestCase
{
    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->user = User::factory()->create();
    }

    public function test_import_page_is_listed_and_reachable(): void
    {
        $this->actingAs($this->user)
            ->get(route('settings.import'))
            ->assertOk()
            ->assertSee('Playlist Import');

        $this->actingAs($this->user)
            ->get(route('settings.import.apple-music.index'))
            ->assertOk()
            ->assertSee('Playlist URL')
            ->assertSee('Wikidata');
    }

    public function test_preview_reads_playlist_tracks(): void
    {
        Http::fake([
            'https://music.apple.com/*' => Http::response(
                file_get_contents(base_path('tests/Fixtures/apple-music-playlist.html')),
                200
            ),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.preview'), [
                'url' => 'https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('playlist.name', 'Desert Island Discs')
            ->assertJsonPath('playlist.tracks.0.title', 'Landslide')
            ->assertJsonPath('playlist.tracks.0.artist_name', 'The Smashing Pumpkins');
    }

    public function test_preview_reads_spotify_playlist_tracks(): void
    {
        Http::fake([
            'https://open.spotify.com/*' => Http::response(
                file_get_contents(base_path('tests/Fixtures/spotify-playlist.html')),
                200
            ),
        ]);

        $response = $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.preview'), [
                'url' => 'https://open.spotify.com/playlist/6S9DWcyLb7SvGaYGUxgrvF?si=otPLOZMyQqe4e2SmqP5CPg',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('playlist.name', 'Space + Time')
            ->assertJsonPath('playlist.tracks.0.title', "People's Faces - Streatham Version")
            ->assertJsonPath('playlist.tracks.0.artist_name', 'Kae Tempest')
            ->assertJsonPath('playlist.tracks.1.artist_name', 'The Staves');
    }

    public function test_import_creates_artist_album_track_and_adds_them_to_a_new_set(): void
    {
        $this->fakeAppleMusicAndWikidata();

        $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.preview'), [
                'url' => 'https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG',
            ])
            ->assertOk();

        $start = $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.start'), [
                'url' => 'https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG',
                'set_mode' => 'new',
                'set_name' => 'Desert Island Discs',
            ]);

        $start->assertOk()->assertJsonPath('success', true);
        $setId = $start->json('set.id');
        $this->assertNotEmpty($setId);

        $import = $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.import-track'), [
                'url' => 'https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG',
                'position' => 1,
                'set_id' => $setId,
            ]);

        $import->assertOk()->assertJsonPath('success', true);

        $artist = Span::where('name', 'The Smashing Pumpkins')->where('type_id', 'band')->first();
        $this->assertNotNull($artist);
        $this->assertSame('Q184217', $artist->metadata['wikidata_id']);
        $this->assertSame('ba0d6274-db14-4ef5-b28d-657ebde1a396', $artist->metadata['musicbrainz']['id']);

        $album = Span::where('metadata->wikidata_id', 'Q1128899')->first();
        $this->assertNotNull($album);
        $this->assertSame('album', $album->metadata['subtype']);
        $this->assertSame('Gish', $album->name);

        $track = Span::where('metadata->wikidata_id', 'Q124538623')->first();
        $this->assertNotNull($track);
        $this->assertSame('track', $track->metadata['subtype']);
        $this->assertSame('Landslide', $track->name);

        $set = Span::find($setId);
        $this->assertTrue($set->containsItem($track));
        $this->assertTrue(
            Connection::where('parent_id', $artist->id)
                ->where('child_id', $album->id)
                ->where('type_id', 'created')
                ->exists()
        );
        $this->assertTrue(
            Connection::where('parent_id', $album->id)
                ->where('child_id', $track->id)
                ->where('type_id', 'contains')
                ->exists()
        );
    }

    public function test_import_can_add_tracks_to_an_existing_set(): void
    {
        $set = Span::create([
            'name' => 'Road trip',
            'type_id' => 'set',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'complete',
            'access_level' => 'private',
        ]);

        $this->fakeAppleMusicAndWikidata();

        $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.preview'), [
                'url' => 'https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG',
            ])
            ->assertOk();

        $import = $this->actingAs($this->user)
            ->postJson(route('settings.import.apple-music.import-track'), [
                'url' => 'https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG',
                'position' => 1,
                'set_id' => $set->id,
            ]);

        $import->assertOk()->assertJsonPath('success', true);
        $this->assertTrue($import->json('added_to_set'));

        $track = Span::find($import->json('track.id'));
        $this->assertNotNull($track);
        $this->assertTrue($set->fresh()->containsItem($track));
    }

    public function test_import_reuses_existing_artist_album_and_track(): void
    {
        $artist = Span::where('name', 'The Smashing Pumpkins')->where('type_id', 'band')->first()
            ?? Span::create([
                'name' => 'The Smashing Pumpkins',
                'type_id' => 'band',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'private',
            ]);
        $album = Span::where('name', 'Pisces Iscariot')->where('metadata->subtype', 'album')->first()
            ?? Span::create([
                'name' => 'Pisces Iscariot',
                'type_id' => 'thing',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'public',
                'metadata' => [
                    'subtype' => 'album',
                    'musicbrainz_id' => 'pisces-mbid',
                ],
            ]);
        $track = Span::where('metadata->musicbrainz_id', 'b35c227f-9840-4e0e-acd2-d9cebd1d041e')->first()
            ?? Span::create([
                'name' => 'Landslide',
                'type_id' => 'thing',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'public',
                'metadata' => [
                    'subtype' => 'track',
                    'musicbrainz_id' => 'b35c227f-9840-4e0e-acd2-d9cebd1d041e',
                ],
            ]);
        $otherTrack = Span::where('metadata->musicbrainz_id', 'fleetwood-landslide')->first()
            ?? Span::create([
                'name' => 'Landslide',
                'type_id' => 'thing',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'public',
                'metadata' => [
                    'subtype' => 'track',
                    'musicbrainz_id' => 'fleetwood-landslide',
                ],
            ]);

        if (!Connection::where('parent_id', $artist->id)->where('child_id', $album->id)->where('type_id', 'created')->exists()) {
            $this->connect($artist, $album, 'created');
        }
        if (!Connection::where('parent_id', $album->id)->where('child_id', $track->id)->where('type_id', 'contains')->exists()) {
            $this->connect($album, $track, 'contains');
        }

        $artistCount = Span::where('name', 'The Smashing Pumpkins')->where('type_id', 'band')->count();
        $pumpkinsTrackCount = Span::where('metadata->subtype', 'track')
            ->where('name', 'Landslide')
            ->where('metadata->musicbrainz_id', 'b35c227f-9840-4e0e-acd2-d9cebd1d041e')
            ->count();

        $this->fakeAppleMusicAndWikidata();

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Landslide',
            'artist_name' => 'The Smashing Pumpkins',
            'album_name' => 'Gish',
        ], $this->user);

        $this->assertTrue($result['success']);
        $this->assertSame($artist->id, $result['artist']['id']);
        $this->assertSame($track->id, $result['track']['id']);
        $this->assertNotSame($otherTrack->id, $result['track']['id']);
        $this->assertSame($artistCount, Span::where('name', 'The Smashing Pumpkins')->where('type_id', 'band')->count());
        $this->assertSame($pumpkinsTrackCount, Span::where('metadata->subtype', 'track')->where('name', 'Landslide')->where('metadata->musicbrainz_id', 'b35c227f-9840-4e0e-acd2-d9cebd1d041e')->count());
        $this->assertSame('Q184217', $artist->fresh()->metadata['wikidata_id']);
    }

    public function test_import_reuses_an_existing_track_album_when_the_playlist_album_is_a_compilation(): void
    {
        $artist = Span::where('name', 'The Smashing Pumpkins')->where('type_id', 'band')->first()
            ?? Span::create([
                'name' => 'The Smashing Pumpkins',
                'type_id' => 'band',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'private',
            ]);
        $album = Span::where('name', 'Pisces Iscariot')->where('metadata->subtype', 'album')->first()
            ?? Span::create([
                'name' => 'Pisces Iscariot',
                'type_id' => 'thing',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'public',
                'metadata' => [
                    'subtype' => 'album',
                    'musicbrainz_id' => 'pisces-mbid',
                ],
            ]);
        $track = Span::where('metadata->musicbrainz_id', 'b35c227f-9840-4e0e-acd2-d9cebd1d041e')->first()
            ?? Span::create([
                'name' => 'Landslide',
                'type_id' => 'thing',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'public',
                'metadata' => [
                    'subtype' => 'track',
                    'musicbrainz_id' => 'b35c227f-9840-4e0e-acd2-d9cebd1d041e',
                ],
            ]);

        if (!Connection::where('parent_id', $artist->id)->where('child_id', $album->id)->where('type_id', 'created')->exists()) {
            $this->connect($artist, $album, 'created');
        }
        if (!Connection::where('parent_id', $album->id)->where('child_id', $track->id)->where('type_id', 'contains')->exists()) {
            $this->connect($album, $track, 'contains');
        }

        $this->fakeAppleMusicAndWikidata();

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Landslide',
            'artist_name' => 'The Smashing Pumpkins',
            'album_name' => 'Rotten Apples: Greatest Hits',
        ], $this->user);

        $this->assertTrue($result['success']);
        $this->assertSame($track->id, $result['track']['id']);
        $this->assertNotNull($result['album']['id'] ?? null);
        $this->assertTrue(
            Connection::where('parent_id', $artist->id)
                ->where('child_id', $result['album']['id'])
                ->where('type_id', 'created')
                ->exists()
        );
        $this->assertSame(0, Span::where('name', 'Rotten Apples: Greatest Hits')->count());
    }

    public function test_import_matches_a_remastered_album_name_to_the_existing_album(): void
    {
        $artist = Span::where('name', 'Nick Drake')->where('type_id', 'person')->first()
            ?? Span::create([
                'name' => 'Nick Drake',
                'type_id' => 'person',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'private',
                'metadata' => ['subtype' => 'public_figure'],
            ]);
        $album = Span::where('name', 'Five Leaves Left')->where('metadata->subtype', 'album')->first()
            ?? Span::create([
                'name' => 'Five Leaves Left',
                'type_id' => 'thing',
                'owner_id' => $this->user->id,
                'updater_id' => $this->user->id,
                'state' => 'placeholder',
                'access_level' => 'public',
                'metadata' => ['subtype' => 'album'],
            ]);
        if (!Connection::where('parent_id', $artist->id)->where('child_id', $album->id)->where('type_id', 'created')->exists()) {
            $this->connect($artist, $album, 'created');
        }

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql') || str_contains($url, 'wikidata.org')) {
                if (($request['action'] ?? '') === 'wbsearchentities' || str_contains($url, 'wbsearchentities')) {
                    return Http::response(['search' => []], 200);
                }
                if (str_contains($url, 'sparql')) {
                    return Http::response(['results' => ['bindings' => []]], 200);
                }

                return Http::response(['entities' => []], 200);
            }

            return Http::response('unexpected ' . $url, 500);
        });

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Saturday Sun',
            'artist_name' => 'Nick Drake',
            'album_name' => 'Five Leaves Left (Remastered)',
        ], $this->user);

        $this->assertTrue($result['success']);
        $this->assertSame($album->id, $result['album']['id']);
        $this->assertSame(1, Span::where('name', 'Five Leaves Left')->where('metadata->subtype', 'album')->count());
        $this->assertSame(0, Span::where('name', 'Five Leaves Left (Remastered)')->count());
    }

    public function test_import_can_reuse_a_starred_band_and_stamp_wikidata_ids(): void
    {
        $artist = Span::create([
            'name' => 'The Magnetic Fields',
            'type_id' => 'band',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'complete',
            'start_year' => 1989,
            'access_level' => 'private',
        ]);
        $starred = Span::create([
            'name' => 'Starred',
            'type_id' => 'set',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'complete',
            'access_level' => 'private',
        ]);
        $this->connect($starred, $artist, 'contains');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                $query = mb_strtolower((string) ($request['query'] ?? ''));
                $id = str_contains($query, 'p658')
                    ? null
                    : (str_contains($query, 'underwear') ? 'Q1234567' : null);

                return Http::response([
                    'results' => [
                        'bindings' => $id ? [
                            ['item' => ['value' => 'http://www.wikidata.org/entity/' . $id]],
                        ] : [],
                    ],
                ], 200);
            }

            if (str_contains($url, 'wikidata.org')) {
                if (($request['action'] ?? '') === 'wbsearchentities') {
                    return Http::response([
                        'search' => [['id' => 'Q746013', 'label' => 'The Magnetic Fields']],
                    ], 200);
                }

                $entities = [];
                foreach (explode('|', (string) ($request['ids'] ?? '')) as $id) {
                    $entities[$id] = match ($id) {
                        'Q746013' => [
                            'id' => 'Q746013',
                            'labels' => ['en' => ['value' => 'The Magnetic Fields']],
                            'descriptions' => ['en' => ['value' => 'American band']],
                            'claims' => [
                                'P31' => [$this->claimId('Q215380')],
                                'P434' => [$this->claimString('magnetic-fields-mbid')],
                                'P571' => [$this->claimDate('+1989-01-01T00:00:00Z', 9)],
                            ],
                        ],
                        'Q1234567' => [
                            'id' => 'Q1234567',
                            'labels' => ['en' => ['value' => 'Underwear']],
                            'claims' => [
                                'P31' => [$this->claimId('Q7366')],
                                'P175' => [$this->claimId('Q746013')],
                            ],
                        ],
                        default => [
                            'id' => $id,
                            'labels' => ['en' => ['value' => $id]],
                            'claims' => [],
                        ],
                    };
                }

                return Http::response(['entities' => $entities], 200);
            }

            return Http::response('unexpected ' . $url, 500);
        });

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Underwear',
            'artist_name' => 'The Magnetic Fields',
            'album_name' => '',
        ], $this->user);

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame($artist->id, $result['artist']['id']);
        $this->assertSame('Q746013', $artist->fresh()->metadata['wikidata_id']);
        $this->assertTrue($starred->fresh()->containsItem($artist));
        $this->assertNull($result['album']);
        $this->assertFalse(
            Connection::where('parent_id', $artist->id)
                ->where('child_id', $result['track']['id'])
                ->where('type_id', 'created')
                ->exists()
        );
    }

    public function test_import_uses_the_spotify_track_page_album_instead_of_connecting_the_track_to_the_artist(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'open.spotify.com/track/')) {
                return Http::response(
                    '<meta property="og:description" content="Kae Tempest · People&#x27;s Faces (Streatham Version) · Song · 2019"/>',
                    200
                );
            }

            if (str_contains($url, 'query.wikidata.org/sparql')) {
                return Http::response(['results' => ['bindings' => []]], 200);
            }

            if (str_contains($url, 'wikidata.org')) {
                if (str_contains($url, 'wbsearchentities') || ($request['action'] ?? '') === 'wbsearchentities') {
                    return Http::response(['search' => []], 200);
                }

                return Http::response(['entities' => []], 200);
            }

            return Http::response('unexpected ' . $url, 500);
        });

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => "People's Faces - Streatham Version",
            'artist_name' => 'Kae Tempest',
            'album_name' => '',
            'spotify_id' => '74rS628M7SR9SV8iOZK23l',
        ], $this->user);

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame("People's Faces (Streatham Version)", $result['album']['name']);

        $artist = Span::find($result['artist']['id']);
        $album = Span::find($result['album']['id']);
        $track = Span::find($result['track']['id']);
        $this->assertTrue(
            Connection::where('parent_id', $artist->id)
                ->where('child_id', $album->id)
                ->where('type_id', 'created')
                ->exists()
        );
        $this->assertTrue(
            Connection::where('parent_id', $album->id)
                ->where('child_id', $track->id)
                ->where('type_id', 'contains')
                ->exists()
        );
        $this->assertFalse(
            Connection::where('parent_id', $artist->id)
                ->where('child_id', $track->id)
                ->where('type_id', 'created')
                ->exists()
        );
    }

    public function test_import_finds_the_album_from_wikidata_when_the_playlist_has_no_album_name(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                $query = mb_strtolower((string) ($request['query'] ?? ''));
                if (str_contains($query, 'p658') && str_contains($query, 'q124538623')) {
                    return Http::response([
                        'results' => [
                            'bindings' => [
                                ['album' => ['value' => 'http://www.wikidata.org/entity/Q1091433']],
                            ],
                        ],
                    ], 200);
                }

                $id = str_contains($query, 'landslide')
                    ? 'Q124538623'
                    : (str_contains($query, 'smashing pumpkins') ? 'Q184217' : null);

                return Http::response([
                    'results' => [
                        'bindings' => $id ? [
                            ['item' => ['value' => 'http://www.wikidata.org/entity/' . $id]],
                        ] : [],
                    ],
                ], 200);
            }

            if (str_contains($url, 'wikidata.org')) {
                if (($request['action'] ?? '') === 'wbsearchentities') {
                    return Http::response([
                        'search' => $this->wikidataSearchResults((string) ($request['search'] ?? '')),
                    ], 200);
                }

                if (($request['action'] ?? '') === 'wbgetentities') {
                    $entities = [];
                    foreach (explode('|', (string) ($request['ids'] ?? '')) as $id) {
                        if ($id === 'Q1091433') {
                            $entities[$id] = [
                                'id' => 'Q1091433',
                                'labels' => ['en' => ['value' => 'Pisces Iscariot']],
                                'claims' => [
                                    'P31' => [$this->claimId('Q482994')],
                                    'P175' => [$this->claimId('Q184217')],
                                ],
                            ];
                            continue;
                        }
                        if ($id !== '') {
                            $entities[$id] = $this->wikidataEntity($id);
                        }
                    }

                    return Http::response(['entities' => $entities], 200);
                }
            }

            return Http::response('unexpected ' . $url, 500);
        });

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Landslide',
            'artist_name' => 'The Smashing Pumpkins',
            'album_name' => '',
        ], $this->user);

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame('Gish', $result['album']['name']);
        $this->assertTrue(
            Connection::where('parent_id', $result['artist']['id'])
                ->where('child_id', $result['album']['id'])
                ->where('type_id', 'created')
                ->exists()
        );
        $this->assertTrue(
            Connection::where('parent_id', $result['album']['id'])
                ->where('child_id', $result['track']['id'])
                ->where('type_id', 'contains')
                ->exists()
        );
        $this->assertFalse(
            Connection::where('parent_id', $result['artist']['id'])
                ->where('child_id', $result['track']['id'])
                ->where('type_id', 'created')
                ->exists()
        );
    }

    public function test_import_can_reuse_a_band_that_already_has_a_mistaken_employment_connection(): void
    {
        $person = Span::create([
            'name' => 'Jarvis Cocker',
            'type_id' => 'person',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'complete',
            'start_year' => 1963,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $artist = Span::create([
            'name' => 'Pulp',
            'type_id' => 'band',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'complete',
            'start_year' => 1978,
            'access_level' => 'private',
        ]);
        $this->insertUncheckedConnection($person, $artist, 'employment');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                return Http::response(['results' => ['bindings' => []]], 200);
            }

            if (str_contains($url, 'wikidata.org')) {
                if (($request['action'] ?? '') === 'wbsearchentities') {
                    $search = mb_strtolower((string) ($request['search'] ?? ''));
                    if (str_contains($search, 'pulp')) {
                        return Http::response([
                            'search' => [['id' => 'Q192668', 'label' => 'Pulp']],
                        ], 200);
                    }

                    return Http::response(['search' => []], 200);
                }

                $entities = [];
                foreach (explode('|', (string) ($request['ids'] ?? '')) as $id) {
                    $entities[$id] = $id === 'Q192668' ? [
                        'id' => 'Q192668',
                        'labels' => ['en' => ['value' => 'Pulp']],
                        'descriptions' => ['en' => ['value' => 'English rock band']],
                        'claims' => [
                            'P31' => [$this->claimId('Q215380')],
                            'P434' => [$this->claimString('pulp-mbid')],
                            'P571' => [$this->claimDate('+1978-01-01T00:00:00Z', 9)],
                        ],
                    ] : [
                        'id' => $id,
                        'labels' => ['en' => ['value' => $id]],
                        'claims' => [],
                    ];
                }

                return Http::response(['entities' => $entities], 200);
            }

            return Http::response('unexpected ' . $url, 500);
        });

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Something Changed',
            'artist_name' => 'Pulp',
            'album_name' => 'Different Class',
        ], $this->user);

        $this->assertTrue($result['success'], $result['error'] ?? '');
        $this->assertSame($artist->id, $result['artist']['id']);
        $this->assertSame('Q192668', $artist->fresh()->metadata['wikidata_id']);
        $this->assertTrue(
            Connection::where('parent_id', $person->id)
                ->where('child_id', $artist->id)
                ->where('type_id', 'employment')
                ->exists()
        );
    }

    public function test_import_falls_back_to_playlist_data_when_wikidata_has_no_match(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                return Http::response(['results' => ['bindings' => []]], 200);
            }

            if (str_contains($url, 'wikidata.org')) {
                if (str_contains($url, 'wbsearchentities')) {
                    return Http::response(['search' => []], 200);
                }

                return Http::response(['entities' => []], 200);
            }

            return Http::response('unexpected ' . $url, 500);
        });

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'The Garden',
            'artist_name' => 'Jack Northover',
            'album_name' => 'Home Recordings',
        ], $this->user);

        $this->assertTrue($result['success']);
        $this->assertSame('playlist', $result['source']);
        $this->assertSame('Jack Northover', $result['artist']['name']);
        $this->assertSame('Home Recordings', $result['album']['name']);
        $this->assertSame('The Garden', $result['track']['name']);
        $this->assertSame(1, Span::where('name', 'Jack Northover')->count());
    }

    public function test_import_matches_a_collaboration_credit_to_the_primary_artist(): void
    {
        $this->fakeAppleMusicAndWikidata();

        $result = app(AppleMusicPlaylistImportService::class)->importTrack([
            'title' => 'Landslide (Remastered)',
            'artist_name' => 'The Smashing Pumpkins & Billy Corgan',
            'album_name' => 'Gish',
        ], $this->user);

        $this->assertTrue($result['success']);
        $this->assertSame('Landslide', $result['track']['name']);
        $this->assertSame('The Smashing Pumpkins', $result['artist']['name']);
    }

    private function fakeAppleMusicAndWikidata(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'music.apple.com')) {
                return Http::response(
                    file_get_contents(base_path('tests/Fixtures/apple-music-playlist.html')),
                    200
                );
            }

            if (str_contains($url, 'query.wikidata.org/sparql')) {
                $query = mb_strtolower((string) ($request['query'] ?? ''));
                $id = str_contains($query, 'p658')
                    ? null
                    : (str_contains($query, 'gish')
                        ? 'Q1128899'
                        : (str_contains($query, 'landslide')
                            ? 'Q124538623'
                            : (str_contains($query, 'smashing pumpkins') ? 'Q184217' : null)));

                return Http::response([
                    'results' => [
                        'bindings' => $id ? [
                            ['item' => ['value' => 'http://www.wikidata.org/entity/' . $id]],
                        ] : [],
                    ],
                ], 200);
            }

            if (str_contains($url, 'wikidata.org')) {
                if (($request['action'] ?? '') === 'wbsearchentities') {
                    return Http::response([
                        'search' => $this->wikidataSearchResults((string) ($request['search'] ?? '')),
                    ], 200);
                }

                if (($request['action'] ?? '') === 'wbgetentities') {
                    $entities = [];
                    foreach (explode('|', (string) ($request['ids'] ?? '')) as $id) {
                        if ($id !== '') {
                            $entities[$id] = $this->wikidataEntity($id);
                        }
                    }

                    return Http::response(['entities' => $entities], 200);
                }
            }

            return Http::response('unexpected ' . $url, 500);
        });
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function wikidataSearchResults(string $search): array
    {
        $search = mb_strtolower($search);

        if (str_contains($search, 'smashing pumpkins') && !str_contains($search, 'landslide') && !str_contains($search, 'gish')) {
            return [['id' => 'Q184217', 'label' => 'The Smashing Pumpkins']];
        }

        if (str_contains($search, 'landslide')) {
            return [
                ['id' => 'Q3392431', 'label' => 'Landslide'],
                ['id' => 'Q124538623', 'label' => 'Landslide'],
            ];
        }

        if (str_contains($search, 'gish')) {
            return [['id' => 'Q1128899', 'label' => 'Gish']];
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function wikidataEntity(string $id): array
    {
        return match ($id) {
            'Q184217' => [
                'id' => 'Q184217',
                'labels' => ['en' => ['value' => 'The Smashing Pumpkins']],
                'descriptions' => ['en' => ['value' => 'American alternative rock band']],
                'claims' => [
                    'P31' => [$this->claimId('Q215380')],
                    'P434' => [$this->claimString('ba0d6274-db14-4ef5-b28d-657ebde1a396')],
                    'P571' => [$this->claimDate('+1988-01-01T00:00:00Z', 9)],
                ],
            ],
            'Q3392431' => [
                'id' => 'Q3392431',
                'labels' => ['en' => ['value' => 'Landslide']],
                'descriptions' => ['en' => ['value' => 'original song written and composed by Stevie Nicks']],
                'claims' => [
                    'P31' => [$this->claimId('Q7366')],
                    'P175' => [$this->claimId('Q14397')],
                ],
            ],
            'Q14397' => [
                'id' => 'Q14397',
                'labels' => ['en' => ['value' => 'Fleetwood Mac']],
                'claims' => [
                    'P31' => [$this->claimId('Q215380')],
                ],
            ],
            'Q124538623' => [
                'id' => 'Q124538623',
                'labels' => ['en' => ['value' => 'Landslide']],
                'descriptions' => ['en' => ['value' => 'vocal track by The Smashing Pumpkins']],
                'claims' => [
                    'P31' => [$this->claimId('Q55850593')],
                    'P175' => [$this->claimId('Q184217')],
                    'P4404' => [$this->claimString('b35c227f-9840-4e0e-acd2-d9cebd1d041e')],
                    'P361' => [$this->claimId('Q1128899')],
                ],
            ],
            'Q1128899' => [
                'id' => 'Q1128899',
                'labels' => ['en' => ['value' => 'Gish']],
                'descriptions' => ['en' => ['value' => '1991 studio album by the Smashing Pumpkins']],
                'claims' => [
                    'P31' => [$this->claimId('Q482994')],
                    'P175' => [$this->claimId('Q184217')],
                    'P436' => [$this->claimString('4ac82f0b-1532-3734-80d7-5c02265197aa')],
                    'P577' => [$this->claimDate('+1991-05-28T00:00:00Z', 11)],
                ],
            ],
            default => [
                'id' => $id,
                'labels' => ['en' => ['value' => $id]],
                'claims' => [],
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function claimId(string $id): array
    {
        return [
            'rank' => 'normal',
            'mainsnak' => [
                'datavalue' => [
                    'value' => ['id' => $id],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function claimString(string $value): array
    {
        return [
            'rank' => 'normal',
            'mainsnak' => [
                'datavalue' => [
                    'value' => $value,
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function claimDate(string $time, int $precision): array
    {
        return [
            'rank' => 'normal',
            'mainsnak' => [
                'datavalue' => [
                    'value' => [
                        'time' => $time,
                        'precision' => $precision,
                    ],
                ],
            ],
        ];
    }

    private function connect(Span $parent, Span $child, string $typeId): void
    {
        $connectionSpan = Span::create([
            'name' => $parent->name . ' ' . $typeId . ' ' . $child->name,
            'type_id' => 'connection',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'placeholder',
            'access_level' => 'private',
        ]);

        Connection::create([
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $typeId,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function insertUncheckedConnection(Span $parent, Span $child, string $typeId): void
    {
        $connectionSpan = Span::create([
            'name' => $parent->name . ' ' . $typeId . ' ' . $child->name,
            'type_id' => 'connection',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'state' => 'placeholder',
            'access_level' => 'private',
        ]);

        DB::table('connections')->insert([
            'id' => (string) Str::uuid(),
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $typeId,
            'connection_span_id' => $connectionSpan->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

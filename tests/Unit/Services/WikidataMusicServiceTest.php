<?php

namespace Tests\Unit\Services;

use App\Services\WikidataMusicService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WikidataMusicServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_resolves_the_smashing_pumpkins_landslide_rather_than_the_fleetwood_mac_song(): void
    {
        $this->fakeWikidata();

        $service = app(WikidataMusicService::class);
        $artist = $service->resolveArtist('The Smashing Pumpkins');
        $song = $service->resolveSong('Landslide', 'The Smashing Pumpkins', $artist['wikidata_id'] ?? null);
        $album = $service->resolveAlbum('Gish', 'The Smashing Pumpkins', $artist['wikidata_id'] ?? null);

        $this->assertSame('Q184217', $artist['wikidata_id']);
        $this->assertSame('band', $artist['type_id']);
        $this->assertSame('Q124538623', $song['wikidata_id']);
        $this->assertSame('Q1128899', $album['wikidata_id']);
    }

    public function test_search_fallback_still_picks_the_artist_track_when_sparql_is_empty(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                return Http::response(['results' => ['bindings' => []]], 200);
            }

            if (($request['action'] ?? '') === 'wbsearchentities') {
                return Http::response([
                    'search' => [
                        ['id' => 'Q3392431'],
                        ['id' => 'Q124538623'],
                    ],
                ], 200);
            }

            return Http::response([
                'entities' => $this->entitiesForIds((string) ($request['ids'] ?? '')),
            ], 200);
        });

        $song = app(WikidataMusicService::class)->resolveSong('Landslide', 'The Smashing Pumpkins', 'Q184217');

        $this->assertSame('Q124538623', $song['wikidata_id']);
    }

    public function test_finds_the_album_from_a_wikidata_track_list_when_the_song_has_no_album_claim(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                $query = (string) ($request['query'] ?? '');
                $id = str_contains($query, 'P658') && str_contains($query, 'Q124538623')
                    ? 'Q1091433'
                    : null;

                return Http::response([
                    'results' => [
                        'bindings' => $id ? [
                            ['album' => ['value' => 'http://www.wikidata.org/entity/' . $id]],
                        ] : [],
                    ],
                ], 200);
            }

            return Http::response([
                'entities' => $this->entitiesForIds((string) ($request['ids'] ?? '')),
            ], 200);
        });

        $album = app(WikidataMusicService::class)->albumForSong([
            'wikidata_id' => 'Q124538623',
            'album_ids' => [],
        ], 'The Smashing Pumpkins', 'Q184217');

        $this->assertSame('Q1091433', $album['wikidata_id']);
        $this->assertSame('Pisces Iscariot', $album['name']);
    }

    public function test_resolves_the_musician_when_several_people_share_a_name(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (($request['action'] ?? '') === 'wbsearchentities') {
                return Http::response([
                    'search' => [
                        ['id' => 'Q211588'],
                        ['id' => 'Q3339735'],
                    ],
                ], 200);
            }

            return Http::response([
                'entities' => $this->entitiesForIds((string) ($request['ids'] ?? '')),
            ], 200);
        });

        $artist = app(WikidataMusicService::class)->resolveArtist('Nick Drake');

        $this->assertSame('Q211588', $artist['wikidata_id']);
        $this->assertSame('person', $artist['type_id']);
    }

    private function fakeWikidata(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_contains($url, 'query.wikidata.org/sparql')) {
                $query = mb_strtolower((string) ($request['query'] ?? ''));
                $id = str_contains($query, 'gish')
                    ? 'Q1128899'
                    : (str_contains($query, 'landslide') ? 'Q124538623' : 'Q184217');

                return Http::response([
                    'results' => [
                        'bindings' => [
                            ['item' => ['value' => 'http://www.wikidata.org/entity/' . $id]],
                        ],
                    ],
                ], 200);
            }

            if (($request['action'] ?? '') === 'wbsearchentities') {
                $search = mb_strtolower((string) ($request['search'] ?? ''));
                if (str_contains($search, 'smashing pumpkins')) {
                    return Http::response(['search' => [['id' => 'Q184217']]], 200);
                }

                return Http::response([
                    'search' => [
                        ['id' => 'Q3392431'],
                        ['id' => 'Q124538623'],
                    ],
                ], 200);
            }

            return Http::response([
                'entities' => $this->entitiesForIds((string) ($request['ids'] ?? '')),
            ], 200);
        });
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function entitiesForIds(string $ids): array
    {
        $entities = [];
        foreach (explode('|', $ids) as $id) {
            $entities[$id] = $this->entity($id);
        }

        return $entities;
    }

    /**
     * @return array<string, mixed>
     */
    private function entity(string $id): array
    {
        return match ($id) {
            'Q184217' => [
                'id' => 'Q184217',
                'labels' => ['en' => ['value' => 'The Smashing Pumpkins']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q215380']]]]],
                ],
            ],
            'Q3392431' => [
                'id' => 'Q3392431',
                'labels' => ['en' => ['value' => 'Landslide']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q7366']]]]],
                    'P175' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q14397']]]]],
                ],
            ],
            'Q14397' => [
                'id' => 'Q14397',
                'labels' => ['en' => ['value' => 'Fleetwood Mac']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q215380']]]]],
                ],
            ],
            'Q124538623' => [
                'id' => 'Q124538623',
                'labels' => ['en' => ['value' => 'Landslide']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q55850593']]]]],
                    'P175' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q184217']]]]],
                    'P4404' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => 'b35c227f-9840-4e0e-acd2-d9cebd1d041e']]]],
                ],
            ],
            'Q211588' => [
                'id' => 'Q211588',
                'labels' => ['en' => ['value' => 'Nick Drake']],
                'descriptions' => ['en' => ['value' => 'British musician (1948–1974)']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q5']]]]],
                    'P434' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => '99ea432a-e3d8-42cb-9d5e-db316a6a8458']]]],
                ],
            ],
            'Q3339735' => [
                'id' => 'Q3339735',
                'labels' => ['en' => ['value' => 'Nick Drake']],
                'descriptions' => ['en' => ['value' => 'British poet and author (1961-)']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q5']]]]],
                    'P434' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => 'c57ebf38-079f-40a1-abee-2fee4c276d00']]]],
                ],
            ],
            'Q1128899' => [
                'id' => 'Q1128899',
                'labels' => ['en' => ['value' => 'Gish']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q482994']]]]],
                    'P175' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q184217']]]]],
                    'P436' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => '4ac82f0b-1532-3734-80d7-5c02265197aa']]]],
                ],
            ],
            'Q1091433' => [
                'id' => 'Q1091433',
                'labels' => ['en' => ['value' => 'Pisces Iscariot']],
                'claims' => [
                    'P31' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q482994']]]]],
                    'P175' => [['rank' => 'normal', 'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q184217']]]]],
                ],
            ],
            default => [
                'id' => $id,
                'labels' => ['en' => ['value' => $id]],
                'claims' => [],
            ],
        };
    }
}

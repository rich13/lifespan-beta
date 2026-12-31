<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NasaSpaceflightImportTest extends TestCase
{
    protected bool $requiresPerTestIsolation = true;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_guest_and_non_admin_cannot_open_the_importer(): void
    {
        $this->get('/admin/import/nasa')->assertRedirect();

        $user = User::factory()->create(['is_admin' => false]);
        $this->actingAs($user)
            ->get('/admin/import/nasa')
            ->assertForbidden();
    }

    public function test_admin_can_open_the_importer_and_see_curated_programmes(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.import.nasa.index'))
            ->assertOk()
            ->assertSee('Project Mercury', false)
            ->assertSee('Apollo program', false)
            ->assertSee('Space Shuttle program', false)
            ->assertSee('Artemis program', false);
    }

    public function test_programme_preview_lists_missions_from_wikidata(): void
    {
        $this->fakeWikidata();

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.programme'), [
                'programme_id' => 'Q46611',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.programme.name', 'Apollo program')
            ->assertJsonPath('data.missions.0.id', 'Q43653')
            ->assertJsonPath('data.missions.0.name', 'Apollo 11');
    }

    public function test_mission_preview_maps_apollo_11_crew_vehicles_and_places(): void
    {
        $this->fakeWikidata();

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.mission'), [
                'mission_id' => 'Q43653',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.mission.name', 'Apollo 11')
            ->assertJsonPath('data.mission.outcome', 'completed');

        $crew = collect($response->json('data.crew'))->pluck('name')->all();
        $this->assertContains('Neil Armstrong', $crew);

        $vessels = collect($response->json('data.vessels'))->pluck('name')->all();
        $this->assertContains('Eagle', $vessels);

        $places = collect($response->json('data.places'));
        $this->assertTrue($places->contains(fn ($place) => ($place['id'] ?? null) === 'Q405'));
        $this->assertSame('celestial_body', $places->firstWhere('id', 'Q405')['subtype'] ?? null);
    }

    public function test_importing_apollo_11_creates_the_programme_journey_graph(): void
    {
        $this->fakeWikidata();

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.import-mission'), [
                'mission_id' => 'Q43653',
                'programme_id' => 'Q46611',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $nasa = Span::query()->where('type_id', 'organisation')->whereJsonContains('metadata->wikidata_id', 'Q23548')->first();
        $programme = Span::query()->where('type_id', 'project')->whereJsonContains('metadata->wikidata_id', 'Q46611')->first();
        $journey = Span::query()->where('type_id', 'journey')->whereJsonContains('metadata->wikidata_id', 'Q43653')->first();
        $armstrong = Span::query()->where('type_id', 'person')->whereJsonContains('metadata->wikidata_id', 'Q1615')->first();
        $eagle = Span::query()->where('type_id', 'thing')->whereJsonContains('metadata->wikidata_id', 'Q192725')->first();
        $moon = Span::query()->where('type_id', 'place')->whereJsonContains('metadata->wikidata_id', 'Q405')->first();
        $launchSite = Span::query()->where('type_id', 'place')->whereJsonContains('metadata->wikidata_id', 'Q188507')->first();

        $this->assertNotNull($nasa);
        $this->assertSame('agency', $nasa->metadata['subtype'] ?? null);
        $this->assertNotNull($programme);
        $this->assertSame('programme', $programme->metadata['subtype'] ?? null);
        $this->assertNotNull($journey);
        $this->assertSame('spaceflight', $journey->metadata['subtype'] ?? null);
        $this->assertSame(1969, $journey->start_year);
        $this->assertSame('completed', $journey->metadata['outcome'] ?? null);
        $this->assertNotNull($armstrong);
        $this->assertSame('public_figure', $armstrong->metadata['subtype'] ?? null);
        $this->assertNotNull($eagle);
        $this->assertSame('vehicle', $eagle->metadata['subtype'] ?? null);
        $this->assertNotNull($moon);
        $this->assertTrue($moon->isCelestialBody());
        $this->assertNotNull($launchSite);

        $this->assertTrue(Connection::where('type_id', 'run_by')->where('parent_id', $programme->id)->where('child_id', $nasa->id)->exists());
        $this->assertTrue(Connection::where('type_id', 'part_of')->where('parent_id', $journey->id)->where('child_id', $programme->id)->exists());
        $this->assertTrue(Connection::where('type_id', 'participation')->where('parent_id', $armstrong->id)->where('child_id', $journey->id)->exists());
        $this->assertTrue(Connection::where('type_id', 'aboard')->where('parent_id', $journey->id)->where('child_id', $eagle->id)->exists());
        $this->assertTrue(Connection::where('type_id', 'travel')->where('parent_id', $journey->id)->where('child_id', $moon->id)->exists());
        $this->assertTrue(Connection::where('type_id', 'travel')->where('parent_id', $journey->id)->where('child_id', $launchSite->id)->exists());

        $this->assertNotEmpty($journey->sources);
        $this->assertSame('https://en.wikipedia.org/wiki/Apollo_11', $journey->sources[0]['url'] ?? null);
    }

    public function test_reimport_matches_existing_wikidata_spans_instead_of_duplicating_them(): void
    {
        $this->fakeWikidata();

        $existingNasa = Span::factory()->create([
            'name' => 'NASA',
            'type_id' => 'organisation',
            'owner_id' => $this->admin->id,
            'updater_id' => $this->admin->id,
            'state' => 'placeholder',
            'metadata' => ['wikidata_id' => 'Q23548'],
        ]);
        $existingProgramme = Span::factory()->create([
            'name' => 'Apollo program',
            'type_id' => 'project',
            'owner_id' => $this->admin->id,
            'updater_id' => $this->admin->id,
            'state' => 'placeholder',
            'metadata' => ['wikidata_id' => 'Q46611'],
        ]);
        $existingJourney = Span::factory()->create([
            'name' => 'Apollo 11',
            'type_id' => 'journey',
            'owner_id' => $this->admin->id,
            'updater_id' => $this->admin->id,
            'metadata' => ['subtype' => 'spaceflight', 'wikidata_id' => 'Q43653'],
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.import-mission'), [
                'mission_id' => 'Q43653',
                'programme_id' => 'Q46611',
            ])
            ->assertOk();

        $this->assertSame(1, Span::where('type_id', 'organisation')->whereJsonContains('metadata->wikidata_id', 'Q23548')->count());
        $this->assertSame(1, Span::where('type_id', 'project')->whereJsonContains('metadata->wikidata_id', 'Q46611')->count());
        $this->assertSame(1, Span::where('type_id', 'journey')->whereJsonContains('metadata->wikidata_id', 'Q43653')->count());
        $this->assertSame($existingNasa->id, Span::whereJsonContains('metadata->wikidata_id', 'Q23548')->value('id'));
        $this->assertSame('agency', $existingNasa->fresh()->metadata['subtype'] ?? null);
        $this->assertSame('programme', $existingProgramme->fresh()->metadata['subtype'] ?? null);
        $this->assertSame($existingJourney->id, Span::where('type_id', 'journey')->whereJsonContains('metadata->wikidata_id', 'Q43653')->value('id'));
        $this->assertTrue(Connection::where('type_id', 'run_by')->where('parent_id', $existingProgramme->id)->where('child_id', $existingNasa->id)->exists());
    }

    public function test_aboard_requires_vehicle_subtype_and_import_sets_it(): void
    {
        $this->fakeWikidata();

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.import-mission'), [
                'mission_id' => 'Q43653',
                'programme_id' => 'Q46611',
            ])
            ->assertOk();

        $eagle = Span::query()->where('type_id', 'thing')->whereJsonContains('metadata->wikidata_id', 'Q192725')->first();
        $this->assertNotNull($eagle);
        $this->assertSame('vehicle', $eagle->metadata['subtype'] ?? null);
    }

    public function test_programme_import_runs_in_the_background_and_creates_missions(): void
    {
        $this->fakeWikidata();

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.import-programme'), [
                'programme_id' => 'Q46611',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->actingAs($this->admin)
            ->getJson(route('admin.import.nasa.status'))
            ->assertOk()
            ->assertJsonPath('job_status', 'completed');

        $this->assertTrue(
            Span::query()->where('type_id', 'journey')->whereJsonContains('metadata->wikidata_id', 'Q43653')->exists()
        );
    }

    public function test_unknown_programme_is_rejected(): void
    {
        $this->actingAs($this->admin)
            ->postJson(route('admin.import.nasa.programme'), [
                'programme_id' => 'Q42',
            ])
            ->assertStatus(422);
    }

    private function fakeWikidata(): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'query.wikidata.org/sparql')) {
                return Http::response([
                    'results' => [
                        'bindings' => [
                            [
                                'mission' => ['value' => 'http://www.wikidata.org/entity/Q43653'],
                                'missionLabel' => ['value' => 'Apollo 11'],
                                'launchDate' => ['value' => '1969-07-16T00:00:00Z'],
                            ],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, 'en.wikipedia.org')) {
                $title = $request['titles'] ?? 'Article';

                return Http::response([
                    'query' => [
                        'pages' => [
                            '1' => [
                                'title' => $title,
                                'extract' => $title.' Wikipedia extract.',
                            ],
                        ],
                    ],
                ]);
            }

            if (str_contains($url, 'wikidata.org')) {
                $ids = preg_split('/\|/', (string) ($request['ids'] ?? '')) ?: [];
                $entities = [];
                foreach ($ids as $id) {
                    if ($id === '') {
                        continue;
                    }
                    $entities[$id] = $this->entity($id);
                }

                return Http::response(['entities' => $entities]);
            }

            if (str_contains($url, 'nominatim')) {
                return Http::response([]);
            }

            return Http::response(['error' => 'unexpected '.$url], 500);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function entity(string $id): array
    {
        $claimId = fn (string $qid) => [[
            'mainsnak' => ['datavalue' => ['value' => ['id' => $qid]]],
        ]];
        $claimDate = fn (string $time) => [[
            'mainsnak' => ['datavalue' => ['value' => ['time' => $time, 'precision' => 11]]],
        ]];

        return match ($id) {
            'Q23548' => [
                'id' => 'Q23548',
                'labels' => ['en' => ['value' => 'National Aeronautics and Space Administration']],
                'descriptions' => ['en' => ['value' => 'American space agency']],
                'claims' => [
                    'P571' => $claimDate('+1958-07-29T00:00:00Z'),
                ],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'NASA']],
            ],
            'Q46611' => [
                'id' => 'Q46611',
                'labels' => ['en' => ['value' => 'Apollo program']],
                'descriptions' => ['en' => ['value' => 'American human spaceflight program']],
                'claims' => [
                    'P580' => $claimDate('+1961-01-01T00:00:00Z'),
                    'P582' => $claimDate('+1972-01-01T00:00:00Z'),
                    'P137' => $claimId('Q23548'),
                    'P3712' => $claimId('Q193589'),
                ],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'Apollo program']],
            ],
            'Q193589' => [
                'id' => 'Q193589',
                'labels' => ['en' => ['value' => 'Moon landing']],
                'claims' => [],
            ],
            'Q43653' => [
                'id' => 'Q43653',
                'labels' => ['en' => ['value' => 'Apollo 11']],
                'descriptions' => ['en' => ['value' => 'first Moon landing']],
                'claims' => [
                    'P31' => $claimId('Q752783'),
                    'P361' => $claimId('Q46611'),
                    'P619' => $claimDate('+1969-07-16T00:00:00Z'),
                    'P620' => $claimDate('+1969-07-24T00:00:00Z'),
                    'P1029' => $claimId('Q1615'),
                    'P1876' => $claimId('Q192725'),
                    'P1427' => $claimId('Q188507'),
                    'P522' => $claimId('Q663611'),
                    'P793' => [[
                        'mainsnak' => ['datavalue' => ['value' => ['id' => 'Q495307']]],
                        'qualifiers' => [
                            'P276' => [['datavalue' => ['value' => ['id' => 'Q405']]]],
                        ],
                    ]],
                ],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'Apollo 11']],
            ],
            'Q1615' => [
                'id' => 'Q1615',
                'labels' => ['en' => ['value' => 'Neil Armstrong']],
                'descriptions' => ['en' => ['value' => 'American astronaut']],
                'claims' => [
                    'P31' => $claimId('Q5'),
                    'P569' => $claimDate('+1930-08-05T00:00:00Z'),
                    'P570' => $claimDate('+2012-08-25T00:00:00Z'),
                ],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'Neil Armstrong']],
            ],
            'Q192725' => [
                'id' => 'Q192725',
                'labels' => ['en' => ['value' => 'Eagle']],
                'descriptions' => ['en' => ['value' => 'Apollo 11 lunar module']],
                'claims' => [],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'Apollo Lunar Module Eagle']],
            ],
            'Q188507' => [
                'id' => 'Q188507',
                'labels' => ['en' => ['value' => 'Kennedy Space Center Launch Complex 39A']],
                'descriptions' => ['en' => ['value' => 'launch pad']],
                'claims' => [
                    'P625' => [[
                        'mainsnak' => ['datavalue' => ['value' => ['latitude' => 28.608, 'longitude' => -80.604]]],
                    ]],
                ],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'Kennedy Space Center Launch Complex 39A']],
            ],
            'Q405' => [
                'id' => 'Q405',
                'labels' => ['en' => ['value' => 'Moon']],
                'descriptions' => ['en' => ['value' => 'natural satellite of Earth']],
                'claims' => [
                    'P31' => $claimId('Q2537'),
                ],
                'sitelinks' => ['enwiki' => ['site' => 'enwiki', 'title' => 'Moon']],
            ],
            'Q663611' => [
                'id' => 'Q663611',
                'labels' => ['en' => ['value' => 'lunar orbit']],
                'claims' => [],
            ],
            default => [
                'id' => $id,
                'labels' => ['en' => ['value' => $id]],
                'descriptions' => ['en' => ['value' => '']],
                'claims' => [],
                'sitelinks' => [],
            ],
        };
    }
}

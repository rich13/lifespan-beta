<?php

namespace Tests\Feature;

use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\SpanType;
use App\Services\PlaceGeometryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlaceOhmBoundaryTest extends TestCase
{
    private array $polygon = [
        'type' => 'Polygon',
        'coordinates' => [
            [[-0.15, 51.50], [-0.13, 51.50], [-0.13, 51.52], [-0.15, 51.52], [-0.15, 51.50]],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        SpanType::firstOrCreate(
            ['type_id' => 'place'],
            ['name' => 'Place', 'description' => 'A location or place']
        );
        SpanType::firstOrCreate(
            ['type_id' => 'geometry'],
            [
                'name' => 'Geometry',
                'description' => 'A geometric representation',
                'metadata' => ['timeless' => true],
            ]
        );
        SpanType::firstOrCreate(
            ['type_id' => 'connection'],
            ['name' => 'Connection', 'description' => 'A connection between spans']
        );
        ConnectionType::firstOrCreate(
            ['type' => 'has_geometry'],
            [
                'forward_predicate' => 'has geometry',
                'forward_description' => 'Has geometry',
                'inverse_predicate' => 'is geometry of',
                'inverse_description' => 'Is geometry of',
                'constraint_type' => 'non_overlapping',
                'allowed_span_types' => [
                    'parent' => ['place'],
                    'child' => ['geometry'],
                ],
            ]
        );
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @test */
    public function an_admin_can_review_dated_boundaries_without_fetching_geometry(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $place = $this->placeWithCurrentBoundary();
        $this->fakeOpenHistoricalMap();

        $response = $this->actingAs($admin)->getJson(route('places.ohm-boundaries.index', $place));

        $response->assertOk();
        $response->assertJsonPath('skipped', 1);
        $response->assertJsonPath('boundaries.0.relation_id', 2695630);
        $response->assertJsonPath('boundaries.0.action', 'import');
        $response->assertJsonPath('boundaries.0.period', 'April 1, 1965 — March 31, 1994');
        $response->assertJsonPath('boundaries.0.selected', true);
        $response->assertJsonPath('boundaries.1.relation_id', 2739897);
        $response->assertJsonPath('boundaries.1.action', 'align_current');
        $response->assertJsonPath('boundaries.1.summary', 'Keep the outline already on the map, and start it on April 1, 1994.');
        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            return str_contains($request->body(), 'London Borough of Camden')
                && !str_contains($request->body(), 'out geom');
        });
    }

    /** @test */
    public function importing_the_earlier_boundary_keeps_todays_outline_and_dates_it_from_1994(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $place = $this->placeWithCurrentBoundary();
        $this->fakeOpenHistoricalMap();

        $response = $this->actingAs($admin)->postJson(route('places.ohm-boundaries.store', $place), [
            'relation_ids' => [2695630, 2739897],
        ]);

        $response->assertOk();
        $response->assertJsonPath('message', 'Imported the earlier outline and started the current outline on April 1, 1994.');
        $this->assertSame(2, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());

        $connections = $place->connectionsAsSubject()->where('type_id', 'has_geometry')->with('connectionSpan')->get();
        $historical = $connections->first(fn ($connection) => $connection->connectionSpan->end_year === 1994);
        $current = $connections->first(fn ($connection) => $connection->connectionSpan->end_year === null);
        $this->assertSame(1965, $historical->connectionSpan->start_year);
        $this->assertSame(4, $historical->connectionSpan->start_month);
        $this->assertSame(1, $historical->connectionSpan->start_day);
        $this->assertSame(3, $historical->connectionSpan->end_month);
        $this->assertSame(31, $historical->connectionSpan->end_day);
        $this->assertSame(1994, $current->connectionSpan->start_year);
        $this->assertSame(4, $current->connectionSpan->start_month);
        $this->assertSame(1, $current->connectionSpan->start_day);

        Carbon::setTestNow('1970-06-01');
        $earlier = $place->fresh()->getBoundary();
        $this->assertSame('Polygon', $earlier['type']);
        $this->assertCount(5, $earlier['coordinates'][0]);
        $this->assertEquals(-0.2, $earlier['coordinates'][0][0][0]);

        Carbon::setTestNow('2026-06-01');
        $this->assertSame($this->polygon, $place->fresh()->getBoundary());

        $again = $this->actingAs($admin)->postJson(route('places.ohm-boundaries.store', $place), [
            'relation_ids' => [2695630, 2739897],
        ]);
        $again->assertOk();
        $again->assertJsonPath('message', 'Those boundaries are already in place.');
        $this->assertSame(2, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
    }

    /** @test */
    public function an_earlier_outline_is_refused_when_it_would_overlap_the_current_one(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $place = $this->placeWithCurrentBoundary();
        $this->fakeOpenHistoricalMap(includeCurrent: false);

        $response = $this->actingAs($admin)->postJson(route('places.ohm-boundaries.store', $place), [
            'relation_ids' => [2695630],
        ]);

        $response->assertStatus(422);
        $this->assertSame(1, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
        $this->assertSame(1965, $place->connectionsAsSubject()->first()->connectionSpan->start_year);
    }

    /** @test */
    public function an_outline_that_does_not_close_is_refused(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $place = $this->placeWithCurrentBoundary();
        Http::fake(function ($request) {
            $body = $request->body();
            if (str_contains($body, 'out geom')) {
                return Http::response([
                    'elements' => [[
                        'type' => 'relation',
                        'id' => 2695630,
                        'members' => [[
                            'role' => 'outer',
                            'geometry' => [
                                ['lon' => -0.2, 'lat' => 51.5],
                                ['lon' => -0.1, 'lat' => 51.5],
                                ['lon' => -0.1, 'lat' => 51.55],
                            ],
                        ]],
                    ]],
                ]);
            }

            return Http::response([
                'elements' => [$this->historicalRelation()],
            ]);
        });

        $response = $this->actingAs($admin)->postJson(route('places.ohm-boundaries.store', $place), [
            'relation_ids' => [2695630],
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'OpenHistoricalMap did not return a closed outline for that boundary.');
        $this->assertSame(1, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
    }

    /** @test */
    public function a_metadata_boundary_can_be_dated_from_the_boundary_card(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $reader = $this->createUserWithoutPersonalSpan();
        $place = $this->placeWithImportedBoundaryOnly();
        $this->fakeOpenHistoricalMap();

        $this->actingAs($reader)->get(route('places.show', $place))
            ->assertOk()
            ->assertDontSee('id="place-geometry-card"', false);

        $this->actingAs($admin)->get(route('places.show', $place))
            ->assertOk()
            ->assertSee('id="place-geometry-card"', false)
            ->assertSee('Imported outline', false)
            ->assertSee('id="place-geometry-ohm-find"', false);

        $choices = $this->actingAs($admin)->getJson(route('places.ohm-boundaries.index', $place));
        $choices->assertOk();
        $choices->assertJsonPath('boundaries.1.summary', 'Keep the imported outline, and start it on April 1, 1994.');
        $choices->assertJsonPath('boundaries.1.selected', true);

        $imported = $this->actingAs($admin)->postJson(route('places.ohm-boundaries.store', $place), [
            'relation_ids' => [2695630, 2739897],
        ]);
        $imported->assertOk();
        $imported->assertJsonPath('message', 'Imported the earlier outline and started the current outline on April 1, 1994.');

        $this->assertSame(2, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
        $this->assertSame($this->polygon, $place->fresh()->getBoundary());

        Carbon::setTestNow('1970-06-01');
        $this->assertEquals(-0.2, $place->fresh()->getBoundary()['coordinates'][0][0][0]);
        Carbon::setTestNow();

        $undated = $this->placeWithImportedBoundaryOnly();
        $onlyEarlier = $this->actingAs($admin)->postJson(route('places.ohm-boundaries.store', $undated), [
            'relation_ids' => [2695630],
        ]);
        $onlyEarlier->assertStatus(422);
        $onlyEarlier->assertJsonPath('message', 'Include the current boundary as well, so the imported outline stays on the map.');
        $this->assertSame(0, $undated->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
    }

    /** @test */
    public function the_boundary_card_offers_the_search_to_an_admin(): void
    {
        $admin = $this->createUserWithoutPersonalSpan(['is_admin' => true]);
        $reader = $this->createUserWithoutPersonalSpan();
        $place = $this->placeWithCurrentBoundary();

        $this->actingAs($admin)->get(route('places.show', $place))
            ->assertOk()
            ->assertSee('id="place-geometry-ohm-find"', false)
            ->assertSee('Find earlier boundaries', false);

        $this->actingAs($reader)->get(route('places.show', $place))
            ->assertOk()
            ->assertDontSee('place-geometry-ohm-find', false);

        $this->actingAs($reader)->postJson(route('places.ohm-boundaries.store', $place), [
            'relation_ids' => [2695630],
        ])->assertForbidden();
    }

    private function placeWithImportedBoundaryOnly(): Span
    {
        return Span::factory()->create([
            'type_id' => 'place',
            'name' => 'London Borough of Camden',
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => [
                'coordinates' => ['latitude' => 51.51, 'longitude' => -0.14],
                'external_refs' => [
                    'osm' => [
                        'place_id' => 51805,
                        'osm_type' => 'relation',
                        'osm_id' => 51805,
                        'canonical_name' => 'London Borough of Camden',
                        'boundary_geojson' => $this->polygon,
                    ],
                ],
            ],
        ]);
    }

    private function placeWithCurrentBoundary(): Span
    {
        $place = Span::factory()->create([
            'type_id' => 'place',
            'name' => 'London Borough of Camden',
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => [
                'coordinates' => ['latitude' => 51.51, 'longitude' => -0.14],
                'external_refs' => [
                    'osm' => [
                        'place_id' => 51805,
                        'osm_type' => 'relation',
                        'osm_id' => 51805,
                        'canonical_name' => 'London Borough of Camden',
                        'boundary_geojson' => $this->polygon,
                    ],
                ],
            ],
        ]);

        app(PlaceGeometryService::class)->attachImportedBoundary($place, 1965, 4, 1);

        return $place->fresh();
    }

    private function fakeOpenHistoricalMap(bool $includeCurrent = true): void
    {
        Http::fake(function ($request) use ($includeCurrent) {
            $body = $request->body();
            if (str_contains($body, 'out geom')) {
                return Http::response(['elements' => [$this->historicalGeometry()]]);
            }

            $elements = [$this->historicalRelation(), $this->undatedRelation()];
            if ($includeCurrent) {
                $elements[] = $this->currentRelation();
            }

            return Http::response(['elements' => $elements]);
        });
    }

    private function historicalRelation(): array
    {
        return [
            'type' => 'relation',
            'id' => 2695630,
            'tags' => [
                'name' => 'London Borough of Camden',
                'boundary' => 'administrative',
                'admin_level' => '8',
                'start_date' => '1965-04-01',
                'end_date' => '1994-04-01',
            ],
        ];
    }

    private function currentRelation(): array
    {
        return [
            'type' => 'relation',
            'id' => 2739897,
            'tags' => [
                'name' => 'London Borough of Camden',
                'boundary' => 'administrative',
                'admin_level' => '8',
                'start_date' => '1994-04-01',
            ],
        ];
    }

    private function undatedRelation(): array
    {
        return [
            'type' => 'relation',
            'id' => 111,
            'tags' => [
                'name' => 'London Borough of Camden',
                'boundary' => 'administrative',
                'start_date' => '1965',
            ],
        ];
    }

    private function historicalGeometry(): array
    {
        return [
            'type' => 'relation',
            'id' => 2695630,
            'members' => [
                [
                    'role' => 'outer',
                    'geometry' => [
                        ['lon' => -0.2, 'lat' => 51.5],
                        ['lon' => -0.1, 'lat' => 51.5],
                    ],
                ],
                [
                    'role' => 'outer',
                    'geometry' => [
                        ['lon' => -0.1, 'lat' => 51.5],
                        ['lon' => -0.1, 'lat' => 51.55],
                        ['lon' => -0.2, 'lat' => 51.55],
                        ['lon' => -0.2, 'lat' => 51.5],
                    ],
                ],
            ],
        ];
    }
}

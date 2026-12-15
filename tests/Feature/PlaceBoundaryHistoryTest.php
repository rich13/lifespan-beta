<?php

namespace Tests\Feature;

use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\SpanType;
use App\Services\BoundaryHistory\BoundaryHistoryImporter;
use App\Services\PlaceGeometryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class PlaceBoundaryHistoryTest extends TestCase
{
    private array $currentOutline = [
        'type' => 'Polygon',
        'coordinates' => [
            [[-0.15, 51.60], [-0.05, 51.60], [-0.05, 51.70], [-0.15, 51.70], [-0.15, 51.60]],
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
    public function hertfordshire_gets_the_census_outlines_and_keeps_the_stored_outline_for_today(): void
    {
        $place = $this->hertfordshire();
        $this->fakeOnsCounties();

        $report = app(BoundaryHistoryImporter::class)->import($place);

        $this->assertSame(['ons-1961', 'ons-1971', 'ons-1991', 'osm-current'], array_column($report['imported'], 'key'));
        $this->assertSame([], $report['already_present']);
        $this->assertTrue(collect($report['gaps'])->contains(fn ($gap) => $gap['start'] === '1989-04-01'));
        $this->assertSame(4, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());

        Http::fake(function () {
            throw new RuntimeException('The boundary history was fetched again.');
        });
        $again = app(BoundaryHistoryImporter::class)->import($place->fresh());
        $this->assertSame([], $again['imported']);
        $this->assertCount(4, $again['already_present']);

        Carbon::setTestNow('1950-01-01');
        $this->assertNull($place->fresh()->getBoundary());

        Carbon::setTestNow('1960-06-01');
        $this->assertSame(-0.20, $place->fresh()->getBoundary()['coordinates'][0][0][0]);

        Carbon::setTestNow('1970-06-01');
        $this->assertSame(-0.30, $place->fresh()->getBoundary()['coordinates'][0][0][0]);

        Carbon::setTestNow('1990-06-01');
        $this->assertNull($place->fresh()->getBoundary());

        Carbon::setTestNow('1992-06-01');
        $this->assertSame(-0.40, $place->fresh()->getBoundary()['coordinates'][0][0][0]);

        Carbon::setTestNow('1993-06-01');
        $this->assertNull($place->fresh()->getBoundary());

        Carbon::setTestNow('2026-06-01');
        $today = $place->fresh();
        $this->assertSame(-0.15, $today->getBoundary()['coordinates'][0][0][0]);
        $this->assertSame($this->currentOutline, $today->getImportedBoundary());

        $this->get(route('places.show', $place))
            ->assertOk()
            ->assertSee('August 13, 1956', false)
            ->assertSee('unstated (ONS)', false)
            ->assertSee('OpenStreetMap (ODbL)', false)
            ->assertSee('present', false);
    }

    /** @test */
    public function a_place_that_only_matches_hertfordshire_by_name_is_refused(): void
    {
        $place = $this->hertfordshire(['wikidata_id' => null]);
        Http::preventStrayRequests();

        try {
            app(BoundaryHistoryImporter::class)->import($place);
            $this->fail('A name-only match should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Q3410', $exception->getMessage());
        }

        $this->assertSame(0, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
    }

    /** @test */
    public function an_outline_outside_england_and_wales_is_not_stored(): void
    {
        $place = $this->hertfordshire();
        Http::fake(function ($request) {
            $url = $request->url();
            if (!str_contains($url, 'Counties_Dec_1961')) {
                throw new RuntimeException('Only the 1961 layer should have been requested.');
            }

            return Http::response($this->featureCollection('CTY61NM', $this->square(-77.0)));
        });

        try {
            app(BoundaryHistoryImporter::class)->import($place);
            $this->fail('An outline in North Carolina should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('outside England and Wales', $exception->getMessage());
        }

        $this->assertSame(0, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
        $this->assertSame($this->currentOutline, $place->fresh()->getBoundary());
    }

    /** @test */
    public function an_existing_geometry_covering_the_same_years_is_left_unchanged(): void
    {
        $place = $this->hertfordshire();
        $existing = app(PlaceGeometryService::class)->attachImportedBoundary($place, 1965, 4, 1);
        $this->fakeOnsCounties();

        try {
            app(BoundaryHistoryImporter::class)->import($place->fresh());
            $this->fail('Overlapping boundary history should be refused.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('overlaps', $exception->getMessage());
        }

        $connections = $place->connectionsAsSubject()->where('type_id', 'has_geometry')->with('connectionSpan')->get();
        $this->assertCount(1, $connections);
        $this->assertSame($existing->id, $connections->first()->id);
        $this->assertSame(1965, $connections->first()->connectionSpan->start_year);
        $this->assertNull($connections->first()->connectionSpan->end_year);
    }

    private function fakeOnsCounties(): void
    {
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $url = $request->url();
            $this->assertStringContainsString('outSR=4326', $url);
            $this->assertStringContainsString('HERTFORDSHIRE', $url);
            $this->assertStringNotContainsString('openhistoricalmap', $url);

            $squares = [
                'Counties_Dec_1961' => [-0.20, 'CTY61NM'],
                'Administrative_Counties_1971' => [-0.30, 'CTY71NM'],
                'CTY_1991_EW' => [-0.40, 'CTY91NM'],
            ];
            foreach ($squares as $service => [$longitude, $field]) {
                if (str_contains($url, $service)) {
                    return Http::response($this->featureCollection($field, $this->square($longitude)));
                }
            }

            throw new RuntimeException('Unexpected boundary request: '.$url);
        });
    }

    private function featureCollection(string $nameField, array $geometry): array
    {
        return [
            'type' => 'FeatureCollection',
            'crs' => ['type' => 'name', 'properties' => ['name' => 'EPSG:4326']],
            'features' => [[
                'type' => 'Feature',
                'properties' => [$nameField => 'Hertfordshire'],
                'geometry' => $geometry,
            ]],
        ];
    }

    private function square(float $longitude): array
    {
        return [
            'type' => 'Polygon',
            'coordinates' => [[
                [$longitude, 51.60],
                [$longitude + 0.1, 51.60],
                [$longitude + 0.1, 51.70],
                [$longitude, 51.70],
                [$longitude, 51.60],
            ]],
        ];
    }

    private function hertfordshire(array $osmOverrides = []): Span
    {
        $osm = array_replace([
            'place_id' => 279691824,
            'osm_type' => 'relation',
            'osm_id' => 57032,
            'canonical_name' => 'Hertfordshire',
            'wikidata_id' => 'Q3410',
            'address' => [
                'state' => 'England',
                'country' => 'United Kingdom',
                'ISO3166-2-lvl4' => 'GB-ENG',
            ],
            'boundary_geojson' => $this->currentOutline,
        ], $osmOverrides);

        return Span::factory()->create([
            'type_id' => 'place',
            'name' => 'Hertfordshire',
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => [
                'coordinates' => ['latitude' => 51.84, 'longitude' => -0.09],
                'external_refs' => [
                    'osm' => $osm,
                ],
            ],
        ]);
    }
}

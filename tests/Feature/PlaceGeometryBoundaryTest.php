<?php

namespace Tests\Feature;

use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\SpanType;
use App\Services\PlaceGeometryService;
use Carbon\Carbon;
use Tests\TestCase;

class PlaceGeometryBoundaryTest extends TestCase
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
    public function a_place_without_a_geometry_span_keeps_its_imported_boundary(): void
    {
        $place = $this->placeWithImportedBoundary();

        $this->assertFalse($place->hasGeometryConnections());
        $this->assertSame($this->polygon, $place->getBoundary());
        $this->assertTrue($place->hasBoundary());
    }

    /** @test */
    public function an_active_geometry_span_supplies_the_boundary_and_an_earlier_date_does_not(): void
    {
        $place = $this->placeWithImportedBoundary();

        app(PlaceGeometryService::class)->attachImportedBoundary($place, 1965, 4, 1);

        Carbon::setTestNow('2026-06-01');
        $current = $place->fresh();
        $this->assertTrue($current->hasGeometryConnections());
        $this->assertSame($this->polygon, $current->getBoundary());
        $this->assertTrue($current->hasBoundary());

        Carbon::setTestNow('1950-01-01');
        $earlier = $place->fresh();
        $this->assertTrue($earlier->hasGeometryConnections());
        $this->assertNull($earlier->getBoundary());
        $this->assertFalse($earlier->hasBoundary());
        $this->assertSame($this->polygon, $earlier->getImportedBoundary());
    }

    /** @test */
    public function the_place_page_shows_the_geometry_span_dates(): void
    {
        $place = $this->placeWithImportedBoundary();
        app(PlaceGeometryService::class)->attachImportedBoundary($place, 1965, 4, 1);

        $response = $this->get(route('places.show', $place));

        $response->assertOk();
        $response->assertSee('id="place-geometry-card"', false);
        $response->assertSee('April 1, 1965', false);
        $response->assertSee('present', false);
    }

    /** @test */
    public function the_geometry_span_page_shows_its_outline_on_a_map(): void
    {
        $place = $this->placeWithImportedBoundary();
        $connection = app(PlaceGeometryService::class)->attachImportedBoundary($place, 1965, 4, 1);

        $response = $this->get(route('spans.show', ['subject' => $connection->child]));

        $response->assertOk();
        $response->assertSee('id="geometry-span-map"', false);
        $response->assertSee('id="geometry-span-geojson"', false);
        $response->assertSee('-0.15', false);
    }

    /** @test */
    public function attaching_the_same_start_date_again_does_not_create_another_geometry_span(): void
    {
        $place = $this->placeWithImportedBoundary();
        $service = app(PlaceGeometryService::class);

        $first = $service->attachImportedBoundary($place, 1965, 4, 1);
        $second = $service->attachImportedBoundary($place->fresh(), 1965, 4, 1);

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, $place->connectionsAsSubject()->where('type_id', 'has_geometry')->count());
    }

    private function placeWithImportedBoundary(): Span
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
}

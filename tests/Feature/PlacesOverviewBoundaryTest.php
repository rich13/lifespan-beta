<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\SpanType;
use Tests\TestCase;

class PlacesOverviewBoundaryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        SpanType::firstOrCreate(
            ['type_id' => 'place'],
            ['name' => 'Place', 'description' => 'A location or place']
        );
    }

    /** @test */
    public function the_places_map_draws_a_stored_area_and_keeps_points_as_points(): void
    {
        $county = $this->place('Hertfordshire', 51.84, -0.10, [
            'type' => 'Polygon',
            'coordinates' => [[[-0.2, 51.7], [-0.0, 51.7], [-0.0, 52.0], [-0.2, 52.0], [-0.2, 51.7]]],
        ]);
        $city = $this->place('London', 51.51, -0.12, [
            'type' => 'Feature',
            'geometry' => [
                'type' => 'Polygon',
                'coordinates' => [[[-0.3, 51.3], [0.2, 51.3], [0.2, 51.7], [-0.3, 51.7], [-0.3, 51.3]]],
            ],
        ]);
        $address = $this->place('108 Frognal', 51.55, -0.18, [
            'type' => 'Point',
            'coordinates' => [-0.18, 51.55],
        ]);
        $relationWithoutOutline = $this->place('Somewhere', 51.50, -0.10, null, 'relation');

        $response = $this->getJson(route('api.places.bounds', [
            'north' => 52.2,
            'south' => 51.2,
            'east' => 0.4,
            'west' => -0.5,
            'zoom' => 6,
        ]));

        $response->assertOk();
        $places = collect($response->json('places'))->keyBy('name');

        $this->assertTrue($places['Hertfordshire']['has_boundary']);
        $this->assertStringContainsString('/boundary', $places['Hertfordshire']['boundary_url']);
        $this->assertSame('Polygon', $places['Hertfordshire']['boundary_geojson']['type']);
        $this->assertTrue($places['London']['has_boundary']);
        $this->assertFalse($places['108 Frognal']['has_boundary']);
        $this->assertNull($places['108 Frognal']['boundary_url']);
        $this->assertNull($places['108 Frognal']['boundary_geojson']);
        $this->assertFalse($places['Somewhere']['has_boundary']);

        $this->getJson($places['Hertfordshire']['boundary_url'])
            ->assertOk()
            ->assertJsonPath('geojson.type', 'Polygon');

        $this->assertNotNull($county->id);
        $this->assertNotNull($city->id);
        $this->assertNotNull($address->id);
        $this->assertNotNull($relationWithoutOutline->id);

        $this->get(route('places.index'))
            ->assertOk()
            ->assertSee('id="places-show-points"', false)
            ->assertSee('id="places-show-boundaries"', false)
            ->assertSee('data-places-layer="point"', false)
            ->assertSee('data-places-layer="boundary"', false);
    }

    private function place(string $name, float $latitude, float $longitude, ?array $boundary, string $osmType = 'relation'): Span
    {
        $osm = [
            'place_id' => 1000,
            'osm_type' => $osmType,
            'osm_id' => random_int(10000, 99999),
            'canonical_name' => $name,
        ];
        if ($boundary !== null) {
            $osm['boundary_geojson'] = $boundary;
        }

        return Span::factory()->create([
            'type_id' => 'place',
            'name' => $name,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => [
                'coordinates' => [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ],
                'external_refs' => [
                    'osm' => $osm,
                ],
            ],
        ]);
    }
}

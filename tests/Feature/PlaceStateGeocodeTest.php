<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use App\Services\OSMGeocodingService;
use Tests\TestCase;

class PlaceStateGeocodeTest extends TestCase
{
    public function test_promoting_a_placeholder_place_geocodes_without_recursing(): void
    {
        $user = User::factory()->create();
        $placeName = 'Herne Hill house '.uniqid();
        $this->mockAutoAcceptGeocode($placeName);

        $place = Span::factory()->create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'building_property'],
        ]);

        $place->state = 'complete';
        $place->save();
        $place->refresh();

        $this->assertSame('complete', $place->state);
        $this->assertSame(51.454, $place->metadata['coordinates']['latitude'] ?? null);
        $this->assertSame(-0.101, $place->metadata['coordinates']['longitude'] ?? null);
    }

    public function test_applying_improve_yaml_can_create_a_new_place_connection(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $placeName = 'Herne Hill house '.uniqid();
        $this->mockAutoAcceptGeocode($placeName);

        $person = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'draft',
            'start_year' => 1944,
            'start_month' => 11,
            'start_day' => 13,
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $yaml = <<<YAML
name: Robert Holden
type: person
state: draft
start: '1944-11-13'
metadata:
  subtype: private_individual
connections:
  residence:
    -
      name: {$placeName}
      type: place
      metadata:
        subtype: building_property
      start: '1948'
      state: complete
YAML;

        $response = $this->postJson(route('spans.improve.apply', $person), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $place = Span::where('name', $placeName)->where('type_id', 'place')->first();
        $this->assertNotNull($place);
        $this->assertSame('complete', $place->state);

        $this->assertDatabaseHas('connections', [
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'type_id' => 'residence',
        ]);
    }

    private function mockAutoAcceptGeocode(string $placeName): void
    {
        $this->mock(OSMGeocodingService::class, function ($mock) use ($placeName) {
            $mock->shouldReceive('evaluateSpan')
                ->andReturn([
                    'decision' => 'auto_accept',
                    'reason' => 'Unambiguous match',
                    'match' => [
                        'osm_data' => [
                            'osm_type' => 'node',
                            'osm_id' => 12345,
                            'place_id' => 67890,
                            'canonical_name' => $placeName,
                            'place_type' => 'house',
                            'coordinates' => [
                                'latitude' => 51.454,
                                'longitude' => -0.101,
                            ],
                        ],
                        'score' => 1.0,
                        'auto_accepted' => true,
                    ],
                    'candidate_count' => 1,
                ]);
        });
    }
}

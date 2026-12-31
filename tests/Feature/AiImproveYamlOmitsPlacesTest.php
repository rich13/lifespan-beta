<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\YamlSpanService;
use Tests\TestCase;

class AiImproveYamlOmitsPlacesTest extends TestCase
{
    public function test_improve_page_yaml_omits_place_connections_and_geometry(): void
    {
        [$user, $event, $place, $thing] = $this->eventWithPlaceAndCreatedThing();
        $this->actingAs($user);

        $response = $this->get(route('spans.improve', $event));

        $response->assertStatus(200);
        $html = $response->getContent();
        $this->assertStringNotContainsString($place->name, $html);
        $this->assertStringNotContainsString('boundary_geojson', $html);
        $this->assertStringNotContainsString('osm_data', $html);
        $this->assertStringContainsString($thing->name, $html);
        $this->assertStringContainsString($event->name, $html);
    }

    public function test_improve_yaml_includes_incoming_features_connections(): void
    {
        $user = User::factory()->create();
        $token = uniqid('feat_', true);

        $person = Span::factory()->create([
            'name' => 'Actor '.$token,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $film = Span::factory()->create([
            'name' => 'Feature Film '.$token,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'film'],
        ]);

        $this->connect($film, $person, 'features', $user);
        $this->actingAs($user);

        $yaml = app(YamlSpanService::class)->spanToYamlForAiImprove($person);
        $this->assertStringContainsString('features_incoming:', $yaml);
        $this->assertStringContainsString($film->name, $yaml);

        $safeYaml = app(YamlSpanService::class)->spanToYamlSafe($person);
        $this->assertStringContainsString('features_incoming:', $safeYaml);
        $this->assertStringContainsString($film->name, $safeYaml);

        $response = $this->get(route('spans.improve', $person));
        $response->assertStatus(200);
        $this->assertStringContainsString('features_incoming', $response->getContent());
        $this->assertStringContainsString($film->name, $response->getContent());
    }

    public function test_yaml_endpoint_still_includes_place_connections(): void
    {
        [$user, $event, $place] = $this->eventWithPlaceAndCreatedThing();
        $this->actingAs($user);

        $response = $this->get(route('spans.yaml', $event));

        $response->assertStatus(200)
            ->assertJson(['success' => true]);

        $yaml = $response->json('yaml_content');
        $this->assertIsString($yaml);
        $this->assertStringContainsString($place->name, $yaml);
        $this->assertStringContainsString('boundary_geojson', $yaml);
        $this->assertStringContainsString('located:', $yaml);
    }

    public function test_improve_yaml_for_a_place_keeps_the_place_but_drops_geometry(): void
    {
        $user = User::factory()->create();
        $place = Span::factory()->create([
            'name' => 'Dallas '.uniqid(),
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => [
                'subtype' => 'city',
                'osm_data' => [
                    'place_id' => 1,
                    'osm_type' => 'relation',
                    'osm_id' => 1,
                    'canonical_name' => 'Dallas',
                    'boundary_geojson' => [
                        'type' => 'Polygon',
                        'coordinates' => [[[-96.8, 32.7], [-96.7, 32.7], [-96.7, 32.8], [-96.8, 32.7]]],
                    ],
                ],
            ],
        ]);

        $yaml = app(YamlSpanService::class)->spanToYamlForAiImprove($place);

        $this->assertStringContainsString($place->name, $yaml);
        $this->assertStringContainsString('city', $yaml);
        $this->assertStringNotContainsString('boundary_geojson', $yaml);
        $this->assertStringNotContainsString('osm_data', $yaml);
    }

    public function test_posted_improve_yaml_is_stripped_of_places(): void
    {
        $yaml = <<<'YAML'
name: Assassination of Example
type: event
connections:
  located:
    - name: Dallas
      type: place
      metadata:
        osm_data:
          boundary_geojson:
            type: Polygon
  created:
    - name: Zapruder film
      type: thing
YAML;

        $stripped = app(YamlSpanService::class)->withoutPlacesFromYaml($yaml);

        $this->assertStringNotContainsString('Dallas', $stripped);
        $this->assertStringNotContainsString('located:', $stripped);
        $this->assertStringNotContainsString('boundary_geojson', $stripped);
        $this->assertStringContainsString('Zapruder film', $stripped);
    }

    public function test_applying_improve_yaml_without_places_keeps_existing_located_connection(): void
    {
        [$user, $event, $place] = $this->eventWithPlaceAndCreatedThing();
        $this->actingAs($user);

        $yaml = <<<YAML
name: '{$event->name}'
type: event
state: draft
description: 'Updated by AI research'
start: '1963-11-22'
metadata:
  subtype: historical
YAML;

        $response = $this->postJson(route('spans.improve.apply', $event), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertStatus(200)->assertJson(['success' => true]);

        $this->assertDatabaseHas('connections', [
            'parent_id' => $event->id,
            'child_id' => $place->id,
            'type_id' => 'located',
        ]);

        $event->refresh();
        $this->assertSame('Updated by AI research', $event->description);
    }

    /**
     * @return array{0: User, 1: Span, 2: Span, 3: Span}
     */
    private function eventWithPlaceAndCreatedThing(): array
    {
        $user = User::factory()->create();
        $token = uniqid('place_', true);

        $event = Span::factory()->create([
            'name' => 'Assassination of Example '.$token,
            'type_id' => 'event',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'draft',
            'start_year' => 1963,
            'start_month' => 11,
            'start_day' => 22,
            'end_year' => 1963,
            'end_month' => 11,
            'end_day' => 22,
            'metadata' => ['subtype' => 'historical'],
        ]);

        $place = Span::factory()->create([
            'name' => 'Dallas '.$token,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => [
                'subtype' => 'city',
                'osm_data' => [
                    'place_id' => 1,
                    'osm_type' => 'relation',
                    'osm_id' => 1,
                    'canonical_name' => 'Dallas',
                    'boundary_geojson' => [
                        'type' => 'Polygon',
                        'coordinates' => [[[-96.8, 32.7], [-96.7, 32.7], [-96.7, 32.8], [-96.8, 32.7]]],
                    ],
                ],
            ],
        ]);

        $thing = Span::factory()->create([
            'name' => 'Zapruder film '.$token,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'artwork'],
        ]);

        $this->connect($event, $place, 'located', $user);
        $this->connect($event, $thing, 'created', $user);

        return [$user, $event, $place, $thing];
    }

    private function connect(Span $parent, Span $child, string $type, User $user): void
    {
        $connectionSpan = Span::factory()->create([
            'name' => "{$parent->name} {$type} {$child->name}",
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
        ]);

        Connection::create([
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $type,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
}

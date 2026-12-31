<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use App\Services\Ai\SchemaGuidedImproveBrief;
use Tests\TestCase;

class PlaceCelestialBodySubtypeTest extends TestCase
{
    public function test_place_schema_lists_celestial_body_above_country(): void
    {
        $place = SpanType::query()->where('type_id', 'place')->first();
        $this->assertNotNull($place);

        $options = $place->getSubtypeOptions();
        $this->assertSame('celestial_body', $options[0] ?? null);
        $this->assertSame('country', $options[1] ?? null);
        $this->assertContains('building_property', $options);
    }

    public function test_subtype_options_endpoint_includes_celestial_body(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->getJson(route('spans.types.subtype-options', ['type' => 'place']))
            ->assertOk()
            ->assertJsonFragment(['celestial_body']);
    }

    public function test_schema_guided_place_brief_lists_celestial_body(): void
    {
        $brief = (new SchemaGuidedImproveBrief())->systemPrompt('place');

        $this->assertStringContainsString('celestial_body', $brief);
        $this->assertStringContainsString('country', $brief);
    }

    public function test_earth_map_bounds_omit_a_celestial_body_even_when_it_has_coordinates(): void
    {
        Span::factory()->create([
            'name' => 'Moon',
            'type_id' => 'place',
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => [
                'subtype' => 'celestial_body',
                'coordinates' => [
                    'latitude' => 0.67,
                    'longitude' => 23.47,
                ],
            ],
        ]);
        Span::factory()->create([
            'name' => 'Tranquillity Base marker',
            'type_id' => 'place',
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => [
                'subtype' => 'building_property',
                'coordinates' => [
                    'latitude' => 0.67,
                    'longitude' => 23.47,
                ],
            ],
        ]);

        $response = $this->getJson(route('api.places.bounds', [
            'north' => 1,
            'south' => 0,
            'east' => 24,
            'west' => 23,
            'zoom' => 6,
        ]));

        $response->assertOk();
        $names = collect($response->json('places'))->pluck('name');
        $this->assertFalse($names->contains('Moon'));
        $this->assertTrue($names->contains('Tranquillity Base marker'));
    }

    public function test_celestial_body_place_page_does_not_ask_to_regeocode(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $moon = Span::factory()->create([
            'name' => 'Moon',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);

        $this->assertTrue($moon->isCelestialBody());

        $this->get(route('places.show', $moon))
            ->assertOk()
            ->assertSee('data-celestial-stage', false)
            ->assertDontSee('Use the re-geocode button to add location data.', false)
            ->assertDontSee('Re-geocode Place', false);
    }
}

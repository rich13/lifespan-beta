<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class CelestialPlacePageTest extends TestCase
{
    public function test_celestial_body_place_page_uses_the_space_stage_instead_of_the_earth_map(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $moon = Span::factory()->create([
            'name' => 'the moon',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);

        $this->get(route('places.show', $moon))
            ->assertOk()
            ->assertSee('data-celestial-stage', false)
            ->assertSee('data-celestial-photo', false)
            ->assertSee('data-image-gallery', false)
            ->assertDontSee('celestial-body', false)
            ->assertSee('No journeys have travelled here yet.', false)
            ->assertSee('No crew recorded yet.', false)
            ->assertDontSee('id="place-map"', false)
            ->assertDontSee('leaflet', false)
            ->assertDontSee('This celestial body is not plotted on the Earth map.', false)
            ->assertDontSee('Re-geocode Place', false)
            ->assertDontSee('Geo data', false);
    }

    public function test_celestial_body_page_lists_journeys_and_crew_in_date_order(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $moon = Span::factory()->create([
            'name' => 'the moon',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);
        $laterJourney = Span::factory()->create([
            'name' => 'Apollo 11',
            'type_id' => 'journey',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1969,
            'start_month' => 7,
            'start_day' => 16,
            'end_year' => 1969,
            'end_month' => 7,
            'end_day' => 24,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        $earlierJourney = Span::factory()->create([
            'name' => 'Apollo 8',
            'type_id' => 'journey',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1968,
            'start_month' => 12,
            'start_day' => 21,
            'end_year' => 1968,
            'end_month' => 12,
            'end_day' => 27,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        $armstrong = Span::factory()->create([
            'name' => 'Neil Armstrong',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $borman = Span::factory()->create([
            'name' => 'Frank Borman',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        Connection::factory()->create([
            'parent_id' => $laterJourney->id,
            'child_id' => $moon->id,
            'type_id' => 'travel',
        ]);
        Connection::factory()->create([
            'parent_id' => $earlierJourney->id,
            'child_id' => $moon->id,
            'type_id' => 'travel',
        ]);
        Connection::factory()->create([
            'parent_id' => $armstrong->id,
            'child_id' => $laterJourney->id,
            'type_id' => 'participation',
        ]);
        Connection::factory()->create([
            'parent_id' => $borman->id,
            'child_id' => $earlierJourney->id,
            'type_id' => 'participation',
        ]);

        $response = $this->get(route('places.show', $moon));

        $response->assertOk();
        $response->assertSee('data-journey-id="'.$earlierJourney->id.'"', false);
        $response->assertSee('data-journey-id="'.$laterJourney->id.'"', false);
        $response->assertSee('Apollo 8', false);
        $response->assertSee('Apollo 11', false);
        $response->assertSee('Frank Borman', false);
        $response->assertSee('Neil Armstrong', false);
        $response->assertDontSee('No journeys have travelled here yet.', false);
        $response->assertDontSee('No crew recorded yet.', false);

        $html = $response->getContent();
        $earlierPos = strpos($html, 'data-journey-id="'.$earlierJourney->id.'"');
        $laterPos = strpos($html, 'data-journey-id="'.$laterJourney->id.'"');
        $this->assertNotFalse($earlierPos);
        $this->assertNotFalse($laterPos);
        $this->assertLessThan($laterPos, $earlierPos);
    }

    public function test_guest_does_not_see_a_private_journey_on_a_public_celestial_body(): void
    {
        $owner = User::factory()->create();
        $moon = Span::factory()->create([
            'name' => 'the moon',
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);
        $journey = Span::factory()->create([
            'name' => 'Secret lunar flight',
            'type_id' => 'journey',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'private',
            'start_year' => 1969,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        Connection::factory()->create([
            'parent_id' => $journey->id,
            'child_id' => $moon->id,
            'type_id' => 'travel',
        ]);

        $this->get(route('places.show', $moon))
            ->assertOk()
            ->assertDontSee('Secret lunar flight', false)
            ->assertSee('No journeys have travelled here yet.', false);
    }

    public function test_earth_place_page_still_uses_the_map(): void
    {
        $place = Span::factory()->create([
            'name' => 'London',
            'type_id' => 'place',
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'city_district',
                'coordinates' => [
                    'latitude' => 51.5074,
                    'longitude' => -0.1278,
                ],
            ],
        ]);

        $this->get(route('places.show', $place))
            ->assertOk()
            ->assertSee('id="place-map"', false)
            ->assertDontSee('data-celestial-stage', false);
    }

    public function test_celestial_body_page_shows_a_photo_that_features_the_place(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $moon = Span::factory()->create([
            'name' => 'the moon',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);
        $photo = Span::factory()->create([
            'name' => 'Earthrise',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'photo',
                'image_url' => 'https://example.test/earthrise.jpg',
            ],
        ]);
        $connectionSpan = Span::factory()->create([
            'name' => 'Earthrise features the moon',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'metadata' => ['timeless' => true],
        ]);
        Connection::factory()->create([
            'parent_id' => $photo->id,
            'child_id' => $moon->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $this->get(route('places.show', $moon))
            ->assertOk()
            ->assertSee('data-celestial-photo', false)
            ->assertSee('Earthrise', false)
            ->assertSee('https://example.test/earthrise.jpg', false);
    }

    public function test_mars_uses_the_space_stage(): void
    {
        $mars = Span::factory()->create([
            'name' => 'Mars',
            'type_id' => 'place',
            'access_level' => 'public',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);

        $this->get(route('places.show', $mars))
            ->assertOk()
            ->assertSee('data-celestial-stage', false)
            ->assertSee('data-celestial-photo', false);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PhotoIndexBreadcrumbTest extends TestCase
{
    public function test_photos_index_breadcrumb_is_just_photos(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('photos.index'));

        $response->assertOk();
        $this->assertSame(['Photos'], $this->breadcrumbTexts($response->getContent()));
    }

    public function test_photos_of_breadcrumb_names_the_featured_span(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'name' => 'Danny Northover',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        $response = $this->actingAs($user)->get(route('photos.of', $person));

        $response->assertOk();
        $this->assertSame(['Photos', 'of Danny Northover'], $this->breadcrumbTexts($response->getContent()));
        $response->assertSee(route('photos.index'), false);
    }

    public function test_photos_in_breadcrumb_names_the_location_span(): void
    {
        $user = User::factory()->create();
        $place = Span::factory()->create([
            'name' => 'Prussia Cove',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        $response = $this->actingAs($user)->get(route('photos.in', $place));

        $response->assertOk();
        $this->assertSame(['Photos', 'in Prussia Cove'], $this->breadcrumbTexts($response->getContent()));
    }

    public function test_photos_of_in_breadcrumb_names_both_spans(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'name' => 'Danny Northover',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $place = Span::factory()->create([
            'name' => 'Prussia Cove',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        $response = $this->actingAs($user)->get(route('photos.of.in', [
            'slug' => $person->slug,
            'locationSlug' => $place->slug,
        ]));

        $response->assertOk();
        $this->assertSame(
            ['Photos', 'of Danny Northover', 'in Prussia Cove'],
            $this->breadcrumbTexts($response->getContent())
        );
        $response->assertSee(route('photos.of', $person), false);
    }

    /**
     * @return list<string>
     */
    private function breadcrumbTexts(string $html): array
    {
        $this->assertSame(1, preg_match(
            '/<nav[^>]*aria-label="breadcrumb"[^>]*>(.*?)<\/nav>/s',
            $html,
            $navMatch
        ));

        preg_match_all(
            '/<li class="breadcrumb-item[^"]*"[^>]*>\s*(?:<a\b[^>]*>)?\s*([^<]+?)\s*(?:<\/a>)?\s*<\/li>/s',
            $navMatch[1],
            $itemMatches
        );

        return array_map('trim', $itemMatches[1]);
    }
}

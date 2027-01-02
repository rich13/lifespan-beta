<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PhotoIndexSubnavTest extends TestCase
{
    public function test_photos_index_renders_filters_in_the_subnav(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('photos.index'));

        $response->assertOk();
        $response->assertSee('data-photos-subnav', false);
        $response->assertSee('has-span-status-bar', false);
        $response->assertSee('id="photos-filter-form"', false);
        $response->assertSee('Search photos…');
        $response->assertSee('Filter by state', false);
        $this->assertStringContainsString('data-photos-subnav', $response->getContent());
        $this->assertMatchesRegularExpression(
            '/data-photos-subnav[\s\S]*id="photos-filter-form"/',
            $response->getContent()
        );
        $this->assertDoesNotMatchRegularExpression(
            '/page-tools[\s\S]*id="photos-filter-form"/',
            $response->getContent()
        );
    }

    public function test_photos_of_during_page_renders_active_filters_in_the_subnav(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'name' => 'Kurt Vonnegut',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $during = Span::factory()->create([
            'name' => 'World War 2',
            'type_id' => 'event',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1939,
            'start_month' => 9,
            'start_day' => 1,
            'end_year' => 1945,
            'end_month' => 9,
            'end_day' => 2,
        ]);

        $response = $this->actingAs($user)->get(route('photos.of.during', [
            'slug' => $person->slug,
            'duringSlug' => $during->slug,
        ]));

        $response->assertOk();
        $response->assertSee('data-photos-subnav', false);
        $response->assertSee('of Kurt Vonnegut');
        $response->assertSee('Clear “of Kurt Vonnegu', false);
        $response->assertSee('1939-09-01–1945-09-02');
        $this->assertMatchesRegularExpression(
            '/data-photos-subnav[\s\S]*Clear “of Kurt Vonnegu/',
            $response->getContent()
        );
    }

    public function test_guest_photos_index_renders_the_subnav_filters(): void
    {
        $response = $this->get(route('photos.index'));

        $response->assertOk();
        $response->assertSee('data-photos-subnav', false);
        $response->assertSee('id="photos-filter-form"', false);
    }

    public function test_photo_show_keeps_the_span_status_bar(): void
    {
        $user = User::factory()->create();
        $photo = Span::factory()->create([
            'name' => 'Subnav Photo',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'photo'],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        $response = $this->actingAs($user)->get(route('photos.show', $photo));

        $response->assertOk();
        $response->assertSee('data-span-status-bar', false);
        $response->assertDontSee('data-photos-subnav', false);
        $response->assertDontSee('id="photos-filter-form"', false);
    }
}

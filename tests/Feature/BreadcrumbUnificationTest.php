<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class BreadcrumbUnificationTest extends TestCase
{
    public function test_admin_pages_use_the_shared_topnav_breadcrumb(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.users.index'));

        $response->assertOk();
        $response->assertSee('aria-label="breadcrumb"', false);
        $response->assertSee(route('admin.dashboard'), false);
        $response->assertSee('Users');
        $response->assertDontSee('admin-breadcrumb', false);
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
    }

    public function test_admin_import_pages_no_longer_render_a_body_breadcrumb(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.import.wikipedia.index'));

        $response->assertOk();
        $response->assertSee('Wikipedia Import');
        $response->assertSee(route('admin.import.index'), false);
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
    }

    public function test_admin_connection_type_pages_render_the_shared_breadcrumb_in_the_topnav(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('admin.connection-types.index'));

        $response->assertOk();
        $response->assertSee('Connection Types');
        $response->assertSee(route('admin.dashboard'), false);
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
        $this->assertDoesNotMatchRegularExpression(
            '/<div class="container[^"]*">.*aria-label="breadcrumb"/s',
            $response->getContent()
        );
    }

    public function test_dataset_show_uses_the_shared_breadcrumb(): void
    {
        $user = User::factory()->create();
        $dataset = Dataset::factory()->create([
            'name' => 'Unified Breadcrumb Dataset',
            'slug' => 'unified-breadcrumb-dataset',
        ]);

        $response = $this->actingAs($user)->get(route('datasets.show', $dataset));

        $response->assertOk();
        $response->assertSee(route('datasets.index'), false);
        $response->assertSee('Unified Breadcrumb Dataset');
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
    }

    public function test_span_edit_uses_the_shared_breadcrumb_starting_with_the_span(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Breadcrumb Edit Span',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
        ]);

        $response = $this->actingAs($user)->get(route('spans.edit', $span));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
        $this->assertBreadcrumbStartsWith($response->getContent(), $span->getDisplayTitle());
        $response->assertSee('Edit');
        $response->assertSee(route('spans.show', $span), false);
    }

    public function test_span_yaml_editor_breadcrumb_starts_with_the_span(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Breadcrumb Yaml Span',
            'type_id' => 'event',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
        ]);

        $response = $this->actingAs($user)->get(route('spans.yaml-editor', $span));

        $response->assertOk();
        $this->assertBreadcrumbStartsWith($response->getContent(), $span->name);
        $response->assertSee('Edit');
    }

    public function test_notes_page_uses_the_shared_breadcrumb(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('notes.index'));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
        $this->assertBreadcrumbStartsWith($response->getContent(), 'Notes');
    }

    public function test_photo_edit_uses_the_shared_breadcrumb(): void
    {
        $user = User::factory()->create();
        $photo = Span::factory()->create([
            'name' => 'Breadcrumb Photo',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'photo'],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
        ]);

        $response = $this->actingAs($user)->get(route('photos.edit', $photo));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
        $this->assertBreadcrumbStartsWith($response->getContent(), 'Photos');
        $response->assertSee('Breadcrumb Photo');
        $response->assertSee('Edit');
    }

    public function test_twitter_import_uses_the_settings_breadcrumb(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('settings.import.twitter.index'));

        $response->assertOk();
        $this->assertSame(1, substr_count($response->getContent(), 'aria-label="breadcrumb"'));
        $this->assertBreadcrumbStartsWith($response->getContent(), 'Settings');
        $response->assertSee('Twitter Import');
        $response->assertSee(route('settings.import'), false);
    }

    public function test_family_page_breadcrumb_starts_with_the_span(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Breadcrumb Family Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
        ]);

        $response = $this->actingAs($user)->get(route('family.show', $span));

        $response->assertOk();
        $this->assertBreadcrumbStartsWith($response->getContent(), 'Breadcrumb Family Person');
        $response->assertSee('Family');
    }

    public function test_date_explore_breadcrumb_starts_with_explore(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('date.explore', ['date' => '2026']));

        $response->assertOk();
        $response->assertSee('aria-label="breadcrumb"', false);
        $response->assertSee(route('explore.index'), false);
        $this->assertBreadcrumbStartsWith($response->getContent(), 'Explore');
    }

    private function assertBreadcrumbStartsWith(string $html, string $expected): void
    {
        $this->assertMatchesRegularExpression(
            '/<nav[^>]*aria-label="breadcrumb"[^>]*>.*?<li class="breadcrumb-item[^"]*"[^>]*>\s*(?:<a\b[^>]*>)?\s*'
            . preg_quote($expected, '/')
            . '\s*</s',
            $html
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<nav[^>]*aria-label="breadcrumb"[^>]*>.*?<li class="breadcrumb-item[^"]*"[^>]*>\s*(?:<a\b[^>]*>)?\s*Spans\s*</s',
            $html
        );
    }
}

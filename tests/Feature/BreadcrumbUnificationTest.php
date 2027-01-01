<?php

namespace Tests\Feature;

use App\Models\Dataset;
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
}

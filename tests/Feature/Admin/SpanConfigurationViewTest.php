<?php

namespace Tests\Feature\Admin;

use App\Models\ConnectionType;
use App\Models\SpanType;
use App\Models\User;
use Tests\TestCase;

class SpanConfigurationViewTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_page_shows_span_type_cards_and_connection_panels(): void
    {
        SpanType::query()->where('type_id', 'person')->firstOrFail();

        ConnectionType::query()->updateOrCreate(
            ['type' => 'employment'],
            [
                'forward_predicate' => 'worked at',
                'forward_description' => 'Worked at an organisation',
                'inverse_predicate' => 'employed',
                'inverse_description' => 'Employed a person',
                'constraint_type' => 'non_overlapping',
                'allowed_span_types' => [
                    'parent' => ['person'],
                    'child' => ['organisation'],
                ],
            ]
        );

        $response = $this->actingAs($this->admin)
            ->get(route('admin.span-configuration'));

        $response->assertOk();
        $response->assertViewIs('admin.span-configuration.index');
        $response->assertSee('Person', false);
        $response->assertSee('Needs dates', false);
        $response->assertSee('Timeless', false);
        $response->assertSee('span-configuration-card-groups', false);
        $response->assertDontSee('badge bg-light text-dark">Needs dates', false);
        $response->assertSee('Connections for Person', false);
        $response->assertSee('span-configuration-subtypes', false);
        $response->assertSee('data-type-id="person"', false);
        $response->assertSee('data-type-id="organisation"', false);
        $response->assertSee('Subtypes for Organisation', false);
        $response->assertSee('Schema for Person', false);
        $response->assertSee('Schema for Organisation', false);
        $response->assertSee('Primary Occupation', false);
        $response->assertSee('university', false);
        $response->assertSee('worked at', false);
        $response->assertSee('span-configuration-connection-toggle', false);
        $response->assertSee('aria-expanded="false"', false);
        $response->assertSee('span-configuration-connection-details', false);
        $response->assertSee('As subject', false);
        $response->assertSee('As object', false);
        $response->assertSee(route('admin.span-types.show', 'person'), false);
        $response->assertSee(route('admin.span-types.edit', 'person'), false);
        $response->assertSee(route('admin.connection-types.show', 'employment'), false);
    }

    public function test_existing_type_pages_remain_available(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.span-types.index'))
            ->assertOk()
            ->assertViewIs('admin.span-types.index');

        $this->actingAs($this->admin)
            ->get(route('admin.connection-types.index'))
            ->assertOk()
            ->assertViewIs('admin.connection-types.index');
    }
}

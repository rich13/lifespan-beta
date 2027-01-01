<?php

namespace Tests\Feature\Admin;

use App\Models\Span;
use App\Models\User;
use Tests\RequiresPerTestIsolation;
use Tests\TestCase;

class NumberedSlugRenameToolTest extends TestCase
{
    use RequiresPerTestIsolation;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_the_tool_is_listed_on_the_data_quality_section(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin');

        $response->assertOk();
        $response->assertSee('Numbered Slug Renames');
        $response->assertSee(route('admin.tools.numbered-slug-renames'), false);
    }

    public function test_non_admin_cannot_open_the_tool(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)
            ->get(route('admin.tools.numbered-slug-renames'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.tools.numbered-slug-renames-action'), [
                'dry_run' => '0',
                'groups' => ['america'],
            ])
            ->assertForbidden();
    }

    public function test_preview_shows_the_proposed_rename(): void
    {
        $this->span('America', 'thing', 'america', ['subtype' => 'track']);
        $this->span('America', 'person', 'america-1');

        $this->actingAs($this->admin)
            ->get(route('admin.tools.numbered-slug-renames'))
            ->assertOk()
            ->assertSee('america-1')
            ->assertSee('america-person')
            ->assertSee('America');
    }

    public function test_dry_run_leaves_slugs_unchanged(): void
    {
        $this->span('America', 'thing', 'america', ['subtype' => 'track']);
        $person = $this->span('America', 'person', 'america-1');

        $this->actingAs($this->admin)
            ->post(route('admin.tools.numbered-slug-renames-action'), [
                'dry_run' => '1',
                'groups' => ['america'],
            ])
            ->assertRedirect(route('admin.tools.numbered-slug-renames'));

        $person->refresh();
        $this->assertSame('america-1', $person->slug);
    }

    public function test_apply_renames_only_the_selected_group(): void
    {
        $this->span('America', 'thing', 'america', ['subtype' => 'track']);
        $america = $this->span('America', 'person', 'america-1');
        $this->span('Blackbird', 'thing', 'blackbird', ['subtype' => 'track']);
        $blackbird = $this->span('Blackbird', 'person', 'blackbird-1');

        $this->actingAs($this->admin)
            ->post(route('admin.tools.numbered-slug-renames-action'), [
                'dry_run' => '0',
                'groups' => ['america'],
            ])
            ->assertRedirect(route('admin.tools.numbered-slug-renames'));

        $america->refresh();
        $blackbird->refresh();

        $this->assertSame('america-person', $america->slug);
        $this->assertSame('blackbird-1', $blackbird->slug);
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function span(string $name, string $typeId, string $slug, array $metadata = []): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => $typeId,
            'slug' => $slug,
            'owner_id' => $this->admin->id,
            'updater_id' => $this->admin->id,
            'start_year' => 1941,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => $metadata,
        ]);
    }
}

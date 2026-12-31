<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\EcholocationStarterService;
use Tests\TestCase;

class EcholocationStarterAdminTest extends TestCase
{
    public function test_guest_cannot_open_the_starter_tool(): void
    {
        $this->get(route('admin.tools.echolocation-starter'))
            ->assertRedirect(route('login'));
    }

    public function test_non_admin_cannot_open_the_starter_tool(): void
    {
        $user = User::factory()->create([
            'is_admin' => false,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user)
            ->get(route('admin.tools.echolocation-starter'))
            ->assertForbidden();
    }

    public function test_admin_sees_discovered_moments_from_existing_spans(): void
    {
        $admin = $this->admin();
        $album = $this->seedAlbum($admin, 'Discovery Album', 1997, 5, 21);
        $this->seedYearOnlyAlbum($admin, 'Year Only Album', 1994);

        $this->actingAs($admin)
            ->get(route('admin.tools.echolocation-starter', ['q' => 'Discovery Album']))
            ->assertOk()
            ->assertSee('Discovery Album')
            ->assertSee('Same date')
            ->assertDontSee('Year Only Album');
    }

    public function test_admin_can_add_and_remove_a_discovered_moment(): void
    {
        $admin = $this->admin();
        $album = $this->seedAlbum($admin, 'Picker Album', 2001, 6, 4);
        $key = app(EcholocationStarterService::class)->makeKey($album->id, 'start', 'same_date');

        $this->actingAs($admin)
            ->post(route('admin.tools.echolocation-starter.update'), [
                'action' => 'add',
                'keys' => [$key],
            ])
            ->assertRedirect();

        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Starter moments')
            ->first();

        $this->assertNotNull($collection);
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $album->id)
                ->where('type_id', 'contains')
                ->exists()
        );

        $this->actingAs($admin)
            ->post(route('admin.tools.echolocation-starter.update'), [
                'action' => 'remove',
                'keys' => [$key],
            ])
            ->assertRedirect();

        $this->assertFalse(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $album->id)
                ->where('type_id', 'contains')
                ->exists()
        );
    }

    public function test_admin_can_add_a_same_age_created_moment(): void
    {
        $admin = $this->admin();
        $connectionSpan = $this->seedCreatedAlbum($admin);
        $key = app(EcholocationStarterService::class)->makeKey($connectionSpan->id, 'start', 'same_age');

        $this->actingAs($admin)
            ->get(route('admin.tools.echolocation-starter', ['q' => 'Picker Person', 'kind' => 'same_age']))
            ->assertOk()
            ->assertSee('Picker Person was')
            ->assertSee('Picker Work');

        $this->actingAs($admin)
            ->post(route('admin.tools.echolocation-starter.update'), [
                'action' => 'add',
                'keys' => [$key],
            ])
            ->assertRedirect();

        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Starter moments')
            ->first();

        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $connectionSpan->id)
                ->where('type_id', 'contains')
                ->whereHas('connectionSpan', fn ($query) => $query->where('metadata->echolocation_kind', 'same_age'))
                ->exists()
        );
    }

    private function admin(): User
    {
        return User::factory()->create([
            'is_admin' => true,
            'email_verified_at' => now(),
        ]);
    }

    private function seedAlbum(User $owner, string $name, int $year, int $month, int $day): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
    }

    private function seedYearOnlyAlbum(User $owner, string $name, int $year): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'start_year' => $year,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
    }

    private function seedCreatedAlbum(User $owner): Span
    {
        $person = Span::create([
            'name' => 'Picker Person',
            'type_id' => 'person',
            'start_year' => 1947,
            'start_month' => 1,
            'start_day' => 8,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $album = $this->seedAlbum($owner, 'Picker Work', 1971, 12, 17);
        $connectionSpan = Span::create([
            'name' => 'Picker Person created Picker Work',
            'type_id' => 'connection',
            'start_year' => 1971,
            'start_month' => 12,
            'start_day' => 17,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $person->id,
            'child_id' => $album->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $connectionSpan;
    }
}

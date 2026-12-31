<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CollectionCleanupTest extends TestCase
{
    public function test_admin_collection_page_shows_cleanup_controls(): void
    {
        [$admin, $collection, $album] = $this->seedCollectionWithAlbum();

        $this->actingAs($admin)
            ->get(route('collections.show', $collection))
            ->assertOk()
            ->assertSee('Select all')
            ->assertSee('Remove selected')
            ->assertSee('Remove')
            ->assertSee($album->name);
    }

    public function test_admin_can_remove_one_duplicate_collection_entry(): void
    {
        [$admin, $collection, $album] = $this->seedCollectionWithAlbum();
        $first = $this->containsConnection($collection, $album);
        $second = $this->addContains($collection, $album, $admin, 'end');

        $this->actingAs($admin)
            ->deleteJson(route('admin.collections.remove-item', $collection), [
                'connection_id' => $second->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue(Connection::query()->whereKey($first->id)->exists());
        $this->assertFalse(Connection::query()->whereKey($second->id)->exists());
    }

    public function test_admin_can_remove_several_collection_entries(): void
    {
        [$admin, $collection, $album] = $this->seedCollectionWithAlbum();
        $other = $this->seedAlbum($admin, 'Kid A');
        $this->actingAs($admin);
        $collection->addToCollection($other);

        $albumConnection = $this->containsConnection($collection, $album);
        $otherConnection = $this->containsConnection($collection, $other);

        $this->actingAs($admin)
            ->deleteJson(route('admin.collections.remove-items', $collection), [
                'connection_ids' => [$albumConnection->id, $otherConnection->id],
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'removed' => 2,
            ]);

        $this->assertFalse(Connection::query()->whereKey($albumConnection->id)->exists());
        $this->assertFalse(Connection::query()->whereKey($otherConnection->id)->exists());
    }

    public function test_connection_writes_do_not_refresh_the_span_connections_view(): void
    {
        $trigger = DB::selectOne(
            "SELECT tgname FROM pg_trigger WHERE tgname = 'connection_sync_trigger' AND NOT tgisinternal"
        );

        $this->assertNull($trigger);
    }

    public function test_guest_cannot_remove_collection_entries(): void
    {
        [, $collection, $album] = $this->seedCollectionWithAlbum();
        $connection = $this->containsConnection($collection, $album);

        $this->post(route('logout'));

        $this->deleteJson(route('admin.collections.remove-items', $collection), [
            'connection_ids' => [$connection->id],
        ])->assertUnauthorized();

        $this->assertTrue(Connection::query()->whereKey($connection->id)->exists());
    }

    /**
     * @return array{0: User, 1: Span, 2: Span}
     */
    private function seedCollectionWithAlbum(): array
    {
        $admin = User::factory()->create([
            'is_admin' => true,
            'email_verified_at' => now(),
        ]);
        $collection = Span::create([
            'name' => 'Cleanup Collection',
            'type_id' => 'collection',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);
        $album = $this->seedAlbum($admin, 'OK Computer');
        $this->actingAs($admin);
        $collection->addToCollection($album);

        return [$admin, $collection->fresh(), $album];
    }

    private function seedAlbum(User $owner, string $name): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'start_year' => 1997,
            'start_month' => 5,
            'start_day' => 21,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
    }

    private function containsConnection(Span $collection, Span $item): Connection
    {
        return Connection::query()
            ->where('parent_id', $collection->id)
            ->where('child_id', $item->id)
            ->where('type_id', 'contains')
            ->firstOrFail();
    }

    private function addContains(Span $collection, Span $item, User $owner, string $edge): Connection
    {
        $connectionSpan = Span::create([
            'name' => $collection->name.' contains '.$item->name,
            'type_id' => 'connection',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
            'metadata' => [
                'timeless' => true,
                'echolocation_edge' => $edge,
            ],
        ]);

        return Connection::create([
            'parent_id' => $collection->id,
            'child_id' => $item->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
}

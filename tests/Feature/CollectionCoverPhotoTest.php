<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class CollectionCoverPhotoTest extends TestCase
{
    public function test_admin_sees_set_cover_photo_when_collection_has_none(): void
    {
        [$admin, $collection] = $this->seedCollection();

        $this->actingAs($admin)
            ->get(route('collections.show', $collection))
            ->assertOk()
            ->assertSee('Set cover photo')
            ->assertDontSee('Change cover')
            ->assertDontSee('Remove cover');
    }

    public function test_admin_sees_change_and_remove_when_collection_has_a_cover(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Station front');
        $this->actingAs($admin);
        $collection->setCoverPhoto($photo);

        $this->actingAs($admin)
            ->get(route('collections.show', $collection))
            ->assertOk()
            ->assertSee('Change cover')
            ->assertSee('Remove cover')
            ->assertSee('Cover Photo')
            ->assertDontSee('Set cover photo');
    }

    public function test_guest_can_view_a_cover_but_cannot_edit_it(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Station front');
        $this->actingAs($admin);
        $collection->setCoverPhoto($photo);

        $this->post(route('logout'));

        $this->get(route('collections.show', $collection))
            ->assertOk()
            ->assertSee('Cover Photo')
            ->assertDontSee('Change cover')
            ->assertDontSee('Remove cover')
            ->assertDontSee('Set cover photo');
    }

    public function test_admin_can_set_a_cover_photo(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Flood water');

        $this->actingAs($admin)
            ->postJson(route('admin.collections.cover-photo.store', $collection), [
                'photo_id' => $photo->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $cover = $collection->fresh()->coverPhotoConnection();
        $this->assertNotNull($cover);
        $this->assertSame($photo->id, $cover->parent_id);
        $this->assertSame($collection->id, $cover->child_id);
        $this->assertSame('features', $cover->type_id);
    }

    public function test_a_photo_features_a_collection_and_a_collection_cannot_feature_a_photo(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Station front');
        $features = \App\Models\ConnectionType::findOrFail('features');

        $this->assertTrue($features->allowsConnection($photo, $collection));
        $this->assertFalse($features->allowsConnection($collection, $photo));
    }

    public function test_a_backwards_cover_connection_is_shown_and_corrected_when_replaced(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Backwards cover');
        $replacement = $this->seedPhoto($admin, 'Correct cover');
        $this->featureBackwards($admin, $collection, $photo);

        $this->actingAs($admin)
            ->get(route('collections.show', $collection))
            ->assertOk()
            ->assertSee('Change cover')
            ->assertSee(route('spans.show', $photo), false);

        $this->assertSame($photo->id, $collection->fresh()->coverPhotoSpan()?->id);

        $this->actingAs($admin)
            ->postJson(route('admin.collections.cover-photo.store', $collection), [
                'photo_id' => $replacement->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $cover = $collection->fresh()->coverPhotoConnection();
        $this->assertNotNull($cover);
        $this->assertSame($replacement->id, $cover->parent_id);
        $this->assertSame($collection->id, $cover->child_id);
        $this->assertFalse(
            Connection::query()
                ->where('type_id', 'features')
                ->where('parent_id', $collection->id)
                ->where('child_id', $photo->id)
                ->exists()
        );
    }

    public function test_admin_can_replace_a_cover_photo(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $first = $this->seedPhoto($admin, 'First cover');
        $second = $this->seedPhoto($admin, 'Second cover');
        $this->actingAs($admin);
        $collection->setCoverPhoto($first);

        $this->actingAs($admin)
            ->postJson(route('admin.collections.cover-photo.store', $collection), [
                'photo_id' => $second->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $covers = $collection->fresh()->coverPhotoConnections();
        $this->assertCount(1, $covers);
        $this->assertSame($second->id, $covers->first()->parent_id);
        $this->assertFalse(
            Connection::query()
                ->where('type_id', 'features')
                ->where('parent_id', $first->id)
                ->where('child_id', $collection->id)
                ->exists()
        );
    }

    public function test_admin_can_remove_a_cover_photo(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Station front');
        $this->actingAs($admin);
        $collection->setCoverPhoto($photo);

        $this->actingAs($admin)
            ->deleteJson(route('admin.collections.cover-photo.destroy', $collection))
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertNull($collection->fresh()->coverPhotoConnection());
    }

    public function test_admin_can_search_public_photos_for_a_cover(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $match = $this->seedPhoto($admin, 'Herne Hill Station');
        $this->seedPhoto($admin, 'Unrelated portrait');
        $this->seedPhoto($admin, 'Private station', 'private');
        $this->seedPhoto($admin, 'Station without image', 'public', false);

        $this->actingAs($admin)
            ->getJson(route('admin.collections.cover-photos.search', $collection).'?q=Station')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonFragment([
                'id' => $match->id,
                'name' => 'Herne Hill Station',
            ])
            ->assertJsonMissing(['name' => 'Unrelated portrait'])
            ->assertJsonMissing(['name' => 'Private station'])
            ->assertJsonMissing(['name' => 'Station without image']);
    }

    public function test_non_admin_cannot_set_or_remove_a_cover_photo(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Station front');
        $user = User::factory()->create([
            'is_admin' => false,
            'email_verified_at' => now(),
        ]);

        $this->actingAs($user)
            ->postJson(route('admin.collections.cover-photo.store', $collection), [
                'photo_id' => $photo->id,
            ])
            ->assertForbidden();

        $this->actingAs($user)
            ->deleteJson(route('admin.collections.cover-photo.destroy', $collection))
            ->assertForbidden();

        $this->assertNull($collection->fresh()->coverPhotoConnection());
    }

    public function test_guest_cannot_set_a_cover_photo(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Station front');

        $this->postJson(route('admin.collections.cover-photo.store', $collection), [
            'photo_id' => $photo->id,
        ])->assertUnauthorized();
    }

    public function test_non_photo_cannot_be_used_as_a_cover(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $album = Span::create([
            'name' => 'OK Computer',
            'type_id' => 'thing',
            'start_year' => 1997,
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);

        $this->actingAs($admin)
            ->postJson(route('admin.collections.cover-photo.store', $collection), [
                'photo_id' => $album->id,
            ])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Please choose a photo.',
            ]);
    }

    public function test_private_photo_cannot_be_used_as_a_cover(): void
    {
        [$admin, $collection] = $this->seedCollection();
        $photo = $this->seedPhoto($admin, 'Private station', 'private');

        $this->actingAs($admin)
            ->postJson(route('admin.collections.cover-photo.store', $collection), [
                'photo_id' => $photo->id,
            ])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Cover photos must be public.',
            ]);
    }

    /**
     * @return array{0: User, 1: Span}
     */
    private function seedCollection(): array
    {
        $admin = User::factory()->create([
            'is_admin' => true,
            'email_verified_at' => now(),
        ]);
        $collection = Span::create([
            'name' => 'Cover Collection',
            'type_id' => 'collection',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);

        return [$admin, $collection->fresh()];
    }

    private function seedPhoto(User $owner, string $name, string $accessLevel = 'public', bool $withImage = true): Span
    {
        $metadata = ['subtype' => 'photo'];
        if ($withImage) {
            $metadata['thumbnail_url'] = 'https://example.com/'.$name.'-thumb.jpg';
            $metadata['large_url'] = 'https://example.com/'.$name.'-large.jpg';
        }

        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'start_year' => 2013,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => $accessLevel,
            'state' => 'complete',
            'metadata' => $metadata,
        ]);
    }

    private function featureBackwards(User $user, Span $collection, Span $photo): Connection
    {
        $connectionSpan = Span::create([
            'name' => $collection->name.' features '.$photo->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'access_level' => 'public',
            'metadata' => [
                'connection_type' => 'features',
                'timeless' => true,
            ],
        ]);

        return Connection::create([
            'parent_id' => $collection->id,
            'child_id' => $photo->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
}

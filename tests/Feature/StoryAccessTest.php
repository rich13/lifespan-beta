<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Group;
use App\Models\Span;
use App\Models\SpanPermission;
use App\Models\User;
use Tests\TestCase;

class StoryAccessTest extends TestCase
{
    public function test_a_guest_cannot_open_a_private_story(): void
    {
        $owner = User::factory()->create();
        $story = $this->span($owner, 'Family Story', 'story', 'private');

        $this->get(route('stories.show', $story))
            ->assertRedirect(route('login'));
    }

    public function test_the_owner_can_open_a_private_story_and_see_private_steps(): void
    {
        $owner = User::factory()->create();
        $story = $this->span($owner, 'Family Story', 'story', 'private');
        $note = $this->span($owner, 'A Private Note', 'note', 'private');

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $note->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->actingAs($owner)
            ->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('A Private Note');
    }

    public function test_a_public_story_cannot_include_a_private_span(): void
    {
        $owner = User::factory()->create();
        $story = $this->span($owner, 'Public Story', 'story', 'public');
        $note = $this->span($owner, 'A Private Note', 'note', 'private');

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $note->id,
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);

        $this->assertNull(
            Connection::where('parent_id', $story->id)->where('child_id', $note->id)->first()
        );
    }

    public function test_a_story_cannot_become_public_while_it_includes_a_private_span(): void
    {
        $owner = User::factory()->create();
        $story = $this->span($owner, 'Family Story', 'story', 'private');
        $note = $this->span($owner, 'A Private Note', 'note', 'private');
        $this->feature($owner, $story, $note);

        $this->actingAs($owner)
            ->putJson(route('stories.access-level.update', $story), [
                'access_level' => 'public',
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);

        $this->assertSame('private', $story->fresh()->access_level);
    }

    public function test_a_featured_span_cannot_become_private_while_it_is_in_a_public_story(): void
    {
        $owner = User::factory()->create();
        $admin = User::factory()->admin()->create();
        $story = $this->span($owner, 'Public Story', 'story', 'public');
        $person = $this->span($owner, 'Ada Lovelace', 'person', 'public');
        $this->feature($owner, $story, $person);

        $this->actingAs($admin)
            ->putJson(route('admin.spans.access-level.update', $person), [
                'access_level' => 'private',
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);

        $this->assertSame('public', $person->fresh()->access_level);
    }

    public function test_a_shared_story_can_include_a_span_shared_with_the_same_group(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $group = Group::factory()->create(['owner_id' => $owner->id]);
        $group->addMember($owner);
        $group->addMember($member);

        $story = $this->span($owner, 'Shared Story', 'story', 'shared');
        $note = $this->span($owner, 'Shared Note', 'note', 'shared');
        $this->share($story, $group);
        $this->share($note, $group);

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $note->id,
            ])
            ->assertOk();

        $this->actingAs($member)
            ->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('Shared Note');
    }

    public function test_a_shared_story_cannot_include_a_span_shared_with_a_different_group(): void
    {
        $owner = User::factory()->create();
        $storyGroup = Group::factory()->create(['owner_id' => $owner->id]);
        $noteGroup = Group::factory()->create(['owner_id' => $owner->id]);
        $storyGroup->addMember($owner);
        $noteGroup->addMember($owner);

        $story = $this->span($owner, 'Shared Story', 'story', 'shared');
        $note = $this->span($owner, 'Other Group Note', 'note', 'shared');
        $this->share($story, $storyGroup);
        $this->share($note, $noteGroup);

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $note->id,
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);
    }

    private function feature(User $user, Span $story, Span $featured): Connection
    {
        $connectionSpan = Span::create([
            'name' => $story->name.' features '.$featured->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'access_level' => $story->access_level,
            'metadata' => ['timeless' => true],
        ]);

        return Connection::create([
            'parent_id' => $story->id,
            'child_id' => $featured->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function share(Span $span, Group $group): void
    {
        SpanPermission::create([
            'span_id' => $span->id,
            'group_id' => $group->id,
            'permission_type' => 'view',
        ]);
    }

    private function span(User $user, string $name, string $type, string $access = 'public'): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => $type,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'access_level' => $access,
        ]);
    }
}

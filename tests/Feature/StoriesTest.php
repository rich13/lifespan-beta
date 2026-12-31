<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class StoriesTest extends TestCase
{
    public function test_stories_index_lists_public_stories_and_the_menu_item(): void
    {
        $user = User::factory()->create();
        $public = $this->span($user, 'The Railway Story', 'story');
        $private = $this->span($user, 'A Private Story', 'story', 'private');

        $this->actingAs($user)
            ->get(route('stories.index'))
            ->assertOk()
            ->assertSee('The Railway Story')
            ->assertSee('A Private Story')
            ->assertSee('Stories')
            ->assertSee(route('stories.index'), false)
            ->assertSee('New Story');

        $this->assertSame('story', $public->type_id);
        $this->assertTrue($private->type->isTimeless());
    }

    public function test_guest_can_view_the_stories_index(): void
    {
        $user = User::factory()->create();
        $this->span($user, 'A Public Story', 'story');

        $this->get(route('stories.index'))
            ->assertOk()
            ->assertSee('A Public Story')
            ->assertDontSee('New Story');
    }

    public function test_admin_can_create_a_public_story(): void
    {
        $admin = User::factory()->admin()->create();

        $response = $this->actingAs($admin)->post(route('admin.stories.store'), [
            'name' => 'Desert Island Discs',
            'description' => 'A story about castaways.',
            'access_level' => 'public',
        ]);

        $story = Span::where('type_id', 'story')->where('name', 'Desert Island Discs')->first();
        $this->assertNotNull($story);
        $this->assertSame('public', $story->access_level);
        $this->assertSame('complete', $story->state);
        $this->assertSame('A story about castaways.', $story->description);
        $response->assertRedirect(route('stories.show', $story));
    }

    public function test_a_non_admin_can_create_a_private_story(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)
            ->post(route('stories.store'), [
                'name' => 'A Family Story',
                'description' => 'Kept at home.',
            ]);

        $story = Span::where('type_id', 'story')->where('name', 'A Family Story')->first();
        $this->assertNotNull($story);
        $this->assertSame('private', $story->access_level);
        $this->assertSame($user->id, $story->owner_id);
        $response->assertRedirect(route('stories.show', $story));
    }

    public function test_a_story_can_feature_any_span_and_a_thing_cannot(): void
    {
        $user = User::factory()->create();
        $story = $this->span($user, 'A Story', 'story');
        $role = $this->span($user, 'A Role', 'role');
        $photo = $this->span($user, 'A Photo', 'thing');
        $person = $this->span($user, 'A Person', 'person');

        $features = ConnectionType::find('features');
        $this->assertNotNull($features);
        $this->assertTrue($features->allowsConnection($story, $role));
        $this->assertFalse($features->allowsConnection($photo, $role));
        $this->assertTrue($features->allowsConnection($photo, $person));
        $this->assertContains('story', $features->unrestrictedChildParentTypes());
        $this->assertNotContains('role', $features->getAllowedObjectTypes());

        $this->actingAs($user);

        $this->postJson('/api/connections/create', [
            'type' => 'features',
            'parent_id' => $story->id,
            'child_id' => $role->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertNotNull(Connection::where('parent_id', $story->id)->where('child_id', $role->id)->where('type_id', 'features')->first());

        $this->postJson('/api/connections/create', [
            'type' => 'features',
            'parent_id' => $photo->id,
            'child_id' => $role->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ])->assertStatus(422);

        $this->assertNull(Connection::where('parent_id', $photo->id)->where('child_id', $role->id)->first());

        $this->postJson('/api/connections/create', [
            'type' => 'features',
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ])->assertOk()->assertJson(['success' => true]);
    }

    public function test_a_story_is_served_from_its_own_page_and_lists_featured_spans(): void
    {
        $user = User::factory()->create();
        $story = $this->span($user, 'The Railway Story', 'story');
        $story->description = 'A line across London.';
        $story->save();
        $person = $this->span($user, 'Ada Lovelace', 'person');
        $person->description = 'A mathematician.';
        $person->save();
        $hidden = $this->span($user, 'A Private Note', 'note', 'private');
        $place = $this->span($user, 'Not A Story', 'place');

        $this->feature($user, $story, $person);

        $this->actingAs($user)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $hidden->id,
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['success' => false]);

        auth()->logout();

        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('The Railway Story')
            ->assertSee('A line across London.')
            ->assertSee('Ada Lovelace')
            ->assertSee('A mathematician.')
            ->assertSee('Person')
            ->assertSee(route('stories.index'), false)
            ->assertDontSee('A Private Note')
            ->assertDontSee('Add to this story');

        $this->get(route('stories.edit', $story))->assertForbidden();

        $this->get(route('spans.show', $story))
            ->assertRedirect(route('stories.show', $story));

        $this->get(route('stories.show', $place))->assertNotFound();

        $this->get(route('stories.show', $hidden))->assertNotFound();
    }

    public function test_an_editor_can_search_for_a_span_or_connection_and_add_it(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $story = $this->span($owner, 'The Railway Story', 'story');
        $poet = $this->span($owner, 'Searchable Poet', 'person');
        $poem = $this->span($owner, 'Searchable Poem', 'thing');
        $link = $this->feature($owner, $poem, $poet);
        $link->connectionSpan->name = 'Searchable poem mentions the poet';
        $link->connectionSpan->save();

        $spanResults = $this->actingAs($owner)
            ->getJson(route('stories.search', ['span' => $story, 'q' => 'Searchable Poet']))
            ->assertOk()
            ->json('results');

        $spanHit = collect($spanResults)->firstWhere('kind', 'span');
        $this->assertNotNull($spanHit);
        $this->assertSame($poet->id, $spanHit['id']);

        $connectionResults = $this->actingAs($owner)
            ->getJson(route('stories.search', ['span' => $story, 'q' => 'mentions the poet']))
            ->assertOk()
            ->json('results');

        $connectionHit = collect($connectionResults)->firstWhere('kind', 'connection');
        $this->assertNotNull($connectionHit);
        $this->assertSame($link->id, $connectionHit['id']);

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $poet->id,
            ])
            ->assertOk()
            ->assertJson(['success' => true])
            ->assertSee('Searchable Poet', false);

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'connection',
                'id' => $link->id,
            ])
            ->assertOk()
            ->assertSee('Searchable poem mentions the poet', false);

        $this->actingAs($owner)
            ->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('Searchable Poet')
            ->assertSee('Searchable poem mentions the poet')
            ->assertDontSee('Add to this story')
            ->assertSee(route('stories.edit', $story), false);

        $this->actingAs($owner)
            ->get(route('stories.edit', $story))
            ->assertOk()
            ->assertSee('Add to this story')
            ->assertSee(route('stories.show', $story), false);

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $poet->id,
            ])
            ->assertStatus(422)
            ->assertJson(['message' => 'Already in this story.']);

        $this->actingAs($other)
            ->getJson(route('stories.search', ['span' => $story, 'q' => 'Searchable']))
            ->assertForbidden();

        $this->actingAs($other)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $poem->id,
            ])
            ->assertForbidden();

        $this->actingAs($other)
            ->get(route('stories.edit', $story))
            ->assertForbidden();
    }

    public function test_story_steps_keep_a_position_and_a_connection_description(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $story = $this->span($owner, 'The Railway Story', 'story');
        $first = $this->span($owner, 'First Station', 'place');
        $second = $this->span($owner, 'Second Station', 'place');

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $first->id,
            ])
            ->assertOk();

        $this->actingAs($owner)
            ->postJson(route('stories.features.store', $story), [
                'kind' => 'span',
                'id' => $second->id,
            ])
            ->assertOk();

        $steps = Connection::where('parent_id', $story->id)
            ->where('type_id', 'features')
            ->with('connectionSpan')
            ->get()
            ->sortBy(fn (Connection $connection) => $connection->connectionSpan->metadata['position'])
            ->values();

        $this->assertSame(1, $steps[0]->connectionSpan->metadata['position']);
        $this->assertSame($first->id, $steps[0]->child_id);
        $this->assertSame(2, $steps[1]->connectionSpan->metadata['position']);
        $this->assertSame($second->id, $steps[1]->child_id);

        $this->actingAs($owner)
            ->get(route('stories.show', $story))
            ->assertOk()
            ->assertSeeInOrder(['First Station', 'Second Station'])
            ->assertDontSee('story-step-form', false)
            ->assertDontSee('story-step-handle', false);

        $this->actingAs($owner)
            ->get(route('stories.edit', $story))
            ->assertOk()
            ->assertSeeInOrder(['First Station', 'Second Station'])
            ->assertSee('story-step-form', false)
            ->assertSee('story-step-handle', false);

        $this->actingAs($owner)
            ->patchJson(route('stories.features.update', ['span' => $story, 'connection' => $steps[1]]), [
                'position' => 1,
                'description' => 'The train stops here first.',
            ])
            ->assertOk()
            ->assertJsonPath('steps.0.id', $steps[1]->id)
            ->assertJsonPath('steps.0.position', 1);

        $steps[1]->connectionSpan->refresh();
        $this->assertSame('The train stops here first.', $steps[1]->connectionSpan->description);
        $this->assertSame(1, $steps[1]->connectionSpan->metadata['position']);

        $this->actingAs($owner)
            ->patchJson(route('stories.features.update', ['span' => $story, 'connection' => $steps[1]]), [
                'position' => 2,
            ])
            ->assertOk()
            ->assertJsonPath('steps.1.id', $steps[1]->id);

        $steps[1]->connectionSpan->refresh();
        $this->assertSame('The train stops here first.', $steps[1]->connectionSpan->description);
        $this->assertSame(2, $steps[1]->connectionSpan->metadata['position']);

        $this->actingAs($owner)
            ->get(route('stories.show', $story))
            ->assertOk()
            ->assertSeeInOrder(['First Station', 'Second Station'])
            ->assertSee('The train stops here first.');

        auth()->logout();

        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('The train stops here first.')
            ->assertDontSee('story-step-form', false)
            ->assertDontSee('story-step-handle', false);

        $this->actingAs($other)
            ->patchJson(route('stories.features.update', ['span' => $story, 'connection' => $steps[1]]), [
                'position' => 2,
                'description' => 'Changed by someone else.',
            ])
            ->assertForbidden();
    }

    public function test_connection_picker_offers_features_for_a_story_and_for_any_object(): void
    {
        $forward = $this->getJson('/api/connection-types?span_type=story&mode=forward')->assertOk()->json();
        $features = collect($forward)->firstWhere('type', 'features');
        $this->assertNotNull($features);
        $this->assertContains('story', $features['allowed_span_types']['unrestricted_child_parents']);

        $reverse = $this->getJson('/api/connection-types?span_type=role&mode=reverse')->assertOk()->json();
        $this->assertNotNull(collect($reverse)->firstWhere('type', 'features'));

        $thingForward = $this->getJson('/api/connection-types?span_type=thing&mode=forward')->assertOk()->json();
        $thingFeatures = collect($thingForward)->firstWhere('type', 'features');
        $this->assertNotNull($thingFeatures);
        $this->assertNotContains('role', $thingFeatures['allowed_span_types']['child']);
        $this->assertContains('person', $thingFeatures['allowed_span_types']['child']);
        $this->assertContains('collection', $thingFeatures['allowed_span_types']['child']);
    }

    private function feature(User $user, Span $story, Span $featured): Connection
    {
        $connectionSpan = Span::create([
            'name' => $story->name.' features '.$featured->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'access_level' => 'public',
            'metadata' => ['timeless' => true],
        ]);

        return Connection::create([
            'parent_id' => $story->id,
            'child_id' => $featured->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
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

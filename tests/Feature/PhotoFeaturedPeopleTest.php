<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PhotoFeaturedPeopleTest extends TestCase
{
    public function test_photo_page_lists_featured_people_in_age_order(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Age order photo', 'public');
        $younger = $this->personOwnedBy($user, 'Younger Person');
        $younger->update([
            'start_year' => 1982,
            'start_month' => 11,
            'start_day' => 7,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $older = $this->personOwnedBy($user, 'Older Person');
        $older->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $this->feature($user, $photo, $younger);
        $this->feature($user, $photo, $older);

        $this->actingAs($user)
            ->get(route('photos.show', $photo))
            ->assertOk()
            ->assertSeeInOrder(['Older Person', 'Younger Person']);
    }

    public function test_owner_sees_the_add_person_button_on_the_photo_page(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Family picnic');

        $this->actingAs($user)
            ->get(route('photos.show', $photo))
            ->assertOk()
            ->assertSee('Add a person')
            ->assertSee(route('photos.features.store', $photo), false);
    }

    public function test_guest_does_not_see_the_add_person_button(): void
    {
        $photo = $this->photoOwnedBy(User::factory()->create(), 'Public picnic', 'public');

        $this->get(route('photos.show', $photo))
            ->assertOk()
            ->assertDontSee('photo-show-feature-add-toggle', false);
    }

    public function test_search_returns_matching_people_who_are_not_already_featured(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Search picnic');
        $match = $this->personOwnedBy($user, 'Ada Lovelace');
        $alreadyFeatured = $this->personOwnedBy($user, 'Ada Byron');
        $this->feature($user, $photo, $alreadyFeatured);
        $this->personOwnedBy($user, 'Alan Turing');

        $results = $this->actingAs($user)
            ->getJson(route('photos.features.search', ['photo' => $photo, 'q' => 'Ada']))
            ->assertOk()
            ->json();

        $ids = collect($results['results'])->pluck('id');
        $this->assertTrue($ids->contains($match->id));
        $this->assertFalse($ids->contains($alreadyFeatured->id));
        $this->assertTrue($results['can_create']);
    }

    public function test_search_ranks_people_called_richard_ahead_of_substring_matches(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Ranking picnic');
        $this->personOwnedBy($user, 'Caradog Prichard');
        $this->personOwnedBy($user, 'Cliff Richard');
        $this->personOwnedBy($user, 'Frederick Richard Simms');
        $this->personOwnedBy($user, 'Richard Northover');

        $names = collect(
            $this->actingAs($user)
                ->getJson(route('photos.features.search', ['photo' => $photo, 'q' => 'Richard']))
                ->assertOk()
                ->json('results')
        )->pluck('name');

        $ranked = $names->filter(fn (string $name) => in_array($name, [
            'Richard Northover',
            'Cliff Richard',
            'Frederick Richard Simms',
            'Caradog Prichard',
        ], true))->values()->all();

        $this->assertSame([
            'Richard Northover',
            'Cliff Richard',
            'Frederick Richard Simms',
            'Caradog Prichard',
        ], $ranked);
    }

    public function test_owner_can_feature_an_existing_person(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Portrait sitting');
        $person = $this->personOwnedBy($user, 'Mary Seacole');

        $this->actingAs($user)
            ->postJson(route('photos.features.store', $photo), [
                'person_id' => $person->id,
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'created_placeholder' => false,
            ])
            ->assertSee('Mary Seacole', false);

        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $photo->id)
                ->where('child_id', $person->id)
                ->where('type_id', 'features')
                ->exists()
        );
    }

    public function test_unknown_name_creates_a_placeholder_person_and_features_them(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Unknown guest photo');

        $this->actingAs($user)
            ->postJson(route('photos.features.store', $photo), [
                'name' => 'Jane Placeholder',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'created_placeholder' => true,
            ]);

        $person = Span::query()
            ->where('type_id', 'person')
            ->where('name', 'Jane Placeholder')
            ->first();

        $this->assertNotNull($person);
        $this->assertSame('placeholder', $person->state);
        $this->assertSame($user->id, $person->owner_id);
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $photo->id)
                ->where('child_id', $person->id)
                ->where('type_id', 'features')
                ->exists()
        );
    }

    public function test_existing_exact_name_is_reused_instead_of_creating_a_placeholder(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Named guest photo');
        $person = $this->personOwnedBy($user, 'Florence Nightingale');

        $this->actingAs($user)
            ->postJson(route('photos.features.store', $photo), [
                'name' => 'Florence Nightingale',
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
                'created_placeholder' => false,
                'person' => [
                    'id' => $person->id,
                    'name' => 'Florence Nightingale',
                ],
            ]);

        $this->assertSame(1, Span::query()->where('name', 'Florence Nightingale')->where('type_id', 'person')->count());
    }

    public function test_other_users_cannot_feature_people_on_someone_elses_photo(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $photo = $this->photoOwnedBy($owner, 'Private portrait', 'public');
        $person = $this->personOwnedBy($other, 'Outsider');

        $this->actingAs($other)
            ->postJson(route('photos.features.store', $photo), [
                'person_id' => $person->id,
            ])
            ->assertForbidden();
    }

    public function test_featuring_the_same_person_twice_is_rejected(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Duplicate feature photo');
        $person = $this->personOwnedBy($user, 'Already There');
        $this->feature($user, $photo, $person);

        $this->actingAs($user)
            ->postJson(route('photos.features.store', $photo), [
                'person_id' => $person->id,
            ])
            ->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Already featured in this photo.',
            ]);
    }

    private function photoOwnedBy(User $user, string $name, string $accessLevel = 'private'): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'photo'],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => $accessLevel,
        ]);
    }

    private function personOwnedBy(User $user, string $name): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
    }

    private function feature(User $user, Span $photo, Span $person): Connection
    {
        $connectionSpan = Span::create([
            'name' => $photo->name.' features '.$person->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'access_level' => $photo->access_level,
            'metadata' => ['timeless' => true],
        ]);

        return Connection::create([
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'type_id' => 'features',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
}

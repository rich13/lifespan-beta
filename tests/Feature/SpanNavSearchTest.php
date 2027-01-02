<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class SpanNavSearchTest extends TestCase
{
    public function test_search_defaults_to_ten_results_and_keeps_existing_fields(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchLimit'.$this->uniqueToken();
        $this->createPeople($user, $needle, 12);

        $response = $this->getJson('/spans/search?q='.urlencode($needle));

        $response->assertOk()
            ->assertJsonCount(10, 'spans')
            ->assertJsonStructure([
                'spans' => [
                    '*' => [
                        'id',
                        'name',
                        'type_id',
                        'type_name',
                        'state',
                        'subtype',
                        'start_year',
                        'end_year',
                        'thumbnail_url',
                    ],
                ],
            ]);
    }

    public function test_search_accepts_limit_thirty(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchThirty'.$this->uniqueToken();
        $this->createPeople($user, $needle, 32);

        $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30')
            ->assertOk()
            ->assertJsonCount(30, 'spans');
    }

    public function test_search_caps_limit_at_thirty(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchCap'.$this->uniqueToken();
        $this->createPeople($user, $needle, 32);

        $this->getJson('/spans/search?q='.urlencode($needle).'&limit=50')
            ->assertOk()
            ->assertJsonCount(30, 'spans');
    }

    public function test_search_includes_years_and_null_thumbnail_when_none_exist(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchYears'.$this->uniqueToken();
        $span = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 1970,
            'end_year' => 1995,
            'metadata' => null,
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $span->id,
                'start_year' => 1970,
                'end_year' => 1995,
                'thumbnail_url' => null,
            ]);
    }

    public function test_search_uses_featured_photo_thumbnail(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchFeatured'.$this->uniqueToken();
        $person = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 1980,
            'end_year' => null,
        ]);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'Portrait of '.$needle,
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => 'https://example.com/featured-'.$needle.'.jpg',
            ],
        ]);
        Connection::factory()->create([
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'type_id' => 'features',
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $person->id,
                'start_year' => 1980,
                'thumbnail_url' => 'https://example.com/featured-'.$needle.'.jpg',
            ]);
    }

    public function test_search_filters_by_included_states(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchState'.$this->uniqueToken();
        $complete = $this->createPersonInState($user, $needle.' Complete', 'complete');
        $draft = $this->createPersonInState($user, $needle.' Draft', 'draft');
        $placeholder = $this->createPersonInState($user, $needle.' Placeholder', 'placeholder');

        $unfiltered = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30');
        $unfiltered->assertOk();
        $this->assertEqualsCanonicalizing(
            [$complete->id, $draft->id, $placeholder->id],
            collect($unfiltered->json('spans'))->pluck('id')->all()
        );

        $completeOnly = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&states=complete');
        $completeOnly->assertOk()
            ->assertJsonCount(1, 'spans')
            ->assertJsonPath('spans.0.id', $complete->id);

        $withoutComplete = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&states=draft,placeholder');
        $withoutComplete->assertOk();
        $this->assertEqualsCanonicalizing(
            [$draft->id, $placeholder->id],
            collect($withoutComplete->json('spans'))->pluck('id')->all()
        );

        $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&states=')
            ->assertOk()
            ->assertJsonCount(0, 'spans');
    }

    public function test_search_filters_by_included_access_levels(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchAccess'.$this->uniqueToken();
        $public = $this->createPersonWithAccess($user, $needle.' Public', 'public');
        $shared = $this->createPersonWithAccess($user, $needle.' Shared', 'shared');
        $private = $this->createPersonWithAccess($user, $needle.' Private', 'private');

        $unfiltered = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30');
        $unfiltered->assertOk();
        $this->assertEqualsCanonicalizing(
            [$public->id, $shared->id, $private->id],
            collect($unfiltered->json('spans'))->pluck('id')->all()
        );

        $publicOnly = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&access=public');
        $publicOnly->assertOk()
            ->assertJsonCount(1, 'spans')
            ->assertJsonPath('spans.0.id', $public->id);

        $withoutPublic = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&access=shared,private');
        $withoutPublic->assertOk();
        $this->assertEqualsCanonicalizing(
            [$shared->id, $private->id],
            collect($withoutPublic->json('spans'))->pluck('id')->all()
        );

        $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&access=')
            ->assertOk()
            ->assertJsonCount(0, 'spans');
    }

    public function test_basic_search_ignores_description_only_matches(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchBasic'.$this->uniqueToken();
        $named = $this->createPersonNamed($user, $needle.' Person', 'A person');
        $described = $this->createPersonNamed($user, 'Unrelated Basic Person', 'Mentions '.$needle.' in the description');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30');

        $response->assertOk();
        $ids = collect($response->json('spans'))->pluck('id');
        $this->assertTrue($ids->contains($named->id));
        $this->assertFalse($ids->contains($described->id));
    }

    public function test_advanced_search_ranks_name_matches_above_description_matches(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchRank'.$this->uniqueToken();
        $descriptionOnly = $this->createPersonNamed($user, 'Described '.$this->uniqueToken(), 'About '.$needle);
        $contains = $this->createPersonNamed($user, 'The '.$needle.' Ensemble', null);
        $prefix = $this->createPersonNamed($user, $needle.' Prefix', null);
        $exact = $this->createPersonNamed($user, $needle, null);

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$exact->id, $prefix->id, $contains->id, $descriptionOnly->id],
            collect($response->json('spans'))->pluck('id')->all()
        );

        $response->assertJsonPath('spans.0.match_field', 'name')
            ->assertJsonPath('spans.0.match_snippet', null)
            ->assertJsonPath('spans.3.match_field', 'description');
        $this->assertStringContainsString($needle, (string) $response->json('spans.3.match_snippet'));
    }

    public function test_advanced_search_ranks_a_close_person_above_a_more_connected_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchClose'.$this->uniqueToken();
        $personal = $this->createPersonNamed($user, 'Searcher '.$this->uniqueToken(), null);
        $personal->forceFill([
            'is_personal_span' => true,
        ])->save();
        $user->forceFill([
            'personal_span_id' => $personal->id,
        ])->save();

        $close = $this->createPersonNamed($user, $needle.' Child', null);
        $distant = $this->createPersonNamed($user, $needle.' Famous', null);
        $place = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'place',
            'name' => 'Place '.$this->uniqueToken(),
            'access_level' => 'public',
        ]);
        $this->connect($personal, $close, 'family');
        $this->connect($distant, $place, 'residence');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$close->id, $distant->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
    }

    public function test_advanced_search_orders_equal_matches_by_connection_count(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchLinks'.$this->uniqueToken();
        $quiet = $this->createPersonNamed($user, $needle.' Alpha', null);
        $linked = $this->createPersonNamed($user, $needle.' Zulu', null);
        $place = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'place',
            'name' => 'Place '.$this->uniqueToken(),
            'access_level' => 'public',
        ]);
        $this->connect($linked, $place, 'residence');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$linked->id, $quiet->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
    }

    public function test_advanced_search_adds_creator_of_an_exact_name_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchCreated'.$this->uniqueToken();
        $album = $this->createThingNamed($user, $needle, 'album', null);
        $band = $this->createBandNamed($user, 'Band '.$this->uniqueToken(), null);
        $this->connect($band, $album, 'created');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$album->id, $band->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
        $response->assertJsonPath('spans.0.match_field', 'name')
            ->assertJsonPath('spans.1.match_field', 'connection');
        $this->assertSame('created '.$needle, $response->json('spans.1.match_snippet'));

        $basic = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30');
        $basic->assertOk();
        $this->assertSame([$album->id], collect($basic->json('spans'))->pluck('id')->all());
        $this->assertArrayNotHasKey('match_field', $basic->json('spans.0'));
    }

    public function test_advanced_search_adds_creator_of_a_prefix_name_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchPrefix'.$this->uniqueToken();
        $book = $this->createThingNamed($user, $needle.' of Champions', 'book', null);
        $author = $this->createPersonNamed($user, 'Author '.$this->uniqueToken(), null);
        $this->connect($author, $book, 'created');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$book->id, $author->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
        $response->assertJsonPath('spans.1.match_field', 'connection');
        $this->assertSame('created '.$book->name, $response->json('spans.1.match_snippet'));
    }

    public function test_advanced_search_adds_member_of_a_strong_name_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchMember'.$this->uniqueToken();
        $band = $this->createBandNamed($user, $needle, null);
        $member = $this->createPersonNamed($user, 'Member '.$this->uniqueToken(), null);
        $this->connect($member, $band, 'membership');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$band->id, $member->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
        $response->assertJsonPath('spans.1.match_field', 'connection');
        $predicate = ConnectionType::query()->where('type', 'membership')->value('forward_predicate');
        $this->assertSame($predicate.' '.$needle, $response->json('spans.1.match_snippet'));
    }

    public function test_advanced_search_does_not_expand_contains_or_description_matches(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchWeak'.$this->uniqueToken();
        $contains = $this->createThingNamed($user, 'The '.$needle.' Ensemble', 'album', null);
        $described = $this->createPersonNamed($user, 'Described '.$this->uniqueToken(), 'About '.$needle);
        $containsCreator = $this->createPersonNamed($user, 'Contains Creator '.$this->uniqueToken(), null);
        $describedWork = $this->createThingNamed($user, 'Work '.$this->uniqueToken(), 'book', null);
        $this->connect($containsCreator, $contains, 'created');
        $this->connect($described, $describedWork, 'created');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $ids = collect($response->json('spans'))->pluck('id');
        $this->assertTrue($ids->contains($contains->id));
        $this->assertTrue($ids->contains($described->id));
        $this->assertFalse($ids->contains($containsCreator->id));
        $this->assertFalse($ids->contains($describedWork->id));
    }

    public function test_advanced_search_adds_photo_of_a_strong_thing_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchFeatures'.$this->uniqueToken();
        $thumb = 'https://example.com/photo-'.$needle.'.jpg';
        $device = $this->createThingNamed($user, $needle, 'device', null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'Image '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => $thumb,
            ],
        ]);
        $this->connect($photo, $device, 'features');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$device->id, $photo->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
        $response->assertJsonPath('spans.0.match_field', 'name')
            ->assertJsonPath('spans.1.match_field', 'connection')
            ->assertJsonPath('spans.1.thumbnail_url', $thumb);
        $predicate = ConnectionType::query()->where('type', 'features')->value('forward_predicate');
        $this->assertSame($predicate.' '.$needle, $response->json('spans.1.match_snippet'));

        $basic = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30');
        $basic->assertOk();
        $this->assertSame([$device->id], collect($basic->json('spans'))->pluck('id')->all());
    }

    public function test_advanced_search_adds_photo_of_a_strong_person_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchPersonPhoto'.$this->uniqueToken();
        $thumb = 'https://example.com/person-photo-'.$needle.'.jpg';
        $person = $this->createPersonNamed($user, $needle, null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'IMG '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => $thumb,
            ],
        ]);
        $this->connect($photo, $person, 'features');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame(
            [$person->id, $photo->id],
            collect($response->json('spans'))->pluck('id')->all()
        );
        $response->assertJsonPath('spans.1.match_field', 'connection')
            ->assertJsonPath('spans.1.thumbnail_url', $thumb);
        $predicate = ConnectionType::query()->where('type', 'features')->value('forward_predicate');
        $this->assertSame($predicate.' '.$needle, $response->json('spans.1.match_snippet'));
    }

    public function test_advanced_search_does_not_add_photo_of_a_contains_thing_match(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchPhotoWeak'.$this->uniqueToken();
        $device = $this->createThingNamed($user, 'The '.$needle.' Machine', 'device', null);
        $photo = $this->createThingNamed($user, 'Image '.$this->uniqueToken(), 'photo', null);
        $this->connect($photo, $device, 'features');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame([$device->id], collect($response->json('spans'))->pluck('id')->all());
    }

    public function test_advanced_overlap_search_finds_a_photo_featuring_both_people(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $left = 'NavSearchLeft'.$this->uniqueToken();
        $right = 'NavSearchRight'.$this->uniqueToken();
        $richard = $this->createPersonNamed($user, $left, null);
        $simon = $this->createPersonNamed($user, $right, null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'IMG '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $solo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'Solo '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $this->connect($photo, $richard, 'features');
        $this->connect($photo, $simon, 'features');
        $this->connect($solo, $richard, 'features');

        for ($i = 1; $i <= 30; $i++) {
            $this->createPersonNamed($user, $left.' Person '.$i, null);
        }

        $response = $this->getJson('/spans/search?q='.urlencode($left.' + '.$right).'&limit=30&mode=advanced');

        $response->assertOk();
        $ids = collect($response->json('spans'))->pluck('id');
        $this->assertTrue($ids->contains($photo->id));
        $this->assertFalse($ids->contains($solo->id));
        $this->assertFalse($ids->contains($richard->id));
        $this->assertFalse($ids->contains($simon->id));

        $match = collect($response->json('spans'))->firstWhere('id', $photo->id);
        $features = ConnectionType::query()->where('type', 'features')->value('forward_predicate');
        $this->assertSame('connection', $match['match_field']);
        $this->assertStringContainsString(trim($features.' '.$richard->name), $match['match_snippet']);
        $this->assertStringContainsString(trim($features.' '.$simon->name), $match['match_snippet']);
    }

    public function test_advanced_overlap_search_follows_shared_residence(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $left = 'NavSearchHomeLeft'.$this->uniqueToken();
        $right = 'NavSearchHomeRight'.$this->uniqueToken();
        $richard = $this->createPersonNamed($user, $left, null);
        $simon = $this->createPersonNamed($user, $right, null);
        $place = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'place',
            'name' => 'Place '.$this->uniqueToken(),
            'access_level' => 'public',
        ]);
        $this->connect($richard, $place, 'residence');
        $this->connect($simon, $place, 'residence');

        $overlap = $this->getJson('/spans/search?q='.urlencode($left.' + '.$right).'&limit=30&mode=advanced');
        $overlap->assertOk();
        $this->assertTrue(collect($overlap->json('spans'))->pluck('id')->contains($place->id));

        $single = $this->getJson('/spans/search?q='.urlencode($left).'&limit=30&mode=advanced');
        $single->assertOk();
        $this->assertFalse(collect($single->json('spans'))->pluck('id')->contains($place->id));
    }

    public function test_basic_search_treats_plus_as_part_of_the_name(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $left = 'NavSearchBasicLeft'.$this->uniqueToken();
        $right = 'NavSearchBasicRight'.$this->uniqueToken();
        $richard = $this->createPersonNamed($user, $left, null);
        $simon = $this->createPersonNamed($user, $right, null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'IMG '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $this->connect($photo, $richard, 'features');
        $this->connect($photo, $simon, 'features');

        $response = $this->getJson('/spans/search?q='.urlencode($left.' + '.$right).'&limit=30');

        $response->assertOk()
            ->assertJsonCount(0, 'spans');
    }

    public function test_advanced_search_ignores_a_trailing_plus(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchTrailing'.$this->uniqueToken();
        $person = $this->createPersonNamed($user, $needle, null);

        $response = $this->getJson('/spans/search?q='.urlencode($needle.' +').'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame([$person->id], collect($response->json('spans'))->pluck('id')->all());
    }

    public function test_advanced_overlap_search_respects_access_filter(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $left = 'NavSearchAccessLeft'.$this->uniqueToken();
        $right = 'NavSearchAccessRight'.$this->uniqueToken();
        $richard = $this->createPersonNamed($user, $left, null);
        $simon = $this->createPersonNamed($user, $right, null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'IMG '.$this->uniqueToken(),
            'access_level' => 'private',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $this->connect($photo, $richard, 'features');
        $this->connect($photo, $simon, 'features');

        $publicOnly = $this->getJson('/spans/search?q='.urlencode($left.' + '.$right).'&limit=30&mode=advanced&access=public');
        $publicOnly->assertOk()
            ->assertJsonCount(0, 'spans');

        $withPrivate = $this->getJson('/spans/search?q='.urlencode($left.' + '.$right).'&limit=30&mode=advanced&access=public,private');
        $withPrivate->assertOk();
        $this->assertSame([$photo->id], collect($withPrivate->json('spans'))->pluck('id')->all());
    }

    public function test_advanced_search_does_not_follow_other_connection_types(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchResidence'.$this->uniqueToken();
        $person = $this->createPersonNamed($user, $needle, null);
        $place = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'place',
            'name' => 'Place '.$this->uniqueToken(),
            'access_level' => 'public',
        ]);
        $this->connect($person, $place, 'residence');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk();
        $this->assertSame([$person->id], collect($response->json('spans'))->pluck('id')->all());
    }

    public function test_advanced_photo_matches_respect_access_filter(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchPhotoAccess'.$this->uniqueToken();
        $device = $this->createThingNamed($user, $needle, 'device', null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'Private Image '.$this->uniqueToken(),
            'access_level' => 'private',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $this->connect($photo, $device, 'features');

        $publicOnly = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced&access=public');
        $publicOnly->assertOk();
        $this->assertSame([$device->id], collect($publicOnly->json('spans'))->pluck('id')->all());

        $withPrivate = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced&access=public,private');
        $withPrivate->assertOk();
        $this->assertSame(
            [$device->id, $photo->id],
            collect($withPrivate->json('spans'))->pluck('id')->all()
        );
    }

    public function test_advanced_search_keeps_featured_photo_when_description_matches_fill_the_limit(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchPhotoLimit'.$this->uniqueToken();
        $person = $this->createPersonNamed($user, $needle, null);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'IMG '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $this->connect($photo, $person, 'features');

        for ($i = 1; $i <= 30; $i++) {
            $this->createPersonNamed($user, 'Described '.$this->uniqueToken(), 'Mentions '.$needle);
        }

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk()
            ->assertJsonCount(30, 'spans');
        $ids = collect($response->json('spans'))->pluck('id');
        $this->assertTrue($ids->contains($person->id));
        $this->assertTrue($ids->contains($photo->id));
    }

    public function test_advanced_search_keeps_direct_matches_when_the_limit_is_full(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchFull'.$this->uniqueToken();
        $exact = $this->createPersonNamed($user, $needle, null);
        $this->createPeople($user, $needle, 30);
        $related = $this->createThingNamed($user, 'Related '.$this->uniqueToken(), 'album', null);
        $this->connect($exact, $related, 'created');

        $response = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced');

        $response->assertOk()
            ->assertJsonCount(30, 'spans');
        $ids = collect($response->json('spans'))->pluck('id');
        $this->assertTrue($ids->contains($exact->id));
        $this->assertFalse($ids->contains($related->id));
    }

    public function test_advanced_search_connection_matches_respect_state_filter(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchConnState'.$this->uniqueToken();
        $album = $this->createThingNamed($user, $needle, 'album', 'complete');
        $band = $this->createBandNamed($user, 'Draft Band '.$this->uniqueToken(), 'draft');
        $this->connect($band, $album, 'created');

        $completeOnly = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced&states=complete');
        $completeOnly->assertOk();
        $this->assertSame([$album->id], collect($completeOnly->json('spans'))->pluck('id')->all());

        $withDraft = $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30&mode=advanced&states=complete,draft');
        $withDraft->assertOk();
        $this->assertSame(
            [$album->id, $band->id],
            collect($withDraft->json('spans'))->pluck('id')->all()
        );
    }

    public function test_search_uses_album_cover_art_thumbnail(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchAlbumCover'.$this->uniqueToken();
        $cover = 'https://example.com/cover-'.$needle.'.jpg';
        $album = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 1997,
            'end_year' => null,
            'metadata' => [
                'subtype' => 'album',
                'cover_art' => [
                    'small' => $cover,
                    'medium' => 'https://example.com/cover-medium-'.$needle.'.jpg',
                ],
            ],
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $album->id,
                'thumbnail_url' => $cover,
            ]);
    }

    public function test_search_uses_containing_album_cover_for_a_track(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchTrackCover'.$this->uniqueToken();
        $cover = 'https://example.com/track-cover-'.$needle.'.jpg';
        $album = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'Album '.$this->uniqueToken(),
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'album',
                'cover_art' => ['small' => $cover],
            ],
        ]);
        $track = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $needle,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'track'],
        ]);
        Connection::factory()->create([
            'parent_id' => $album->id,
            'child_id' => $track->id,
            'type_id' => 'contains',
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $track->id,
                'thumbnail_url' => $cover,
            ]);
    }

    public function test_search_uses_stored_thumbnail_url(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchStored'.$this->uniqueToken();
        $book = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 2001,
            'end_year' => null,
            'metadata' => [
                'subtype' => 'book',
                'thumbnail_url' => 'https://example.com/book-'.$needle.'.jpg',
            ],
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $book->id,
                'start_year' => 2001,
                'thumbnail_url' => 'https://example.com/book-'.$needle.'.jpg',
            ]);
    }

    private function createThingNamed(User $user, string $name, string $subtype, ?string $state): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $name,
            'description' => null,
            'access_level' => 'public',
            'state' => $state ?? 'complete',
            'start_year' => 1997,
            'end_year' => null,
            'metadata' => ['subtype' => $subtype],
        ]);
    }

    private function createBandNamed(User $user, string $name, ?string $state): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'band',
            'name' => $name,
            'description' => null,
            'access_level' => 'public',
            'state' => $state ?? 'complete',
            'start_year' => 1985,
            'end_year' => null,
        ]);
    }

    private function connect(Span $parent, Span $child, string $typeId): void
    {
        Connection::factory()->create([
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $typeId,
        ]);
    }

    private function createPersonNamed(User $user, string $name, ?string $description): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $name,
            'description' => $description,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1980,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'start_precision' => 'year',
            'end_precision' => null,
        ]);
    }

    private function createPersonWithAccess(User $user, string $name, string $accessLevel): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $name,
            'access_level' => $accessLevel,
            'state' => 'complete',
            'start_year' => 1980,
            'end_year' => null,
        ]);
    }

    private function createPersonInState(User $user, string $name, string $state): Span
    {
        $hasDates = $state !== 'placeholder';

        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $name,
            'access_level' => 'public',
            'state' => $state,
            'start_year' => $hasDates ? 1980 : null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'start_precision' => $hasDates ? 'year' : null,
            'end_precision' => null,
        ]);
    }

    private function createPeople(User $user, string $needle, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            Span::factory()->create([
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'type_id' => 'person',
                'name' => $needle.' Person '.$i,
                'access_level' => 'public',
                'start_year' => 1900 + $i,
                'end_year' => 1950 + $i,
            ]);
        }
    }

    private function uniqueToken(): string
    {
        return substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 12);
    }
}

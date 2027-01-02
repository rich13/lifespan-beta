<?php

namespace Tests\Feature;

use App\Models\Moment;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\TestCase;

class MomentSearchTest extends TestCase
{
    public function test_moment_search_returns_a_sentence_when_the_person_or_event_matches(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $person = $this->createPerson($user, 'Neil '.$token, 'public');
        $event = $this->createThing($user, $token.' Mission', 'public');
        $moment = $this->createMoment($person, 'participation', [
            'event_span_id' => $event->id,
            'phrase_span_id' => $event->id,
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
        ]);

        $byPerson = $this->getJson('/moments/search?q='.urlencode('Neil '.$token).'&limit=30');
        $byPerson->assertOk()
            ->assertJsonPath('moments.0.id', $moment->id)
            ->assertJsonPath('moments.0.sentence', 'Neil '.$token.' took part in '.$token.' Mission on 16 July 1969')
            ->assertJsonPath('moments.0.url', '/spans/@1969-07-16/'.$person->slug)
            ->assertJsonPath('moments.0.target_id', $event->id);

        $byEvent = $this->getJson('/moments/search?q='.urlencode($token.' Mission').'&limit=30');
        $byEvent->assertOk()
            ->assertJsonPath('moments.0.id', $moment->id)
            ->assertJsonPath('moments.0.url', '/spans/@1969-07-16/'.$person->slug);
    }

    public function test_moment_search_links_to_the_person_on_the_moments_first_day(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $person = $this->createPerson($user, 'Neil '.$token, 'public');
        $role = $this->createThing($user, 'Commander '.$token, 'public');
        $moment = $this->createMoment($person, 'has_role', [
            'event_span_id' => $role->id,
            'phrase_span_id' => $role->id,
            'd_min' => '1969-07-01',
            'd_max' => '1969-07-31',
        ]);

        $this->getJson('/moments/search?q='.urlencode('Commander '.$token).'&limit=30')
            ->assertOk()
            ->assertJsonPath('moments.0.id', $moment->id)
            ->assertJsonPath('moments.0.url', '/spans/@1969-07-01/'.$person->slug);
    }

    public function test_moment_search_hides_moments_the_viewer_cannot_see(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $token = $this->uniqueToken();
        $privatePerson = $this->createPerson($owner, 'Private '.$token, 'private');
        $publicEvent = $this->createThing($owner, $token.' Flight', 'public');
        $moment = $this->createMoment($privatePerson, 'participation', [
            'event_span_id' => $publicEvent->id,
            'phrase_span_id' => $publicEvent->id,
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
            'is_public' => false,
        ]);

        $this->actingAs($owner);
        $this->getJson('/moments/search?q='.urlencode($token).'&limit=30')
            ->assertOk()
            ->assertJsonPath('moments.0.id', $moment->id);

        $this->actingAs($stranger);
        $this->getJson('/moments/search?q='.urlencode($token).'&limit=30')
            ->assertOk()
            ->assertJsonCount(0, 'moments');

        auth()->logout();
        $this->getJson('/moments/search?q='.urlencode($token).'&limit=30')
            ->assertOk()
            ->assertJsonCount(0, 'moments');
    }

    public function test_moment_search_hides_a_moment_when_a_related_span_is_private(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $token = $this->uniqueToken();
        $person = $this->createPerson($owner, 'Public '.$token, 'public');
        $privateEvent = $this->createThing($owner, $token.' Secret', 'private');
        $this->createMoment($person, 'participation', [
            'event_span_id' => $privateEvent->id,
            'phrase_span_id' => $privateEvent->id,
            'd_min' => '1970-01-01',
            'd_max' => '1970-01-01',
            'is_public' => false,
        ]);

        $this->actingAs($stranger);
        $this->getJson('/moments/search?q='.urlencode($token).'&limit=30')
            ->assertOk()
            ->assertJsonCount(0, 'moments');
    }

    public function test_moment_search_applies_state_and_access_filters(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $publicPerson = $this->createPerson($user, $token.' Public', 'public');
        $privatePerson = $this->createPerson($user, $token.' Private', 'private');
        $draftPerson = $this->createPerson($user, $token.' Draft', 'public', 'draft');
        $publicEvent = $this->createThing($user, $token.' Public Event', 'public');
        $privateEvent = $this->createThing($user, $token.' Private Event', 'private');
        $draftEvent = $this->createThing($user, $token.' Draft Event', 'public', 'draft');

        $publicMoment = $this->createMoment($publicPerson, 'participation', [
            'event_span_id' => $publicEvent->id,
            'phrase_span_id' => $publicEvent->id,
        ]);
        $this->createMoment($privatePerson, 'participation', [
            'event_span_id' => $privateEvent->id,
            'phrase_span_id' => $privateEvent->id,
            'is_public' => false,
        ]);
        $this->createMoment($draftPerson, 'participation', [
            'event_span_id' => $draftEvent->id,
            'phrase_span_id' => $draftEvent->id,
        ]);

        $publicOnly = $this->getJson('/moments/search?q='.urlencode($token).'&limit=30&access=public&states=complete');
        $publicOnly->assertOk()
            ->assertJsonCount(1, 'moments')
            ->assertJsonPath('moments.0.id', $publicMoment->id);
    }

    public function test_moment_search_plus_query_requires_every_term(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $person = $this->createPerson($user, 'Armstrong '.$token, 'public');
        $event = $this->createThing($user, 'Apollo '.$token, 'public');
        $otherEvent = $this->createThing($user, 'Gemini '.$token, 'public');
        $match = $this->createMoment($person, 'participation', [
            'event_span_id' => $event->id,
            'phrase_span_id' => $event->id,
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
        ]);
        $this->createMoment($person, 'participation', [
            'event_span_id' => $otherEvent->id,
            'phrase_span_id' => $otherEvent->id,
            'd_min' => '1966-03-16',
            'd_max' => '1966-03-16',
        ]);

        $response = $this->getJson('/moments/search?q='.urlencode('Armstrong + Apollo').'&limit=30');
        $response->assertOk()
            ->assertJsonCount(1, 'moments')
            ->assertJsonPath('moments.0.id', $match->id);
    }

    public function test_moment_search_caps_limit_at_thirty(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $person = $this->createPerson($user, $token.' Person', 'public');

        for ($i = 1; $i <= 32; $i++) {
            $event = $this->createThing($user, $token.' Event '.$i, 'public');
            $this->createMoment($person, 'participation', [
                'event_span_id' => $event->id,
                'phrase_span_id' => $event->id,
                'd_min' => sprintf('1960-01-%02d', min($i, 28)),
                'd_max' => sprintf('1960-01-%02d', min($i, 28)),
            ]);
        }

        $this->getJson('/moments/search?q='.urlencode($token).'&limit=50')
            ->assertOk()
            ->assertJsonCount(30, 'moments');
    }

    public function test_moment_search_ranks_the_closest_name_match_first(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $other = $this->createPerson($user, 'Somebody Else', 'public');
        $event = $this->createThing($user, $token, 'public');
        $related = $this->createMoment($other, 'participation', [
            'event_span_id' => $event->id,
            'phrase_span_id' => $event->id,
            'd_min' => '1900-01-01',
            'd_max' => '1900-01-01',
        ]);

        $expected = [];
        foreach ([$token => 1990, $token.' Prefix' => 1980, 'Contains '.$token => 1970] as $name => $year) {
            $person = $this->createPerson($user, (string) $name, 'public');
            $expected[] = $this->createMoment($person, 'death', [
                'd_min' => $year.'-01-01',
                'd_max' => $year.'-01-01',
            ])->id;
        }
        $expected[] = $related->id;

        $response = $this->getJson('/moments/search?q='.urlencode($token).'&limit=30')->assertOk();

        $this->assertSame($expected, collect($response->json('moments'))->pluck('id')->all());
    }

    public function test_moment_search_collapses_duplicate_family_birth_sentences(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $parent = $this->createPerson($user, 'Parent '.$token, 'public');
        $sibling = $this->createPerson($user, 'Sibling '.$token, 'public');
        $child = $this->createPerson($user, 'Child '.$token, 'public');

        $this->createMoment($parent, 'family', [
            'event_span_id' => $child->id,
            'phrase_span_id' => $child->id,
            'other_span_id' => $child->id,
            'd_min' => '1839-12-27',
            'd_max' => '1839-12-27',
        ]);
        $this->createMoment($sibling, 'family', [
            'event_span_id' => $child->id,
            'phrase_span_id' => $child->id,
            'other_span_id' => $child->id,
            'd_min' => '1839-12-27',
            'd_max' => '1839-12-27',
        ]);

        $response = $this->getJson('/moments/search?q='.urlencode($token).'&limit=30');
        $response->assertOk();
        $sentences = collect($response->json('moments'))->pluck('sentence');
        $this->assertSame(1, $sentences->filter(fn ($sentence) => $sentence === 'Child '.$token.' was born on 27 December 1839')->count());
    }

    public function test_empty_moment_search_returns_no_moments(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->getJson('/moments/search?q=&limit=30')
            ->assertOk()
            ->assertJsonCount(0, 'moments');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function createMoment(Span $subject, string $relation, array $overrides = []): Moment
    {
        return Moment::query()->create(array_merge([
            'fingerprint' => sha1($this->uniqueToken().$subject->id.$relation.Str::uuid()),
            'subject_id' => $subject->id,
            'relation' => $relation,
            'edge' => 'start',
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
            'is_public' => true,
            'is_first' => false,
        ], $overrides));
    }

    private function createPerson(User $user, string $name, string $accessLevel, string $state = 'complete'): Span
    {
        $person = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $name,
            'access_level' => $accessLevel,
            'state' => $state,
            'start_year' => 1930,
            'end_year' => null,
        ]);

        Moment::query()->where('subject_id', $person->id)->delete();

        return $person;
    }

    private function createThing(User $user, string $name, string $accessLevel, string $state = 'complete'): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $name,
            'access_level' => $accessLevel,
            'state' => $state,
            'start_year' => 1969,
            'end_year' => null,
        ]);
    }

    private function uniqueToken(): string
    {
        return substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Moment;
use App\Models\MomentRebuild;
use App\Models\Span;
use App\Models\User;
use App\Services\MomentRebuildService;
use Illuminate\Support\Str;
use Tests\TestCase;

class SpanAtDatePageTest extends TestCase
{
    public function test_dated_span_page_shows_moments_covering_that_day(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = $this->uniqueToken();
        $person = $this->createPerson($user, 'Neil '.$token);
        $mission = $this->createThing($user, $token.' Mission');
        $role = $this->createThing($user, 'Commander '.$token);
        $this->markMomentsRebuilt($person);

        $this->createMoment($person, 'participation', [
            'event_span_id' => $mission->id,
            'phrase_span_id' => $mission->id,
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
        ]);
        $this->createMoment($person, 'has_role', [
            'event_span_id' => $role->id,
            'phrase_span_id' => $role->id,
            'd_min' => '1969-07-01',
            'd_max' => '1969-07-31',
        ]);
        $this->createMoment($person, 'death', [
            'd_min' => '2012-08-25',
            'd_max' => '2012-08-25',
        ]);

        $response = $this->get(route('spans.at-date', [
            'span' => $person,
            'date' => '1969-07-16',
        ]));

        $response->assertOk();
        $response->assertSee('Moments');
        $response->assertSee('Neil '.$token.' took part in '.$token.' Mission on 16 July 1969');
        $response->assertSee('Neil '.$token.' started as Commander '.$token.' in July 1969');
        $response->assertSee('Neil '.$token.' died on 25 August 2012');
        $response->assertDontSee('World Leaders');
        $response->assertDontSee('Questions');
        $response->assertSee('Whole life');
        $response->assertSee(route('spans.show', $person), false);
        $response->assertSee('id="marker-reflection-'.$person->id.'"', false);
        $response->assertSee('data-nearby-moments-card', false);
    }

    public function test_dated_span_page_hides_moments_with_private_related_spans(): void
    {
        $owner = User::factory()->create();
        $stranger = User::factory()->create();
        $token = $this->uniqueToken();
        $person = $this->createPerson($owner, 'Public '.$token);
        $privateEvent = $this->createThing($owner, $token.' Secret', 'private');
        $this->markMomentsRebuilt($person);
        $this->createMoment($person, 'participation', [
            'event_span_id' => $privateEvent->id,
            'phrase_span_id' => $privateEvent->id,
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
            'is_public' => false,
        ]);

        $this->actingAs($stranger);
        $this->get(route('spans.at-date', [
            'span' => $person,
            'date' => '1969-07-16',
        ]))
            ->assertOk()
            ->assertDontSee($token.' Secret');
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
            'edge' => $relation === 'death' ? 'end' : 'start',
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
            'is_public' => true,
            'is_first' => false,
        ], $overrides));
    }

    private function createPerson(User $user, string $name): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $name,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1930,
            'start_month' => 8,
            'start_day' => 5,
            'end_year' => 2012,
            'end_month' => 8,
            'end_day' => 25,
        ]);
    }

    private function createThing(User $user, string $name, string $accessLevel = 'public'): Span
    {
        return Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $name,
            'access_level' => $accessLevel,
            'state' => 'complete',
            'start_year' => 1969,
            'end_year' => null,
        ]);
    }

    private function markMomentsRebuilt(Span $person): void
    {
        MomentRebuild::query()->updateOrInsert(
            ['subject_id' => $person->id],
            ['rebuilt_at' => now(), 'version' => MomentRebuildService::VERSION]
        );
    }

    private function uniqueToken(): string
    {
        return substr(str_replace('-', '', (string) Str::uuid()), 0, 12);
    }
}

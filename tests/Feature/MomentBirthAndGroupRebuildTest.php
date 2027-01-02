<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Moment;
use App\Models\MomentRebuild;
use App\Models\Span;
use App\Models\User;
use App\Services\MomentRebuildService;
use Tests\TestCase;

class MomentBirthAndGroupRebuildTest extends TestCase
{
    public function test_rebuilding_a_person_stores_their_birth_and_death(): void
    {
        $user = User::factory()->create();
        $person = Span::create([
            'name' => 'Carla Example',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1985,
            'start_month' => 1,
            'start_day' => 2,
            'end_year' => 2020,
            'end_month' => 6,
            'end_day' => 3,
        ])->fresh();

        app(MomentRebuildService::class)->rebuildPerson($person);

        $birth = Moment::query()
            ->where('subject_id', $person->id)
            ->where('relation', 'birth')
            ->first();

        $this->assertNotNull($birth);
        $this->assertSame('1985-01-02', $birth->d_min?->toDateString());
        $this->assertTrue(
            Moment::query()
                ->where('subject_id', $person->id)
                ->where('relation', 'death')
                ->exists()
        );
        $this->assertSame(
            MomentRebuildService::VERSION,
            (int) MomentRebuild::query()->where('subject_id', $person->id)->value('version')
        );
    }

    public function test_a_choir_album_is_stored_as_a_moment_on_the_choir(): void
    {
        $user = User::factory()->create();
        $choir = Span::create([
            'name' => 'College Choir',
            'type_id' => 'band',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1940,
        ])->fresh();
        $album = Span::create([
            'name' => 'Ceremony of Carols',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1995,
            'start_month' => 1,
            'start_day' => 2,
            'metadata' => ['subtype' => 'album'],
        ]);
        $connectionSpan = Span::create([
            'name' => 'College Choir created Ceremony of Carols',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1995,
            'start_month' => 1,
            'start_day' => 2,
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $choir->id,
            'child_id' => $album->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $moment = Moment::query()
            ->where('subject_id', $choir->id)
            ->where('relation', 'band_created')
            ->where('event_span_id', $album->id)
            ->first();

        $this->assertNotNull($moment);
        $this->assertSame('1995-01-02', $moment->d_min?->toDateString());

        $this->actingAs($user);
        $this->get(route('spans.at-date', ['span' => $choir, 'date' => '1995-01-02']))
            ->assertOk()
            ->assertSee('College Choir released Ceremony of Carols on 2 January 1995');
    }

    public function test_birth_moment_appears_on_the_person_dated_page_and_in_search(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $person = Span::create([
            'name' => 'David Example',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1980,
            'start_month' => 1,
            'start_day' => 2,
        ])->fresh();

        app(MomentRebuildService::class)->rebuildPerson($person);

        $this->get(route('spans.at-date', ['span' => $person, 'date' => '1980-01-02']))
            ->assertOk()
            ->assertSee('David Example was born on 2 January 1980');

        $this->getJson('/moments/search?q='.urlencode('David Example').'&limit=30')
            ->assertOk()
            ->assertJsonFragment(['sentence' => 'David Example was born on 2 January 1980']);
    }

    public function test_the_dated_page_refreshes_a_person_from_an_older_version(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);
        $person = Span::create([
            'name' => 'Outdated Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1971,
            'start_month' => 5,
            'start_day' => 4,
        ])->fresh();

        Moment::query()->where('subject_id', $person->id)->delete();
        MomentRebuild::query()->updateOrInsert(
            ['subject_id' => $person->id],
            ['rebuilt_at' => now(), 'version' => 1]
        );

        $this->get(route('spans.at-date', ['span' => $person, 'date' => '1971-05-04']))
            ->assertOk()
            ->assertSee('Outdated Person was born on 4 May 1971');
    }

    public function test_prepare_deploy_rebuilds_moments_from_an_older_version(): void
    {
        $user = User::factory()->create();
        $person = Span::create([
            'name' => 'Stale Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1970,
            'start_month' => 5,
            'start_day' => 4,
        ])->fresh();

        Moment::query()->where('subject_id', $person->id)->delete();
        MomentRebuild::query()->updateOrInsert(
            ['subject_id' => $person->id],
            ['rebuilt_at' => now(), 'version' => 1]
        );

        $this->artisan('echoes:prepare-deploy')->assertSuccessful();

        $this->assertTrue(
            Moment::query()
                ->where('subject_id', $person->id)
                ->where('relation', 'birth')
                ->exists()
        );
        $this->assertSame(
            MomentRebuildService::VERSION,
            (int) MomentRebuild::query()->where('subject_id', $person->id)->value('version')
        );
    }
}

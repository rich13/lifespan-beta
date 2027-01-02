<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\MomentRebuildService;
use Carbon\Carbon;
use Tests\TestCase;

class ExperimentalHomePageTest extends TestCase
{
    public function test_guest_is_redirected_from_the_experimental_homepage(): void
    {
        $this->get(route('home.experimental'))->assertRedirect(route('login'));
    }

    public function test_experimental_homepage_shows_birth_choir_and_discovery_moments(): void
    {
        Carbon::setTestNow('2027-01-02');

        $user = User::factory()->create();
        $you = Span::create([
            'name' => 'Home Viewer',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'complete',
            'start_year' => 1976,
            'start_month' => 3,
            'start_day' => 4,
        ])->fresh();
        $user->forceFill(['personal_span_id' => $you->id])->save();

        $birthday = Span::create([
            'name' => 'Carla Example',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1985,
            'start_month' => 1,
            'start_day' => 2,
        ])->fresh();
        app(MomentRebuildService::class)->rebuildPerson($birthday);

        $death = Span::create([
            'name' => 'Pete Example',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1930,
            'start_month' => 5,
            'start_day' => 6,
            'end_year' => 2011,
            'end_month' => 1,
            'end_day' => 2,
        ])->fresh();
        app(MomentRebuildService::class)->rebuildPerson($death);

        $deceasedBirthday = Span::create([
            'name' => 'Alan Example',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1899,
            'start_month' => 1,
            'start_day' => 3,
            'end_year' => 1964,
            'end_month' => 4,
            'end_day' => 27,
        ])->fresh();
        app(MomentRebuildService::class)->rebuildPerson($deceasedBirthday);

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

        $this->actingAs($user)
            ->get(route('home.experimental'))
            ->assertOk()
            ->assertSee('experimental homepage', false)
            ->assertSee('This time of year')
            ->assertSee('Births and starts')
            ->assertSee('Deaths and ends')
            ->assertSee('Carla Example turns 42, born on 2 January 1985.')
            ->assertDontSee('Alan Example turns')
            ->assertDontSee('Alan Example would have turned')
            ->assertSee('16 years since Pete Example died on 2 January 2011.')
            ->assertSee('32 years since College Choir released Ceremony of Carols on 2 January 1995.')
            ->assertSeeInOrder([
                'Births and starts',
                'Carla Example turns 42, born on 2 January 1985.',
                '32 years since College Choir released Ceremony of Carols on 2 January 1995.',
                'Deaths and ends',
                '16 years since Pete Example died on 2 January 2011.',
            ])
            ->assertSee('Echoes around now')
            ->assertSee('At your age')
            ->assertSee('Further afield');
    }

    public function test_experimental_homepage_echoes_endpoint_returns_family_echoes(): void
    {
        Carbon::setTestNow('2026-12-29');

        $user = User::factory()->create();
        $you = Span::create([
            'name' => 'You',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'complete',
            'start_year' => 1980,
            'start_month' => 5,
            'start_day' => 4,
        ])->fresh();
        $user->forceFill(['personal_span_id' => $you->id])->save();

        $sibling = Span::create([
            'name' => 'Sibling',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'complete',
            'start_year' => 2006,
            'start_month' => 12,
            'start_day' => 29,
        ])->fresh();
        $parent = Span::create([
            'name' => 'Parent',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'complete',
            'start_year' => 1950,
            'start_month' => 1,
            'start_day' => 1,
        ])->fresh();
        $you->addParent($parent);
        $sibling->addParent($parent);

        $place = Span::create([
            'name' => 'Bristol',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $residenceSpan = Span::create([
            'name' => 'You lived in Bristol',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'start_year' => 2000,
            'start_month' => 12,
            'start_day' => 29,
        ]);
        Connection::create([
            'type_id' => 'residence',
            'parent_id' => $you->id,
            'child_id' => $place->id,
            'connection_span_id' => $residenceSpan->id,
        ]);

        app(MomentRebuildService::class)->rebuildPerson($you->fresh());
        app(MomentRebuildService::class)->rebuildPerson($sibling->fresh());
        app(MomentRebuildService::class)->rebuildPerson($parent->fresh());

        $this->actingAs($user)
            ->get(route('home.experimental.echoes'))
            ->assertOk()
            ->assertSee('Bristol');
    }
}

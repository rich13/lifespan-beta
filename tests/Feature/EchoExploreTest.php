<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\EchoService;
use Carbon\Carbon;
use Tests\TestCase;

class EchoExploreTest extends TestCase
{
    public function test_guest_is_redirected_from_echo_page(): void
    {
        $this->get(route('echoes.index'))->assertRedirect(route('login'));
    }

    public function test_old_explore_echo_url_redirects_to_echoes(): void
    {
        $this->get('/explore/echo')->assertRedirect('/echoes');
        $this->get('/explore/echo/questions')->assertRedirect('/echoes/questions');
    }

    public function test_guest_is_redirected_from_an_echo_page(): void
    {
        $this->get('/echoes/abcd1234')->assertRedirect(route('login'));
    }

    public function test_same_age_starter_moment_can_echo_on_the_explore_page(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 2002, 1, 8);
        $this->attachPersonalSpan($user, $you);

        $owner = User::factory()->create();
        $bowie = Span::create([
            'name' => 'David Bowie',
            'type_id' => 'person',
            'start_year' => 1947,
            'start_month' => 1,
            'start_day' => 8,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $album = Span::create([
            'name' => 'Hunky Dory',
            'type_id' => 'thing',
            'start_year' => 1971,
            'start_month' => 12,
            'start_day' => 17,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
        $created = Span::create([
            'name' => 'David Bowie created Hunky Dory',
            'type_id' => 'connection',
            'start_year' => 1971,
            'start_month' => 12,
            'start_day' => 17,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $bowie->id,
            'child_id' => $album->id,
            'connection_span_id' => $created->id,
        ]);
        $this->addToStarterCollection($created, $owner, 'same_age');

        $echoes = app(EchoService::class)->culturalEchoes($user, $you->fresh(), Carbon::parse('2026-12-31'));
        $echo = $echoes->first(fn (array $item) => $item['event_span']->id === $album->id);

        $this->assertNotNull($echo);
        $this->assertSame($you->id, $echo['now']->id);
        $this->assertSame($bowie->id, $echo['then']->id);
        $this->assertStringContainsString('David Bowie', $echo['sentence']);
        $this->assertStringContainsString('Hunky Dory', $echo['sentence']);

        $page = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-31')
            ->get(route('echoes.index'));
        $page->assertOk();
        $assembled = $this->assembledEchoPage($user, '2026-12-31');
        $this->assertStringContainsString('Hunky Dory', $assembled);
        $this->assertStringContainsString('Where were you living', $assembled);
    }

    public function test_maya_echoes_the_bristol_move(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-29'));
        $echo = $echoes->first(function (array $item) use ($maya) {
            return $item['now']->id === $maya->id
                && $item['relation'] === 'residence';
        });

        $this->assertNotNull($echo);
        $this->assertSame('2026-12-29', $echo['echo_date']->toDateString());
        $this->assertFalse($echo['approximate']);
        $this->assertSame('now', $echo['group']);
        $this->assertStringContainsString('Maya is now the age you were when you moved to Bristol', $echo['sentence']);
    }

    public function test_birth_dates_alone_can_make_an_echo(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $child = $this->person($user, 'Maya', 2005, 8, 20);
        $child->addParent($you);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2005-08-20'));
        $birthEcho = $echoes->first(fn (array $item) => $item['relation'] === 'family');

        $this->assertNotNull($birthEcho);
        $this->assertSame($child->id, $birthEcho['event_span']->id);
    }

    public function test_year_only_event_is_approximate(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, null, null);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-29'));
        $echo = $echoes->first(fn (array $item) => $item['relation'] === 'residence' && $item['now']->id === $maya->id);

        $this->assertNotNull($echo);
        $this->assertTrue($echo['approximate']);
        $this->assertStringContainsString('about the age', $echo['sentence']);
        $this->assertStringNotContainsString('12 September', $echo['event_date_label']);
        $this->assertStringStartsWith('This year, ', $echo['list_sentence']);
        $this->assertStringNotContainsString('–', $echo['list_sentence']);
        $this->assertStringNotContainsString('In 2026', $echo['list_sentence']);
    }

    public function test_month_level_echo_uses_the_earlier_month(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 4, null);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-29'));
        $echo = $echoes->first(fn (array $item) => $item['relation'] === 'residence' && $item['now']->id === $maya->id);

        $this->assertNotNull($echo);
        $this->assertFalse($echo['approximate']);
        $this->assertFalse($echo['echo_min']->equalTo($echo['echo_max']));
        $this->assertStringStartsWith('Around '.$echo['echo_min']->format('F Y').', ', $echo['list_sentence']);
        $this->assertStringContainsString('Maya', $echo['list_sentence']);
        $this->assertStringNotContainsString('–', $echo['list_sentence']);
        $this->assertStringNotContainsString('In ', $echo['list_sentence']);
    }

    public function test_older_person_can_echo_a_younger_persons_moment(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005, 8, 20);
        $maya->addParent($you);
        $this->residence($user, $maya, 'Bristol', 2010, 9, 12);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('1985-05-27'));
        $echo = $echoes->first(function (array $item) use ($you, $maya) {
            return $item['now']->id === $you->id
                && $item['then']->id === $maya->id
                && $item['relation'] === 'residence';
        });

        $this->assertNotNull($echo);
        $this->assertSame('1985-05-27', $echo['echo_date']->toDateString());
        $this->assertStringContainsString('You are now the age Maya was when they moved to Bristol', $echo['sentence']);
    }

    public function test_echo_page_includes_family_types_whose_echoes_are_later_or_earlier(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $greatGran = $this->person($user, 'Great Gran', 1890, 1, 1, 1960, 1, 1);
        $gran = $this->person($user, 'Gran', 1920, 1, 1);
        $parent = $this->person($user, 'Pat', 1950, 1, 1);
        $child = $this->person($user, 'Maya', 2014, 4, 7);
        $gran->addParent($greatGran);
        $parent->addParent($gran);
        $you->addParent($parent);
        $child->addParent($you);
        $this->residence($user, $child, 'Bristol', 2018, 9, 1);

        $page = app(EchoService::class)->page($user, $you->fresh(), Carbon::parse('2026-12-29'));
        $greatGrandparents = $page['by_family']->first(fn (array $group) => $group['title'] === 'Great-Grandparents');
        $children = $page['by_family']->first(fn (array $group) => $group['title'] === 'Partners & Children');

        $this->assertNotNull($greatGrandparents);
        $this->assertTrue($greatGrandparents['items']->contains(
            fn (array $echo) => $echo['then']->id === $greatGran->id || $echo['now']->id === $greatGran->id
        ));
        $this->assertNotNull($children);
        $this->assertTrue($children['items']->contains(
            fn (array $echo) => $echo['then']->id === $child->id || $echo['now']->id === $child->id
        ));
        $this->assertTrue(
            $page['later']->concat($page['earlier'])->contains(
                fn (array $echo) => in_array($echo['group'], ['later', 'earlier'], true)
            )
        );
        $this->assertTrue($page['by_person']->contains(
            fn (array $group) => $group['person']->id === $greatGran->id
        ));
        $this->assertTrue($page['by_person']->contains(
            fn (array $group) => $group['person']->id === $child->id
        ));

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.index'));

        $response->assertOk();
        $response->assertSee('By family');
        $response->assertSee('Great-Grandparents');
        $response->assertSee('Partners & Children');
        $assembled = $this->assembledEchoPage($user, '2026-12-29');
        $this->assertStringContainsString('Great Gran', $assembled);
        $this->assertStringContainsString('Maya', $assembled);
    }

    public function test_dead_person_is_never_the_now_person(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $father = $this->person($user, 'David', 1950, 1, 1, 2000, 1, 1);
        $you->addParent($father);
        $this->residence($user, $father, 'Bristol', 1972, 6, 1);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2002-06-01'));

        $this->assertTrue($echoes->isNotEmpty());
        $this->assertTrue($echoes->every(fn (array $item) => $item['now']->id !== $father->id));
        $this->assertTrue($echoes->contains(fn (array $item) => $item['then']->id === $father->id && $item['now']->id === $you->id));
    }

    public function test_ended_relationship_can_echo_its_start_and_end(): void
    {
        [$user, $you] = $this->youAndMaya();
        $sam = $this->person($user, 'Sam', 1978, 1, 1);
        $this->relationship($user, $you, $sam, 2001, 9, 12, 2004, 6, 1);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-29'));
        $starts = $echoes->filter(fn (array $item) => $item['relation'] === 'relationship' && $item['edge'] === 'start');
        $ends = $echoes->filter(fn (array $item) => $item['relation'] === 'relationship' && $item['edge'] === 'end');

        $this->assertTrue($starts->isNotEmpty());
        $this->assertTrue($ends->isNotEmpty());
    }

    public function test_death_can_be_the_original_moment(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $father = $this->person($user, 'David', 1950, 1, 1, 2000, 1, 1);
        $you->addParent($father);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2030-01-01'));
        $death = $echoes->first(fn (array $item) => $item['relation'] === 'death' && $item['then']->id === $father->id);

        $this->assertNotNull($death);
        $this->assertSame($you->id, $death['now']->id);
        $this->assertStringContainsString('died', $death['sentence']);
    }

    public function test_hidden_span_does_not_appear(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $place = $this->residence($user, $you, 'Secret Town', 2001, 9, 12);
        $place['place']->update(['access_level' => 'private', 'owner_id' => User::factory()->create()->id]);
        $place['connection_span']->update(['access_level' => 'private', 'owner_id' => User::factory()->create()->id]);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-29'));

        $this->assertTrue($echoes->every(fn (array $item) => $item['event_span']?->name !== 'Secret Town'));
        $this->assertTrue($echoes->every(fn (array $item) => $item['now']->id !== $maya->id || $item['relation'] !== 'residence'));
    }

    public function test_year_range_job_is_possibly_going_on(): void
    {
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);
        $this->employment($user, $you, 'The record shop', 2001, 2003);

        $page = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'));
        $job = $page['concurrent']->first(fn (array $item) => str_contains($item['label'], 'record shop'));

        $this->assertNotNull($page['hero']);
        $this->assertNotNull($job);
        $this->assertSame('possibly', $job['answer']);

        $connection = $job['connection'];
        $connectionUrl = route('spans.connection.by-id', [
            'subject' => $connection->parent,
            'predicate' => 'worked-at',
            'object' => $connection->child,
            'shortId' => $connection->connectionSpan->short_id,
        ]);
        $this->assertSame($connectionUrl, $job['url']);

        $explore = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.index'));
        $explore->assertOk();
        $assembled = $this->assembledEchoPage($user, '2026-12-29');
        $this->assertStringContainsString($connectionUrl, $assembled);
        $this->assertStringNotContainsString('<a href="'.route('spans.show', $connection->child).'">working at The record shop</a>', $assembled);

        $echoPage = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.show', $page['hero']['short_id']));
        $echoPage->assertOk();
        $echoPage->assertSee($connectionUrl, false);
        $echoPage->assertDontSee('<a href="'.route('spans.show', $connection->child).'">working at The record shop</a>', false);
    }

    public function test_empty_page_shows_questions_and_no_random_people(): void
    {
        $user = User::factory()->create();
        $you = $user->personalSpan;
        $you->update(['name' => 'Lonely']);
        $missingBirth = Span::create([
            'name' => 'Tom',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        $connectionSpan = Span::create([
            'name' => 'Lonely - Tom Family Connection',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'family',
            'parent_id' => $you->id,
            'child_id' => $missingBirth->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
        Span::factory()->create([
            'name' => 'Random Famous Person',
            'type_id' => 'person',
            'access_level' => 'public',
            'start_year' => 1940,
            'start_month' => 1,
            'start_day' => 1,
        ]);

        $response = $this->actingAs($user)->get(route('echoes.index'));

        $response->assertOk();
        $response->assertDontSee('Random Famous Person');
        $questions = $this->actingAs($user)->get(route('echoes.questions'));
        $questions->assertOk();
        $questions->assertSee('When was Tom born?');
    }

    public function test_echo_page_shows_the_bristol_sentence(): void
    {
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.index'));

        $response->assertOk();
        $response->assertSee('explore-echo-page', false);
        $response->assertSee('data-tour="main-menu-echoes"', false);
        $response->assertSee(route('echoes.index'), false);
        $response->assertDontSee('<h1 class="display-4 mb-3">Echoes</h1>', false);
        $response->assertDontSee('Moments from one life coming round again in another');
        $response->assertSee('col-md-6 col-lg-4', false);
        $response->assertSee('Now');
        $response->assertSee('Coming up');
        $response->assertSee('Just gone');
        $response->assertSee('Chronological');
        $response->assertSee('By person');
        $response->assertSee('data-echo-group="person"', false);
        $response->assertSee('Maya');
        $response->assertSee('You');
        $assembled = $this->assembledEchoPage($user, '2026-12-29');
        $this->assertStringContainsString('On 29 December 2026, Maya is now the age you were when you moved to Bristol', strip_tags($assembled));
        $this->assertStringContainsString('Bristol', $assembled);
        $this->assertStringNotContainsString('<div class="small text-muted mt-1">', $assembled);
        $this->assertStringNotContainsString('<div class="small mt-1">', $assembled);
        $this->assertStringNotContainsString('→', $assembled);
        $echo = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['relation'] === 'residence');
        $this->assertNotEmpty($echo['short_id']);
        $showUrl = route('echoes.show', $echo['short_id']);
        $dateUrl = route('date.explore', ['date' => '2026-12-29']);
        $this->assertStringContainsString($showUrl, $assembled);
        $this->assertStringContainsString('bi-soundwave', $assembled);
        $this->assertStringContainsString('On <a href="'.$dateUrl.'">29 December 2026</a>, ', $assembled);
        $this->assertStringNotContainsString('On <a href="'.$showUrl.'">29 December 2026</a>', $assembled);
        $this->assertStringNotContainsString('>On 29 December 2026</a>', $assembled);
        $this->assertStringNotContainsString('>On 29 December 2026, </a>', $assembled);
    }

    public function test_an_echo_keeps_the_same_short_id(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $first = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');
        $second = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $this->assertNotEmpty($first['short_id']);
        $this->assertSame($first['short_id'], $second['short_id']);
        $this->assertSame(
            1,
            \App\Models\StoredEcho::query()->where('short_id', $first['short_id'])->count()
        );
    }

    public function test_echo_page_shows_the_stored_echo(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $echo = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.show', $echo['short_id']));

        $response->assertOk();
        $response->assertSeeText('On 29 December 2026, Maya is now the age you were when you moved to Bristol');
        $response->assertSee('bi-soundwave', false);
        $response->assertSee('On <a href="'.route('date.explore', ['date' => '2026-12-29']).'">29 December 2026</a>, ', false);
        $response->assertDontSee('→');
        $response->assertSeeText('29 December 2026');
        $response->assertSeeText('12 September 2001');
        $this->assertSame('21 years old', $echo['then_age_label']);
        $this->assertSame('21 years old', $echo['now_age_label']);
        $response->assertSeeText('21 years old');
        $response->assertSee(route('spans.at-date', ['span' => $you, 'date' => '2001-09-12']), false);
        $response->assertSee(route('spans.at-date', ['span' => $maya, 'date' => '2026-12-29']), false);
        $response->assertDontSee('The moment');
        $response->assertSee('col-md-4', false);

        $connection = Connection::query()
            ->with(['parent', 'child', 'type', 'connectionSpan'])
            ->findOrFail($echo['connection_id']);
        $connectionUrl = route('spans.connection.by-id', [
            'subject' => $connection->parent,
            'predicate' => 'lived-in',
            'object' => $connection->child,
            'shortId' => $connection->connectionSpan->short_id,
        ]);
        $response->assertSee($connectionUrl, false);
        $response->assertSeeText('You moved to Bristol');
        $response->assertSeeText('View connection');
        $response->assertDontSee('echo-page-mini-map', false);
    }

    public function test_echo_page_shows_a_mini_map_for_a_place_connection(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $place = $this->residence($user, $you, 'Bristol', 2001, 9, 12);
        $place['place']->update([
            'metadata' => [
                'coordinates' => [
                    'latitude' => 51.4545,
                    'longitude' => -2.5879,
                ],
            ],
        ]);

        $echo = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.show', $echo['short_id']));

        $response->assertOk();
        $response->assertSee('echo-page-mini-map', false);
        $response->assertSee('data-lat="51.4545"', false);
        $response->assertSee('data-lng="-2.5879"', false);
        $response->assertSee('leaflet@1.9.4', false);
    }

    public function test_echo_page_is_hidden_when_the_viewer_cannot_see_it(): void
    {
        $owner = User::factory()->create();
        $richard = $this->person($owner, 'Richard', 1980, 5, 4);
        $richard->update(['access_level' => 'private']);
        $maya = $this->person($owner, 'Maya', 2005, 8, 20);
        $maya->update(['access_level' => 'private']);
        $maya->addParent($richard);
        $this->residence($owner, $richard, 'Bristol', 2001, 9, 12);
        $this->attachPersonalSpan($owner, $richard);

        $echo = app(EchoService::class)->page($owner, $richard->fresh(), Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['relation'] === 'residence');
        $this->assertNotEmpty($echo['short_id']);

        $viewer = User::factory()->create();
        $viewerPerson = $this->person($viewer, 'Viewer', 1975, 1, 1);
        $this->attachPersonalSpan($viewer, $viewerPerson);

        $this->actingAs($viewer)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.show', $echo['short_id']))
            ->assertNotFound();
    }

    public function test_echo_page_includes_a_cousin_from_the_family_card(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $gran = $this->person($user, 'Gran', 1920, 1, 1);
        $parent = $this->person($user, 'Pat', 1950, 1, 1);
        $uncle = $this->person($user, 'Alex', 1952, 1, 1);
        $cousin = $this->person($user, 'Casey', 2005, 8, 20);
        $parent->addParent($gran);
        $uncle->addParent($gran);
        $you->addParent($parent);
        $cousin->addParent($uncle);
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $circle = app(EchoService::class)->circle($you->fresh());
        $this->assertTrue($circle->contains(fn (Span $person) => $person->id === $cousin->id));

        $echoes = app(EchoService::class)->listen($user, $you->fresh(), Carbon::parse('2026-12-29'));
        $echo = $echoes->first(fn (array $item) => $item['now']->id === $cousin->id && $item['relation'] === 'residence');

        $this->assertNotNull($echo);
        $this->assertStringContainsString('Casey is now the age you were when you moved to Bristol', $echo['sentence']);

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('echoes.index'));

        $response->assertOk();
        $assembled = $this->assembledEchoPage($user, '2026-12-29');
        $this->assertStringContainsString('Casey is now the age you were when you moved to Bristol', strip_tags($assembled));
    }

    public function test_echo_page_groups_echoes_by_person_and_includes_you(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $page = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'));
        $mayaGroup = $page['by_person']->first(fn (array $group) => $group['person']->id === $maya->id);
        $youGroup = $page['by_person']->first(fn (array $group) => $group['is_you']);

        $this->assertNotNull($mayaGroup);
        $this->assertFalse($mayaGroup['is_you']);
        $this->assertTrue($mayaGroup['items']->contains(
            fn (array $echo) => $echo['relation'] === 'residence' && $echo['now']->id === $maya->id
        ));
        $this->assertNotNull($youGroup);
        $this->assertSame($you->id, $youGroup['person']->id);
        $this->assertTrue($page['by_person']->first()['is_you']);
        $this->assertTrue($youGroup['items']->contains(
            fn (array $echo) => $echo['relation'] === 'residence' && $echo['then']->id === $you->id
        ));

        $familyPeople = $page['by_family']
            ->flatMap(fn (array $group) => $group['items'])
            ->flatMap(fn (array $echo) => [$echo['now']->id, $echo['then']->id])
            ->unique()
            ->sort()
            ->values();
        $personPeople = $page['by_person']
            ->pluck('person.id')
            ->unique()
            ->sort()
            ->values();
        $displayedPeople = $page['now']
            ->concat($page['coming_up'])
            ->concat($page['just_gone'])
            ->concat($page['later'])
            ->concat($page['earlier'])
            ->flatMap(fn (array $echo) => [$echo['now']->id, $echo['then']->id])
            ->unique()
            ->sort()
            ->values();

        $this->assertSame($familyPeople->all(), $personPeople->all());
        $this->assertSame($displayedPeople->all(), $personPeople->all());
    }

    public function test_echo_page_people_sets_include_cultural_echoes(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 2002, 1, 8);
        $this->attachPersonalSpan($user, $you);
        $owner = User::factory()->create();
        $bowie = Span::create([
            'name' => 'David Bowie',
            'type_id' => 'person',
            'start_year' => 1947,
            'start_month' => 1,
            'start_day' => 8,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $album = Span::create([
            'name' => 'Hunky Dory',
            'type_id' => 'thing',
            'start_year' => 1971,
            'start_month' => 12,
            'start_day' => 17,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
        $created = Span::create([
            'name' => 'David Bowie created Hunky Dory',
            'type_id' => 'connection',
            'start_year' => 1971,
            'start_month' => 12,
            'start_day' => 17,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $bowie->id,
            'child_id' => $album->id,
            'connection_span_id' => $created->id,
        ]);
        $this->addToStarterCollection($created, $owner, 'same_age');

        $page = app(EchoService::class)->page($user, $you->fresh(), Carbon::parse('2026-12-31'));
        $others = $page['by_family']->first(fn (array $group) => $group['title'] === 'Others');

        $this->assertNotNull($others);
        $this->assertTrue($others['items']->contains(
            fn (array $echo) => $echo['then']->id === $bowie->id || $echo['now']->id === $bowie->id
        ));
        $this->assertTrue($page['by_person']->contains(
            fn (array $group) => $group['person']->id === $bowie->id
        ));

        $familyPeople = $page['by_family']
            ->flatMap(fn (array $group) => $group['items'])
            ->flatMap(fn (array $echo) => [$echo['now']->id, $echo['then']->id])
            ->unique()
            ->sort()
            ->values();
        $personPeople = $page['by_person']
            ->pluck('person.id')
            ->unique()
            ->sort()
            ->values();
        $displayedPeople = $page['now']
            ->concat($page['coming_up'])
            ->concat($page['just_gone'])
            ->concat($page['later'])
            ->concat($page['earlier'])
            ->flatMap(fn (array $echo) => [$echo['now']->id, $echo['then']->id])
            ->unique()
            ->sort()
            ->values();

        $this->assertSame($familyPeople->all(), $personPeople->all());
        $this->assertSame($displayedPeople->all(), $personPeople->all());
        $this->assertTrue($personPeople->contains($bowie->id));

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-31')
            ->get(route('echoes.index'));

        $response->assertOk();
        $response->assertSee('Others');
        $response->assertSee('data-echo-family-group="Others"', false);
    }

    public function test_person_span_page_shows_echoes_for_that_person(): void
    {
        Carbon::setTestNow('2026-12-29');
        [$user, $you, $maya] = $this->youAndMaya();
        $place = $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $you));

        $response->assertOk();
        $response->assertSee('id="span-echo-card-'.$you->id.'"', false);
        $response->assertSeeText('On 29 December 2026, Maya is now the age you were when you moved to Bristol');
        $response->assertSee('On <a href="'.route('date.explore', ['date' => '2026-12-29']).'">29 December 2026</a>, ', false);
        $this->assertSpanNameLink($response->getContent(), $maya, 'Maya');
        $response->assertDontSee('>you</a>', false);
        $this->assertSpanNameLink($response->getContent(), $place['place'], 'Bristol');

        $echo = app(EchoService::class)->spanPage($user, $you, Carbon::parse('2026-12-29'))['hero'];
        $this->assertNotEmpty($echo['short_id']);
        $response->assertSee('bi-soundwave', false);
        $response->assertSee('aria-label="'.$echo['echo_date_label'].'"', false);
        $response->assertSee(route('echoes.show', $echo['short_id']), false);
        $response->assertDontSee('<a href="'.route('echoes.show', $echo['short_id']).'">'.$echo['echo_date_label'].'</a>', false);
        $response->assertDontSee('small d-block', false);
    }

    public function test_parent_span_page_shows_earlier_echoes(): void
    {
        Carbon::setTestNow('2026-12-29');
        $user = User::factory()->create();
        $you = $this->person($user, 'Alex', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $parent = $this->person($user, 'Pat', 1950, 1, 1);
        $you->addParent($parent);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $parent));

        $response->assertOk();
        $response->assertSee('id="span-echo-card-'.$parent->id.'"', false);
        $response->assertSeeText('you were the age Pat was when Alex was born');
        $response->assertDontSee('You were the age Pat was when Alex was born');
        $this->assertSpanNameLink($response->getContent(), $parent, 'Pat');
        $response->assertDontSee('>you</a>', false);
    }

    public function test_span_page_prioritises_works_over_family_relationships(): void
    {
        Carbon::setTestNow('2026-12-29');
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $author = $this->person($user, 'Pat Author', 1950, 1, 1);
        $partner = $this->person($user, 'Sam Partner', 1951, 1, 1);
        $this->book($user, $author, 'The Quiet Book', 1973, 6, 1);
        $this->relationship($user, $author, $partner, 1980, 1, 1, 1990, 1, 1);

        $page = app(EchoService::class)->spanPage($user, $author, Carbon::parse('2026-12-29'));

        $this->assertNotNull($page['hero']);
        $this->assertSame('created', $page['hero']['relation']);
        $this->assertStringContainsString('The Quiet Book came out', $page['hero']['sentence']);
        $this->assertSame('created', $page['earlier']->first()['relation']);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $author));

        $response->assertOk();
        $response->assertSeeText('The Quiet Book came out');
        $response->assertSeeText('their relationship with Sam Partner ended');
    }

    public function test_span_page_prioritises_film_appearances_over_family_relationships(): void
    {
        Carbon::setTestNow('2026-12-29');
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $actor = $this->person($user, 'Pat Actor', 1942, 7, 13);
        $partner = $this->person($user, 'Sam Partner', 1945, 1, 1);
        $film = $this->filmAppearance($user, $actor, 'The Quiet Film', 1981, 6, 12);
        $this->relationship($user, $actor, $partner, 1980, 1, 1, 1990, 1, 1);

        $page = app(EchoService::class)->spanPage($user, $actor, Carbon::parse('2026-12-29'));

        $this->assertNotNull($page['hero']);
        $this->assertSame('features', $page['hero']['relation']);
        $this->assertSame($film->id, $page['hero']['event_span']->id);
        $this->assertStringContainsString('appeared in The Quiet Film', $page['hero']['sentence']);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $actor));

        $response->assertOk();
        $response->assertSeeText('appeared in The Quiet Film');
        $this->assertSpanNameLink($response->getContent(), $film, 'The Quiet Film');
        $response->assertSeeText('their relationship with Sam Partner ended');

        $filmPage = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $film));
        $filmPage->assertOk();
        $filmPage->assertSee('id="span-echo-card-'.$film->id.'"', false);
        $filmPage->assertSeeText('appeared in The Quiet Film');
    }

    public function test_photo_features_do_not_become_film_appearance_echoes(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $person = $this->person($user, 'Pat Person', 1950, 1, 1);
        $this->photoFeature($user, $person, 'A Portrait', 1973, 6, 1);

        $page = app(EchoService::class)->spanPage($user, $person, Carbon::parse('2026-12-29'));
        $echoes = collect([$page['hero']])
            ->merge($page['now'])
            ->merge($page['coming_up'])
            ->merge($page['just_gone'])
            ->merge($page['later'])
            ->merge($page['earlier'])
            ->filter();

        $this->assertTrue($echoes->every(fn (array $echo) => $echo['relation'] !== 'features'));
    }

    public function test_span_page_echoes_a_programme_appearance(): void
    {
        Carbon::setTestNow('2026-12-29');
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $presenter = $this->person($user, 'Pat Presenter', 1955, 3, 2);
        $programme = $this->appearance($user, $presenter, 'The Quiet Programme', 'programme', 1984, 9, 8);

        $page = app(EchoService::class)->spanPage($user, $presenter, Carbon::parse('2026-12-29'));

        $this->assertNotNull($page['hero']);
        $this->assertSame('features', $page['hero']['relation']);
        $this->assertSame($programme->id, $page['hero']['event_span']->id);
        $this->assertStringContainsString('appeared in The Quiet Programme', $page['hero']['sentence']);
    }

    public function test_span_page_prioritises_participation_over_ordinary_life_events(): void
    {
        Carbon::setTestNow('2026-12-29');
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $astronaut = $this->person($user, 'Pat Astronaut', 1930, 8, 5);
        $partner = $this->person($user, 'Sam Partner', 1932, 1, 1);
        $mission = $this->participation($user, $astronaut, 'The Quiet Mission', 'journey', 1969, 7, 16);
        $this->relationship($user, $astronaut, $partner, 1956, 1, 1, 1994, 1, 1);
        $this->employment($user, $astronaut, 'The Quiet Agency', 1958, 1971);

        $page = app(EchoService::class)->spanPage($user, $astronaut, Carbon::parse('2026-12-29'));

        $this->assertNotNull($page['hero']);
        $this->assertSame('participation', $page['hero']['relation']);
        $this->assertSame($mission->id, $page['hero']['event_span']->id);
        $this->assertStringContainsString('took part in The Quiet Mission', $page['hero']['sentence']);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $astronaut));

        $response->assertOk();
        $response->assertSeeText('took part in The Quiet Mission');
        $this->assertSpanNameLink($response->getContent(), $mission, 'The Quiet Mission');
    }

    public function test_future_echoes_in_the_now_window_say_will_be(): void
    {
        Carbon::setTestNow('2026-12-20');
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-20'));
        $echo = $echoes->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $this->assertNotNull($echo);
        $this->assertSame('now', $echo['group']);
        $this->assertSame('2026-12-29', $echo['echo_date']->toDateString());
        $this->assertStringContainsString('Maya will be the age you were when you moved to Bristol', $echo['sentence']);
        $this->assertStringNotContainsString('is now', $echo['sentence']);
    }

    public function test_just_gone_echoes_do_not_say_recently(): void
    {
        Carbon::setTestNow('2027-03-01');
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $echoes = app(EchoService::class)->listen($user, $you, Carbon::parse('2027-03-01'));
        $echo = $echoes->first(fn (array $item) => $item['relation'] === 'residence');

        $this->assertNotNull($echo);
        $this->assertSame('just_gone', $echo['group']);
        $this->assertStringContainsString('Maya was the age you were when you moved to Bristol', $echo['sentence']);
        $this->assertStringNotContainsString('recently', $echo['sentence']);
    }

    public function test_span_page_lists_put_the_echo_date_first(): void
    {
        Carbon::setTestNow('2026-12-29');
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);
        $this->residence($user, $you, 'Leeds', 2001, 12, 1);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $you));

        $response->assertOk();
        $response->assertSeeText('On 19 March 2027, Maya will be the age you were when you moved to Leeds');
    }

    public function test_another_persons_page_echoes_between_the_viewer_and_that_person(): void
    {
        Carbon::setTestNow('2026-12-29');
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $maya));

        $response->assertOk();
        $response->assertSeeText('Maya is now the age you were when you moved to Bristol');
    }

    public function test_another_persons_page_hides_echoes_that_do_not_involve_the_viewer(): void
    {
        Carbon::setTestNow('2026-12-29');
        $owner = User::factory()->create();
        $richard = $this->person($owner, 'Richard', 1980, 5, 4);
        $maya = $this->person($owner, 'Maya', 2005, 8, 20);
        $maya->addParent($richard);
        $this->residence($owner, $richard, 'Bristol', 2001, 9, 12);
        $viewer = User::factory()->create();
        $viewerPerson = $this->person($viewer, 'Viewer', 1975, 1, 1);
        $this->attachPersonalSpan($viewer, $viewerPerson);

        $response = $this->followingRedirects()
            ->actingAs($viewer)
            ->get(route('spans.show', $maya));

        $response->assertOk();
        $response->assertDontSeeText('Maya is now the age Richard was when they moved to Bristol');
        $response->assertDontSeeText('the age you were');
    }

    public function test_own_span_page_hides_echoes_between_other_people(): void
    {
        Carbon::setTestNow('2026-12-29');
        [$user, $you, $maya] = $this->youAndMaya();
        $tom = $this->person($user, 'Tom', 2004, 8, 20);
        $tom->addParent($you);
        $this->residence($user, $tom, 'Leeds', 2025, 12, 29);

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $you));

        $response->assertOk();
        $response->assertDontSeeText('Maya is now the age Tom was when they moved to Leeds');
    }

    public function test_place_span_page_shows_echoes_between_the_viewer_and_that_place(): void
    {
        Carbon::setTestNow('2026-12-29');
        [$user, $you, $maya] = $this->youAndMaya();
        $place = $this->residence($user, $you, 'Bristol', 2001, 9, 12);
        $this->residence($user, $maya, 'Bristol', 2010, 1, 1);
        $mayaResidence = Connection::where('parent_id', $maya->id)->where('type_id', 'residence')->first();
        $mayaResidence->update(['child_id' => $place['place']->id]);

        $response = $this->actingAs($user)
            ->get(route('places.show', $place['place']));

        $response->assertOk();
        $response->assertSee('id="span-echo-card-'.$place['place']->id.'"', false);
        $response->assertSeeText('Maya is now the age you were when you moved to Bristol');
    }

    public function test_band_membership_echoes_an_album_released_while_they_were_in_the_band(): void
    {
        Carbon::setTestNow('2026-12-29');
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $singer = $this->person($user, 'Pat Singer', 1968, 10, 7);
        $band = $this->band($user, 'The Quiet Band', 1985);
        $this->membership($user, $singer, $band, 1985, null, null);
        $album = $this->album($user, $band, 'The Quiet Album', 1997, 5, 21);

        $page = app(EchoService::class)->spanPage($user, $singer, Carbon::parse('2026-12-29'));
        $echo = collect([$page['hero']])
            ->merge($page['now'])
            ->merge($page['coming_up'])
            ->merge($page['just_gone'])
            ->merge($page['later'])
            ->merge($page['earlier'])
            ->first(fn ($item) => is_array($item) && ($item['relation'] ?? null) === 'band_created');

        $this->assertNotNull($echo);
        $this->assertSame($album->id, $echo['event_span']->id);
        $this->assertSame($band->id, $echo['via_span']->id);
        $this->assertStringContainsString('The Quiet Band released The Quiet Album', $echo['sentence']);

        $personPage = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $singer));
        $personPage->assertOk();
        $personPage->assertSeeText('The Quiet Band released The Quiet Album');
        $this->assertSpanNameLink($personPage->getContent(), $band, 'The Quiet Band');
        $this->assertSpanNameLink($personPage->getContent(), $album, 'The Quiet Album');

        $albumPage = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $album));
        $albumPage->assertOk();
        $albumPage->assertSee('id="span-echo-card-'.$album->id.'"', false);
        $albumPage->assertSeeText('The Quiet Band released The Quiet Album');

        $bandPage = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $band));
        $bandPage->assertOk();
        $bandPage->assertSeeText('The Quiet Band released The Quiet Album');
    }

    public function test_album_released_after_leaving_the_band_does_not_echo(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $singer = $this->person($user, 'Pat Singer', 1968, 10, 7);
        $band = $this->band($user, 'The Quiet Band', 1985);
        $this->membership($user, $singer, $band, 1985, 1990, null);
        $this->album($user, $band, 'The Later Album', 1997, 5, 21);

        $page = app(EchoService::class)->spanPage($user, $singer, Carbon::parse('2026-12-29'));
        $echoes = collect([$page['hero']])
            ->merge($page['earlier'])
            ->merge($page['later'])
            ->filter();

        $this->assertTrue($echoes->every(fn (array $echo) => $echo['relation'] !== 'band_created'));
    }

    public function test_band_tracks_do_not_echo_through_membership(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $singer = $this->person($user, 'Pat Singer', 1968, 10, 7);
        $band = $this->band($user, 'The Quiet Band', 1985);
        $this->membership($user, $singer, $band, 1985, null, null);
        $this->album($user, $band, 'The Quiet Track', 1997, 5, 21, 'track');

        $page = app(EchoService::class)->spanPage($user, $singer, Carbon::parse('2026-12-29'));
        $echoes = collect([$page['hero']])
            ->merge($page['earlier'])
            ->merge($page['later'])
            ->filter();

        $this->assertTrue($echoes->every(fn (array $echo) => ($echo['event_span']->name ?? null) !== 'The Quiet Track'));
    }

    public function test_place_span_page_hides_echoes_that_are_not_about_that_place(): void
    {
        Carbon::setTestNow('2026-12-29');
        [$user, $you, $maya] = $this->youAndMaya();
        $place = $this->residence($user, $you, 'Bristol', 2001, 9, 12);
        $this->residence($user, $you, 'Leeds', 2001, 9, 12);

        $response = $this->actingAs($user)
            ->get(route('places.show', $place['place']));

        $response->assertOk();
        $response->assertSeeText('Maya is now the age you were when you moved to Bristol');
        $response->assertDontSeeText('Maya is now the age you were when you moved to Leeds');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @return array{0: User, 1: Span, 2: Span}
     */
    private function youAndMaya(): array
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005, 8, 20);
        $maya->addParent($you);

        return [$user, $you->fresh(), $maya->fresh()];
    }

    private function attachPersonalSpan(User $user, Span $span): void
    {
        $span->update([
            'is_personal_span' => true,
            'owner_id' => $user->id,
            'access_level' => 'private',
        ]);
        $user->personal_span_id = $span->id;
        $user->save();
        $user->unsetRelation('personalSpan');
    }

    private function person(
        User $user,
        string $name,
        int $year,
        ?int $month,
        ?int $day,
        ?int $endYear = null,
        ?int $endMonth = null,
        ?int $endDay = null
    ): Span {
        return Span::create([
            'name' => $name,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'end_day' => $endDay,
        ])->fresh();
    }

    /**
     * @return array{place: Span, connection_span: Span}
     */
    private function residence(User $user, Span $person, string $placeName, int $year, ?int $month, ?int $day): array
    {
        $place = Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' lived in '.$placeName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        Connection::create([
            'type_id' => 'residence',
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return ['place' => $place->fresh(), 'connection_span' => $connectionSpan->fresh()];
    }

    private function relationship(
        User $user,
        Span $person,
        Span $other,
        int $startYear,
        int $startMonth,
        int $startDay,
        int $endYear,
        int $endMonth,
        int $endDay
    ): void {
        $connectionSpan = Span::create([
            'name' => $person->name.' and '.$other->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $startYear,
            'start_month' => $startMonth,
            'start_day' => $startDay,
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'end_day' => $endDay,
        ]);
        Connection::create([
            'type_id' => 'relationship',
            'parent_id' => $person->id,
            'child_id' => $other->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function band(User $user, string $name, int $year): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'band',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
        ])->fresh();
    }

    private function membership(
        User $user,
        Span $person,
        Span $band,
        int $year,
        ?int $endYear,
        ?int $endMonth,
        ?int $endDay = null
    ): void {
        $connectionSpan = Span::create([
            'name' => $person->name.' joined '.$band->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'end_day' => $endDay,
        ]);
        Connection::create([
            'type_id' => 'membership',
            'parent_id' => $person->id,
            'child_id' => $band->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function album(
        User $user,
        Span $creator,
        string $title,
        int $year,
        int $month,
        int $day,
        string $subtype = 'album'
    ): Span {
        $album = Span::create([
            'name' => $title,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'metadata' => ['subtype' => $subtype],
        ]);
        $connectionSpan = Span::create([
            'name' => $creator->name.' created '.$title,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $creator->id,
            'child_id' => $album->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $album->fresh();
    }

    private function filmAppearance(
        User $user,
        Span $person,
        string $title,
        int $year,
        int $month,
        int $day
    ): Span {
        return $this->appearance($user, $person, $title, 'film', $year, $month, $day);
    }

    private function appearance(
        User $user,
        Span $person,
        string $title,
        string $subtype,
        int $year,
        int $month,
        int $day
    ): Span {
        $work = Span::create([
            'name' => $title,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'metadata' => ['subtype' => $subtype],
        ]);
        $connectionSpan = Span::create([
            'name' => $work->name.' features '.$person->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'features',
            'parent_id' => $work->id,
            'child_id' => $person->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $work->fresh();
    }

    private function participation(
        User $user,
        Span $person,
        string $name,
        string $typeId,
        int $year,
        int $month,
        int $day
    ): Span {
        $event = Span::create([
            'name' => $name,
            'type_id' => $typeId,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' took part in '.$name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        Connection::create([
            'type_id' => 'participation',
            'parent_id' => $person->id,
            'child_id' => $event->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $event->fresh();
    }

    private function photoFeature(
        User $user,
        Span $person,
        string $title,
        int $year,
        int $month,
        int $day
    ): void {
        $photo = Span::create([
            'name' => $title,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'metadata' => ['subtype' => 'photo'],
        ]);
        $connectionSpan = Span::create([
            'name' => $photo->name.' features '.$person->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'features',
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function book(User $user, Span $person, string $title, int $year, int $month, int $day): void
    {
        $book = Span::create([
            'name' => $title,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'metadata' => ['subtype' => 'book'],
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' created '.$title,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $person->id,
            'child_id' => $book->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function employment(User $user, Span $person, string $orgName, int $startYear, int $endYear): void
    {
        $org = Span::create([
            'name' => $orgName,
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $startYear,
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' worked at '.$orgName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $startYear,
            'end_year' => $endYear,
        ]);
        Connection::create([
            'type_id' => 'employment',
            'parent_id' => $person->id,
            'child_id' => $org->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function addToStarterCollection(Span $item, User $owner, string $kind): void
    {
        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Starter moments')
            ->first();

        if (! $collection) {
            $collection = Span::create([
                'name' => 'Starter moments',
                'type_id' => 'collection',
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'state' => 'complete',
                'access_level' => 'public',
            ]);
        }

        $connectionSpan = Span::create([
            'name' => $collection->name.' contains '.$item->name,
            'type_id' => 'connection',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
            'metadata' => [
                'timeless' => true,
                'echolocation_edge' => 'start',
                'echolocation_kind' => $kind,
            ],
        ]);

        Connection::create([
            'parent_id' => $collection->id,
            'child_id' => $item->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function assembledEchoPage(User $user, ?string $date = null): string
    {
        $shellRequest = $this->actingAs($user);
        if ($date) {
            $shellRequest = $shellRequest->withCookie('time_travel_date', $date);
        }
        $html = $shellRequest->get(route('echoes.index'))->assertOk()->getContent();

        preg_match_all('/data-echo-person-slug="([^"]+)"/', $html, $matches);
        $heroShortId = null;
        $heroSort = null;
        foreach ($matches[1] as $slug) {
            $sliceRequest = $this->actingAs($user);
            if ($date) {
                $sliceRequest = $sliceRequest->withCookie('time_travel_date', $date);
            }
            $slice = $sliceRequest->withCredentials()->getJson(route('echoes.slice', ['person' => $slug]));
            $slice->assertOk();
            foreach ($slice->json('echoes') as $echo) {
                $html .= $echo['html'];
            }
            $hero = $slice->json('hero');
            if ($hero && ($heroSort === null || $hero['sort'] < $heroSort)) {
                $heroSort = $hero['sort'];
                $heroShortId = $hero['short_id'] ?? null;
                $html .= $hero['html'];
            }
        }

        if ($heroShortId) {
            $concurrentRequest = $this->actingAs($user);
            if ($date) {
                $concurrentRequest = $concurrentRequest->withCookie('time_travel_date', $date);
            }
            $html .= $concurrentRequest->withCredentials()->get(route('echoes.concurrent', $heroShortId))->assertOk()->getContent();
        }

        $questionsRequest = $this->actingAs($user);
        if ($date) {
            $questionsRequest = $questionsRequest->withCookie('time_travel_date', $date);
        }
        $html .= $questionsRequest->withCredentials()->get(route('echoes.questions'))->assertOk()->getContent();

        return $html;
    }

    private function assertSpanNameLink(string $html, Span $span, string $label): void
    {
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('spans.show', $span), '/').'"[^>]*>'.preg_quote($label, '/').'<\/a>/',
            $html
        );
    }
}

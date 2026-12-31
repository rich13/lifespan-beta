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
        $this->get(route('explore.echo'))->assertRedirect(route('login'));
    }

    public function test_guest_is_redirected_from_an_echo_page(): void
    {
        $this->get('/echoes/abcd1234')->assertRedirect(route('login'));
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
            ->get(route('explore.echo'));
        $explore->assertOk();
        $explore->assertSee($connectionUrl, false);
        $explore->assertDontSee('<a href="'.route('spans.show', $connection->child).'">working at The record shop</a>', false);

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

        $response = $this->actingAs($user)->get(route('explore.echo'));

        $response->assertOk();
        $response->assertSee('When was Tom born?');
        $response->assertDontSee('Random Famous Person');
    }

    public function test_echo_page_shows_the_bristol_sentence(): void
    {
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '2026-12-29')
            ->get(route('explore.echo'));

        $response->assertOk();
        $response->assertSeeText('On 29 December 2026, Maya is now the age you were when you moved to Bristol');
        $response->assertSee('Bristol');
        $response->assertSee('explore-echo-page', false);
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
        $response->assertSee('>You</a>', false);
        $echo = app(EchoService::class)->page($user, $you, Carbon::parse('2026-12-29'))['now']
            ->first(fn (array $item) => $item['relation'] === 'residence');
        $this->assertNotEmpty($echo['short_id']);
        $response->assertSee(route('echoes.show', $echo['short_id']), false);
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
        $response->assertSeeText('29 December 2026');
        $response->assertSeeText('12 September 2001');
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
            ->get(route('explore.echo'));

        $response->assertOk();
        $response->assertSeeText('Casey is now the age you were when you moved to Bristol');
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
        $response->assertSee('<a href="'.route('spans.show', $maya).'">Maya</a>', false);
        $response->assertDontSee('<a href="'.route('spans.show', $you).'">you</a>', false);
        $response->assertSee('<a href="'.route('spans.show', $place['place']).'">Bristol</a>', false);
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
        $response->assertSee('<a href="'.route('spans.show', $parent).'">Pat</a>', false);
        $response->assertDontSee('<a href="'.route('spans.show', $you).'">you</a>', false);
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
        $personPage->assertSee('<a href="'.route('spans.show', $band).'">The Quiet Band</a>', false);
        $personPage->assertSee('<a href="'.route('spans.show', $album).'">The Quiet Album</a>', false);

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
}

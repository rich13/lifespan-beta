<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\EcholocationService;
use Carbon\Carbon;
use Tests\TestCase;

class EcholocationExploreTest extends TestCase
{
    public function test_guest_is_redirected_from_echolocation_page(): void
    {
        $this->get(route('explore.echolocation'))->assertRedirect(route('login'));
    }

    public function test_same_age_lands_on_the_matching_day_in_this_life(): void
    {
        $birth = Carbon::parse('1969-06-10');
        $service = app(EcholocationService::class);
        $moment = [
            'key' => 'same-age-example',
            'kind' => 'same_age',
            'label' => 'HMS Beagle',
            'sentence' => 'Charles Darwin was 22 when the Beagle voyage began.',
            'year' => 1831,
            'month' => 12,
            'day' => 27,
            'birth_year' => 1809,
            'birth_month' => 2,
            'birth_day' => 12,
        ];

        $bounce = $service->landMoment(
            $moment,
            $birth,
            Carbon::parse('2026-12-30'),
            Carbon::parse('2025-12-30')
        );

        $this->assertNotNull($bounce);
        $this->assertSame('1992-04-25', $bounce['landing']->toDateString());
        $this->assertSame(22, $bounce['age_years']);
    }

    public function test_year_only_birth_is_never_used_for_same_age(): void
    {
        $service = app(EcholocationService::class);
        $moment = [
            'key' => 'same-age-example',
            'kind' => 'same_age',
            'label' => 'HMS Beagle',
            'sentence' => 'Charles Darwin was 22 when the Beagle voyage began.',
            'year' => 1831,
            'month' => 12,
            'day' => 27,
            'birth_year' => 1809,
            'birth_month' => null,
            'birth_day' => null,
        ];

        $bounce = $service->landMoment(
            $moment,
            Carbon::parse('1969-06-10'),
            Carbon::parse('2026-12-30'),
            Carbon::parse('2025-12-30')
        );

        $this->assertNull($bounce);
    }

    public function test_year_only_leaving_uses_the_age_stretch(): void
    {
        $service = app(EcholocationService::class);
        $moment = [
            'key' => 'darwin-edinburgh-end',
            'kind' => 'same_age',
            'label' => 'University of Edinburgh Medical School',
            'sentence' => 'Charles Darwin left University of Edinburgh Medical School in 1827. Charles Darwin was 17 or 18.',
            'year' => 1827,
            'month' => null,
            'day' => null,
            'window_from' => '1827-01-01',
            'window_to' => '1827-12-31',
            'birth_year' => 1809,
            'birth_month' => 2,
            'birth_day' => 12,
        ];

        $bounce = $service->landMoment(
            $moment,
            Carbon::parse('2000-02-13'),
            Carbon::parse('2026-12-30'),
            Carbon::parse('2025-12-30')
        );

        $this->assertNotNull($bounce);
        $this->assertTrue($bounce['window']);
        $this->assertSame('2017-02-13', $bounce['window_from']->toDateString());
        $this->assertSame('2019-02-12', $bounce['window_to']->toDateString());
        $this->assertSame('17 or 18', $bounce['age_label']);
        $this->assertSame('When you were 17 or 18.', $bounce['when_label']);
    }

    public function test_darwin_leaving_edinburgh_reads_the_year_only_end(): void
    {
        $connectionSpan = $this->seedDarwinEdinburgh();

        $moment = app(EcholocationService::class)->momentFromSpan($connectionSpan, 'end', 'same_age');

        $this->assertNotNull($moment);
        $this->assertSame('same_age', $moment['kind']);
        $this->assertSame('Charles Darwin left University of Edinburgh Medical School in 1827. Charles Darwin was 17 or 18.', $moment['sentence']);
        $this->assertSame('1827-01-01', $moment['window_from']);
        $this->assertSame('1827-12-31', $moment['window_to']);
        $this->assertSame($connectionSpan->id.':end', $moment['key']);
    }

    public function test_bounce_comes_from_a_starter_collection_span(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());

        $this->assertNotNull($bounce);
        $this->assertTrue($this->starterCollectionContains($bounce['key']));
        $this->assertContains($bounce['kind'], ['same_date', 'same_age']);
        $this->assertNotSame('', $bounce['sentence']);
        $this->assertTrue($bounce['landing']->gte(Carbon::parse('1976-02-13')));
        $this->assertTrue($bounce['landing']->lte(Carbon::parse('2025-12-30')));

        Carbon::setTestNow();
    }

    public function test_year_only_collection_span_is_not_offered(): void
    {
        Carbon::setTestNow('2026-12-30');

        $owner = User::factory()->create();
        $yearOnly = Span::create([
            'name' => 'Year Only Album',
            'type_id' => 'thing',
            'start_year' => 1994,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
        $this->addToStarterCollection($yearOnly, $owner);

        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());

        $this->assertTrue($bounce === null || $bounce['key'] !== $yearOnly->id);
        if ($bounce) {
            $this->assertTrue($bounce['landing']->lte(Carbon::parse('2025-12-30')));
        }

        Carbon::setTestNow();
    }

    public function test_same_age_moment_reads_the_person_and_work_dates(): void
    {
        $owner = User::factory()->create();
        $person = Span::create([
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
        $connectionSpan = Span::create([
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
            'parent_id' => $person->id,
            'child_id' => $album->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $moment = app(EcholocationService::class)->momentFromSpan($connectionSpan);

        $this->assertNotNull($moment);
        $this->assertSame('same_age', $moment['kind']);
        $this->assertSame('David Bowie was 24 when Hunky Dory came out.', $moment['sentence']);
        $this->assertSame(1971, $moment['year']);
        $this->assertSame(12, $moment['month']);
        $this->assertSame(17, $moment['day']);
        $this->assertSame(1947, $moment['birth_year']);
        $this->assertSame(1, $moment['birth_month']);
        $this->assertSame(8, $moment['birth_day']);
    }

    public function test_sync_command_builds_the_starter_collection_from_existing_spans(): void
    {
        $album = $this->seedStarterAlbum();
        Connection::query()
            ->where('child_id', $album->id)
            ->where('type_id', 'contains')
            ->delete();

        $this->artisan('echolocation:sync-starter-moments')->assertSuccessful();

        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Starter moments')
            ->first();

        $this->assertNotNull($collection);
        $this->assertSame('public', $collection->access_level);
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $album->id)
                ->where('type_id', 'contains')
                ->exists()
        );

        $laterAlbum = $this->seedPublicAlbum('Concrete and Gold', 2017, 9, 15);
        $this->artisan('echolocation:sync-starter-moments')->assertSuccessful();
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $laterAlbum->id)
                ->where('type_id', 'contains')
                ->exists()
        );

        $sameAgeSpan = $this->seedSameAgeAlbum('Max Richter', 1966, 3, 22, 'Memoryhouse', 2002, 5, 27);
        $this->artisan('echolocation:sync-starter-moments')->assertSuccessful();
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $sameAgeSpan->id)
                ->where('type_id', 'contains')
                ->exists()
        );

        $darwinSpan = $this->seedDarwinEdinburgh();
        $viewer = User::factory()->create();
        \Cache::put('collection_contents_'.$collection->id.'_guest', collect(['stale']), 604800);
        \Cache::put('collection_contents_'.$collection->id.'_'.$viewer->id, collect(['stale']), 604800);
        $this->artisan('echolocation:sync-starter-moments')->assertSuccessful();
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $collection->id)
                ->where('child_id', $darwinSpan->id)
                ->where('type_id', 'contains')
                ->whereHas('connectionSpan', fn ($query) => $query->where('metadata->echolocation_edge', 'end'))
                ->exists()
        );
        $this->assertFalse(\Cache::has('collection_contents_'.$collection->id.'_guest'));
        $this->assertFalse(\Cache::has('collection_contents_'.$collection->id.'_'.$viewer->id));
    }

    public function test_a_child_born_in_2017_can_get_a_later_starter_moment(): void
    {
        Carbon::setTestNow('2026-12-30');

        $owner = User::factory()->create();
        $album = Span::query()
            ->where('type_id', 'thing')
            ->where('name', 'Concrete and Gold')
            ->where('metadata->subtype', 'album')
            ->first();
        if (! $album) {
            $album = Span::create([
                'name' => 'Concrete and Gold',
                'type_id' => 'thing',
                'start_year' => 2017,
                'start_month' => 9,
                'start_day' => 15,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }
        $this->addToStarterCollection($album, $owner);

        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 2017,
            'start_month' => 2,
            'start_day' => 7,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());

        $this->assertNotNull($bounce);
        $this->assertTrue($bounce['landing']->gte(Carbon::parse('2017-02-07')));
        $this->assertTrue($bounce['landing']->lte(Carbon::parse('2025-12-30')));

        Carbon::setTestNow();
    }

    public function test_one_answer_creates_a_private_placeholder_with_no_dates(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $you = $user->personalSpan;
        $you->update([
            'name' => 'You',
            'start_year' => 1969,
            'start_month' => 6,
            'start_day' => 10,
            'access_level' => 'private',
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $you->fresh());
        $this->assertNotNull($bounce);

        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $connection = Connection::query()
            ->where('parent_id', $you->id)
            ->where('type_id', 'residence')
            ->with(['child', 'connectionSpan'])
            ->first();

        $this->assertNotNull($connection);
        $this->assertSame('Leeds', $connection->child->name);
        $this->assertSame('private', $connection->child->access_level);
        $this->assertSame('placeholder', $connection->child->state);
        $this->assertSame('private', $connection->connectionSpan->access_level);
        $this->assertSame('placeholder', $connection->connectionSpan->state);
        $this->assertNull($connection->connectionSpan->start_year);
        $this->assertNull($connection->connectionSpan->end_year);
        $this->assertSame($bounce['landing']->toDateString(), $connection->connectionSpan->metadata['echolocation']['there'][0]['from']);

        $this->assertFalse($connection->fresh()->isActiveAt(Carbon::parse('2026-12-30')));
        $this->assertTrue($connection->fresh()->isActiveAt($bounce['landing']));

        $other = User::factory()->create();
        $this->actingAs($other)->get(route('places.show', $connection->child))->assertForbidden();

        Carbon::setTestNow();
    }

    public function test_undated_connection_without_echolocation_metadata_stays_active(): void
    {
        $user = User::factory()->create();
        $you = $user->personalSpan;
        $place = Span::create([
            'name' => 'York',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['timeless' => true],
        ]);
        $connectionSpan = Span::create([
            'name' => $you->name.' lived in York',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
        ]);
        $connection = Connection::create([
            'type_id' => 'residence',
            'parent_id' => $you->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $this->assertTrue($connection->fresh()->isActiveAt(Carbon::parse('2026-12-30')));
    }

    public function test_page_asks_where_you_were_living(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->assertNotNull($bounce);

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('Where were you living?')
            ->assertSee('when you were')
            ->assertSee($bounce['sentence'])
            ->assertSee('Timeline')
            ->assertSee('id="timeline-seed-'.$user->personalSpan->id.'"', false)
            ->assertDontSee('Places so far')
            ->assertDontSee('Channel Tunnel');

        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('When did you move there?')
            ->assertSee('Save this date')
            ->assertSee('Timeline')
            ->assertSee('id="timeline-seed-'.$user->personalSpan->id.'"', false)
            ->assertSee('Leeds')
            ->assertDontSee('Places so far')
            ->assertDontSee($bounce['sentence'])
            ->assertDontSee('Were you already living in Leeds')
            ->assertDontSee('The ends stay open until we know when you arrived and left.');

        Carbon::setTestNow();
    }

    public function test_page_offers_many_moments_at_once(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $owner = User::factory()->create();
        $laterAlbum = Span::query()
            ->where('name', 'Kid A')
            ->where('metadata->subtype', 'album')
            ->first();
        if (! $laterAlbum) {
            $laterAlbum = Span::create([
                'name' => 'Kid A',
                'type_id' => 'thing',
                'start_year' => 2000,
                'start_month' => 8,
                'start_day' => 3,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }
        $this->addToStarterCollection($laterAlbum, $owner);

        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounces = app(EcholocationService::class)->offeredBounces($user, $user->personalSpan->fresh());
        $this->assertGreaterThan(1, $bounces->count());

        $page = $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('container-fluid py-4 explore-echolocation-page', false)
            ->assertSee('Where were you living?')
            ->assertSee('Skip this moment');

        foreach ($bounces->take(2) as $bounce) {
            $page->assertSee($bounce['sentence']);
        }

        Carbon::setTestNow();
    }

    public function test_a_later_moment_can_be_answered_without_taking_the_first(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $owner = User::factory()->create();
        $laterAlbum = Span::query()
            ->where('name', 'Kid A')
            ->where('metadata->subtype', 'album')
            ->first();
        if (! $laterAlbum) {
            $laterAlbum = Span::create([
                'name' => 'Kid A',
                'type_id' => 'thing',
                'start_year' => 2000,
                'start_month' => 8,
                'start_day' => 3,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }
        $this->addToStarterCollection($laterAlbum, $owner);

        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $service = app(EcholocationService::class);
        $first = $service->nextBounce($user, $user->personalSpan->fresh());
        $later = $service->offeredBounces($user, $user->personalSpan->fresh())
            ->first(fn (array $bounce) => $bounce['key'] !== $first['key']);

        $this->assertNotNull($first);
        $this->assertNotNull($later);

        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $later['key'],
            'place_name' => 'York',
        ])->assertRedirect(route('explore.echolocation'));

        $this->assertTrue(
            $service->offeredBounces($user, $user->personalSpan->fresh())
                ->contains(fn (array $bounce) => $bounce['key'] === $first['key'])
        );
        $this->assertFalse(
            $service->offeredBounces($user, $user->personalSpan->fresh())
                ->contains(fn (array $bounce) => $bounce['key'] === $later['key'])
        );

        Carbon::setTestNow();
    }

    public function test_timeline_seed_includes_each_saved_residence(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $owner = User::factory()->create();
        $laterAlbum = Span::create([
            'name' => 'Kid A',
            'type_id' => 'thing',
            'start_year' => 2000,
            'start_month' => 8,
            'start_day' => 3,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
        $this->addToStarterCollection($laterAlbum, $owner);

        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $first = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $first['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $second = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->assertNotNull($second);
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $second['key'],
            'place_name' => 'York',
        ])->assertRedirect(route('explore.echolocation'));

        $html = $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('Timeline')
            ->assertDontSee('Places so far')
            ->getContent();

        preg_match('/<script type="application\/json" id="timeline-seed-'.$user->personalSpan->id.'">(.*?)<\/script>/s', $html, $matches);
        $this->assertNotEmpty($matches[1] ?? null);
        $seed = json_decode($matches[1], true);
        $placeNames = collect($seed['span']['connections'] ?? [])->pluck('target_name')->all();

        $this->assertContains('Leeds', $placeNames);
        $this->assertContains('York', $placeNames);

        Carbon::setTestNow();
    }

    public function test_after_a_hit_the_next_question_asks_when_you_moved_there(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $edge = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->assertNotNull($edge);
        $this->assertSame('before', $edge['side']);
        $this->assertSame('date', $edge['kind']);
        $this->assertSame('You were living in Leeds on '.$bounce['landing']->format('j F Y').'. When did you move there?', $edge['question']);

        $startYear = $bounce['landing']->year - 1;
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $edge['connection_span_id'],
            'side' => 'before',
            'answer' => 'date',
            'year' => $startYear,
        ])->assertRedirect(route('explore.echolocation'));

        $connection = Connection::query()
            ->where('parent_id', $user->personalSpan->id)
            ->where('type_id', 'residence')
            ->with('connectionSpan')
            ->first();

        $this->assertSame($startYear, $connection->connectionSpan->metadata['echolocation']['start']['year']);
        $this->assertNull($connection->connectionSpan->start_year);
        $this->assertNull($connection->connectionSpan->end_year);

        $next = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->assertNotNull($next);
        $this->assertSame('after', $next['side']);
        $this->assertSame('You were living in Leeds on '.$bounce['landing']->format('j F Y').'. When did you leave?', $next['question']);

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('When did you leave?')
            ->assertSee('I still live there');

        Carbon::setTestNow();
    }

    public function test_both_dates_are_written_only_when_start_and_end_are_known(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $start = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $startDate = $bounce['landing']->copy()->subYears(2);
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $start['connection_span_id'],
            'side' => 'before',
            'answer' => 'date',
            'day' => $startDate->day,
            'month' => $startDate->month,
            'year' => $startDate->year,
        ])->assertRedirect(route('explore.echolocation'));

        $connection = Connection::query()
            ->where('parent_id', $user->personalSpan->id)
            ->where('type_id', 'residence')
            ->with('connectionSpan')
            ->first();

        $this->assertNull($connection->connectionSpan->start_year);

        $end = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $endYear = $bounce['landing']->year + 2;
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $end['connection_span_id'],
            'side' => 'after',
            'answer' => 'date',
            'year' => $endYear,
        ])->assertRedirect(route('explore.echolocation'));

        $connection->connectionSpan->refresh();
        $this->assertSame($startDate->year, $connection->connectionSpan->start_year);
        $this->assertSame($startDate->month, $connection->connectionSpan->start_month);
        $this->assertSame($startDate->day, $connection->connectionSpan->start_day);
        $this->assertSame($endYear, $connection->connectionSpan->end_year);
        $this->assertNull($connection->connectionSpan->end_month);
        $this->assertNull($connection->connectionSpan->end_day);

        Carbon::setTestNow();
    }

    public function test_still_living_there_writes_the_start_and_leaves_the_end_open(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $start = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $start['connection_span_id'],
            'side' => 'before',
            'answer' => 'date',
            'year' => $bounce['landing']->year - 1,
        ])->assertRedirect(route('explore.echolocation'));

        $end = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $end['connection_span_id'],
            'side' => 'after',
            'answer' => 'still',
        ])->assertRedirect(route('explore.echolocation'));

        $connection = Connection::query()
            ->where('parent_id', $user->personalSpan->id)
            ->where('type_id', 'residence')
            ->with('connectionSpan')
            ->first();

        $this->assertSame($bounce['landing']->year - 1, $connection->connectionSpan->start_year);
        $this->assertNull($connection->connectionSpan->end_year);
        $this->assertTrue($connection->connectionSpan->metadata['echolocation']['still']);

        Carbon::setTestNow();
    }

    public function test_a_move_in_date_after_the_known_day_is_rejected(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $edge = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $tooLate = $bounce['landing']->copy()->addDay();
        $this->actingAs($user)->from(route('explore.echolocation'))->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $edge['connection_span_id'],
            'side' => 'before',
            'answer' => 'date',
            'day' => $tooLate->day,
            'month' => $tooLate->month,
            'year' => $tooLate->year,
        ])->assertRedirect(route('explore.echolocation'))
            ->assertSessionHasErrors('edge');

        $connection = Connection::query()
            ->where('parent_id', $user->personalSpan->id)
            ->where('type_id', 'residence')
            ->with('connectionSpan')
            ->first();

        $this->assertNull($connection->connectionSpan->metadata['echolocation']['start']);

        Carbon::setTestNow();
    }

    public function test_a_filled_residence_skips_bounces_that_land_inside_it(): void
    {
        Carbon::setTestNow('2026-12-30');

        $covered = $this->seedStarterAlbum();
        $owner = User::factory()->create();
        $laterAlbum = Span::query()
            ->where('name', 'Kid A')
            ->where('metadata->subtype', 'album')
            ->first();
        if (! $laterAlbum) {
            $laterAlbum = Span::create([
                'name' => 'Kid A',
                'type_id' => 'thing',
                'start_year' => 2000,
                'start_month' => 8,
                'start_day' => 3,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }
        $this->addToStarterCollection($laterAlbum, $owner);

        $user = User::factory()->create();
        $you = $user->personalSpan;
        $you->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);
        $this->datedResidence($user, $you, 'Leeds', 1996, 1999);

        $bounce = app(EcholocationService::class)->nextBounce($user, $you->fresh());

        $this->assertNotNull($bounce);
        $this->assertNotSame($covered->id, $bounce['key']);
        $this->assertFalse(
            Carbon::parse('1996-01-01')->lte($bounce['landing']) && $bounce['landing']->lte(Carbon::parse('1999-12-31'))
        );

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee($bounce['label'])
            ->assertDontSee('OK Computer came out.')
            ->assertSee('Where were you living?');

        Carbon::setTestNow();
    }

    public function test_an_unfinished_stay_only_skips_the_known_day(): void
    {
        Carbon::setTestNow('2026-12-30');

        $knownDayAlbum = $this->seedStarterAlbum();
        $owner = User::factory()->create();
        $laterAlbum = Span::query()
            ->where('name', 'Kid A')
            ->where('metadata->subtype', 'album')
            ->first();
        if (! $laterAlbum) {
            $laterAlbum = Span::create([
                'name' => 'Kid A',
                'type_id' => 'thing',
                'start_year' => 2000,
                'start_month' => 8,
                'start_day' => 3,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }
        $this->addToStarterCollection($laterAlbum, $owner);

        $user = User::factory()->create();
        $you = $user->personalSpan;
        $you->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);
        $this->unfinishedResidence($user, $you, 'Leeds', '1997-05-21');

        $bounce = app(EcholocationService::class)->nextBounce($user, $you->fresh());

        $this->assertNotNull($bounce);
        $this->assertNotSame($knownDayAlbum->id, $bounce['key']);
        $this->assertNotSame('1997-05-21', $bounce['landing']->toDateString());

        Carbon::setTestNow();
    }

    public function test_leaving_both_edges_returns_to_a_vertical_bounce(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $owner = User::factory()->create();
        $laterAlbum = Span::query()
            ->where('name', 'Kid A')
            ->where('metadata->subtype', 'album')
            ->first();
        if (! $laterAlbum) {
            $laterAlbum = Span::create([
                'name' => 'Kid A',
                'type_id' => 'thing',
                'start_year' => 2000,
                'start_month' => 8,
                'start_day' => 3,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }
        $this->addToStarterCollection($laterAlbum, $owner);

        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $start = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $start['connection_span_id'],
            'side' => 'before',
            'answer' => 'leave',
        ])->assertRedirect(route('explore.echolocation'));

        $end = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->assertSame('after', $end['side']);

        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $end['connection_span_id'],
            'side' => 'after',
            'answer' => 'leave',
        ])->assertRedirect(route('explore.echolocation'));

        $this->assertNull(app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh()));

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('Where were you living?')
            ->assertDontSee('The ends stay open until we know when you arrived and left.');

        Carbon::setTestNow();
    }

    public function test_a_left_stay_is_offered_again_when_no_bounce_remains(): void
    {
        Carbon::setTestNow('2026-12-30');

        $this->seedStarterAlbum();
        $user = User::factory()->create();
        $user->personalSpan->update([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);

        $bounce = app(EcholocationService::class)->nextBounce($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.answer'), [
            'moment_key' => $bounce['key'],
            'place_name' => 'Leeds',
        ])->assertRedirect(route('explore.echolocation'));

        $start = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $start['connection_span_id'],
            'side' => 'before',
            'answer' => 'leave',
        ])->assertRedirect(route('explore.echolocation'));

        $end = app(EcholocationService::class)->nextEdgeQuestion($user, $user->personalSpan->fresh());
        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $end['connection_span_id'],
            'side' => 'after',
            'answer' => 'leave',
        ])->assertRedirect(route('explore.echolocation'));

        $service = app(EcholocationService::class);
        while ($next = $service->nextBounce($user, $user->personalSpan->fresh())) {
            $this->actingAs($user)->post(route('explore.echolocation.skip'), [
                'moment_key' => $next['key'],
            ])->assertRedirect(route('explore.echolocation'));
        }

        $this->assertNull($service->nextEdgeQuestion($user, $user->personalSpan->fresh()));
        $deferred = $service->currentEdgeQuestion($user, $user->personalSpan->fresh());
        $this->assertNotNull($deferred);
        $this->assertSame('before', $deferred['side']);
        $this->assertSame('You were living in Leeds on '.$bounce['landing']->format('j F Y').'. When did you move there?', $deferred['question']);

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('When did you move there?')
            ->assertSee('Leeds')
            ->assertDontSee('Where were you living?');

        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $deferred['connection_span_id'],
            'side' => 'before',
            'answer' => 'leave',
        ])->assertRedirect(route('explore.echolocation'));

        $after = $service->currentEdgeQuestion($user, $user->personalSpan->fresh());
        $this->assertNotNull($after);
        $this->assertSame('after', $after['side']);

        $this->actingAs($user)->post(route('explore.echolocation.edge'), [
            'connection_span_id' => $after['connection_span_id'],
            'side' => 'after',
            'answer' => 'leave',
        ])->assertRedirect(route('explore.echolocation'));

        $this->assertNull($service->currentEdgeQuestion($user, $user->personalSpan->fresh()));

        $this->actingAs($user)
            ->get(route('explore.echolocation'))
            ->assertOk()
            ->assertSee('Finish Leeds')
            ->assertDontSee('When did you move there?');

        $this->actingAs($user)
            ->get(route('explore.echolocation', ['continue' => 1]))
            ->assertOk()
            ->assertSee('When did you move there?');

        Carbon::setTestNow();
    }

    private function datedResidence(User $user, Span $you, string $placeName, int $startYear, ?int $endYear = null): Connection
    {
        $place = Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['timeless' => true],
        ]);
        $connectionSpan = Span::create([
            'name' => $you->name.' lived in '.$placeName,
            'type_id' => 'connection',
            'start_year' => $startYear,
            'end_year' => $endYear,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => $endYear ? 'complete' : 'draft',
        ]);

        return Connection::create([
            'type_id' => 'residence',
            'parent_id' => $you->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function unfinishedResidence(User $user, Span $you, string $placeName, string $knownDay): Connection
    {
        $place = Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['timeless' => true],
        ]);
        $connectionSpan = Span::create([
            'name' => $you->name.' lived in '.$placeName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
            'metadata' => [
                'echolocation' => [
                    'there' => [[
                        'from' => $knownDay,
                        'to' => $knownDay,
                        'via' => 'known-day',
                    ]],
                    'not_there' => [],
                    'start' => null,
                    'end' => null,
                    'always' => false,
                    'still' => false,
                    'start_left' => true,
                    'end_left' => true,
                ],
            ],
        ]);

        return Connection::create([
            'type_id' => 'residence',
            'parent_id' => $you->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function starterCollectionContains(string $spanId): bool
    {
        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Starter moments')
            ->first();

        if (! $collection) {
            return false;
        }

        return Connection::query()
            ->where('parent_id', $collection->id)
            ->where('child_id', $spanId)
            ->where('type_id', 'contains')
            ->exists();
    }

    private function seedPublicAlbum(string $name, int $year, int $month, int $day): Span
    {
        $album = Span::query()
            ->where('type_id', 'thing')
            ->where('name', $name)
            ->where('metadata->subtype', 'album')
            ->first();

        if ($album) {
            return $album;
        }

        $owner = User::factory()->create();

        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'album'],
        ]);
    }

    private function seedSameAgeAlbum(string $personName, int $birthYear, int $birthMonth, int $birthDay, string $albumName, int $year, int $month, int $day): Span
    {
        $owner = User::factory()->create();
        $person = Span::query()
            ->where('type_id', 'person')
            ->where('name', $personName)
            ->first();
        if (! $person) {
            $person = Span::create([
                'name' => $personName,
                'type_id' => 'person',
                'start_year' => $birthYear,
                'start_month' => $birthMonth,
                'start_day' => $birthDay,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
            ]);
        }

        $album = $this->seedPublicAlbum($albumName, $year, $month, $day);
        $existing = Connection::query()
            ->where('type_id', 'created')
            ->where('parent_id', $person->id)
            ->where('child_id', $album->id)
            ->with('connectionSpan')
            ->first();
        if ($existing?->connectionSpan) {
            return $existing->connectionSpan;
        }

        $connectionSpan = Span::create([
            'name' => $person->name.' created '.$album->name,
            'type_id' => 'connection',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $person->id,
            'child_id' => $album->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $connectionSpan;
    }

    private function seedDarwinEdinburgh(): Span
    {
        $owner = User::factory()->create();
        $person = Span::query()
            ->where('type_id', 'person')
            ->where('name', 'Charles Darwin')
            ->first();
        if (! $person) {
            $person = Span::create([
                'name' => 'Charles Darwin',
                'type_id' => 'person',
                'start_year' => 1809,
                'start_month' => 2,
                'start_day' => 12,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
            ]);
        }

        $school = Span::query()
            ->where('type_id', 'organisation')
            ->where('name', 'University of Edinburgh Medical School')
            ->first();
        if (! $school) {
            $school = Span::create([
                'name' => 'University of Edinburgh Medical School',
                'type_id' => 'organisation',
                'start_year' => 1726,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
            ]);
        }

        $existing = Connection::query()
            ->where('type_id', 'education')
            ->where('parent_id', $person->id)
            ->where('child_id', $school->id)
            ->with('connectionSpan')
            ->first();
        if ($existing?->connectionSpan) {
            return $existing->connectionSpan;
        }

        $connectionSpan = Span::create([
            'name' => 'Charles Darwin educated at University of Edinburgh Medical School',
            'type_id' => 'connection',
            'start_year' => 1825,
            'end_year' => 1827,
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);
        Connection::create([
            'type_id' => 'education',
            'parent_id' => $person->id,
            'child_id' => $school->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $connectionSpan;
    }

    private function seedStarterAlbum(): Span
    {
        $owner = User::factory()->create();
        $album = Span::query()
            ->where('type_id', 'thing')
            ->where('name', 'OK Computer')
            ->where('metadata->subtype', 'album')
            ->first();

        if (! $album) {
            $album = Span::create([
                'name' => 'OK Computer',
                'type_id' => 'thing',
                'start_year' => 1997,
                'start_month' => 5,
                'start_day' => 21,
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'access_level' => 'public',
                'state' => 'complete',
                'metadata' => ['subtype' => 'album'],
            ]);
        }

        $this->addToStarterCollection($album, $owner);

        return $album;
    }

    private function addToStarterCollection(Span $item, User $owner): Span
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

        $exists = Connection::query()
            ->where('parent_id', $collection->id)
            ->where('child_id', $item->id)
            ->where('type_id', 'contains')
            ->exists();

        if (! $exists) {
            $connectionSpan = Span::create([
                'name' => $collection->name.' contains '.$item->name,
                'type_id' => 'connection',
                'owner_id' => $owner->id,
                'updater_id' => $owner->id,
                'state' => 'complete',
                'access_level' => 'public',
                'metadata' => ['timeless' => true],
            ]);

            Connection::create([
                'parent_id' => $collection->id,
                'child_id' => $item->id,
                'type_id' => 'contains',
                'connection_span_id' => $connectionSpan->id,
            ]);
        }

        return $collection;
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}

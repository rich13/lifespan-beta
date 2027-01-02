<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Group;
use App\Models\Span;
use App\Models\SpanPermission;
use App\Models\User;
use Tests\TestCase;

class SettingsPrivacyPageTest extends TestCase
{
    public function test_privacy_page_requires_auth(): void
    {
        $response = $this->get('/settings/privacy');

        $response->assertRedirect(route('login'));
    }

    public function test_privacy_page_loads_for_authenticated_user(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/settings/privacy');

        $response->assertOk();
        $response->assertViewIs('settings.privacy');
        $response->assertSee('Connections');
        $response->assertSee('privacy-audience-you', false);

        $filtered = $this->actingAs($user)->get('/settings/privacy?span_type=thing&subtype=photo&connection_type=created&audience=guest');
        $filtered->assertOk();
        $filtered->assertViewIs('settings.privacy');
        $response->assertDontSee('Who can see your personal span');
        $response->assertSee(route('settings.privacy'), false);
        $response->assertDontSee('graph-container');
    }

    public function test_old_spans_settings_url_redirects_to_privacy(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/settings/spans');

        $response->assertRedirect('/settings/privacy');
        $response->assertStatus(301);
    }

    public function test_privacy_page_lists_personal_connections_and_guest_visibility(): void
    {
        [$user, $personal, $place, $connectionSpan] = $this->makeEducationConnection(
            personalAccess: 'private',
            placeAccess: 'public',
            connectionAccess: 'public'
        );

        $response = $this->actingAs($user)->get(route('settings.privacy'));

        $response->assertOk();
        $response->assertSee('Studied at');
        $response->assertDontSee('privacy-group-toggle', false);
        $response->assertSee($place->name);
        $response->assertSee($personal->name);
        $response->assertSee('aria-label="Span types"', false);
        $response->assertDontSee('Span types · showing');
        $response->assertDontSee('data-privacy-span-type-label', false);
        $response->assertSee('privacy-span-type-organisation', false);
        $response->assertSee('name="privacy-span-type"', false);
        $response->assertSee('privacy-connection-type-education', false);
        $response->assertSee('name="privacy-connection-type"', false);
        $response->assertSee('aria-label="Connection types"', false);
        $response->assertSee('aria-label="Subtypes"', false);
        $response->assertSee('privacy-subtype-filters d-flex flex-wrap gap-1 mb-3 d-none', false);
        $response->assertDontSee('Connection types · showing');
        $response->assertDontSee('data-privacy-connection-type-label', false);
        $response->assertSee('Organisation');
        $response->assertDontSee('Overall visibility');
        $response->assertDontSee('Who can see your personal span');
        $response->assertDontSee('privacy-filter-all', false);
        $response->assertDontSee('data-privacy-count="total"', false);
        $response->assertSee('Viewing as');
        $response->assertSee('privacy-audience-guest', false);
        $response->assertSee('Hidden because your personal span is hidden');
        $response->assertSee(route('settings.privacy.access.update', $connectionSpan->id), false);
        $response->assertSee('privacy-icon-button', false);
        $response->assertSee('privacy-access-button', false);
        $response->assertSee('privacy-access-popover', false);
        $response->assertSee('data-connection-id=', false);
        $response->assertSee('data-span-id="'.$personal->id.'"', false);
        $response->assertSee('privacy-access-overruled', false);
        $response->assertSee('privacy-visibility-info', false);
        $response->assertSee('Visible to you. This span is private, so only you can see it. You can see it because you are viewing as yourself.');
        $response->assertSee('privacy-shared-subject', false);
        $response->assertSee('data-subject-id="'.$personal->id.'"', false);
        $response->assertSee('aria-label="Access: Private"', false);
        $this->assertSame('private', $personal->fresh()->access_level);
    }

    public function test_guest_can_see_a_connection_only_when_all_three_spans_are_public(): void
    {
        [$user, $personal, $place] = $this->makeEducationConnection(
            personalAccess: 'public',
            placeAccess: 'public',
            connectionAccess: 'public'
        );

        $dashboard = app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh());
        $row = collect($dashboard['connections'])->firstWhere('other.id', $place->id);

        $this->assertNotNull($row);
        $this->assertSame($personal->id, $row['subject']['id']);
        $this->assertSame($place->id, $row['object']['id']);
        $this->assertSame('studied at', $row['predicate']);
        $this->assertSame('education', $row['connection_type']);
        $this->assertContains('organisation', collect($dashboard['spanTypes'])->pluck('id'));
        $this->assertContains('education', collect($dashboard['connectionTypes'])->pluck('id'));
        $this->assertSame('organisation', $dashboard['defaultSpanType']);
        $this->assertNull($dashboard['defaultSpanSubtype']);
        $this->assertSame('education', $dashboard['defaultConnectionType']);
        $this->assertContains('starred', collect($dashboard['spanSubtypes'])->where('span_type', 'set')->pluck('id'));
        $this->assertTrue($row['audiences']['guest']);
        $this->assertSame('Visible', $row['labels']['guest']);
        $this->assertSame('Visible to guests. This span is public, so guests can see it.', $row['subject']['visibility_reasons']['guest']);
        $this->assertNull($row['subject']['thumbnail_url']);
        $this->assertNull($row['object']['thumbnail_url']);

        $personal->update(['access_level' => 'public']);
        $place->update(['access_level' => 'public']);
        Span::where('id', $row['connection_span']['id'])->update(['access_level' => 'private']);

        $dashboard = app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh());
        $row = collect($dashboard['connections'])->firstWhere('other.id', $place->id);

        $this->assertFalse($row['audiences']['guest']);
        $this->assertSame('Hidden because this connection is hidden', $row['labels']['guest']);
        $this->assertSame('Hidden from guests. This span is private, so only you can see it.', $row['connection_span']['visibility_reasons']['guest']);
    }

    public function test_privacy_page_filters_connections_by_span_subtype(): void
    {
        $user = User::factory()->create();
        $personal = $user->personalSpan;

        $photo = Span::factory()->create([
            'name' => 'Privacy Test Photo',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $film = Span::factory()->create([
            'name' => 'Privacy Test Film',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'film'],
        ]);

        foreach ([$photo, $film] as $thing) {
            $connectionSpan = Span::factory()->create([
                'name' => $personal->name.' created '.$thing->name,
                'type_id' => 'connection',
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'access_level' => 'private',
            ]);
            Connection::create([
                'parent_id' => $personal->id,
                'child_id' => $thing->id,
                'type_id' => 'created',
                'connection_span_id' => $connectionSpan->id,
            ]);
        }

        $dashboard = app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh());
        $subtypeIds = collect($dashboard['spanSubtypes'])->where('span_type', 'thing')->pluck('id')->all();

        $this->assertSame(['film', 'photo'], $subtypeIds);
        $this->assertSame('set', $dashboard['defaultSpanType']);
        $this->assertSame('desertislanddiscs', $dashboard['defaultSpanSubtype']);
        $this->assertSame('photo', collect($dashboard['connections'])->firstWhere('other.id', $photo->id)['other']['subtype']);

        $response = $this->actingAs($user)->get('/settings/privacy?span_type=thing&subtype=film');
        $response->assertOk();
        $response->assertSee('aria-label="Subtypes"', false);
        $response->assertSee('privacy-subtype-thing-film', false);
        $response->assertSee('privacy-subtype-thing-photo', false);
        $response->assertSee('name="privacy-subtype"', false);
        $response->assertSee('id="privacy-subtype-all"', false);
        $response->assertSee('id="privacy-connection-type-all"', false);
        $response->assertSee('Film');
        $response->assertSee('Photo');
        $response->assertSee('data-subtype="photo"', false);
        $response->assertSee('data-subtype="film"', false);

        $filtered = $this->actingAs($user)->get('/settings/privacy?span_type=thing&subtype=photo&connection_type=created');
        $filtered->assertOk();
        $filtered->assertSee('privacy-subtype-thing-photo', false);
    }

    public function test_subject_and_object_cards_use_own_or_featured_thumbnails(): void
    {
        [$user, $personal, $place] = $this->makeEducationConnection(
            personalAccess: 'private',
            placeAccess: 'public',
            connectionAccess: 'public'
        );

        $personPhoto = Span::factory()->create([
            'name' => 'Richard portrait',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => 'https://example.com/richard.jpg',
            ],
        ]);
        Connection::factory()->create([
            'parent_id' => $personPhoto->id,
            'child_id' => $personal->id,
            'type_id' => 'features',
        ]);

        $placePhoto = Span::factory()->create([
            'name' => 'University photo',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => 'https://example.com/university.jpg',
            ],
        ]);
        Connection::factory()->create([
            'parent_id' => $placePhoto->id,
            'child_id' => $place->id,
            'type_id' => 'features',
        ]);

        $dashboard = app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh());
        $education = collect($dashboard['connections'])->firstWhere('other.id', $place->id);
        $featuredPerson = collect($dashboard['connections'])->firstWhere('other.id', $personPhoto->id);

        $this->assertSame('https://example.com/richard.jpg', $education['subject']['thumbnail_url']);
        $this->assertSame('https://example.com/university.jpg', $education['object']['thumbnail_url']);
        $this->assertSame($personal->id, $featuredPerson['subject']['id']);
        $this->assertSame($personPhoto->id, $featuredPerson['object']['id']);
        $this->assertSame('is subject of', $featuredPerson['predicate']);
        $this->assertSame('https://example.com/richard.jpg', $featuredPerson['object']['thumbnail_url']);
        $this->assertSame('https://example.com/richard.jpg', $featuredPerson['subject']['thumbnail_url']);

        $response = $this->actingAs($user)->get(route('settings.privacy'));
        $response->assertOk();
        $response->assertSee('https://example.com/richard.jpg', false);
        $response->assertSee('privacy-span-card-thumb', false);
        $response->assertSee('Is subject of');
    }

    public function test_group_audience_sees_a_shared_connection_granted_to_that_group(): void
    {
        [$user, $personal, $place, $connectionSpan] = $this->makeEducationConnection(
            personalAccess: 'public',
            placeAccess: 'public',
            connectionAccess: 'shared'
        );

        $group = Group::factory()->create([
            'name' => 'Northovers',
            'owner_id' => $user->id,
        ]);
        $group->addMember($user);

        SpanPermission::create([
            'span_id' => $connectionSpan->id,
            'group_id' => $group->id,
            'permission_type' => 'view',
        ]);

        $dashboard = app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh());
        $row = collect($dashboard['connections'])->firstWhere('other.id', $place->id);

        $this->assertFalse($row['audiences']['guest']);
        $this->assertTrue($row['audiences']['groups'][$group->id]);
        $this->assertSame('Visible', $row['labels']['groups'][$group->id]);
        $this->assertSame('Hidden from guests. This span is shared, and guests can only see public spans.', $row['connection_span']['visibility_reasons']['guest']);
        $this->assertSame('Visible to Northovers. This span is shared, and that group has been given access.', $row['connection_span']['visibility_reasons']['groups'][$group->id]);

        $response = $this->actingAs($user)->get(route('settings.privacy'));
        $response->assertOk();
        $response->assertSee('id="privacy-group-'.$group->id.'"', false);
        $response->assertSee('name="privacy-group"', false);
        $response->assertSee('Northovers');
        $response->assertDontSee('privacy-filter-all', false);
    }

    public function test_private_span_stays_hidden_from_a_group_even_when_a_grant_row_exists(): void
    {
        [$user, $personal, $place, $connectionSpan] = $this->makeEducationConnection(
            personalAccess: 'private',
            placeAccess: 'public',
            connectionAccess: 'public'
        );

        $group = Group::factory()->create([
            'name' => 'Northovers',
            'owner_id' => $user->id,
        ]);
        $group->users()->attach($user->id);

        SpanPermission::create([
            'span_id' => $personal->id,
            'group_id' => $group->id,
            'permission_type' => 'view',
        ]);
        $personal->update(['access_level' => 'private']);

        $dashboard = app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh());
        $row = collect($dashboard['connections'])->firstWhere('other.id', $place->id);

        $this->assertSame('private', $dashboard['personal']['access_level']);
        $this->assertFalse($dashboard['personal']['visible']['groups'][$group->id]);
        $this->assertFalse($row['audiences']['groups'][$group->id]);
        $this->assertSame('Hidden because your personal span is hidden', $row['labels']['groups'][$group->id]);
        $this->assertSame('Hidden from Northovers. This span is private, so group access does not apply.', $dashboard['personal']['visibility_reasons']['groups'][$group->id]);

        $member = User::factory()->create();
        $group->addMember($member);
        $this->assertFalse($personal->fresh()->hasPermission($member, 'view'));
        $this->assertSame('public', $connectionSpan->fresh()->access_level);
    }

    public function test_making_a_span_private_clears_its_group_permissions(): void
    {
        [$user, , , $connectionSpan] = $this->makeEducationConnection(
            personalAccess: 'private',
            placeAccess: 'public',
            connectionAccess: 'shared'
        );

        $group = Group::factory()->create([
            'name' => 'Northovers',
            'owner_id' => $user->id,
        ]);
        $group->addMember($user);

        SpanPermission::create([
            'span_id' => $connectionSpan->id,
            'group_id' => $group->id,
            'permission_type' => 'view',
        ]);

        $response = $this->actingAs($user)->putJson(
            route('settings.privacy.access.update', $connectionSpan->id),
            ['access_level' => 'private']
        );

        $response->assertOk()->assertJson(['success' => true, 'access_level' => 'private']);
        $updatedRow = collect($response->json('dashboard.connections'))->firstWhere('connection_span.id', $connectionSpan->id);
        $this->assertSame('private', $updatedRow['connection_span']['access_level'] ?? null);
        $this->assertSame('private', $connectionSpan->fresh()->access_level);
        $this->assertDatabaseMissing('span_permissions', [
            'span_id' => $connectionSpan->id,
            'group_id' => $group->id,
        ]);
    }

    public function test_owner_can_update_connection_access_from_privacy_settings(): void
    {
        [$user, , , $connectionSpan] = $this->makeEducationConnection(
            personalAccess: 'private',
            placeAccess: 'public',
            connectionAccess: 'private'
        );

        $response = $this->actingAs($user)->putJson(
            route('settings.privacy.access.update', $connectionSpan->id),
            ['access_level' => 'public']
        );

        $response->assertOk()->assertJson(['success' => true, 'access_level' => 'public']);
        $updatedRow = collect($response->json('dashboard.connections'))->firstWhere('connection_span.id', $connectionSpan->id);
        $this->assertSame('public', $updatedRow['connection_span']['access_level'] ?? null);
        $this->assertSame('Visible to guests. This span is public, so guests can see it.', $updatedRow['connection_span']['visibility_reasons']['guest'] ?? null);
        $this->assertSame('public', $connectionSpan->fresh()->access_level);
    }

    public function test_owner_can_update_group_permissions_and_receive_refreshed_dashboard_state(): void
    {
        [$user, $personal, $place, $connectionSpan] = $this->makeEducationConnection(
            personalAccess: 'public',
            placeAccess: 'public',
            connectionAccess: 'shared'
        );

        $group = Group::factory()->create([
            'name' => 'Northovers',
            'owner_id' => $user->id,
        ]);
        $group->addMember($user);

        $response = $this->actingAs($user)->putJson(
            route('settings.privacy.groups.update', $connectionSpan->id),
            ['groups' => [$group->id]]
        );

        $response->assertOk()->assertJson(['success' => true]);
        $updatedRow = collect($response->json('dashboard.connections'))->firstWhere('connection_span.id', $connectionSpan->id);
        $this->assertSame('shared', $updatedRow['connection_span']['access_level'] ?? null);
        $this->assertTrue($updatedRow['audiences']['groups'][$group->id] ?? false);
        $this->assertSame(
            'Visible to Northovers. This span is shared, and that group has been given access.',
            $updatedRow['connection_span']['visibility_reasons']['groups'][$group->id] ?? null
        );
        $this->assertDatabaseHas('span_permissions', [
            'span_id' => $connectionSpan->id,
            'group_id' => $group->id,
        ]);
        $this->assertSame($place->id, $updatedRow['other']['id'] ?? null);
        $this->assertSame($personal->id, $response->json('dashboard.personal.id'));
    }

    public function test_user_cannot_update_access_for_a_span_they_do_not_own(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Someone Else Place',
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'private',
        ]);

        $response = $this->actingAs($other)->putJson(
            route('settings.privacy.access.update', $span->id),
            ['access_level' => 'public']
        );

        $response->assertForbidden();
        $this->assertSame('private', $span->fresh()->access_level);
    }

    public function test_overview_counts_a_connection_as_public_only_when_all_three_spans_are_public(): void
    {
        [$user, $personal] = $this->makeEducationConnection('public', 'public', 'public');

        $this->assertSame(['public' => 1, 'shared' => 0, 'private' => 0], $this->organisationCounts($this->overviewFor($user)));
        $this->assertNull($this->overviewFor($user)['personal_limit']);

        $personal->update(['access_level' => 'private']);
        $overview = $this->overviewFor($user);

        $this->assertSame(3, $overview['totals']['private'], 'The two default sets are connected and private too.');
        $this->assertSame(['public' => 0, 'shared' => 0, 'private' => 1], $this->organisationCounts($overview));
        $this->assertSame(1, $overview['personal_limit']['public_if_changed']);

        $this->actingAs($user)->get(route('settings.privacy'))
            ->assertOk()
            ->assertSee('because your personal span is private')
            ->assertSee('Making it public would show 1 connection to everyone.');
    }

    public function test_overview_lists_groups_the_user_is_not_in_and_people_given_direct_access(): void
    {
        [$user, , , $connectionSpan] = $this->makeEducationConnection('public', 'public', 'shared');
        $this->assertSame(1, $this->organisationCounts($this->overviewFor($user))['private'], 'Shared with nobody is still private.');

        $member = User::factory()->create();
        $group = Group::factory()->create(['name' => 'Book club', 'owner_id' => $member->id]);
        $group->addMember($member);
        $connectionSpan->grantGroupPermission($group, 'view');
        $connectionSpan->grantPermission($member, 'view');
        $friend = User::factory()->create();
        $connectionSpan->grantPermission($friend, 'edit');

        $overview = $this->overviewFor($user);

        $this->assertSame(['public' => 0, 'shared' => 1, 'private' => 0], $this->organisationCounts($overview));
        $this->assertEqualsCanonicalizing(
            ['group:'.$group->id, 'user:'.$friend->id],
            array_column($overview['shared_with'], 'key'),
            'A person already covered by a listed group is not listed again.'
        );
    }

    public function test_overview_requires_one_audience_to_see_all_three_spans(): void
    {
        [$user, , $place, $connectionSpan] = $this->makeEducationConnection('public', 'shared', 'shared');
        $family = Group::factory()->create(['name' => 'Family', 'owner_id' => $user->id]);
        $flatmates = Group::factory()->create(['name' => 'Flatmates', 'owner_id' => $user->id]);
        $place->grantGroupPermission($family, 'view');
        $connectionSpan->grantGroupPermission($flatmates, 'view');
        $family->addMember($user);
        $flatmates->addMember($user);

        $this->assertSame(1, $this->organisationCounts($this->overviewFor($user))['private']);

        $both = User::factory()->create();
        $family->addMember($both);
        $flatmates->addMember($both);
        $overview = $this->overviewFor($user);

        $this->assertSame(1, $this->organisationCounts($overview)['shared']);
        $this->assertSame(['user:'.$both->id], array_column($overview['shared_with'], 'key'));
        $this->assertTrue($connectionSpan->fresh()->hasPermission($both, 'view') && $place->fresh()->hasPermission($both, 'view'));
    }

    public function test_changing_access_returns_an_updated_overview(): void
    {
        [$user, , , $connectionSpan] = $this->makeEducationConnection('public', 'public', 'public');

        $response = $this->actingAs($user)->putJson(
            route('settings.privacy.access.update', $connectionSpan->id),
            ['access_level' => 'private']
        );

        $response->assertOk();
        $this->assertSame('private', $response->json('dashboard.connections.0.reach.access'));
        $this->assertStringContainsString('id="privacy-overview"', $response->json('dashboard.overview_html'));
    }

    /**
     * @return array<string, mixed>
     */
    private function overviewFor(User $user): array
    {
        return app(\App\Services\PersonalSpanPrivacyService::class)->dashboardFor($user->fresh())['overview'];
    }

    /**
     * @param  array<string, mixed>  $overview
     * @return array{public: int, shared: int, private: int}
     */
    private function organisationCounts(array $overview): array
    {
        return collect($overview['types'])->firstWhere('id', 'organisation')['counts'];
    }

    /**
     * @return array{0: User, 1: Span, 2: Span, 3: Span}
     */
    private function makeEducationConnection(
        string $personalAccess,
        string $placeAccess,
        string $connectionAccess
    ): array {
        $user = User::factory()->create();
        $personal = $user->personalSpan;
        $personal->update(['access_level' => $personalAccess]);

        $place = Span::factory()->create([
            'name' => 'Privacy Test University',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => $placeAccess,
            'start_year' => 1990,
        ]);

        $connectionSpan = Span::factory()->create([
            'name' => $personal->name.' studied at Privacy Test University',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => $connectionAccess,
            'start_year' => 1994,
            'end_year' => 1997,
        ]);

        Connection::create([
            'parent_id' => $personal->id,
            'child_id' => $place->id,
            'type_id' => 'education',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return [$user->fresh(), $personal->fresh(), $place->fresh(), $connectionSpan->fresh()];
    }
}

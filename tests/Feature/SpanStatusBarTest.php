<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class SpanStatusBarTest extends TestCase
{
    public function test_span_show_page_renders_status_in_the_secondary_topnav(): void
    {
        $user = User::factory()->create();
        $span = $this->spanOwnedBy($user, 'Status Bar Person', 'person', [
            'start_year' => 1978,
            'start_month' => 1,
            'start_day' => 3,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        $response = $this->actingAs($user)->get(route('spans.show', $span));

        $response->assertOk();
        $response->assertSee('data-span-status-bar', false);
        $response->assertSee('data-component="status-buttons"', false);
        $response->assertSee('has-span-status-bar', false);
        $response->assertSee('data-span-status-dates', false);
        $response->assertSee('3 January, 1978 – now');
        $response->assertDontSee('January 3, 1978');
        $response->assertDontSee($span->fresh()->getDisplayTitleWithDates());
        $this->assertSame(1, substr_count($response->getContent(), 'data-component="status-buttons"'));
    }

    public function test_guest_sees_the_status_bar_on_a_public_span(): void
    {
        $user = User::factory()->create();
        $span = $this->spanOwnedBy($user, 'Public Status Person', 'person');

        $response = $this->get(route('spans.show', $span));

        $response->assertOk();
        $response->assertSee('data-span-status-bar', false);
        $response->assertSee('Public Status Person');
        $response->assertSee($user->name);
    }

    public function test_status_bar_is_absent_from_pages_that_do_not_render_a_span(): void
    {
        $user = User::factory()->create();
        $span = $this->spanOwnedBy($user, 'Editable Status Person', 'person');

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertDontSee('data-span-status-bar', false);

        $this->actingAs($user)
            ->get(route('spans.edit', $span))
            ->assertOk()
            ->assertDontSee('data-span-status-bar', false);
    }

    public function test_specialised_span_pages_render_the_status_bar(): void
    {
        $user = User::factory()->create();
        $place = $this->spanOwnedBy($user, 'Status Bar Place', 'place');
        $moon = Span::factory()->create([
            'name' => 'Status Bar Moon',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'celestial_body'],
        ]);
        $photo = Span::factory()->create([
            'name' => 'Status Bar Photo',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'photo'],
        ]);
        $story = $this->spanOwnedBy($user, 'Status Bar Story', 'story');
        $person = $this->spanOwnedBy($user, 'At Date Status Person', 'person', [
            'start_year' => 1900,
            'start_month' => 1,
            'start_day' => 1,
            'end_year' => 2000,
            'end_month' => 1,
            'end_day' => 1,
        ]);

        $this->actingAs($user);

        $this->get(route('places.show', $place))
            ->assertOk()
            ->assertSee('data-span-status-bar', false);

        $this->get(route('places.show', $moon))
            ->assertOk()
            ->assertSee('data-span-status-bar', false);

        $this->get(route('photos.show', $photo))
            ->assertOk()
            ->assertSee('data-span-status-bar', false)
            ->assertDontSee('Photo Status');

        $this->get(route('photos.edit', $photo))
            ->assertOk()
            ->assertSee('data-span-status-bar', false)
            ->assertSee('data-component="status-buttons"', false)
            ->assertDontSee('id="access_level"', false);

        $this->get(route('stories.show', $story))
            ->assertOk()
            ->assertSee('data-span-status-bar', false)
            ->assertSee(route('stories.access-level.update', $story), false);

        $this->get(route('spans.experimental.show', ['spanSlug' => $person->slug]))
            ->assertOk()
            ->assertSee('data-span-status-bar', false);

        $this->get(route('spans.at-date', ['span' => $person, 'date' => '1950-06-15']))
            ->assertOk()
            ->assertSee('data-span-status-bar', false);
    }

    public function test_connection_page_renders_the_connection_span_status_bar(): void
    {
        [$user, $connectionSpan, $url] = $this->memberOfConnection();

        $response = $this->actingAs($user)->get($url);

        $response->assertOk();
        $response->assertSee('data-span-status-bar', false);
        $response->assertSee('data-component="status-buttons"', false);
        $response->assertSee('data-span-status-dates', false);
        $response->assertSee($connectionSpan->fresh()->getDisplayDateRange());
        $this->assertSame(1, substr_count($response->getContent(), 'data-component="status-buttons"'));
    }

    public function test_guest_sees_the_status_bar_on_a_public_connection(): void
    {
        [, $connectionSpan, $url] = $this->memberOfConnection();

        $response = $this->get($url);

        $response->assertOk();
        $response->assertSee('data-span-status-bar', false);
        $response->assertSee($connectionSpan->fresh()->getDisplayDateRange());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function spanOwnedBy(User $user, string $name, string $type, array $overrides = []): Span
    {
        return Span::factory()->create(array_merge([
            'name' => $name,
            'type_id' => $type,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
        ], $overrides));
    }

    /**
     * @return array{0: User, 1: Span, 2: string}
     */
    private function memberOfConnection(): array
    {
        $type = ConnectionType::query()->where('type', 'membership')->first();
        $this->assertNotNull($type, 'The membership connection type is missing from the test database.');

        $user = User::factory()->create();
        $subject = $this->spanOwnedBy($user, 'Status Bar Member', 'person', [
            'start_year' => 1978,
            'start_month' => 1,
            'start_day' => 3,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $object = $this->spanOwnedBy($user, 'Status Bar Band', 'organisation', [
            'start_year' => 1990,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $connectionSpan = $this->spanOwnedBy($user, 'Status Bar Member was member of Status Bar Band', 'connection', [
            'start_year' => 2001,
            'start_month' => 6,
            'start_day' => 15,
            'end_year' => 2004,
            'end_month' => 8,
            'end_day' => 20,
        ]);

        Connection::create([
            'parent_id' => $subject->id,
            'child_id' => $object->id,
            'type_id' => $type->type,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $connectionSpan = $connectionSpan->fresh();
        $url = route('spans.connection.by-id', [
            'subject' => $subject,
            'predicate' => str_replace(' ', '-', $type->forward_predicate),
            'object' => $object,
            'shortId' => $connectionSpan->short_id,
        ]);

        return [$user, $connectionSpan, $url];
    }
}

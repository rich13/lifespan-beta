<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpanTimelineSeedPageTest extends TestCase
{
    public function test_public_span_page_embeds_timeline_seed_for_the_current_span(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'end_year' => 1852,
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $school = Span::factory()->create([
            'type_id' => 'organisation',
            'access_level' => 'public',
            'name' => 'University of London',
        ]);
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $school->id,
            'type_id' => 'education',
        ]);

        $response = $this->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$person->id.'"', false);
        $response->assertSee('loadCurrentSpanTimelinePayloads', false);
        $response->assertSee($school->name);
        $this->assertStringContainsString($school->id, $response->getContent());
    }

    public function test_experimental_span_page_embeds_the_same_timeline_seed(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'end_year' => 1852,
        ]);

        $response = $this->get(route('spans.experimental.show', ['spanSlug' => $person->slug]));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$person->id.'"', false);
        $response->assertSee('timeline_seed');
    }

    public function test_authenticated_span_page_embeds_personal_span_timeline_seed(): void
    {
        $user = \App\Models\User::factory()->create();
        $personalSpan = $user->personalSpan;
        $this->assertNotNull($personalSpan);

        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'end_year' => 1852,
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $place = Span::factory()->create([
            'type_id' => 'place',
            'access_level' => 'public',
            'name' => 'London',
        ]);
        Connection::factory()->create([
            'parent_id' => $personalSpan->id,
            'child_id' => $place->id,
            'type_id' => 'residence',
        ]);

        $response = $this->actingAs($user)->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$person->id.'"', false);
        $response->assertSee('id="timeline-seed-'.$personalSpan->id.'"', false);
        $response->assertSee('data-compare-card', false);
        $response->assertSee('London');
    }

    public function test_authenticated_band_page_embeds_the_personal_timeline_seed_for_you(): void
    {
        $user = \App\Models\User::factory()->create();
        $personalSpan = $user->personalSpan;
        $this->assertNotNull($personalSpan);

        $band = Span::factory()->create([
            'type_id' => 'band',
            'access_level' => 'public',
            'name' => 'The Peggy Vestas',
        ]);

        $response = $this->actingAs($user)->get(route('spans.show', $band));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$band->id.'"', false);
        $response->assertSee('id="timeline-seed-'.$personalSpan->id.'"', false);
        $response->assertDontSee('data-compare-card', false);
    }

    public function test_timeline_view_embeds_current_and_personal_seeds(): void
    {
        $user = \App\Models\User::factory()->create();
        $personalSpan = $user->personalSpan;
        $this->assertNotNull($personalSpan);

        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'end_year' => 1852,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $response = $this->actingAs($user)->get(route('spans.timeline-view', $person));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$person->id.'"', false);
        $response->assertSee('id="timeline-seed-'.$personalSpan->id.'"', false);
        $response->assertSee('loadCurrentSpanTimelinePayloads', false);
    }

    public function test_compare_page_embeds_seeds_for_both_spans(): void
    {
        $user = \App\Models\User::factory()->create();
        $personalSpan = $user->personalSpan;
        $this->assertNotNull($personalSpan);
        $personalSpan->update(['start_year' => 1990]);

        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'end_year' => 1852,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $response = $this->actingAs($user)->get(route('spans.compare', $person));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$person->id.'"', false);
        $response->assertSee('id="timeline-seed-'.$personalSpan->id.'"', false);
    }

    public function test_family_timeline_loads_members_through_batch_timeline(): void
    {
        $user = \App\Models\User::factory()->create();
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'end_year' => 1852,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
        ]);

        $response = $this->actingAs($user)->get(route('family.show', $person));

        $response->assertOk();
        $response->assertSee('/api/spans/batch-timeline', false);
        $response->assertDontSee('fetch(`/api/spans/${span.id}`', false);
    }

    public function test_event_page_timeline_seed_includes_a_person_from_an_undated_ended_connection(): void
    {
        $event = Span::factory()->create([
            'type_id' => 'event',
            'access_level' => 'public',
            'name' => 'Assassination of JFK',
            'start_year' => 1963,
            'start_month' => 11,
            'start_day' => 22,
            'end_year' => 1963,
            'end_month' => 11,
            'end_day' => 22,
        ]);
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'John Fitzgerald Kennedy',
            'start_year' => 1917,
            'end_year' => 1963,
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $ended = Connection::factory()->create([
            'parent_id' => $event->id,
            'child_id' => $person->id,
            'type_id' => 'ended',
        ]);
        DB::table('spans')->where('id', $ended->connection_span_id)->update([
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        $response = $this->get(route('spans.show', $event));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$event->id.'"', false);
        $response->assertSee('"type_id":"event"', false);
        $response->assertSee('lifeBarAppearance', false);
        $response->assertSee('fractionalYearToEnd', false);
        $response->assertSee('isPointEventSpan', false);
        $response->assertSee('eventBar.start_month', false);
        $response->assertSee('context-overlay-events?start_year=', false);
        $response->assertSee('&v=2', false);
        $response->assertSee('John Fitzgerald Kennedy');
        $this->assertStringContainsString($person->id, $response->getContent());
    }

    public function test_journey_page_timeline_colours_the_journey_bar_like_an_event(): void
    {
        $journey = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Apollo 11',
            'start_year' => 1969,
            'start_month' => 7,
            'start_day' => 16,
            'end_year' => 1969,
            'end_month' => 7,
            'end_day' => 24,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);

        $response = $this->get(route('spans.show', $journey));

        $response->assertOk();
        $response->assertSee('id="timeline-seed-'.$journey->id.'"', false);
        $response->assertSee('"type_id":"journey"', false);
        $response->assertSee("spanTypeId === 'event' || spanTypeId === 'journey'", false);
        $response->assertSee("getConnectionColor(spanTypeId)", false);
        $response->assertSee("'journey': '#0e7490'", false);
    }
}

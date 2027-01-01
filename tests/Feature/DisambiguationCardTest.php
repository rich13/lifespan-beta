<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class DisambiguationCardTest extends TestCase
{
    public function test_span_page_lists_other_spans_with_the_same_name(): void
    {
        $owner = User::factory()->create();
        $person = Span::factory()->public()->create([
            'name' => 'Disambiguation America',
            'slug' => 'disambiguation-america-1',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1941,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $track = Span::factory()->public()->create([
            'name' => 'Disambiguation America',
            'slug' => 'disambiguation-america',
            'type_id' => 'thing',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1971,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'track'],
        ]);
        Span::factory()->public()->create([
            'name' => 'Disambiguation America Live',
            'slug' => 'disambiguation-america-live',
            'type_id' => 'thing',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1975,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'album'],
        ]);

        $show = $this->get(route('spans.show', ['subject' => $person->slug]));
        $show->assertOk();
        $show->assertSee('data-disambiguation-card', false);
        $show->assertSee('Other spans with this name');
        $show->assertSee('disambiguation-america');
        $show->assertSee('thing / track');
        $show->assertSee('from 1971');
        $show->assertSee('data-disambiguation-span-id="'.$track->id.'"', false);
        $show->assertDontSee('data-disambiguation-span-id="'.$person->id.'"', false);
        $show->assertDontSee('disambiguation-america-live');
        $show->assertDontSee('<code class="ms-2">disambiguation-america</code>', false);

        $experimental = $this->get(route('spans.experimental.show', ['spanSlug' => $person->slug]));
        $experimental->assertOk();
        $experimental->assertSee('data-disambiguation-card', false);
        $experimental->assertSee('data-card-id="disambiguation"', false);
        $experimental->assertSee($track->slug);
    }

    public function test_card_matches_punctuation_variants_and_hides_private_spans(): void
    {
        $owner = User::factory()->create();
        $viewer = User::factory()->create();
        $person = Span::factory()->public()->create([
            'name' => 'Disambiguation John F. Kennedy',
            'slug' => 'disambiguation-john-f-kennedy',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1917,
        ]);
        Span::factory()->public()->create([
            'name' => 'Disambiguation John F Kennedy',
            'slug' => 'disambiguation-john-f-kennedy-2',
            'type_id' => 'thing',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1960,
            'metadata' => ['subtype' => 'photo'],
        ]);
        Span::factory()->create([
            'name' => 'Disambiguation John F. Kennedy',
            'slug' => 'disambiguation-john-f-kennedy-private',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1917,
            'access_level' => 'private',
        ]);

        $this->actingAs($viewer)
            ->get(route('spans.show', ['subject' => $person->slug]))
            ->assertOk()
            ->assertSee('data-disambiguation-card', false)
            ->assertSee('disambiguation-john-f-kennedy-2')
            ->assertDontSee('disambiguation-john-f-kennedy-private');
    }

    public function test_card_is_omitted_when_no_other_span_shares_the_name(): void
    {
        $person = Span::factory()->public()->create([
            'name' => 'Disambiguation Unique Person',
            'slug' => 'disambiguation-unique-person',
            'type_id' => 'person',
            'start_year' => 1900,
        ]);

        $this->get(route('spans.show', ['subject' => $person->slug]))
            ->assertOk()
            ->assertDontSee('data-disambiguation-card', false);
    }
}

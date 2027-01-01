<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BandMembersCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_band_show_page_lists_members_in_membership_start_order(): void
    {
        $band = Span::factory()->create([
            'type_id' => 'band',
            'access_level' => 'public',
            'name' => 'Fleetwood Mac',
            'start_year' => 1967,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $green = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Peter Green',
            'start_year' => 1946,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 2020,
            'end_month' => null,
            'end_day' => null,
        ]);
        $nicks = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Stevie Nicks',
            'start_year' => 1948,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $album = Span::factory()->create([
            'type_id' => 'thing',
            'access_level' => 'public',
            'name' => 'Rumours',
            'metadata' => ['subtype' => 'album'],
        ]);

        $greenMembership = Span::factory()->create([
            'type_id' => 'connection',
            'access_level' => 'public',
            'name' => 'Peter Green is member of Fleetwood Mac',
            'start_year' => 1967,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1970,
            'end_month' => null,
            'end_day' => null,
        ]);
        $nicksMembership = Span::factory()->create([
            'type_id' => 'connection',
            'access_level' => 'public',
            'name' => 'Stevie Nicks is member of Fleetwood Mac',
            'start_year' => 1975,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        Connection::factory()->create([
            'parent_id' => $green->id,
            'child_id' => $band->id,
            'type_id' => 'membership',
            'connection_span_id' => $greenMembership->id,
        ]);
        Connection::factory()->create([
            'parent_id' => $nicks->id,
            'child_id' => $band->id,
            'type_id' => 'membership',
            'connection_span_id' => $nicksMembership->id,
        ]);
        Connection::factory()->create([
            'parent_id' => $band->id,
            'child_id' => $album->id,
            'type_id' => 'created',
        ]);

        $response = $this->get(route('spans.show', ['subject' => $band->slug]));

        $response->assertOk();
        $response->assertSee('data-band-members-card', false);
        $response->assertSee('data-band-member-id="'.$green->id.'"', false);
        $response->assertSee('data-band-member-id="'.$nicks->id.'"', false);
        $response->assertSee('Peter Green', false);
        $response->assertSee('Stevie Nicks', false);
        $response->assertDontSee('data-band-member-id="'.$album->id.'"', false);

        $html = $response->getContent();
        $greenPos = strpos($html, 'data-band-member-id="'.$green->id.'"');
        $nicksPos = strpos($html, 'data-band-member-id="'.$nicks->id.'"');
        $this->assertNotFalse($greenPos);
        $this->assertNotFalse($nicksPos);
        $this->assertLessThan($nicksPos, $greenPos);
    }

    public function test_card_is_omitted_when_the_span_is_not_a_band_or_has_no_members(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Stevie Nicks',
        ]);

        $this->get(route('spans.show', ['subject' => $person->slug]))
            ->assertOk()
            ->assertDontSee('data-band-members-card', false);

        $band = Span::factory()->create([
            'type_id' => 'band',
            'access_level' => 'public',
            'name' => 'Unmembered Band',
        ]);

        $this->get(route('spans.show', ['subject' => $band->slug]))
            ->assertOk()
            ->assertDontSee('data-band-members-card', false);
    }
}

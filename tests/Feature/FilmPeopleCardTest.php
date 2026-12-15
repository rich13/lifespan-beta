<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FilmPeopleCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_film_show_page_lists_featured_people_in_the_order_they_were_added(): void
    {
        $film = Span::factory()->create([
            'type_id' => 'thing',
            'access_level' => 'public',
            'name' => 'Ghostbusters',
            'start_year' => 1984,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'film'],
        ]);
        $weaver = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Sigourney Weaver',
            'start_year' => 1949,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $murray = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Bill Murray',
            'start_year' => 1950,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $director = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ivan Reitman',
            'start_year' => 1946,
        ]);
        $studio = Span::factory()->create([
            'type_id' => 'organisation',
            'access_level' => 'public',
            'name' => 'Columbia Pictures',
        ]);

        $weaverConnection = Connection::factory()->create([
            'parent_id' => $film->id,
            'child_id' => $weaver->id,
            'type_id' => 'features',
        ]);
        $murrayConnection = Connection::factory()->create([
            'parent_id' => $film->id,
            'child_id' => $murray->id,
            'type_id' => 'features',
        ]);
        $weaverConnection->created_at = '2024-01-01 00:00:00';
        $weaverConnection->save();
        $murrayConnection->created_at = '2024-06-01 00:00:00';
        $murrayConnection->save();

        Connection::factory()->create([
            'parent_id' => $director->id,
            'child_id' => $film->id,
            'type_id' => 'created',
        ]);
        Connection::factory()->create([
            'parent_id' => $film->id,
            'child_id' => $studio->id,
            'type_id' => 'features',
        ]);

        $response = $this->get(route('spans.show', ['subject' => $film->slug]));

        $response->assertOk();
        $response->assertSee('data-film-people-card', false);
        $response->assertSee('data-film-person-id="'.$weaver->id.'"', false);
        $response->assertSee('data-film-person-id="'.$murray->id.'"', false);
        $response->assertSee('35 years old', false);
        $response->assertSee('34 years old', false);
        $response->assertDontSee('from 1949', false);
        $response->assertDontSee('data-film-person-id="'.$director->id.'"', false);
        $response->assertDontSee('data-film-person-id="'.$studio->id.'"', false);

        $html = $response->getContent();
        $weaverPos = strpos($html, 'data-film-person-id="'.$weaver->id.'"');
        $murrayPos = strpos($html, 'data-film-person-id="'.$murray->id.'"');
        $this->assertNotFalse($weaverPos);
        $this->assertNotFalse($murrayPos);
        $this->assertLessThan($murrayPos, $weaverPos);

        $personPage = $this->get(route('spans.show', ['subject' => $murray->slug]));
        $personPage->assertOk();
        $personPage->assertSee('Ghostbusters', false);
        $personPage->assertSee('34 years old', false);
    }

    public function test_card_is_omitted_when_the_span_is_not_a_film_or_has_no_people(): void
    {
        $album = Span::factory()->create([
            'type_id' => 'thing',
            'access_level' => 'public',
            'name' => 'Thriller',
            'metadata' => ['subtype' => 'album'],
        ]);

        $this->get(route('spans.show', ['subject' => $album->slug]))
            ->assertOk()
            ->assertDontSee('data-film-people-card', false);

        $film = Span::factory()->create([
            'type_id' => 'thing',
            'access_level' => 'public',
            'name' => 'Uncast Film',
            'metadata' => ['subtype' => 'film'],
        ]);

        $this->get(route('spans.show', ['subject' => $film->slug]))
            ->assertOk()
            ->assertDontSee('data-film-people-card', false);
    }
}

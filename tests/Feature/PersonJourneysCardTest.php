<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Tests\TestCase;

class PersonJourneysCardTest extends TestCase
{
    public function test_person_page_lists_journeys_they_took_part_in_in_date_order(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Neil Armstrong',
            'start_year' => 1930,
            'end_year' => 2012,
        ]);
        $laterJourney = Span::factory()->create([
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
        $earlierJourney = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Gemini 8',
            'start_year' => 1966,
            'start_month' => 3,
            'start_day' => 16,
            'end_year' => 1966,
            'end_month' => 3,
            'end_day' => 17,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        $event = Span::factory()->create([
            'type_id' => 'event',
            'access_level' => 'public',
            'name' => 'Korean War',
            'start_year' => 1950,
            'end_year' => 1953,
        ]);

        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $laterJourney->id,
            'type_id' => 'participation',
        ]);
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $earlierJourney->id,
            'type_id' => 'participation',
        ]);
        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $event->id,
            'type_id' => 'participation',
        ]);

        $response = $this->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('data-person-journeys-card', false);
        $response->assertSee('data-person-journey-id="'.$earlierJourney->id.'"', false);
        $response->assertSee('data-person-journey-id="'.$laterJourney->id.'"', false);
        $response->assertSee('Gemini 8', false);
        $response->assertSee('Apollo 11', false);
        $response->assertDontSee('data-person-journey-id="'.$event->id.'"', false);

        $html = $response->getContent();
        $earlierPos = strpos($html, 'data-person-journey-id="'.$earlierJourney->id.'"');
        $laterPos = strpos($html, 'data-person-journey-id="'.$laterJourney->id.'"');

        $this->assertNotFalse($earlierPos);
        $this->assertNotFalse($laterPos);
        $this->assertLessThan($laterPos, $earlierPos);
    }

    public function test_journeys_card_is_omitted_when_the_person_took_part_in_no_journeys(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
        ]);
        $event = Span::factory()->create([
            'type_id' => 'event',
            'access_level' => 'public',
            'name' => 'A lecture',
            'start_year' => 1843,
        ]);
        $journey = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Apollo 11',
            'start_year' => 1969,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);

        Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $event->id,
            'type_id' => 'participation',
        ]);

        $this->get(route('spans.show', $person))
            ->assertOk()
            ->assertDontSee('data-person-journeys-card', false);

        $this->get(route('spans.show', $journey))
            ->assertOk()
            ->assertDontSee('data-person-journeys-card', false);
    }
}

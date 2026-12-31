<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Tests\TestCase;

class ProjectPartsCardTest extends TestCase
{
    public function test_project_page_lists_spans_that_were_part_of_the_project_in_date_order(): void
    {
        $project = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Apollo program',
            'start_year' => 1961,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1972,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'programme'],
        ]);
        $laterFlight = Span::factory()->create([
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
        $earlierFlight = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Apollo 8',
            'start_year' => 1968,
            'start_month' => 12,
            'start_day' => 21,
            'end_year' => 1968,
            'end_month' => 12,
            'end_day' => 27,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        $nestedProject = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Apollo Applications',
            'start_year' => 1968,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1972,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'programme'],
        ]);

        Connection::factory()->create([
            'parent_id' => $laterFlight->id,
            'child_id' => $project->id,
            'type_id' => 'part_of',
        ]);
        Connection::factory()->create([
            'parent_id' => $earlierFlight->id,
            'child_id' => $project->id,
            'type_id' => 'part_of',
        ]);
        Connection::factory()->create([
            'parent_id' => $nestedProject->id,
            'child_id' => $project->id,
            'type_id' => 'part_of',
        ]);

        $response = $this->get(route('spans.show', $project));

        $response->assertOk();
        $response->assertSee('data-project-parts-card', false);
        $response->assertSee('data-project-part-id="'.$earlierFlight->id.'"', false);
        $response->assertSee('data-project-part-id="'.$laterFlight->id.'"', false);
        $response->assertSee('data-project-part-id="'.$nestedProject->id.'"', false);
        $response->assertSee('Apollo 8', false);
        $response->assertSee('Apollo 11', false);
        $response->assertSee('Apollo Applications', false);

        $html = $response->getContent();
        $earlierPos = strpos($html, 'data-project-part-id="'.$earlierFlight->id.'"');
        $nestedPos = strpos($html, 'data-project-part-id="'.$nestedProject->id.'"');
        $laterPos = strpos($html, 'data-project-part-id="'.$laterFlight->id.'"');

        $this->assertNotFalse($earlierPos);
        $this->assertNotFalse($nestedPos);
        $this->assertNotFalse($laterPos);
        $this->assertLessThan($earlierPos, $nestedPos);
        $this->assertLessThan($laterPos, $earlierPos);
    }

    public function test_parts_card_is_omitted_when_the_span_is_not_a_project_or_has_no_parts(): void
    {
        $emptyProject = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Empty programme',
            'start_year' => 1961,
            'metadata' => ['subtype' => 'programme'],
        ]);
        $journey = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Apollo 11',
            'start_year' => 1969,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);

        $this->get(route('spans.show', $emptyProject))
            ->assertOk()
            ->assertDontSee('data-project-parts-card', false);

        $this->get(route('spans.show', $journey))
            ->assertOk()
            ->assertDontSee('data-project-parts-card', false);
    }
}

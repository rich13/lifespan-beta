<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Tests\TestCase;

class PartOfCardTest extends TestCase
{
    public function test_journey_page_lists_the_project_it_was_part_of(): void
    {
        $project = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Apollo program',
            'start_year' => 1961,
            'end_year' => 1972,
            'metadata' => ['subtype' => 'programme'],
        ]);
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

        Connection::factory()->create([
            'parent_id' => $journey->id,
            'child_id' => $project->id,
            'type_id' => 'part_of',
        ]);

        $response = $this->get(route('spans.show', $journey));

        $response->assertOk();
        $response->assertSee('data-part-of-card', false);
        $response->assertSee('data-part-of-id="'.$project->id.'"', false);
        $response->assertSee('Apollo program', false);
        $response->assertDontSee('data-project-parts-card', false);
    }

    public function test_nested_project_lists_the_parent_project_it_was_part_of(): void
    {
        $parent = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Apollo program',
            'start_year' => 1961,
            'metadata' => ['subtype' => 'programme'],
        ]);
        $nested = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Apollo Applications',
            'start_year' => 1968,
            'metadata' => ['subtype' => 'programme'],
        ]);

        Connection::factory()->create([
            'parent_id' => $nested->id,
            'child_id' => $parent->id,
            'type_id' => 'part_of',
        ]);

        $this->get(route('spans.show', $nested))
            ->assertOk()
            ->assertSee('data-part-of-card', false)
            ->assertSee('data-part-of-id="'.$parent->id.'"', false)
            ->assertSee('Apollo program', false);
    }

    public function test_part_of_card_is_omitted_when_the_span_was_not_part_of_anything(): void
    {
        $journey = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Solo flight',
            'start_year' => 1969,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        $project = Span::factory()->create([
            'type_id' => 'project',
            'access_level' => 'public',
            'name' => 'Apollo program',
            'start_year' => 1961,
            'metadata' => ['subtype' => 'programme'],
        ]);

        $this->get(route('spans.show', $journey))
            ->assertOk()
            ->assertDontSee('data-part-of-card', false);

        $this->get(route('spans.show', $project))
            ->assertOk()
            ->assertDontSee('data-part-of-card', false);
    }
}

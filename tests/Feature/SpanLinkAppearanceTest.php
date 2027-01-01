<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpanLinkAppearanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_education_link_colour_follows_the_connection_span_in_the_href(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'state' => 'complete',
        ]);
        $school = Span::factory()->create([
            'type_id' => 'organisation',
            'access_level' => 'public',
            'name' => 'University of London',
            'state' => 'complete',
        ]);
        $education = Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $school->id,
            'type_id' => 'education',
        ]);
        Span::query()->whereKey($education->connection_span_id)->update(['state' => 'placeholder']);
        $education->connectionSpan->refresh();

        $response = $this->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('University of London');
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('spans.show', $education->connectionSpan), '/').'"[^>]*class="[^"]*span-link--placeholder[^"]*"[^>]*>\s*University of London\s*<\/a>/',
            $response->getContent()
        );
        $this->assertDoesNotMatchRegularExpression(
            '/<a href="'.preg_quote(route('spans.show', $school), '/').'"[^>]*class="[^"]*span-link--placeholder[^"]*"/',
            $response->getContent()
        );
    }

    public function test_complete_span_name_links_use_the_complete_class(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'start_year' => 1815,
            'state' => 'complete',
        ]);
        $school = Span::factory()->create([
            'type_id' => 'organisation',
            'access_level' => 'public',
            'name' => 'University of London',
            'state' => 'complete',
        ]);
        $education = Connection::factory()->create([
            'parent_id' => $person->id,
            'child_id' => $school->id,
            'type_id' => 'education',
        ]);
        $education->connectionSpan->update(['state' => 'complete']);

        $response = $this->get(route('spans.show', $person));

        $response->assertOk();
        $this->assertMatchesRegularExpression(
            '/<a href="'.preg_quote(route('spans.show', $education->connectionSpan), '/').'"[^>]*class="[^"]*span-link--complete[^"]*"[^>]*>\s*University of London\s*<\/a>/',
            $response->getContent()
        );
    }

    public function test_layout_exposes_the_shared_span_link_state_map(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Ada Lovelace',
            'state' => 'complete',
        ]);

        $response = $this->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('window.LifespanSpanLinkStates', false);
        $response->assertSee('span-link--placeholder', false);
        $response->assertSee('span-link--draft', false);
    }
}

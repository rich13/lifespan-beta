<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use App\Services\WikimediaService;
use Mockery;
use Tests\TestCase;

class ResearchPageTest extends TestCase
{
    public function test_research_breadcrumb_links_back_to_the_span(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $response = $this->actingAs($user)->get(route('research.show', $span));

        $response->assertOk();
        $response->assertSee(route('spans.show', $span), false);
        $this->assertMatchesRegularExpression(
            '/<a href="' . preg_quote(route('spans.show', $span), '/') . '"[^>]*>\s*' . preg_quote($span->getDisplayTitle(), '/') . '\s*<\/a>/',
            $response->getContent()
        );
        $this->assertDoesNotMatchRegularExpression(
            '/breadcrumb-item active[^>]*>\s*' . preg_quote($span->getDisplayTitle(), '/') . '\s*</',
            $response->getContent()
        );
    }

    public function test_private_individual_research_page_shows_magic_spanner_tab(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => 'Robert went to Alleyn\'s School.',
            'start_year' => 1944,
            'start_month' => 11,
            'start_day' => 13,
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $response = $this->actingAs($user)->get(route('research.show', $span));

        $response->assertOk();
        $response->assertSee('Magic spanner');
        $response->assertSee('id="magic-spanner-tab"', false);
        $response->assertSee('col-lg-5', false);
        $response->assertSee('col-lg-3', false);
        $response->assertSee(route('research.magic-spanner', $span), false);
        $response->assertSee('id="add-notes-template-btn"', false);
        $response->assertSee('Add template');
        $response->assertSee('I was born on 13 November 1944 in [birth place].', false);
        $response->assertDontSee('[birth date]', false);
    }

    public function test_public_figure_research_page_hides_magic_spanner_tab(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Ada Lovelace',
            'type_id' => 'person',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => 'Ada wrote notes about engines.',
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $wikimedia = Mockery::mock(WikimediaService::class);
        $wikimedia->shouldReceive('getFullWikipediaArticle')->andReturn(null);
        $this->app->instance(WikimediaService::class, $wikimedia);

        $response = $this->actingAs($user)->get(route('research.show', $span));

        $response->assertOk();
        $response->assertDontSee('id="magic-spanner-tab"', false);
        $response->assertDontSee('id="add-notes-template-btn"', false);
    }

    public function test_empty_notes_are_prefilled_from_the_span_story_without_saving(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => null,
            'start_year' => 1944,
            'start_month' => 11,
            'start_day' => 13,
            'metadata' => ['subtype' => 'private_individual', 'gender' => 'male'],
        ]);

        $story = app(\App\Services\ConfigurableStoryGeneratorService::class)->generateStory($span);
        $draft = app(\App\Services\ConfigurableStoryGeneratorService::class)->plainTextFromStory($story);

        $this->assertNotSame('', $draft);
        $this->assertStringNotContainsString('<a ', $draft);

        $response = $this->actingAs($user)->get(route('research.show', $span));

        $response->assertOk();
        $response->assertSee('Started from the span story. Save to keep these notes.');
        $response->assertSee($draft, false);
        $this->assertNull($span->fresh()->notes);
    }

    public function test_existing_notes_are_not_replaced_by_the_span_story(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'notes' => 'Robert went to Alleyn\'s School.',
            'start_year' => 1944,
            'start_month' => 11,
            'start_day' => 13,
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $response = $this->actingAs($user)->get(route('research.show', $span));

        $response->assertOk();
        $response->assertSee('Robert went to Alleyn\'s School.');
        $response->assertDontSee('Started from the span story. Save to keep these notes.');
        $this->assertSame('Robert went to Alleyn\'s School.', $span->fresh()->notes);
    }
}

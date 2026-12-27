<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use App\Services\Ai\ConnectionWikipediaExcerpt;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ConnectionWikipediaExcerptTest extends TestCase
{
    public function test_the_connection_page_offers_improve(): void
    {
        [$user, $connectionSpan] = $this->educationConnection();

        $url = $this->connectionUrl($connectionSpan);

        $this->actingAs($user)
            ->get($url)
            ->assertOk()
            ->assertSee('id="improve-span-btn"', false)
            ->assertSee(route('spans.improve', $connectionSpan), false);
    }

    public function test_the_improve_page_reads_the_wikipedia_article_rather_than_yaml(): void
    {
        [$user, $connectionSpan] = $this->educationConnection();

        $this->actingAs($user)
            ->get(route('spans.improve', $connectionSpan))
            ->assertOk()
            ->assertSee('Reads the Wikipedia article and copies the passages about this connection.', false)
            ->assertSee('David Bowie', false)
            ->assertSee('Bromley Technical High School', false)
            ->assertSee('Save description', false)
            ->assertDontSee('Classic prompts', false);
    }

    public function test_research_returns_the_excerpt_for_review(): void
    {
        [$user, $connectionSpan] = $this->educationConnection();

        $this->mock(ConnectionWikipediaExcerpt::class, function ($mock) {
            $mock->shouldReceive('research')->once()->andReturn([
                'success' => true,
                'empty' => false,
                'article' => [
                    'title' => 'David Bowie',
                    'url' => 'https://en.wikipedia.org/wiki/David_Bowie',
                    'span_name' => 'David Bowie',
                ],
                'passages' => [[
                    'section' => 'Early life',
                    'text' => 'They were schoolmates at Bromley Technical High School.',
                ]],
                'suggestions' => [[
                    'name' => 'Peter Frampton',
                    'span_type' => 'person',
                    'detail' => 'They were schoolmates at Bromley Technical High School.',
                ]],
                'description' => 'They were schoolmates at Bromley Technical High School.',
                'source_url' => 'https://en.wikipedia.org/wiki/David_Bowie#Early_life',
                'source_title' => 'Wikipedia: David Bowie — Early life',
                'current_description' => null,
            ]);
        });

        $this->actingAs($user)
            ->postJson(route('spans.improve.connection', $connectionSpan))
            ->assertOk()
            ->assertJsonPath('passages.0.section', 'Early life')
            ->assertJsonPath('suggestions.0.name', 'Peter Frampton');
    }

    public function test_saving_writes_the_article_wording_and_the_section_source(): void
    {
        [$user, $connectionSpan] = $this->educationConnection();
        $connectionSpan->update([
            'sources' => [[
                'title' => 'Wikipedia',
                'url' => 'https://en.wikipedia.org/wiki/David_Bowie',
                'type' => 'web',
                'added_by' => 'wikipedia_bulk_import',
            ]],
        ]);

        $description = 'They were schoolmates at Bromley Technical High School.';
        Cache::put(app(ConnectionWikipediaExcerpt::class)->cacheKey($connectionSpan), [
            'description' => $description,
            'source_url' => 'https://en.wikipedia.org/wiki/David_Bowie#Early_life',
            'source_title' => 'Wikipedia: David Bowie — Early life',
        ], now()->addHour());

        $this->actingAs($user)
            ->postJson(route('spans.improve.connection.apply', $connectionSpan))
            ->assertOk()
            ->assertJsonPath('success', true);

        $connectionSpan->refresh();
        $this->assertSame($description, $connectionSpan->description);
        $this->assertTrue($connectionSpan->description_from_wikipedia);
        $this->assertSame(
            'https://en.wikipedia.org/wiki/David_Bowie#Early_life',
            $connectionSpan->wikipediaDescriptionUrl()
        );
    }

    public function test_saving_without_a_reading_is_refused(): void
    {
        [$user, $connectionSpan] = $this->educationConnection();

        $this->actingAs($user)
            ->postJson(route('spans.improve.connection.apply', $connectionSpan))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertNull($connectionSpan->fresh()->description);
    }

    public function test_a_saved_excerpt_renders_as_blockquotes_with_section_links(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        [, $connectionSpan] = $this->educationConnection();
        $connectionSpan->updateWithWikipediaDescription([
            'description' => "> They were schoolmates at Bromley Technical High School.\n>\n> — [Early life](<https://en.wikipedia.org/wiki/David_Bowie#Early_life>)",
        ], true);

        $this->actingAs($admin)
            ->view('components.spans.cards.description-card', ['span' => $connectionSpan->fresh()])
            ->assertSee('<blockquote>', false)
            ->assertSee('https://en.wikipedia.org/wiki/David_Bowie#Early_life', false)
            ->assertSee('Early life', false)
            ->assertSee('They were schoolmates at Bromley Technical High School.', false);
    }

    public function test_a_connection_to_a_private_individual_hides_the_wikipedia_import(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        [, $connectionSpan] = $this->educationConnection('private_individual');

        $this->actingAs($admin)
            ->view('components.spans.cards.description-card', ['span' => $connectionSpan])
            ->assertDontSee('Research this', false)
            ->assertDontSee('js-fetch-wikimedia-description', false)
            ->assertDontSee('Update from Wikidata', false)
            ->assertDontSee('Fetch from Wikidata', false);

        $this->actingAs($admin)
            ->get($this->connectionUrl($connectionSpan))
            ->assertOk()
            ->assertDontSee('id="improve-span-btn"', false);
    }

    public function test_a_public_figure_connection_offers_research_instead_of_a_wikidata_update(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        [, $connectionSpan] = $this->educationConnection();

        $this->actingAs($admin)
            ->view('components.spans.cards.description-card', ['span' => $connectionSpan])
            ->assertSee('Research this', false)
            ->assertSee(route('spans.improve', $connectionSpan), false)
            ->assertDontSee('js-fetch-wikimedia-description', false)
            ->assertDontSee('Update from Wikidata', false)
            ->assertDontSee('Fetch from Wikidata', false);
    }

    public function test_someone_who_cannot_edit_the_connection_cannot_open_improve(): void
    {
        [, $connectionSpan] = $this->educationConnection();
        $other = User::factory()->create();

        $this->actingAs($other)
            ->get(route('spans.improve', $connectionSpan))
            ->assertForbidden();
    }

    /**
     * @return array{0: User, 1: Span}
     */
    private function educationConnection(string $subjectSubtype = 'public_figure'): array
    {
        $type = ConnectionType::query()->where('type', 'education')->first();
        $this->assertNotNull($type, 'The education connection type is missing from the test database.');

        $user = User::factory()->create();
        $subject = Span::create([
            'name' => 'David Bowie',
            'type_id' => 'person',
            'slug' => 'david-bowie-excerpt-'.$user->id,
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => $subjectSubtype],
        ]);
        $object = Span::create([
            'name' => 'Bromley Technical High School',
            'type_id' => 'organisation',
            'slug' => 'bromley-technical-high-school-excerpt-'.$user->id,
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
        ]);
        $connectionSpan = Span::create([
            'name' => 'David Bowie studied at Bromley Technical High School',
            'type_id' => 'connection',
            'slug' => 'david-bowie-studied-at-bromley-excerpt-'.$user->id,
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1958,
            'end_year' => 1963,
            'start_precision' => 'year',
            'end_precision' => 'year',
            'metadata' => [
                'connection_type' => 'education',
                'level' => 'secondary',
                'course' => 'Art',
            ],
        ]);

        Connection::create([
            'parent_id' => $subject->id,
            'child_id' => $object->id,
            'type_id' => 'education',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return [$user, $connectionSpan];
    }

    private function connectionUrl(Span $connectionSpan): string
    {
        $connection = Connection::query()
            ->where('connection_span_id', $connectionSpan->id)
            ->with(['parent', 'child', 'type'])
            ->firstOrFail();

        return route('spans.connection.by-id', [
            'subject' => $connection->parent,
            'predicate' => str_replace(' ', '-', $connection->type->forward_predicate),
            'object' => $connection->child,
            'shortId' => $connectionSpan->short_id,
        ]);
    }
}

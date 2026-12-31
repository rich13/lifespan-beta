<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\Span;
use App\Models\User;
use App\Services\WikipediaSpanMatcherService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestHelpers;

class WikipediaSpanMatcherTest extends TestCase
{
    use RefreshDatabase, TestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        
        // Create a test user
        $this->user = User::factory()->create();
    }

    public function test_finds_years_and_creates_date_links(): void
    {
        $text = "David Grohl was born in 1969 and joined Nirvana in 1990. He left in 1994.";

        $matcher = new WikipediaSpanMatcherService();
        $result = $matcher->highlightMatches($text);

        // Should find years and create links to date exploration pages
        $this->assertStringContainsString('href="' . route('date.explore', ['date' => '1969']) . '"', $result);
        $this->assertStringContainsString('href="' . route('date.explore', ['date' => '1990']) . '"', $result);
        $this->assertStringContainsString('href="' . route('date.explore', ['date' => '1994']) . '"', $result);
    }

    public function test_handles_quoted_entity_names(): void
    {
        // Act as the test user so access control works correctly
        $this->actingAs($this->user);
        
        // Create a span for an album (using thing type with album subtype)
        $nevermind = Span::factory()->create([
            'name' => 'Nevermind',
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'album'],
            'owner_id' => $this->user->id,
            'access_level' => 'public'
        ]);

        $text = 'Nirvana released "Nevermind" in 1991. The album "Nevermind" was a huge success.';

        $matcher = new WikipediaSpanMatcherService();
        $matchingSpans = $matcher->findMatchingSpans($text);
        
        // Find the span in the matcher results to get the correct URL
        $foundNevermind = null;
        foreach ($matchingSpans as $match) {
            if (!empty($match['spans'])) {
                foreach ($match['spans'] as $span) {
                    if ($span['id'] === $nevermind->id) {
                        $foundNevermind = $span;
                        break 2;
                    }
                }
            }
        }
        
        $this->assertNotNull($foundNevermind, 'Matcher should find the Nevermind span we created');
        
        $result = $matcher->highlightMatches($text);
        
        // Use the span we created for the expected URL (slug can be nevermind or nevermind-2 depending on reserved names)
        $nevermindUrl = route('spans.show', $nevermind->slug ?? $nevermind->id);
        $this->assertStringContainsString('href="' . $nevermindUrl . '"', $result);
        
        // Count the number of links to the album
        $nevermindLinks = substr_count($result, 'href="' . $nevermindUrl . '"');
        $this->assertEquals(2, $nevermindLinks, 'Should find 2 occurrences of Nevermind');
    }

    public function test_existing_wikipedia_links_are_left_intact(): void
    {
        $this->actingAs($this->user);

        Span::factory()->create([
            'name' => 'Death',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'access_level' => 'public',
        ]);

        $html = '<blockquote><p>Bowie died in 2016.</p><p>— <a href="https://en.wikipedia.org/wiki/David_Bowie#Death">Death</a></p></blockquote>';
        $result = (new WikipediaSpanMatcherService())->highlightMatches($html);

        $this->assertStringContainsString('href="https://en.wikipedia.org/wiki/David_Bowie#Death"', $result);
        $this->assertStringContainsString('>Death</a>', $result);
        $this->assertStringNotContainsString('#<a ', $result);
        $this->assertStringContainsString(route('date.explore', ['date' => '2016']), $result);
    }

    public function test_links_span_names_that_include_numbers_or_lowercase_words(): void
    {
        $this->actingAs($this->user);

        $flight = Span::factory()->create([
            'name' => 'Apollo 11',
            'type_id' => 'journey',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
        $programme = Span::factory()->create([
            'name' => 'Apollo program',
            'type_id' => 'project',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'programme'],
        ]);

        $text = "Apollo 11 was the fifth crewed mission of NASA's Apollo program.";
        $result = (new WikipediaSpanMatcherService())->highlightMatches($text, null, $flight);

        $this->assertStringContainsString('href="'.route('spans.show', $flight->slug ?? $flight->id).'"', $result);
        $this->assertStringContainsString('>Apollo 11</a>', $result);
        $this->assertStringContainsString('href="'.route('spans.show', $programme->slug ?? $programme->id).'"', $result);
        $this->assertStringContainsString('>Apollo program</a>', $result);
    }

    public function test_links_full_names_even_when_preceded_by_a_title(): void
    {
        $this->actingAs($this->user);

        $armstrong = Span::factory()->create([
            'name' => 'Neil Armstrong',
            'type_id' => 'person',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $collins = Span::factory()->create([
            'name' => 'Michael Collins',
            'type_id' => 'person',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $text = 'Crewed by Commander Neil Armstrong and Command Module Pilot Michael Collins.';
        $result = (new WikipediaSpanMatcherService())->highlightMatches($text);

        $this->assertStringContainsString('>Neil Armstrong</a>', $result);
        $this->assertStringContainsString('href="'.route('spans.show', $armstrong->slug ?? $armstrong->id).'"', $result);
        $this->assertStringContainsString('>Michael Collins</a>', $result);
        $this->assertStringContainsString('href="'.route('spans.show', $collins->slug ?? $collins->id).'"', $result);
    }

    public function test_prefers_the_longest_matching_span_name(): void
    {
        $this->actingAs($this->user);

        Span::factory()->create([
            'name' => 'Zeta',
            'type_id' => 'project',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ]);
        $flight = Span::factory()->create([
            'name' => 'Zeta 11',
            'type_id' => 'journey',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ]);

        $flight->refresh();
        $result = (new WikipediaSpanMatcherService())->highlightMatches('Zeta 11 landed on the Moon.');

        $this->assertStringContainsString('>Zeta 11</a>', $result);
        $this->assertStringContainsString('href="'.route('spans.show', $flight->slug ?? $flight->id).'"', $result);
        $this->assertStringNotContainsString('>Zeta</a>', $result);
    }

    public function test_does_not_link_lowercase_single_word_names(): void
    {
        $this->actingAs($this->user);

        Span::factory()->create([
            'name' => 'On',
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ]);
        $moon = Span::factory()->create([
            'name' => 'Moon',
            'type_id' => 'place',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ]);

        $result = (new WikipediaSpanMatcherService())->highlightMatches('On the way, they landed on the Moon.');

        $this->assertStringNotContainsString('>On</a>', $result);
        $this->assertStringNotContainsString('>on</a>', $result);
        $this->assertStringContainsString('>Moon</a>', $result);
        $this->assertStringContainsString('href="'.route('spans.show', $moon->slug ?? $moon->id).'"', $result);
    }

    public function test_does_not_link_a_name_inside_a_longer_word(): void
    {
        $this->actingAs($this->user);

        Span::factory()->create([
            'name' => 'Ann',
            'type_id' => 'person',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ]);

        $result = (new WikipediaSpanMatcherService())->highlightMatches('Annie lived in London.');

        $this->assertStringNotContainsString('>Ann</a>', $result);
        $this->assertStringContainsString('Annie lived in London.', $result);
    }

    public function test_does_not_link_private_spans_for_guests(): void
    {
        $owner = $this->user;
        $private = Span::factory()->create([
            'name' => 'Secret Mission',
            'type_id' => 'event',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'private',
        ]);

        $result = (new WikipediaSpanMatcherService())->highlightMatches('Secret Mission began in 1969.');

        $this->assertStringNotContainsString(route('spans.show', $private->slug ?? $private->id), $result);
        $this->assertStringContainsString(route('date.explore', ['date' => '1969']), $result);
    }
}

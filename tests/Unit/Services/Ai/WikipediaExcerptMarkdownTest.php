<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\WikipediaExcerptMarkdown;
use Tests\TestCase;

class WikipediaExcerptMarkdownTest extends TestCase
{
    public function test_each_passage_is_a_blockquote_citing_its_section(): void
    {
        $formatted = (new WikipediaExcerptMarkdown())->format([
            'title' => 'David Bowie',
            'url' => 'https://en.wikipedia.org/wiki/David_Bowie',
            'sections' => [
                ['line' => 'Early life', 'anchor' => 'Early_life'],
                ['line' => 'Music career', 'anchor' => 'Music_career'],
            ],
        ], [
            [
                'section' => 'Early life',
                'text' => 'After taking his eleven-plus exam, Bowie went to Bromley Technical High School.',
            ],
            [
                'section' => 'Music career',
                'text' => "They were schoolmates at Bromley Technical High School.\nFrampton's band played the same bill.",
            ],
        ]);

        $this->assertStringContainsString(
            '> After taking his eleven-plus exam, Bowie went to Bromley Technical High School.',
            $formatted['description']
        );
        $this->assertStringContainsString(
            '> — [Early life](<https://en.wikipedia.org/wiki/David_Bowie#Early_life>)',
            $formatted['description']
        );
        $this->assertStringContainsString(
            '> — [Music career](<https://en.wikipedia.org/wiki/David_Bowie#Music_career>)',
            $formatted['description']
        );
        $this->assertSame(
            'https://en.wikipedia.org/wiki/David_Bowie#Early_life',
            $formatted['passages'][0]['source_url']
        );
        $this->assertSame(
            'https://en.wikipedia.org/wiki/David_Bowie#Music_career',
            $formatted['sources'][1]['url']
        );
    }

    public function test_a_combined_heading_uses_the_subsection_anchor(): void
    {
        $formatted = (new WikipediaExcerptMarkdown())->format([
            'title' => 'David Bowie',
            'url' => 'https://en.wikipedia.org/wiki/David_Bowie',
            'sections' => [
                ['line' => 'Personal life', 'anchor' => 'Personal_life'],
                ['line' => 'Relationships', 'anchor' => 'Relationships'],
            ],
        ], [
            [
                'section' => 'Personal life – Relationships',
                'text' => 'The couple resided primarily in New York City and London.',
            ],
        ]);

        $this->assertSame(
            'https://en.wikipedia.org/wiki/David_Bowie#Relationships',
            $formatted['passages'][0]['source_url']
        );
    }

    public function test_consecutive_passages_from_one_section_share_a_citation(): void
    {
        $section = 'Marriage, University of Chicago, and early employment';
        $url = 'https://en.wikipedia.org/wiki/Kurt_Vonnegut#Marriage,_University_of_Chicago,_and_early_employment';
        $formatted = (new WikipediaExcerptMarkdown())->format([
            'title' => 'Kurt Vonnegut',
            'url' => 'https://en.wikipedia.org/wiki/Kurt_Vonnegut',
            'sections' => [
                ['line' => $section, 'anchor' => 'Marriage,_University_of_Chicago,_and_early_employment'],
                ['line' => 'Writing career', 'anchor' => 'Writing_career'],
            ],
        ], [
            ['section' => $section, 'text' => 'The pair moved to Chicago.'],
            ['section' => $section, 'text' => 'He studied under anthropologist Robert Redfield.'],
            ['section' => $section, 'text' => 'Vonnegut failed to write a dissertation.'],
            ['section' => 'Writing career', 'text' => 'He later wrote Cat\'s Cradle.'],
        ]);

        $html = \Illuminate\Support\Str::markdown($formatted['description']);
        $this->assertSame(2, substr_count($html, '<blockquote>'));
        $this->assertSame(1, substr_count($formatted['description'], $section));
        $this->assertStringContainsString("> The pair moved to Chicago.\n>\n> He studied under anthropologist Robert Redfield.\n>\n> Vonnegut failed to write a dissertation.\n>\n> — [{$section}](<{$url}>)", $formatted['description']);
        $this->assertStringContainsString('> — [Writing career](<https://en.wikipedia.org/wiki/Kurt_Vonnegut#Writing_career>)', $formatted['description']);
        $this->assertCount(2, $formatted['sources']);
        $this->assertCount(4, $formatted['passages']);
    }
}

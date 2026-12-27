<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\WikipediaPassageMatcher;
use Tests\TestCase;

class WikipediaPassageMatcherTest extends TestCase
{
    private WikipediaPassageMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new WikipediaPassageMatcher();
    }

    public function test_it_keeps_a_sentence_copied_from_the_article(): void
    {
        $article = "Early life\n\nAfter taking his eleven-plus exam, Bowie went to Bromley Technical High School.";
        $quote = 'After taking his eleven-plus exam, Bowie went to Bromley Technical High School.';

        $kept = $this->matcher->keep($article, [
            ['section' => 'Early life', 'text' => $quote],
        ]);

        $this->assertSame([
            ['section' => 'Early life', 'text' => $quote],
        ], $kept);
    }

    public function test_it_returns_the_article_wording_when_only_whitespace_differs(): void
    {
        $article = "They  were schoolmates at Bromley Technical High School.";
        $excerpt = $this->matcher->excerpt($article, 'They were schoolmates at Bromley Technical High School.');

        $this->assertSame('They  were schoolmates at Bromley Technical High School.', $excerpt);
    }

    public function test_it_keeps_the_article_apostrophe_when_the_quote_uses_a_straight_one(): void
    {
        $article = "Bowie\u{2019}s band the Konrads played at Bromley Technical High School during lunch.";
        $quote = "Bowie's band the Konrads played at Bromley Technical High School during lunch.";

        $this->assertSame($article, $this->matcher->excerpt($article, $quote));
    }

    public function test_it_drops_a_paraphrase_and_a_short_fragment(): void
    {
        $article = 'After taking his eleven-plus exam, Bowie went to Bromley Technical High School.';

        $this->assertNull($this->matcher->excerpt($article, 'Bowie attended Bromley Technical High School after his eleven-plus.'));
        $this->assertNull($this->matcher->excerpt($article, 'Bromley Technical High School'));
        $this->assertSame([], $this->matcher->keep($article, [
            ['section' => 'Early life', 'text' => 'Bowie attended Bromley Technical High School after his eleven-plus.'],
        ]));
    }

    public function test_it_keeps_only_names_that_appear_in_the_passages(): void
    {
        $passages = [[
            'section' => 'Early life',
            'text' => 'They were schoolmates at Bromley Technical High School. Frampton played with the Little Ravens.',
        ]];

        $kept = $this->matcher->namedInPassages([
            ['name' => 'Peter Frampton', 'span_type' => 'person', 'detail' => 'schoolmates'],
            ['name' => 'Little Ravens', 'span_type' => 'band', 'detail' => 'played with the Little Ravens'],
            ['name' => 'George Underwood', 'span_type' => 'person', 'detail' => 'punched him at school'],
        ], $passages);

        $this->assertSame(['Little Ravens'], array_column($kept, 'name'));
    }
}

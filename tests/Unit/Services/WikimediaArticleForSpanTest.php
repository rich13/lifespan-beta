<?php

namespace Tests\Unit\Services;

use App\Models\Span;
use App\Services\WikimediaService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WikimediaArticleForSpanTest extends TestCase
{
    public function test_a_stored_wikipedia_source_is_fetched_as_plain_text(): void
    {
        Http::fake(function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            if (($query['action'] ?? '') === 'query') {
                return Http::response([
                    'query' => [
                        'pages' => [
                            '1' => [
                                'title' => 'David Bowie',
                                'extract' => "Early life\n\nBowie went to Bromley Technical High School.",
                            ],
                        ],
                    ],
                ]);
            }

            if (($query['action'] ?? '') === 'parse') {
                return Http::response([
                    'parse' => [
                        'sections' => [
                            ['line' => 'Early life', 'anchor' => 'Early_life'],
                        ],
                    ],
                ]);
            }

            return Http::response('unexpected', 500);
        });

        $span = new Span([
            'name' => 'David Bowie',
            'type_id' => 'person',
            'sources' => [[
                'url' => 'https://en.wikipedia.org/wiki/David_Bowie',
            ]],
        ]);

        $article = app(WikimediaService::class)->articleForSpan($span);

        $this->assertSame('David Bowie', $article['title']);
        $this->assertSame('https://en.wikipedia.org/wiki/David_Bowie', $article['url']);
        $this->assertStringContainsString('Bromley Technical High School', $article['text']);
        $this->assertSame('Early_life', $article['sections'][0]['anchor']);
        Http::assertNotSent(function ($request) {
            return str_contains($request->url(), 'action=opensearch');
        });
    }

    public function test_a_private_individual_is_not_looked_up(): void
    {
        Http::fake();

        $span = new Span([
            'name' => 'A Neighbour',
            'type_id' => 'person',
            'metadata' => ['subtype' => 'private_individual'],
        ]);

        $this->assertNull(app(WikimediaService::class)->articleForSpan($span));
        Http::assertNothingSent();
    }
}

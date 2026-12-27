<?php

namespace App\Services\Ai;

use Anthropic\Client;
use Anthropic\Messages\TextBlock;
use App\Models\Connection;
use App\Models\Span;
use App\Services\WikimediaService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reads the subject's Wikipedia article and lifts the passages about one connection.
 * The description is the article's own wording. Suggested names are not created.
 */
class ConnectionWikipediaExcerpt
{
    public const SOURCE_ADDED_BY = 'wikipedia_connection_extract';

    private const ARTICLE_CHAR_LIMIT = 180000;

    private ?Client $client = null;

    public function __construct(
        private readonly WikimediaService $wikimedia,
        private readonly WikipediaPassageMatcher $matcher,
        private readonly WikipediaExcerptMarkdown $markdown,
    ) {}

    public function cacheKey(Span $span): string
    {
        return 'connection_wikipedia_excerpt:'.$span->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function research(Span $span): array
    {
        $connection = Connection::query()
            ->where('connection_span_id', $span->id)
            ->with(['parent', 'child', 'type'])
            ->first();

        if (! $connection || ! $connection->parent || ! $connection->child || ! $connection->type) {
            return $this->failure('This span is not linked as a connection.');
        }

        if ($connection->parent->isPrivateIndividual()) {
            return $this->failure($connection->parent->name.' is a private individual, so there is no public article to read.');
        }

        $article = $this->wikimedia->articleForSpan($connection->parent);
        $articleSpan = $connection->parent;
        if ($article === null && ! $connection->child->isPrivateIndividual()) {
            $article = $this->wikimedia->articleForSpan($connection->child);
            $articleSpan = $connection->child;
        }

        if ($article === null) {
            return $this->failure('No Wikipedia article found for '.$connection->parent->name.'.');
        }

        $article['text'] = $this->limitArticle($article['text']);
        Cache::forget($this->cacheKey($span));

        try {
            $extracted = $this->ask($connection, $span, $articleSpan, $article);
        } catch (\RuntimeException $e) {
            return $this->failure($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('Connection Wikipedia excerpt failed', [
                'span_id' => $span->id,
                'error' => $e->getMessage(),
            ]);

            return $this->failure('Could not read the Wikipedia article.');
        }

        if ($extracted === null) {
            return $this->failure('The article reader did not return any passages.');
        }

        $passages = $this->matcher->keep($article['text'], $extracted['passages']);
        $suggestions = $this->matcher->namedInPassages($extracted['suggestions'], $passages);
        $formatted = $this->markdown->format($article, $passages);
        $description = $formatted['description'];
        $primary = $formatted['sources'][0] ?? [
            'url' => $article['url'],
            'title' => 'Wikipedia: '.$article['title'],
        ];

        $result = [
            'success' => true,
            'empty' => $description === '',
            'message' => $description === ''
                ? 'The Wikipedia article for '.$articleSpan->name.' does not discuss this connection.'
                : null,
            'article' => [
                'title' => $article['title'],
                'url' => $article['url'],
                'span_name' => $articleSpan->name,
            ],
            'passages' => $formatted['passages'],
            'suggestions' => $suggestions,
            'description' => $description,
            'source_url' => $primary['url'],
            'source_title' => $primary['title'],
            'sources' => $formatted['sources'],
            'current_description' => $span->description,
        ];

        if ($description !== '') {
            Cache::put($this->cacheKey($span), [
                'description' => $description,
                'source_url' => $primary['url'],
                'source_title' => $primary['title'],
                'sources' => $formatted['sources'],
            ], now()->addHour());
        }

        return $result;
    }

    /**
     * Save the cached excerpt onto the connection span.
     *
     * @return array{success: bool, error?: string, message?: string}
     */
    public function apply(Span $span): array
    {
        $cached = Cache::get($this->cacheKey($span));
        if (! is_array($cached) || ! is_string($cached['description'] ?? null) || trim($cached['description']) === '') {
            return $this->failure('Read the article again before saving. Nothing is waiting to be saved.');
        }

        $incoming = is_array($cached['sources'] ?? null) ? $cached['sources'] : [[
            'title' => (string) ($cached['source_title'] ?? 'Wikipedia'),
            'url' => (string) ($cached['source_url'] ?? ''),
        ]];
        $incoming = array_values(array_filter($incoming, function ($source) {
            $url = is_array($source) ? ($source['url'] ?? null) : null;

            return is_string($url) && str_contains($url, 'wikipedia.org');
        }));
        if ($incoming === []) {
            return $this->failure('The excerpt has no Wikipedia source.');
        }

        $sources = $span->sources ?? [];
        foreach (array_reverse($incoming) as $source) {
            $url = $source['url'];
            $alreadyListed = false;
            foreach ($sources as $existing) {
                $existingUrl = is_array($existing) ? ($existing['url'] ?? null) : $existing;
                if (is_string($existingUrl) && $existingUrl === $url) {
                    $alreadyListed = true;
                    break;
                }
            }
            if ($alreadyListed) {
                continue;
            }
            array_unshift($sources, [
                'title' => (string) ($source['title'] ?? 'Wikipedia'),
                'url' => $url,
                'type' => 'web',
                'added_by' => self::SOURCE_ADDED_BY,
            ]);
        }

        $span->updateWithWikipediaDescription([
            'description' => $cached['description'],
            'sources' => $sources,
        ], true);

        Cache::forget($this->cacheKey($span));

        return [
            'success' => true,
            'message' => 'Description saved from the Wikipedia article.',
        ];
    }

    /**
     * @param  array{title: string, url: string, text: string, sections: list<array{line: string, anchor: string}>}  $article
     * @return array{passages: list<array<string, mixed>>, suggestions: list<array<string, mixed>>}|null
     */
    private function ask(Connection $connection, Span $span, Span $articleSpan, array $article): ?array
    {
        $client = $this->client();
        if (! $client) {
            throw new \RuntimeException('Anthropic API key is not configured.');
        }

        $predicate = $connection->type->forward_predicate;
        $start = $span->formatted_start_date ?: '';
        $end = $span->formatted_end_date ?: '';
        $dates = $start !== '' && $end !== '' ? $start.' – '.$end : ($start !== '' ? $start : $end);
        $metadata = $span->metadata ?? [];
        unset($metadata['connection_type']);

        $prompt = "Connection: {$connection->parent->name} {$predicate} {$connection->child->name}\n";
        $prompt .= 'Known dates on the connection: '.($dates !== '' ? $dates : 'none')."\n";
        $prompt .= 'Known metadata: '.(empty($metadata) ? 'none' : json_encode($metadata))."\n";
        $prompt .= "Article: {$article['title']} ({$article['url']}), the Wikipedia article for {$articleSpan->name}.\n\n";
        $prompt .= "Copy only sentences from the article below that the article itself ties to this connection. ";
        $prompt .= "A nearby sentence that says \"at school\" without naming {$connection->child->name} stays out.\n\n";
        $prompt .= $article['text'];

        $response = $client->messages->create(
            model: config('services.anthropic.model', 'claude-sonnet-5'),
            system: $this->systemPrompt(),
            messages: [
                ['role' => 'user', 'content' => $prompt],
            ],
            maxTokens: 8192,
        );

        $decoded = $this->decodeJson($this->responseText($response));
        if ($decoded === null) {
            return null;
        }

        return [
            'passages' => is_array($decoded['passages'] ?? null) ? $decoded['passages'] : [],
            'suggestions' => is_array($decoded['suggestions'] ?? null) ? $decoded['suggestions'] : [],
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'TEXT'
You extract text from the Wikipedia article in the user message. Use only that article. Do not add facts from memory.

Return JSON only, with this shape:
{"passages":[{"section":"","text":""}],"suggestions":[{"name":"","span_type":"","detail":""}]}

passages: sentences copied verbatim from the article that are about the connection. Keep the article's words and punctuation. Put the section heading in section, not in text. Leave passages empty when the article does not discuss the connection.

suggestions: other people, groups, places, or things named inside those passages. span_type is person, organisation, band, place, thing, or event. detail is the copied sentence they came from. Leave suggestions empty when there are none.
TEXT;
    }

    private function limitArticle(string $text): string
    {
        if (mb_strlen($text) <= self::ARTICLE_CHAR_LIMIT) {
            return $text;
        }

        return mb_substr($text, 0, self::ARTICLE_CHAR_LIMIT)."\n\n[Article truncated]";
    }

    private function client(): ?Client
    {
        if ($this->client) {
            return $this->client;
        }

        $apiKey = config('services.anthropic.api_key');
        if (! is_string($apiKey) || $apiKey === '') {
            return null;
        }

        return $this->client = new Client(apiKey: $apiKey);
    }

    private function responseText(object $response): string
    {
        $parts = [];
        foreach ($response->content as $block) {
            if ($block instanceof TextBlock) {
                $parts[] = $block->text;
            }
        }

        return implode("\n", $parts);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(string $text): ?array
    {
        $text = trim($text);
        $text = (string) preg_replace('/^```(?:json)?\s*/', '', $text);
        $text = (string) preg_replace('/\s*```$/', '', $text);

        $decoded = json_decode($text, true);
        if (is_array($decoded)) {
            return $decoded;
        }

        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end <= $start) {
            return null;
        }

        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @return array{success: false, error: string}
     */
    private function failure(string $error): array
    {
        return [
            'success' => false,
            'error' => $error,
        ];
    }
}

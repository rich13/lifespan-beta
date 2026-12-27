<?php

namespace App\Services\Ai;

/**
 * Keeps model output only when it is copied from the article that was supplied.
 */
class WikipediaPassageMatcher
{
    private const MIN_QUOTE_LENGTH = 40;

    /**
     * @param  list<array<string, mixed>>  $passages
     * @return list<array{section: string, text: string}>
     */
    public function keep(string $article, array $passages): array
    {
        $kept = [];
        $seen = [];

        foreach ($passages as $passage) {
            $quote = trim((string) ($passage['text'] ?? ''));
            $excerpt = $this->excerpt($article, $quote);
            if ($excerpt === null) {
                continue;
            }

            $key = mb_strtolower($this->flatten($excerpt));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $kept[] = [
                'section' => trim((string) ($passage['section'] ?? '')),
                'text' => $excerpt,
            ];
        }

        return $kept;
    }

    /**
     * Suggestions whose name is written inside a kept passage.
     *
     * @param  list<array<string, mixed>>  $suggestions
     * @param  list<array{section: string, text: string}>  $passages
     * @return list<array{name: string, span_type: string, detail: string}>
     */
    public function namedInPassages(array $suggestions, array $passages): array
    {
        $haystack = mb_strtolower(implode("\n", array_column($passages, 'text')));
        $kept = [];
        $seen = [];

        foreach ($suggestions as $suggestion) {
            $name = trim((string) ($suggestion['name'] ?? ''));
            if (mb_strlen($name) < 2) {
                continue;
            }

            $key = mb_strtolower($name);
            if (isset($seen[$key]) || ! str_contains($haystack, $key)) {
                continue;
            }
            $seen[$key] = true;

            $kept[] = [
                'name' => $name,
                'span_type' => trim((string) ($suggestion['span_type'] ?? '')),
                'detail' => trim((string) ($suggestion['detail'] ?? '')),
            ];
        }

        return $kept;
    }

    public function excerpt(string $article, string $quote): ?string
    {
        $quote = trim($quote);
        if (mb_strlen($this->flatten($quote)) < self::MIN_QUOTE_LENGTH) {
            return null;
        }

        $exact = mb_strpos($article, $quote);
        if ($exact !== false) {
            return $quote;
        }

        $articleChars = preg_split('//u', $article, -1, PREG_SPLIT_NO_EMPTY);
        if ($articleChars === false) {
            return null;
        }

        $normalised = '';
        $map = [];
        $pendingSpace = false;
        $started = false;

        foreach ($articleChars as $index => $character) {
            $character = $this->straightenQuotes($character);
            if (preg_match('/\s/u', $character)) {
                if ($started) {
                    $pendingSpace = true;
                }
                continue;
            }
            if ($pendingSpace) {
                $normalised .= ' ';
                $map[] = $index;
                $pendingSpace = false;
            }
            $normalised .= $character;
            $map[] = $index;
            $started = true;
        }

        $normalisedQuote = $this->flatten($quote);
        $position = mb_strpos($normalised, $normalisedQuote);
        if ($position === false) {
            return null;
        }

        $length = mb_strlen($normalisedQuote);
        $start = $map[$position];
        $end = $map[$position + $length - 1];

        return mb_substr($article, $start, $end - $start + 1);
    }

    private function flatten(string $value): string
    {
        $value = $this->straightenQuotes($value);

        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private function straightenQuotes(string $value): string
    {
        return str_replace(
            ["\u{2018}", "\u{2019}", "\u{201C}", "\u{201D}"],
            ["'", "'", '"', '"'],
            $value
        );
    }
}

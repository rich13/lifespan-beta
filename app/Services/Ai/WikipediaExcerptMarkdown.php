<?php

namespace App\Services\Ai;

/**
 * Turns verified article passages into markdown blockquotes.
 * Consecutive passages from the same section share one citation.
 */
class WikipediaExcerptMarkdown
{
    /**
     * @param  array{title: string, url: string, sections?: list<array{line: string, anchor: string}>}  $article
     * @param  list<array{section?: string, text?: string}>  $passages
     * @return array{
     *     description: string,
     *     passages: list<array{section: string, text: string, source_url: string}>,
     *     sources: list<array{title: string, url: string}>
     * }
     */
    public function format(array $article, array $passages): array
    {
        $formatted = [];
        $sources = [];
        $seen = [];
        $groups = [];

        foreach ($passages as $passage) {
            $text = trim((string) ($passage['text'] ?? ''));
            if ($text === '') {
                continue;
            }

            $section = trim((string) ($passage['section'] ?? ''));
            $url = $this->sectionUrl($article, $section);
            $label = $section !== '' ? $section : (string) $article['title'];
            $title = 'Wikipedia: '.$article['title'];
            if ($section !== '' && str_contains($url, '#')) {
                $title .= ' — '.$section;
            }

            $formatted[] = [
                'section' => $section,
                'text' => $text,
                'source_url' => $url,
            ];

            if (! isset($seen[$url])) {
                $seen[$url] = true;
                $sources[] = ['title' => $title, 'url' => $url];
            }

            $last = array_key_last($groups);
            if ($last !== null && $groups[$last]['url'] === $url && $groups[$last]['label'] === $label) {
                $groups[$last]['texts'][] = $text;
                continue;
            }

            $groups[] = [
                'url' => $url,
                'label' => $label,
                'texts' => [$text],
            ];
        }

        $blocks = [];
        foreach ($groups as $group) {
            $quoted = [];
            foreach ($group['texts'] as $index => $text) {
                if ($index > 0) {
                    $quoted[] = '>';
                }
                $lines = preg_split("/\R/u", $text) ?: [$text];
                foreach ($lines as $line) {
                    $quoted[] = '> '.$this->escape($line);
                }
            }
            $quoted[] = '>';
            $quoted[] = '> — ['.$this->escape($group['label']).'](<'.$group['url'].'>)';
            $blocks[] = implode("\n", $quoted);
        }

        return [
            'description' => implode("\n\n", $blocks),
            'passages' => $formatted,
            'sources' => $sources,
        ];
    }

    /**
     * @param  array{title: string, url: string, sections?: list<array{line: string, anchor: string}>}  $article
     */
    private function sectionUrl(array $article, string $section): string
    {
        $url = (string) $article['url'];
        if ($section === '') {
            return $url;
        }

        $candidates = [$section];
        $parts = preg_split('/\s[–—-]\s+/u', $section) ?: [];
        if (count($parts) > 1) {
            $candidates[] = trim((string) end($parts));
        }

        foreach ($candidates as $candidate) {
            $anchor = $this->anchorFor($article, $candidate);
            if ($anchor !== null) {
                return $url.'#'.$anchor;
            }
        }

        return $url;
    }

    /**
     * @param  array{sections?: list<array{line: string, anchor: string}>}  $article
     */
    private function anchorFor(array $article, string $section): ?string
    {
        foreach ($article['sections'] ?? [] as $item) {
            if (strcasecmp((string) ($item['line'] ?? ''), $section) !== 0) {
                continue;
            }
            $anchor = (string) ($item['anchor'] ?? '');
            if ($anchor !== '') {
                return $anchor;
            }
        }

        return null;
    }

    private function escape(string $value): string
    {
        return str_replace(
            ['\\', '`', '*', '_', '[', ']'],
            ['\\\\', '\\`', '\\*', '\\_', '\\[', '\\]'],
            $value
        );
    }
}

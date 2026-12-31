<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Support\Collection;

class WikipediaSpanMatcherService
{
    /**
     * Parse text and find matching spans.
     */
    public function findMatchingSpans(string $text, ?Span $contextSpan = null): array
    {
        $candidates = $this->candidateSpans($text);
        if ($candidates->isEmpty()) {
            return [];
        }

        $preferredIds = $this->preferredSpanIds($contextSpan);
        $matches = [];

        foreach ($candidates->groupBy(fn (Span $span) => mb_strtolower($span->name)) as $spans) {
            $span = $this->pickBestSpan($spans, $preferredIds);
            foreach ($this->findTextPosition($text, $span->name) as $position) {
                $matchedText = substr($text, $position['start'], $position['length']);
                if ($this->isUnmarkedSingleWord($span->name, $matchedText)) {
                    continue;
                }

                $matches[] = [
                    'entity' => $matchedText,
                    'spans' => [$span->toArray()],
                    'text_position' => $position,
                    'type' => 'span',
                ];
            }
        }

        return $matches;
    }

    /**
     * Find full dates in text (e.g., "25 August 1862", "January 1, 2000")
     */
    public function findFullDates(string $text): array
    {
        $matches = [];

        // Month names
        $months = [
            'January' => 1, 'February' => 2, 'March' => 3, 'April' => 4,
            'May' => 5, 'June' => 6, 'July' => 7, 'August' => 8,
            'September' => 9, 'October' => 10, 'November' => 11, 'December' => 12,
        ];
        $monthPattern = implode('|', array_keys($months));

        // Pattern 1: "25 August 1862" or "1 January 2000" (day month year)
        preg_match_all('/\b(\d{1,2})\s+('.$monthPattern.')\s+(\d{4})\b/', $text, $dateMatches1, PREG_OFFSET_CAPTURE);

        foreach ($dateMatches1[0] as $index => $match) {
            $fullDate = $match[0];
            $position = $match[1];
            $day = (int) $dateMatches1[1][$index][0];
            $monthName = $dateMatches1[2][$index][0];
            $year = (int) $dateMatches1[3][$index][0];
            $month = $months[$monthName];

            $matches[] = [
                'entity' => $fullDate,
                'text_position' => [
                    'start' => $position,
                    'end' => $position + strlen($fullDate),
                    'length' => strlen($fullDate),
                ],
                'type' => 'full_date',
                'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            ];
        }

        // Pattern 2: "August 25, 1862" or "January 1, 2000" (month day, year - American style)
        preg_match_all('/\b('.$monthPattern.')\s+(\d{1,2}),\s+(\d{4})\b/', $text, $dateMatches2, PREG_OFFSET_CAPTURE);

        foreach ($dateMatches2[0] as $index => $match) {
            $fullDate = $match[0];
            $position = $match[1];
            $monthName = $dateMatches2[1][$index][0];
            $day = (int) $dateMatches2[2][$index][0];
            $year = (int) $dateMatches2[3][$index][0];
            $month = $months[$monthName];

            $matches[] = [
                'entity' => $fullDate,
                'text_position' => [
                    'start' => $position,
                    'end' => $position + strlen($fullDate),
                    'length' => strlen($fullDate),
                ],
                'type' => 'full_date',
                'date' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            ];
        }

        // Pattern 3: "August 1862" or "January 2000" (month year - no day)
        preg_match_all('/\b('.$monthPattern.')\s+(\d{4})\b/', $text, $dateMatches3, PREG_OFFSET_CAPTURE);

        foreach ($dateMatches3[0] as $index => $match) {
            $fullDate = $match[0];
            $position = $match[1];
            $monthName = $dateMatches3[1][$index][0];
            $year = (int) $dateMatches3[2][$index][0];
            $month = $months[$monthName];

            $matches[] = [
                'entity' => $fullDate,
                'text_position' => [
                    'start' => $position,
                    'end' => $position + strlen($fullDate),
                    'length' => strlen($fullDate),
                ],
                'type' => 'month_year',
                'date' => sprintf('%04d-%02d', $year, $month),
            ];
        }

        return $matches;
    }

    /**
     * Find years in text and create date links
     */
    public function findYears(string $text): array
    {
        $matches = [];

        // Look for 4-digit years (1000-2999)
        preg_match_all('/\b(1[0-9]{3}|2[0-9]{3})\b/', $text, $yearMatches);

        foreach ($yearMatches[0] as $year) {
            $positions = $this->findTextPosition($text, $year);
            foreach ($positions as $position) {
                $matches[] = [
                    'entity' => $year,
                    'text_position' => $position,
                    'type' => 'year',
                    'year' => (int) $year,
                ];
            }
        }

        return $matches;
    }

    /**
     * Find all whole-phrase positions of a name in the text.
     */
    private function findTextPosition(string $text, string $entity): array
    {
        $entity = trim($entity);
        if ($entity === '') {
            return [];
        }

        $pattern = '/(?<![\p{L}\p{N}])'.preg_quote($entity, '/').'(?![\p{L}\p{N}])/iu';
        if (! preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $positions = [];
        foreach ($found[0] as $match) {
            $positions[] = [
                'start' => $match[1],
                'end' => $match[1] + strlen($match[0]),
                'length' => strlen($match[0]),
            ];
        }

        return $positions;
    }

    /**
     * Render markdown, then add span/date links. Safe to call from a deferred request.
     */
    public function linkedHtmlFromMarkdown(?string $markdown, ?Span $contextSpan = null): ?string
    {
        if ($markdown === null || trim($markdown) === '') {
            return null;
        }

        return $this->highlightMatches(\Illuminate\Support\Str::markdown($markdown), null, $contextSpan);
    }

    /**
     * Highlight matching entities and years in text with links.
     *
     * The optional second argument is kept for callers that already pass
     * precomputed span matches.
     */
    public function highlightMatches(string $text, mixed $precomputedMatches = null, ?Span $contextSpan = null): string
    {
        $spanMatches = is_array($precomputedMatches)
            ? $precomputedMatches
            : $this->findMatchingSpans($text, $contextSpan);
        $fullDateMatches = $this->findFullDates($text);
        $yearMatches = $this->findYears($text);

        $allMatches = array_merge($spanMatches, $fullDateMatches, $yearMatches);

        usort($allMatches, function ($a, $b) {
            if ($a['text_position']['start'] !== $b['text_position']['start']) {
                return $a['text_position']['start'] - $b['text_position']['start'];
            }

            return $b['text_position']['length'] - $a['text_position']['length'];
        });

        $highlightedText = $text;
        $offset = 0;
        $processedRanges = [];
        $protectedRanges = $this->htmlProtectedRanges($text);

        foreach ($allMatches as $match) {
            $position = $match['text_position'];
            $type = $match['type'];
            $matchedText = substr($text, $position['start'], $position['length']);

            $overlaps = false;
            foreach (array_merge($processedRanges, $protectedRanges) as $range) {
                if ($position['start'] < $range['end'] && $position['end'] > $range['start']) {
                    $overlaps = true;
                    break;
                }
            }
            if ($overlaps) {
                continue;
            }

            if ($type === 'span' && ! empty($match['spans'])) {
                $span = $match['spans'][0];
                $routeKey = $span['slug'] ?? $span['id'];
                $link = route('spans.show', $routeKey);

                $classes = 'text-decoration-none';
                if (isset($span['state']) && $span['state'] === 'placeholder') {
                    $classes .= ' text-placeholder';
                }

                $replacement = '<a href="'.e($link).'" class="'.e($classes).'" title="'.e($span['name']).'">'.e($matchedText).'</a>';
            } elseif ($type === 'full_date') {
                $date = $match['date'];
                $link = route('date.explore', ['date' => $date]);

                $replacement = '<a href="'.e($link).'" class="text-decoration-none" title="View events on '.e($matchedText).'">'.e($matchedText).'</a>';
            } elseif ($type === 'month_year') {
                $date = $match['date'];
                $link = route('date.explore', ['date' => $date]);

                $replacement = '<a href="'.e($link).'" class="text-decoration-none" title="View events in '.e($matchedText).'">'.e($matchedText).'</a>';
            } elseif ($type === 'year') {
                $year = $match['year'];
                $link = route('date.explore', ['date' => $year]);

                $replacement = '<a href="'.e($link).'" class="text-decoration-none">'.e($matchedText).'</a>';
            } else {
                continue;
            }

            $highlightedText = substr_replace(
                $highlightedText,
                $replacement,
                $position['start'] + $offset,
                $position['length']
            );

            $offset += strlen($replacement) - $position['length'];
            $processedRanges[] = [
                'start' => $position['start'],
                'end' => $position['end'],
            ];
        }

        return $highlightedText;
    }

    /**
     * Byte ranges of existing anchors and tags. Matches use the same byte offsets.
     *
     * @return list<array{start: int, end: int}>
     */
    private function htmlProtectedRanges(string $html): array
    {
        $ranges = [];

        if (preg_match_all('/<a\b[^>]*>.*?<\/a>/is', $html, $anchors, PREG_OFFSET_CAPTURE)) {
            foreach ($anchors[0] as $anchor) {
                $ranges[] = [
                    'start' => $anchor[1],
                    'end' => $anchor[1] + strlen($anchor[0]),
                ];
            }
        }

        if (preg_match_all('/<[^>]+>/', $html, $tags, PREG_OFFSET_CAPTURE)) {
            foreach ($tags[0] as $tag) {
                $ranges[] = [
                    'start' => $tag[1],
                    'end' => $tag[1] + strlen($tag[0]),
                ];
            }
        }

        return $ranges;
    }

    /**
     * @return Collection<int, Span>
     */
    private function candidateSpans(string $text): Collection
    {
        $haystack = mb_strtolower($this->plainText($text));
        if (trim($haystack) === '') {
            return collect();
        }

        return Span::query()
            ->viewableBy(auth()->user())
            ->where('type_id', '!=', 'connection')
            ->whereRaw('char_length(trim(name)) >= 2')
            ->whereRaw('strpos(?, lower(name)) > 0', [$haystack])
            ->get(['id', 'name', 'slug', 'state', 'type_id', 'access_level', 'owner_id'])
            ->reject(fn (Span $span) => $this->isTooShortSingleWordName($span->name));
    }

    /**
     * @return list<string>
     */
    private function preferredSpanIds(?Span $contextSpan): array
    {
        if (! $contextSpan) {
            return [];
        }

        $ids = [$contextSpan->id];
        $connections = Connection::query()
            ->where(function ($query) use ($contextSpan) {
                $query->where('parent_id', $contextSpan->id)
                    ->orWhere('child_id', $contextSpan->id);
            })
            ->get(['parent_id', 'child_id']);

        foreach ($connections as $connection) {
            $ids[] = $connection->parent_id;
            $ids[] = $connection->child_id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  Collection<int, Span>  $spans
     * @param  list<string>  $preferredIds
     */
    private function pickBestSpan(Collection $spans, array $preferredIds): Span
    {
        return $spans
            ->sortBy(function (Span $span) use ($preferredIds) {
                $preferred = in_array($span->id, $preferredIds, true) ? 0 : 1;
                $stateRank = match ($span->state) {
                    'complete' => 0,
                    'draft' => 1,
                    default => 2,
                };

                return sprintf('%d-%d-%s', $preferred, $stateRank, $span->id);
            })
            ->first();
    }

    /**
     * Very short single-word names are too easy to collide with ordinary text,
     * unless the name is an acronym such as NASA or U2.
     */
    private function isTooShortSingleWordName(string $spanName): bool
    {
        $spanName = trim($spanName);
        if ($spanName === '' || str_contains($spanName, ' ')) {
            return false;
        }

        if (preg_match('/^[A-Z0-9]{2,}$/', $spanName) === 1) {
            return false;
        }

        return mb_strlen($spanName) < 4;
    }

    /**
     * Single-word names that appear entirely in lowercase are ordinary words,
     * not the span. Multi-word names stay case-insensitive.
     */
    private function isUnmarkedSingleWord(string $spanName, string $matchedText): bool
    {
        if (str_contains(trim($spanName), ' ')) {
            return false;
        }

        return preg_match('/\p{Ll}/u', $matchedText) === 1
            && mb_strtolower($matchedText) === $matchedText;
    }

    private function plainText(string $text): string
    {
        $withoutTags = preg_replace('/<[^>]+>/', ' ', $text) ?? $text;
        $decoded = html_entity_decode($withoutTags, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return preg_replace('/\s+/', ' ', $decoded) ?? $decoded;
    }
}

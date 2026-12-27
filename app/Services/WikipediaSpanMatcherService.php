<?php

namespace App\Services;

use App\Models\Span;
use Illuminate\Support\Str;

class WikipediaSpanMatcherService
{
    /**
     * Parse Wikipedia text and find matching spans and dates
     */
    public function findMatchingSpans(string $text): array
    {
        $matches = [];
        
        // Extract potential entity names from the text
        $entities = $this->extractEntities($text);
        
        foreach ($entities as $entity) {
            $spans = $this->findSpansByName($entity);
            if (!empty($spans)) {
                $positions = $this->findTextPosition($text, $entity);
                foreach ($positions as $position) {
                    $matches[] = [
                        'entity' => $entity,
                        'spans' => $spans,
                        'text_position' => $position,
                        'type' => 'span'
                    ];
                }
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
            'September' => 9, 'October' => 10, 'November' => 11, 'December' => 12
        ];
        $monthPattern = implode('|', array_keys($months));
        
        // Pattern 1: "25 August 1862" or "1 January 2000" (day month year)
        preg_match_all('/\b(\d{1,2})\s+(' . $monthPattern . ')\s+(\d{4})\b/', $text, $dateMatches1, PREG_OFFSET_CAPTURE);
        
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
                    'length' => strlen($fullDate)
                ],
                'type' => 'full_date',
                'date' => sprintf('%04d-%02d-%02d', $year, $month, $day)
            ];
        }
        
        // Pattern 2: "August 25, 1862" or "January 1, 2000" (month day, year - American style)
        preg_match_all('/\b(' . $monthPattern . ')\s+(\d{1,2}),\s+(\d{4})\b/', $text, $dateMatches2, PREG_OFFSET_CAPTURE);
        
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
                    'length' => strlen($fullDate)
                ],
                'type' => 'full_date',
                'date' => sprintf('%04d-%02d-%02d', $year, $month, $day)
            ];
        }
        
        // Pattern 3: "August 1862" or "January 2000" (month year - no day)
        preg_match_all('/\b(' . $monthPattern . ')\s+(\d{4})\b/', $text, $dateMatches3, PREG_OFFSET_CAPTURE);
        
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
                    'length' => strlen($fullDate)
                ],
                'type' => 'month_year',
                'date' => sprintf('%04d-%02d', $year, $month)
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
                    'year' => (int) $year
                ];
            }
        }
        
        return $matches;
    }

    /**
     * Extract potential entity names from text
     */
    private function extractEntities(string $text): array
    {
        $entities = [];
        
        // Look for simple two-word Title Case names (e.g., "Thomas Vyse", "John Smith")
        // This should be checked FIRST to catch simple names before the more complex pattern
        preg_match_all('/\b[A-Z][A-Za-z\']+\s+[A-Z][A-Za-z\']+\b/', $text, $simpleNameMatches);
        
        // Look for multi-word Title Case phrases allowing lowercase connector words
        // Example: "Monkey Gone to Heaven", "The Lord of the Rings", "Conservative Party"
        $connectorWords = '(?:of|to|and|or|the|a|an|in|on|for|with|from|by|at|as|but|nor|so|yet)';
        // Pattern: Start with capital word, followed by any mix of capital words or connector words, but MUST end with a capital word
        preg_match_all("/\b[A-Z][A-Za-z']+(?:\s+(?:[A-Z][A-Za-z']+|" . $connectorWords . "))*\s+[A-Z][A-Za-z']+\b/u", $text, $multiWordMatches);
        
        // Look for single capitalized words that are at least 4 characters (e.g., "London", "Trump")
        preg_match_all('/\b[A-Z][a-z]{3,}\b/', $text, $singleWordMatches);
        
        // Look for acronyms (e.g., "BBC", "NASA", "FBI")
        preg_match_all('/\b[A-Z]{2,}\b/', $text, $acronymMatches);
        
        // Look for quoted phrases (e.g., "Nevermind", "Foo Fighters")
        preg_match_all('/"([^"]+)"/', $text, $quotedMatches);
        
        $allMatches = array_merge($simpleNameMatches[0], $multiWordMatches[0], $singleWordMatches[0], $acronymMatches[0], $quotedMatches[1] ?? []);
        
        foreach ($allMatches as $match) {
            // Filter out common words that aren't likely to be entities
            if ($this->isLikelyEntity($match)) {
                $entities[] = $match;
            }
        }
        
        // Remove duplicates and sort by length (longer names first)
        $entities = array_unique($entities);
        usort($entities, function($a, $b) {
            return strlen($b) - strlen($a);
        });
        
        return array_slice($entities, 0, 50); // Limit to top 50
    }

    /**
     * Check if a word/phrase is likely to be an entity
     */
    private function isLikelyEntity(string $text): bool
    {
        $commonWords = [
            'The', 'This', 'That', 'These', 'Those', 'When', 'Where', 'What', 'Who', 'Why', 'How',
            'And', 'Or', 'But', 'For', 'With', 'From', 'Into', 'During', 'Including', 'Until', 'Against',
            'Among', 'Throughout', 'Describing', 'It', 'As', 'At', 'Be', 'This', 'Have', 'From', 'Or',
            'An', 'By', 'We', 'Will', 'Can', 'The', 'Or', 'Had', 'By', 'Her', 'Were', 'More', 'An', 'Will',
            'My', 'One', 'All', 'Would', 'There', 'Their', 'What', 'So', 'Up', 'Out', 'If', 'About', 'Who',
            'Get', 'Which', 'Go', 'Me', 'When', 'Make', 'Can', 'Like', 'Time', 'No', 'Just', 'Him', 'Know',
            'Take', 'People', 'Into', 'Year', 'Your', 'Good', 'Some', 'Could', 'Them', 'See', 'Other', 'Than',
            'Then', 'Now', 'Look', 'Only', 'Come', 'Its', 'Over', 'Think', 'Also', 'Back', 'After', 'Use',
            'Two', 'How', 'Our', 'Work', 'First', 'Well', 'Way', 'Even', 'New', 'Want', 'Because', 'Any',
            'These', 'Give', 'Day', 'Most', 'Us', 'Now', 'Then', 'Here', 'There', 'Where', 'Why', 'How',
            'What', 'When', 'Who', 'Which', 'Whose', 'Whom', 'That', 'This', 'These', 'Those', 'I', 'You',
            'He', 'She', 'It', 'We', 'They', 'Me', 'Him', 'Her', 'Us', 'Them', 'My', 'Your', 'His', 'Her',
            'Its', 'Our', 'Their', 'Mine', 'Yours', 'His', 'Hers', 'Ours', 'Theirs', 'Myself', 'Yourself',
            'Himself', 'Herself', 'Itself', 'Ourselves', 'Yourselves', 'Themselves', 'Am', 'Is', 'Are',
            'Was', 'Were', 'Be', 'Been', 'Being', 'Have', 'Has', 'Had', 'Do', 'Does', 'Did', 'Will',
            'Would', 'Could', 'Should', 'May', 'Might', 'Must', 'Can', 'Shall', 'Ought', 'Need', 'Dare'
        ];
        
        // Skip if it's a common word
        if (in_array($text, $commonWords)) {
            return false;
        }
        
        // Skip if it's too short (less than 2 characters)
        if (strlen($text) < 2) {
            return false;
        }
        
        // Skip if it's just numbers
        if (is_numeric($text)) {
            return false;
        }
        
        // Skip single-word leading articles, but allow multi-word phrases like "The Beatles"
        if (preg_match('/^(The|A|An)\s+/i', $text)) {
            // If it's a single word (no additional words), skip
            if (!str_contains($text, ' ')) {
                return false;
            }
            // Otherwise allow multi-word entities starting with an article
        }
        
        return true;
    }

    /**
     * Find spans by name (searching in name and metadata)
     */
    private function findSpansByName(string $name): array
    {
        // Normalise entity: trim, collapse whitespace, normalise quotes
        $normalise = function(string $s): string {
            $s = trim($s);
            // Replace fancy quotes/apostrophes with ASCII
            $s = str_replace(["\u{201C}","\u{201D}","\u{2018}","\u{2019}"], ['"','"','\'','\''], $s);
            // Collapse multiple whitespace to single spaces
            $s = preg_replace('/\s+/', ' ', $s);
            return $s;
        };

        $name = $normalise($name);
        
        // Get current user for access control
        $user = auth()->user();

        // Build query with access control
        $buildQuery = function($namePattern) use ($user) {
            $query = Span::where('name', 'ILIKE', $namePattern);
            
            // Apply access control
            if (!$user) {
                // Guest users can only see public spans
                $query->where('access_level', 'public');
            } elseif (!$user->is_admin) {
                // Regular users can see public spans and their own spans
                $query->where(function ($q) use ($user) {
                    $q->where('access_level', 'public')
                      ->orWhere('owner_id', $user->id);
                });
            }
            // Admins can see all spans (no additional restriction)
            
            return $query;
        };

        // Use exact matching to avoid finding partial matches
        $query = $buildQuery($name);
        $results = $query->limit(5)->get();
        if ($results->isNotEmpty()) {
            return $results->toArray();
        }

        // If no results and the name starts with an article, also try without the leading article
        if (preg_match('/^(The|A|An)\s+(.*)$/i', $name, $m)) {
            $stripped = $m[2];
            $altResults = $buildQuery($stripped)->limit(5)->get();
            if ($altResults->isNotEmpty()) {
                return $altResults->toArray();
            }
        }

        // Try without surrounding quotes
        if (preg_match('/^"(.+)"$/', $name, $m)) {
            $unquoted = $m[1];
            $altResults = $buildQuery($unquoted)->limit(5)
                ->get();
            if ($altResults->isNotEmpty()) {
                return $altResults->toArray();
            }
        }

        return [];
    }

    /**
     * Find all positions of an entity in the text
     */
    private function findTextPosition(string $text, string $entity): array
    {
        $positions = [];
        $offset = 0;
        
        while (($position = stripos($text, $entity, $offset)) !== false) {
            $positions[] = [
                'start' => $position,
                'end' => $position + strlen($entity),
                'length' => strlen($entity)
            ];
            $offset = $position + 1; // Move past this occurrence to find the next one
        }
        
        return $positions;
    }

    /**
     * Render markdown, then add span/date links. Safe to call from a deferred request.
     */
    public function linkedHtmlFromMarkdown(?string $markdown): ?string
    {
        if ($markdown === null || trim($markdown) === '') {
            return null;
        }

        return $this->highlightMatches(\Illuminate\Support\Str::markdown($markdown));
    }

    /**
     * Highlight matching entities and years in text with links
     */
    public function highlightMatches(string $text): string
    {
        // Find spans, full dates, and years
        $spanMatches = $this->findMatchingSpans($text);
        $fullDateMatches = $this->findFullDates($text);
        $yearMatches = $this->findYears($text);
        
        // Combine all matches
        $allMatches = array_merge($spanMatches, $fullDateMatches, $yearMatches);
        
        // Sort matches by position (earliest first) and length (longest first to avoid partial matches)
        // This ensures "25 August 1862" takes priority over just "1862"
        usort($allMatches, function($a, $b) {
            if ($a['text_position']['start'] !== $b['text_position']['start']) {
                return $a['text_position']['start'] - $b['text_position']['start'];
            }
            return $b['text_position']['length'] - $a['text_position']['length'];
        });
        
        $highlightedText = $text;
        $offset = 0;
        // Track processed ranges to avoid overlapping replacements
        $processedRanges = [];
        // Leave existing links and tags alone, so a Wikipedia citation is not rewritten.
        $protectedRanges = $this->htmlProtectedRanges($text);
        
        foreach ($allMatches as $match) {
            $entity = $match['entity'];
            $position = $match['text_position'];
            $type = $match['type'];
            
            // Skip if this position overlaps any processed range (avoid overlapping matches)
            $overlaps = false;
            foreach (array_merge($processedRanges, $protectedRanges) as $range) {
                // Overlap if start < range_end and end > range_start
                if ($position['start'] < $range['end'] && $position['end'] > $range['start']) {
                    $overlaps = true;
                    break;
                }
            }
            if ($overlaps) {
                continue;
            }
            
            if ($type === 'span' && !empty($match['spans'])) {
                $span = $match['spans'][0]; // Use the first matching span
                // Use slug if available, otherwise fall back to ID
                $routeKey = $span['slug'] ?? $span['id'];
                $link = route('spans.show', $routeKey);
                
                $classes = 'text-decoration-none';
                // Add placeholder class if the span is in placeholder state
                if (isset($span['state']) && $span['state'] === 'placeholder') {
                    $classes .= ' text-placeholder';
                }
                
                $replacement = '<a href="' . e($link) . '" class="' . e($classes) . '" title="' . e($span['name']) . '">' . e($entity) . '</a>';
            } elseif ($type === 'full_date') {
                // Full date like "25 August 1862"
                $date = $match['date'];
                $link = route('date.explore', ['date' => $date]);
                
                $replacement = '<a href="' . e($link) . '" class="text-decoration-none" title="View events on ' . e($entity) . '">' . e($entity) . '</a>';
            } elseif ($type === 'month_year') {
                // Month and year like "August 1862"
                $date = $match['date'];
                $link = route('date.explore', ['date' => $date]);
                
                $replacement = '<a href="' . e($link) . '" class="text-decoration-none" title="View events in ' . e($entity) . '">' . e($entity) . '</a>';
            } elseif ($type === 'year') {
                $year = $match['year'];
                $link = route('date.explore', ['date' => $year]);
                
                $replacement = '<a href="' . e($link) . '" class="text-decoration-none">' . e($entity) . '</a>';
            } else {
                continue; // Skip if no valid match
            }
            
            $highlightedText = substr_replace(
                $highlightedText,
                $replacement,
                $position['start'] + $offset,
                $position['length']
            );
            
            $offset += strlen($replacement) - $position['length'];
            // Record this processed range using original text coordinates
            $processedRanges[] = [
                'start' => $position['start'],
                'end' => $position['end']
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
} 
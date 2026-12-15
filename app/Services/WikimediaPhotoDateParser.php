<?php

namespace App\Services;

/**
 * Resolve a photograph date from Wikimedia Commons metadata.
 *
 * Prefer explicit taken-date sources (Taken on templates, a date written in
 * the description, photograph-year categories, a calendar Date field) over
 * filenames. Commons |Date= and SDC P571 often repeat a Flickr/upload
 * timestamp; those are treated as untrusted. Copyright years are ignored.
 */
class WikimediaPhotoDateParser
{
    /**
     * @param  array{
     *     date?: string,
     *     title?: string,
     *     description?: string,
     *     uploaded_at?: string,
     *     categories?: list<string>,
     *     taken_on?: string
     * }  $sources
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    public function resolveFromSources(array $sources): array
    {
        $dateString = (string) ($sources['date'] ?? '');
        $title = (string) ($sources['title'] ?? '');
        $description = $this->withoutCopyrightNotice((string) ($sources['description'] ?? ''));
        $uploadedAt = (string) ($sources['uploaded_at'] ?? '');
        $categories = is_array($sources['categories'] ?? null) ? $sources['categories'] : [];
        $takenOn = (string) ($sources['taken_on'] ?? '');

        if ($takenOn !== '') {
            $fromTemplate = $this->parseDateString($takenOn);
            if ($fromTemplate['year'] !== null) {
                return $fromTemplate;
            }
        }

        $parsed = $this->parseDateString($dateString);
        if ($parsed['year'] !== null && ! $this->looksLikeUploadDate($dateString, $parsed, $uploadedAt, $title, $description, $categories)) {
            return $parsed;
        }

        $proseDate = $this->parseProseDate($description);
        if ($proseDate['year'] !== null) {
            return $proseDate;
        }

        $categoryDate = $this->dateFromCategories($categories);
        if ($categoryDate['year'] !== null) {
            return $categoryDate;
        }

        $titleYears = $this->extractYears($title);
        if (count($titleYears) === 1) {
            return [
                'year' => $titleYears[0],
                'month' => null,
                'day' => null,
            ];
        }

        $descriptionYears = $this->extractYears($description);
        if (count($descriptionYears) === 1) {
            return [
                'year' => $descriptionYears[0],
                'month' => null,
                'day' => null,
            ];
        }

        return $parsed;
    }

    /**
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    public function resolve(string $dateString, string $title = '', string $description = '', string $uploadedAt = ''): array
    {
        return $this->resolveFromSources([
            'date' => $dateString,
            'title' => $title,
            'description' => $description,
            'uploaded_at' => $uploadedAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $image
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    public function resolveFromCommonsImage(array $image): array
    {
        $metadata = is_array($image['metadata'] ?? null) ? $image['metadata'] : [];

        return $this->resolveFromSources([
            'date' => $metadata['date'] ?? '',
            'title' => $image['title'] ?? '',
            'description' => $metadata['description'] ?? '',
            'uploaded_at' => $image['timestamp'] ?? '',
            'categories' => $metadata['categories'] ?? [],
            'taken_on' => $metadata['taken_on'] ?? '',
        ]);
    }

    /**
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    public function parseDateString(string $dateString): array
    {
        $date = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        if ($dateString === '') {
            return $date;
        }

        if (preg_match('/(\d{4})-(\d{1,2})-(\d{1,2})/', $dateString, $matches)) {
            $month = (int) $matches[2];
            $day = (int) $matches[3];
            if ($month >= 1 && $month <= 12 && $day >= 1 && $day <= 31) {
                $date['year'] = (int) $matches[1];
                $date['month'] = $month;
                $date['day'] = $day;

                return $date;
            }
        }

        if (preg_match('/\b((?:18|19|20)\d{2})\b/', $dateString, $matches)) {
            $date['year'] = (int) $matches[1];
        }

        return $date;
    }

    /**
     * @return list<int>
     */
    public function extractYears(string $text): array
    {
        if ($text === '') {
            return [];
        }

        preg_match_all('/\b((?:18|19|20)\d{2})\b/', $text, $matches);

        $currentYear = (int) date('Y');
        $years = [];
        foreach ($matches[1] as $year) {
            $year = (int) $year;
            if ($year >= 1800 && $year <= $currentYear) {
                $years[] = $year;
            }
        }

        return array_values(array_unique($years));
    }

    /**
     * A single calendar date written in prose, such as "March 8, 1996" or "8 March 1996".
     *
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    public function parseProseDate(string $text): array
    {
        $empty = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        if ($text === '') {
            return $empty;
        }

        $months = $this->monthNamePattern();
        $found = [];

        if (preg_match_all('/\b('.$months.')\s+(\d{1,2})(?:st|nd|rd|th)?[,]?\s+((?:18|19|20)\d{2})\b/i', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $parsed = $this->dateFromParts((int) $match[3], $match[1], (int) $match[2]);
                if ($parsed['year'] !== null) {
                    $found[$this->dateKey($parsed)] = $parsed;
                }
            }
        }

        if (preg_match_all('/\b(\d{1,2})(?:st|nd|rd|th)?\s+('.$months.')[,]?\s+((?:18|19|20)\d{2})\b/i', $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $parsed = $this->dateFromParts((int) $match[3], $match[2], (int) $match[1]);
                if ($parsed['year'] !== null) {
                    $found[$this->dateKey($parsed)] = $parsed;
                }
            }
        }

        if (count($found) !== 1) {
            return $empty;
        }

        return array_values($found)[0];
    }

    /**
     * Month-and-year categories such as "March 1996 in Washington, D.C.",
     * otherwise a photograph-year category.
     *
     * @param  list<string>  $categories
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    public function dateFromCategories(array $categories): array
    {
        $empty = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        $monthDates = [];
        $months = $this->monthNamePattern();
        foreach ($categories as $category) {
            $category = trim((string) $category);
            if (! preg_match('/^('.$months.')\s+((?:18|19|20)\d{2})\b/i', $category, $matches)) {
                continue;
            }

            $month = $this->monthNumber($matches[1]);
            if ($month === null) {
                continue;
            }

            $parsed = [
                'year' => (int) $matches[2],
                'month' => $month,
                'day' => null,
            ];
            $monthDates[$parsed['year'].'-'.$parsed['month']] = $parsed;
        }

        if (count($monthDates) === 1) {
            return array_values($monthDates)[0];
        }

        $year = $this->yearFromPhotographCategories($categories);
        if ($year === null) {
            return $empty;
        }

        return [
            'year' => $year,
            'month' => null,
            'day' => null,
        ];
    }

    /**
     * @param  list<string>  $categories
     */
    public function yearFromPhotographCategories(array $categories): ?int
    {
        foreach ($categories as $category) {
            $category = trim((string) $category);
            if (preg_match('/^((?:18|19|20)\d{2})(?: portrait)? photographs$/i', $category, $matches)) {
                return (int) $matches[1];
            }
            if (preg_match('/^Photographs taken in ((?:18|19|20)\d{2})$/i', $category, $matches)) {
                return (int) $matches[1];
            }
        }

        return null;
    }

    /**
     * @param  array{year: int|null, month: int|null, day: int|null}  $parsed
     * @param  list<string>  $categories
     */
    protected function looksLikeUploadDate(string $dateString, array $parsed, string $uploadedAt, string $title, string $description = '', array $categories = []): bool
    {
        $hintYears = $this->extractYears($title);
        if (count($hintYears) !== 1) {
            $hintYears = $this->extractYears($description);
        }
        if (count($hintYears) !== 1) {
            $fromCategory = $this->dateFromCategories($categories);
            if ($fromCategory['year'] !== null) {
                $hintYears = [$fromCategory['year']];
            }
        }

        $hasConflictingHint = count($hintYears) === 1
            && $parsed['year'] !== null
            && abs($hintYears[0] - $parsed['year']) > 1;

        if ($this->looksLikeTimestamp($dateString)) {
            return $hasConflictingHint;
        }

        if (! $hasConflictingHint || $parsed['month'] === null || $parsed['day'] === null) {
            return false;
        }

        if ($uploadedAt === '') {
            return true;
        }

        $upload = $this->parseDateString($uploadedAt);
        if ($upload['year'] === null || $upload['month'] === null || $upload['day'] === null) {
            return true;
        }

        try {
            $stated = new \DateTime(sprintf('%04d-%02d-%02d', $parsed['year'], $parsed['month'], $parsed['day']));
            $uploaded = new \DateTime(sprintf('%04d-%02d-%02d', $upload['year'], $upload['month'], $upload['day']));

            return abs((int) $stated->diff($uploaded)->days) <= 1;
        } catch (\Exception $e) {
            return false;
        }
    }

    protected function looksLikeTimestamp(string $dateString): bool
    {
        return (bool) preg_match('/\d{1,2}:\d{2}/', $dateString);
    }

    protected function withoutCopyrightNotice(string $text): string
    {
        $stripped = preg_replace('/(?:©|\(c\)|\bcopyright\b)\s*[^.\n]*/iu', ' ', $text);
        $stripped = preg_replace('/\s+/u', ' ', $stripped ?? $text) ?? $text;

        return trim($stripped);
    }

    /**
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    protected function dateFromParts(int $year, string $monthName, int $day): array
    {
        $empty = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        $month = $this->monthNumber($monthName);
        if ($month === null || $day < 1 || $day > 31 || $year < 1800) {
            return $empty;
        }

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
        ];
    }

    /**
     * @param  array{year: int|null, month: int|null, day: int|null}  $date
     */
    protected function dateKey(array $date): string
    {
        return $date['year'].'-'.$date['month'].'-'.$date['day'];
    }

    protected function monthNamePattern(): string
    {
        return implode('|', array_keys($this->monthNumbers()));
    }

    protected function monthNumber(string $name): ?int
    {
        return $this->monthNumbers()[strtolower($name)] ?? null;
    }

    /**
     * @return array<string, int>
     */
    protected function monthNumbers(): array
    {
        return [
            'january' => 1,
            'february' => 2,
            'march' => 3,
            'april' => 4,
            'may' => 5,
            'june' => 6,
            'july' => 7,
            'august' => 8,
            'september' => 9,
            'october' => 10,
            'november' => 11,
            'december' => 12,
        ];
    }
}

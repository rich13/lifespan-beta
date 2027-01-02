<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\DateHelper;
use Carbon\Carbon;

/**
 * Guess when a YouTube video was captured.
 *
 * Prefer an explicit recording date, then a date written in the title or
 * description. The upload date is ignored: archive footage is often posted
 * years after it was recorded.
 */
class YoutubeVideoDateGuesser
{
    public function __construct(
        private readonly WikimediaPhotoDateParser $photoDateParser,
    ) {}

    /**
     * @return array{
     *     year: int|null,
     *     month: int|null,
     *     day: int|null,
     *     source: string|null,
     *     label: string|null
     * }
     */
    public function guess(?string $recordingDate, string $title, string $description, ?string $uploadedAt): array
    {
        $fromRecording = $this->parseRecordingDate($recordingDate);
        if ($fromRecording['year'] !== null) {
            return $this->withSource($fromRecording, 'recording');
        }

        $fromTitle = $this->dateFromText($title, $uploadedAt);
        if ($fromTitle['year'] !== null) {
            return $this->withSource($fromTitle, 'title');
        }

        $fromDescription = $this->dateFromText($description, $uploadedAt);
        if ($fromDescription['year'] !== null) {
            return $this->withSource($fromDescription, 'description');
        }

        return $this->withSource([
            'year' => null,
            'month' => null,
            'day' => null,
        ], null);
    }

    /**
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    private function parseRecordingDate(?string $recordingDate): array
    {
        $empty = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        $recordingDate = trim((string) $recordingDate);
        if ($recordingDate === '') {
            return $empty;
        }

        $partial = DateHelper::parsePartialDate(substr($recordingDate, 0, 10));
        if ($partial !== null) {
            return $partial;
        }

        try {
            $parsed = Carbon::parse($recordingDate);
        } catch (\Throwable) {
            return $empty;
        }

        return [
            'year' => (int) $parsed->year,
            'month' => (int) $parsed->month,
            'day' => (int) $parsed->day,
        ];
    }

    /**
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    private function dateFromText(string $text, ?string $uploadedAt): array
    {
        $empty = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        $text = trim($text);
        if ($text === '') {
            return $empty;
        }

        $prose = $this->photoDateParser->parseProseDate($text);
        if ($prose['year'] !== null) {
            return $prose;
        }

        $monthYear = $this->parseMonthYear($text);
        if ($monthYear['year'] !== null) {
            return $monthYear;
        }

        $uploadYear = $this->yearFromTimestamp($uploadedAt);
        $years = array_values(array_filter(
            $this->photoDateParser->extractYears($text),
            fn (int $year): bool => $uploadYear === null || $year !== $uploadYear
        ));

        if (count($years) !== 1) {
            return $empty;
        }

        return [
            'year' => $years[0],
            'month' => null,
            'day' => null,
        ];
    }

    /**
     * @return array{year: int|null, month: int|null, day: int|null}
     */
    private function parseMonthYear(string $text): array
    {
        $empty = [
            'year' => null,
            'month' => null,
            'day' => null,
        ];

        $months = 'January|February|March|April|May|June|July|August|September|October|November|December|Jan|Feb|Mar|Apr|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec';
        if (! preg_match_all('/\b('.$months.')\s+((?:18|19|20)\d{2})\b/i', $text, $matches, PREG_SET_ORDER)) {
            return $empty;
        }

        $found = [];
        foreach ($matches as $match) {
            $month = $this->monthNumber($match[1]);
            if ($month === null) {
                continue;
            }
            $found[$match[2].'-'.$month] = [
                'year' => (int) $match[2],
                'month' => $month,
                'day' => null,
            ];
        }

        if (count($found) !== 1) {
            return $empty;
        }

        return array_values($found)[0];
    }

    private function monthNumber(string $name): ?int
    {
        $map = [
            'january' => 1, 'jan' => 1,
            'february' => 2, 'feb' => 2,
            'march' => 3, 'mar' => 3,
            'april' => 4, 'apr' => 4,
            'may' => 5,
            'june' => 6, 'jun' => 6,
            'july' => 7, 'jul' => 7,
            'august' => 8, 'aug' => 8,
            'september' => 9, 'sep' => 9, 'sept' => 9,
            'october' => 10, 'oct' => 10,
            'november' => 11, 'nov' => 11,
            'december' => 12, 'dec' => 12,
        ];

        return $map[strtolower($name)] ?? null;
    }

    private function yearFromTimestamp(?string $timestamp): ?int
    {
        $timestamp = trim((string) $timestamp);
        if ($timestamp === '') {
            return null;
        }

        try {
            return (int) Carbon::parse($timestamp)->year;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  array{year: int|null, month: int|null, day: int|null}  $date
     * @return array{year: int|null, month: int|null, day: int|null, source: string|null, label: string|null}
     */
    private function withSource(array $date, ?string $source): array
    {
        return [
            'year' => $date['year'],
            'month' => $date['month'],
            'day' => $date['day'],
            'source' => $date['year'] !== null ? $source : null,
            'label' => $date['year'] !== null
                ? (string) DateHelper::formatDate(
                    $date['year'],
                    $date['month'],
                    $date['day'],
                    $date['day'] ? 'day' : ($date['month'] ? 'month' : 'year')
                )
                : null,
        ];
    }
}

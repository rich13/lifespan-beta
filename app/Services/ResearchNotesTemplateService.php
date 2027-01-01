<?php

namespace App\Services;

use App\Models\Span;

class ResearchNotesTemplateService
{
    public function templateFor(Span $span): ?string
    {
        if (!$span->offersNotesMagicSpanner()) {
            return null;
        }

        $template = trim((string) config('research_notes_template.person.template', ''));
        if ($template === '') {
            return null;
        }

        $birthDate = $this->birthDateFor($span);
        if ($birthDate !== null) {
            $template = str_replace('[birth date]', $birthDate, $template);
        }

        return $template;
    }

    public function birthDateFor(Span $span): ?string
    {
        if (!$span->start_year) {
            return null;
        }

        $year = (int) $span->start_year;
        $month = $span->start_month ? (int) $span->start_month : null;
        $day = $span->start_day ? (int) $span->start_day : null;

        if ($day && $month) {
            return $day . ' ' . date('F', mktime(0, 0, 0, $month, 1)) . ' ' . $year;
        }

        if ($month) {
            return date('F', mktime(0, 0, 0, $month, 1)) . ' ' . $year;
        }

        return (string) $year;
    }

    public function filledNotes(string $notes, ?Span $span = null): string
    {
        $notes = trim($notes);
        if ($notes === '') {
            return '';
        }

        if ($span && $this->templateFor($span) === null) {
            return $notes;
        }

        $notes = preg_replace('/<!--.*?-->/s', '', $notes) ?? $notes;
        $kept = [];
        $pendingFriendsHeading = null;

        foreach (preg_split("/\r\n|\n|\r/", $notes) ?: [] as $rawLine) {
            $line = trim($rawLine);

            if ($line === '') {
                if ($pendingFriendsHeading === null && $kept !== [] && end($kept) !== '') {
                    $kept[] = '';
                }
                continue;
            }

            if ($this->hasUnfilledPlaceholder($line)) {
                $partial = $this->partiallyFilledLine($line);
                if ($partial === null) {
                    continue;
                }
                $line = $partial;
            }

            if (strcasecmp($line, 'My friends include:') === 0) {
                $pendingFriendsHeading = $line;
                continue;
            }

            if ($pendingFriendsHeading !== null) {
                if ($kept !== [] && end($kept) !== '') {
                    $kept[] = '';
                }
                $kept[] = $pendingFriendsHeading;
                $pendingFriendsHeading = null;
            }

            $kept[] = $line;
        }

        return trim(implode("\n", $kept));
    }

    public function hasFilledNotes(string $notes, ?Span $span = null): bool
    {
        return $this->filledNotes($notes, $span) !== '';
    }

    public function hasUnfilledPlaceholder(string $line): bool
    {
        return (bool) preg_match('/\[[^\]]+\]/', $line);
    }

    private function partiallyFilledLine(string $line): ?string
    {
        if (preg_match('/^I was born on (?!\[birth date\])(.+) in \[birth place\]\.$/', $line, $matches) === 1) {
            return 'I was born on ' . trim($matches[1]) . '.';
        }

        if (preg_match('/^I was born on \[birth date\] in (?!\[birth place\])(.+)\.$/', $line, $matches) === 1) {
            return 'I was born in ' . trim($matches[1]) . '.';
        }

        return null;
    }
}

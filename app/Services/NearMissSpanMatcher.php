<?php

namespace App\Services;

use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Find existing spans whose names are close to a proposed new name,
 * such as "Alleyns" and "Alleyn's".
 */
class NearMissSpanMatcher
{
    private const MAX_SUGGESTIONS = 3;

    /**
     * @return array<int, array{id: string, name: string, type: string, url: string, state: string|null}>
     */
    public function find(string $name, string $type, ?User $viewer = null): array
    {
        $name = trim($name);
        $type = trim($type);
        $folded = $this->fold($name);
        if ($name === '' || $type === '' || $folded === '') {
            return [];
        }

        $candidates = $this->candidates($folded, $type, $viewer);
        $scored = [];

        foreach ($candidates as $span) {
            $score = $this->score($name, $span->name);
            if ($score === null) {
                continue;
            }

            $scored[] = [
                'span' => $span,
                'score' => $score,
            ];
        }

        usort($scored, function (array $left, array $right) {
            if ($left['score'] !== $right['score']) {
                return $left['score'] <=> $right['score'];
            }

            $leftPublic = $left['span']->access_level === 'public' ? 0 : 1;
            $rightPublic = $right['span']->access_level === 'public' ? 0 : 1;
            if ($leftPublic !== $rightPublic) {
                return $leftPublic <=> $rightPublic;
            }

            return strcasecmp($left['span']->name, $right['span']->name);
        });

        return array_map(function (array $row) {
            /** @var Span $span */
            $span = $row['span'];

            return [
                'id' => $span->id,
                'name' => $span->name,
                'type' => $span->type_id,
                'url' => route('spans.show', $span),
                'state' => $span->state,
            ];
        }, array_slice($scored, 0, self::MAX_SUGGESTIONS));
    }

    public function isNearMiss(string $proposedName, string $existingName): bool
    {
        return $this->score($proposedName, $existingName) !== null;
    }

    public function fold(string $name): string
    {
        $name = mb_strtolower(trim($name));
        $folded = preg_replace('/[^a-z0-9]+/u', '', $name);

        return is_string($folded) ? $folded : '';
    }

    /**
     * @return Collection<int, Span>
     */
    private function candidates(string $folded, string $type, ?User $viewer): Collection
    {
        $prefixLength = min(4, mb_strlen($folded));
        $prefix = mb_substr($folded, 0, $prefixLength);

        return Span::query()
            ->where('type_id', $type)
            ->viewableBy($viewer)
            ->where(function ($query) use ($folded, $prefix) {
                $query->whereRaw($this->foldedNameSql() . ' = ?', [$folded]);
                if (mb_strlen($folded) >= 5) {
                    $query->orWhereRaw($this->foldedNameSql() . ' LIKE ?', [$prefix . '%']);
                }
            })
            ->limit(40)
            ->get();
    }

    private function foldedNameSql(): string
    {
        return "regexp_replace(lower(name), '[^a-z0-9]+', '', 'g')";
    }

    private function score(string $proposedName, string $existingName): ?int
    {
        $proposed = trim($proposedName);
        $existing = trim($existingName);
        if ($proposed === '' || $existing === '') {
            return null;
        }

        if (mb_strtolower($proposed) === mb_strtolower($existing)) {
            return null;
        }

        $proposedFolded = $this->fold($proposed);
        $existingFolded = $this->fold($existing);
        if ($proposedFolded === '' || $existingFolded === '') {
            return null;
        }

        if ($proposedFolded === $existingFolded) {
            return 0;
        }

        $shortest = min(mb_strlen($proposedFolded), mb_strlen($existingFolded));
        if ($shortest < 5) {
            return null;
        }

        $distance = levenshtein($proposedFolded, $existingFolded);
        if ($distance === 1) {
            return 1;
        }

        if ($distance === 2 && $shortest >= 10) {
            return 2;
        }

        return null;
    }
}

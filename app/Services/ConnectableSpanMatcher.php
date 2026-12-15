<?php

namespace App\Services;

use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Find a span we can connect to, including when the suggested name is a
 * longer form of one we already have ("London, England" and "London").
 */
class ConnectableSpanMatcher
{
    public function find(string $name, string $type, ?User $viewer = null): ?Span
    {
        $name = $this->normalise($name);
        $type = trim($type);
        if ($name === '' || $type === '') {
            return null;
        }

        $needles = array_values(array_unique(array_filter([
            $name,
            $this->primaryName($name),
        ])));

        $exact = $this->candidateQuery($type, $viewer)
            ->where(function ($query) use ($needles) {
                foreach ($needles as $needle) {
                    $query->orWhere('name', 'ilike', $this->escapeLike($needle));
                }
            })
            ->get();

        $longer = $this->candidateQuery($type, $viewer)
            ->where(function ($query) use ($needles) {
                foreach ($needles as $needle) {
                    $query->orWhere('name', 'ilike', $this->escapeLike($needle) . ',%');
                }
            })
            ->orderByRaw('char_length(name)')
            ->limit(30)
            ->get();

        $candidates = $exact->merge($longer)->unique('id');

        $scored = $candidates->map(function (Span $span) use ($name) {
            $score = $this->score($span->name, $name);
            if ($score === null) {
                return null;
            }

            return ['span' => $span, 'score' => $score];
        })->filter()->values();

        if ($scored->isEmpty()) {
            return null;
        }

        $bestScore = $scored->min('score');
        $best = $scored->where('score', $bestScore)->pluck('span');

        if ($bestScore >= 2 && $this->distinctNames($best)->count() > 1) {
            return null;
        }

        return $this->prefer($best);
    }

    private function candidateQuery(string $type, ?User $viewer)
    {
        return Span::query()
            ->where('type_id', $type)
            ->viewableBy($viewer)
            ->withCount(['connectionsAsSubject', 'connectionsAsObject']);
    }

    private function prefer(Collection $spans): ?Span
    {
        return $spans->sortBy(function (Span $span) {
            $stateRank = match ($span->state) {
                'complete' => 0,
                'draft' => 1,
                default => 2,
            };
            $publicRank = $span->access_level === 'public' ? 0 : 1;
            $connections = (int) ($span->connections_as_subject_count ?? 0)
                + (int) ($span->connections_as_object_count ?? 0);

            return sprintf(
                '%d-%d-%08d-%05d-%s',
                $publicRank,
                $stateRank,
                99999999 - min($connections, 99999999),
                mb_strlen($span->name),
                $span->id
            );
        })->first();
    }

    /**
     * @param Collection<int, Span> $spans
     */
    private function distinctNames(Collection $spans): Collection
    {
        return $spans->map(fn (Span $span) => mb_strtolower($this->normalise($span->name)))->unique();
    }

    private function score(string $candidateName, string $wanted): ?int
    {
        $candidate = mb_strtolower($this->normalise($candidateName));
        $wantedNorm = mb_strtolower($this->normalise($wanted));
        $primary = mb_strtolower($this->primaryName($wanted));

        if ($candidate === $wantedNorm) {
            return 0;
        }

        if ($primary !== $wantedNorm && $candidate === $primary) {
            return 1;
        }

        if (str_starts_with($candidate, $wantedNorm . ',')) {
            return 2;
        }

        if ($primary === $wantedNorm || !str_starts_with($candidate, $primary . ',')) {
            return null;
        }

        $wantedRest = trim(mb_substr($wantedNorm, mb_strlen($primary)), " ,");
        $candidateRest = trim(mb_substr($candidate, mb_strlen($primary)), " ,");
        if ($wantedRest === '') {
            return 2;
        }

        foreach (array_filter(array_map('trim', explode(',', $wantedRest))) as $part) {
            if ($part !== '' && str_contains($candidateRest, $part)) {
                return 3;
            }
        }

        return null;
    }

    private function primaryName(string $name): string
    {
        $withoutParen = trim((string) preg_replace('/\s*\([^)]*\)\s*$/u', '', $name));
        $primary = trim(explode(',', $withoutParen !== '' ? $withoutParen : $name)[0]);

        return $primary !== '' ? $primary : $name;
    }

    private function normalise(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}

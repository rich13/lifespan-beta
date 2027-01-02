<?php

namespace App\Services;

use App\Models\Moment;
use App\Models\Span;
use App\Models\User;
use App\Support\MomentSentence;
use App\Support\ViewerCloseness;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Moment lookup for the desktop nav search Moments tab.
 *
 * A moment matches when the person or a related span name matches the query.
 * Only moments whose person and related spans the viewer can see are returned.
 */
class MomentSearchService
{
    /** Spare rows to load, because relatives can share one sentence. */
    private const CANDIDATES_PER_RESULT = 10;

    /** @var list<string> */
    private const ACCESS_LEVELS = ['public', 'shared', 'private'];

    /** @var list<string> */
    private const RELATED_SPAN_KEYS = [
        'event_span_id',
        'other_span_id',
        'phrase_span_id',
        'via_span_id',
        'connection_span_id',
    ];

    /**
     * @return list<array{id: string, sentence: string, url: string, subject_id: string, target_id: string}>
     */
    public function search(Request $request, ?User $user, int $limit): array
    {
        $query = trim((string) $request->get('q', ''));
        if ($query === '') {
            return [];
        }

        $terms = $this->searchTerms($query);
        if ($terms === []) {
            return [];
        }

        $moments = $this->baseQuery($request, $user);
        foreach ($terms as $term) {
            $this->applyTermMatch($moments, $term);
        }

        $this->applyMatchOrder($moments, $terms);
        ViewerCloseness::orderBy($moments, 'subject_id', ViewerCloseness::ranks($user));

        $ranked = $moments
            ->orderBy('d_min')
            ->orderBy('id')
            ->limit($limit * self::CANDIDATES_PER_RESULT)
            ->with(['subject', 'eventSpan', 'otherSpan', 'phraseSpan', 'viaSpan', 'connectionSpan'])
            ->get()
            ->unique(fn (Moment $moment) => MomentSentence::sentence($moment))
            ->take($limit)
            ->values();

        return $ranked
            ->map(fn (Moment $moment) => $this->payload($moment))
            ->all();
    }

    private function baseQuery(Request $request, ?User $user): Builder
    {
        $moments = Moment::query();

        $moments->whereHas('subject', function (Builder $subject) use ($request, $user) {
            $this->constrainVisibleSpan($subject, $request, $user);
        });

        foreach (self::RELATED_SPAN_KEYS as $foreignKey) {
            $relation = $this->relationForForeignKey($foreignKey);
            $moments->where(function (Builder $related) use ($foreignKey, $relation, $request, $user) {
                $related->whereNull($foreignKey)
                    ->orWhereHas($relation, function (Builder $span) use ($request, $user) {
                        $this->constrainVisibleSpan($span, $request, $user);
                    });
            });
        }

        return $moments;
    }

    private function constrainVisibleSpan(Builder $spans, Request $request, ?User $user): void
    {
        $spans->viewableBy($user);
        $this->applyStateFilter($spans, $request);
        $this->applyAccessFilter($spans, $request);
    }

    private function applyTermMatch(Builder $moments, string $term): void
    {
        $contains = '%'.$this->escapeLike($term).'%';

        $moments->where(function (Builder $match) use ($contains) {
            $match->whereHas('subject', function (Builder $subject) use ($contains) {
                $subject->where('name', 'ilike', $contains);
            })
                ->orWhereHas('eventSpan', function (Builder $span) use ($contains) {
                    $span->where('name', 'ilike', $contains);
                })
                ->orWhereHas('otherSpan', function (Builder $span) use ($contains) {
                    $span->where('name', 'ilike', $contains);
                })
                ->orWhereHas('phraseSpan', function (Builder $span) use ($contains) {
                    $span->where('name', 'ilike', $contains);
                })
                ->orWhereHas('viaSpan', function (Builder $span) use ($contains) {
                    $span->where('name', 'ilike', $contains);
                })
                ->orWhereHas('connectionSpan', function (Builder $span) use ($contains) {
                    $span->where('name', 'ilike', $contains);
                });
        });
    }

    /**
     * Closest name match first: the person's own name, then any related span's.
     * With several terms, the weakest match decides.
     *
     * @param  list<string>  $terms
     */
    private function applyMatchOrder(Builder $moments, array $terms): void
    {
        $subject = '(SELECT name FROM spans WHERE spans.id = moments.subject_id)';
        $related = 'EXISTS (SELECT 1 FROM spans WHERE spans.id IN ('
            .implode(', ', array_map(fn (string $key) => 'moments.'.$key, self::RELATED_SPAN_KEYS))
            .') AND spans.name ILIKE ?)';

        $cases = [];
        $bindings = [];
        foreach ($terms as $term) {
            $exact = $this->escapeLike($term);
            $cases[] = "CASE
                WHEN {$subject} ILIKE ? THEN 0
                WHEN {$subject} ILIKE ? THEN 1
                WHEN {$subject} ILIKE ? THEN 2
                WHEN {$related} THEN 3
                WHEN {$related} THEN 4
                ELSE 5
            END";
            array_push($bindings, $exact, $exact.'%', '%'.$exact.'%', $exact, $exact.'%');
        }

        $moments->orderByRaw('GREATEST('.implode(', ', $cases).')', $bindings);
    }

    /**
     * @return array{id: string, sentence: string, url: string, subject_id: string, target_id: string}
     */
    private function payload(Moment $moment): array
    {
        $targetId = $this->targetId($moment);

        return [
            'id' => $moment->id,
            'sentence' => MomentSentence::sentence($moment),
            'url' => $this->url($moment),
            'subject_id' => $moment->subject_id,
            'target_id' => $targetId,
        ];
    }

    private function url(Moment $moment): string
    {
        $span = $moment->subject;
        $spanKey = $span instanceof Span && is_string($span->slug) && $span->slug !== ''
            ? $span->slug
            : $moment->subject_id;

        if (! $moment->d_min) {
            return '/spans/'.$spanKey;
        }

        return route('spans.at-date', [
            'span' => $spanKey,
            'date' => Carbon::parse($moment->d_min)->toDateString(),
        ], false);
    }

    private function targetId(Moment $moment): string
    {
        foreach ([$moment->phraseSpan, $moment->eventSpan, $moment->otherSpan] as $span) {
            if ($span instanceof Span && $span->id !== $moment->subject_id) {
                return $span->id;
            }
        }

        return $moment->subject_id;
    }

    /**
     * @return list<string>
     */
    private function searchTerms(string $query): array
    {
        if (! str_contains($query, '+')) {
            return [$query];
        }

        return array_values(array_filter(
            array_map('trim', explode('+', $query)),
            fn (string $term) => $term !== ''
        ));
    }

    private function applyStateFilter(Builder $spans, Request $request): void
    {
        if (! $request->has('states')) {
            return;
        }

        $requestedStates = $request->get('states');
        $stateList = is_array($requestedStates)
            ? $requestedStates
            : explode(',', (string) $requestedStates);
        $states = array_values(array_intersect(
            array_map('trim', $stateList),
            ['placeholder', 'draft', 'complete']
        ));

        if ($states === []) {
            $spans->whereRaw('1 = 0');

            return;
        }

        $spans->whereIn('state', $states);
    }

    private function applyAccessFilter(Builder $spans, Request $request): void
    {
        if (! $request->has('access')) {
            return;
        }

        $requestedAccess = $request->get('access');
        $accessList = is_array($requestedAccess)
            ? $requestedAccess
            : explode(',', (string) $requestedAccess);
        $accessLevels = array_values(array_intersect(
            array_map('trim', $accessList),
            self::ACCESS_LEVELS
        ));

        if ($accessLevels === []) {
            $spans->whereRaw('1 = 0');

            return;
        }

        $spans->whereIn('access_level', $accessLevels);
    }

    private function relationForForeignKey(string $foreignKey): string
    {
        return match ($foreignKey) {
            'event_span_id' => 'eventSpan',
            'other_span_id' => 'otherSpan',
            'phrase_span_id' => 'phraseSpan',
            'via_span_id' => 'viaSpan',
            default => 'connectionSpan',
        };
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}

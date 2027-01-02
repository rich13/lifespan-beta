<?php

namespace App\Services;

use App\Models\Moment;
use App\Models\Span;
use App\Models\User;
use App\Support\MomentSentence;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Moments for a span's dated companion page.
 *
 * A moment belongs on the page when its date range covers the viewed day
 * and the viewer can see the person and the related spans.
 */
class SpanAtDateMomentService
{
    /** @var list<string> */
    private const RELATED_SPAN_KEYS = [
        'event_span_id',
        'other_span_id',
        'phrase_span_id',
        'via_span_id',
        'connection_span_id',
    ];

    public function __construct(
        private MomentRebuildService $rebuilds,
    ) {
    }

    /**
     * @return array{
     *     on_this_day: list<array<string, mixed>>,
     *     during: list<array<string, mixed>>,
     *     before: array<string, mixed>|null,
     *     after: array<string, mixed>|null
     * }
     */
    public function page(Span $span, string $date, ?User $user): array
    {
        if ($span->type_id === 'person') {
            $this->rebuilds->ensurePerson($span);
        }

        if (in_array($span->type_id, ['band', 'organisation'], true)) {
            $this->rebuilds->ensureGroup($span);
        }

        $day = Carbon::parse($date)->toDateString();
        $covering = $this->visibleMoments($span, $user)
            ->whereDate('d_min', '<=', $day)
            ->whereDate('d_max', '>=', $day)
            ->orderBy('d_min')
            ->orderBy('relation')
            ->get();

        $onThisDay = [];
        $during = [];
        foreach ($covering as $moment) {
            $payload = $this->payload($moment);
            if ($this->isExactDay($moment, $day)) {
                $onThisDay[] = $payload;
            } else {
                $during[] = $payload;
            }
        }

        return [
            'on_this_day' => $onThisDay,
            'during' => $during,
            'before' => $this->neighbour($span, $user, $day, 'before'),
            'after' => $this->neighbour($span, $user, $day, 'after'),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function neighbour(Span $span, ?User $user, string $day, string $direction): ?array
    {
        $query = $this->visibleMoments($span, $user);

        if ($direction === 'before') {
            $moment = $query
                ->whereDate('d_max', '<', $day)
                ->orderByDesc('d_max')
                ->orderByDesc('d_min')
                ->first();
        } else {
            $moment = $query
                ->whereDate('d_min', '>', $day)
                ->orderBy('d_min')
                ->orderBy('d_max')
                ->first();
        }

        return $moment instanceof Moment ? $this->payload($moment) : null;
    }

    private function visibleMoments(Span $span, ?User $user): Builder
    {
        $moments = Moment::query()
            ->with(['subject', 'eventSpan', 'otherSpan', 'phraseSpan', 'viaSpan', 'connectionSpan']);

        $moments->where(function (Builder $match) use ($span) {
            $match->where('subject_id', $span->id);
            foreach (self::RELATED_SPAN_KEYS as $foreignKey) {
                $match->orWhere($foreignKey, $span->id);
            }
        });

        $moments->whereHas('subject', function (Builder $subject) use ($user) {
            $subject->viewableBy($user);
        });

        foreach (self::RELATED_SPAN_KEYS as $foreignKey) {
            $relation = $this->relationForForeignKey($foreignKey);
            $moments->where(function (Builder $related) use ($foreignKey, $relation, $user) {
                $related->whereNull($foreignKey)
                    ->orWhereHas($relation, function (Builder $relatedSpan) use ($user) {
                        $relatedSpan->viewableBy($user);
                    });
            });
        }

        return $moments;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Moment $moment): array
    {
        $named = MomentSentence::namedSpan($moment);
        $subject = $moment->subject;
        $subjectKey = $subject instanceof Span && is_string($subject->slug) && $subject->slug !== ''
            ? $subject->slug
            : $moment->subject_id;
        $anchor = $moment->d_min
            ? Carbon::parse($moment->d_min)->toDateString()
            : null;

        return [
            'id' => $moment->id,
            'sentence' => MomentSentence::sentence($moment),
            'when' => MomentSentence::whenLabel($moment),
            'span' => $named,
            'subject' => $subject,
            'url' => $anchor
                ? route('spans.at-date', ['span' => $subjectKey, 'date' => $anchor], false)
                : '/spans/'.$subjectKey,
        ];
    }

    private function isExactDay(Moment $moment, string $day): bool
    {
        if (! $moment->d_min) {
            return false;
        }

        $min = Carbon::parse($moment->d_min)->toDateString();
        $max = $moment->d_max ? Carbon::parse($moment->d_max)->toDateString() : $min;

        return $min === $day && $max === $day;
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
}

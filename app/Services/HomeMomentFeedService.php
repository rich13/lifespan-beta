<?php

namespace App\Services;

use App\Helpers\AnniversaryHelper;
use App\Models\Moment;
use App\Models\Span;
use App\Models\User;
use App\Support\HomeMomentCopy;
use App\Support\MomentSentence;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Moment feeds for the experimental homepage.
 */
class HomeMomentFeedService
{
    /** @var list<string> */
    private const RELATED_SPAN_KEYS = [
        'event_span_id',
        'other_span_id',
        'phrase_span_id',
        'via_span_id',
        'connection_span_id',
    ];

    /** @var list<string> */
    private const DISCOVERY_RELATIONS = [
        'created',
        'band_created',
        'features',
        'has_role',
        'residence',
        'participation',
        'membership',
        'employment',
        'education',
    ];

    public function __construct(
        private EchoService $echoes,
        private MomentRebuildService $rebuilds,
    ) {
    }

    /**
     * @return array{
     *     calendar_starts: list<array<string, mixed>>,
     *     calendar_ends: list<array<string, mixed>>,
     *     at_your_age: list<array<string, mixed>>,
     *     further_afield: list<array<string, mixed>>
     * }
     */
    public function page(?User $user, ?Span $personalSpan, Carbon $date): array
    {
        if ($personalSpan) {
            $this->rebuilds->ensurePerson($personalSpan);
        }

        $calendar = $this->calendar($user, $personalSpan, $date);
        $calendarIds = collect($calendar['starts'])->concat($calendar['ends'])->pluck('id');

        return [
            'calendar_starts' => $calendar['starts'],
            'calendar_ends' => $calendar['ends'],
            'at_your_age' => $this->atYourAge($user, $personalSpan, $date, $calendarIds),
            'further_afield' => $this->furtherAfield($user, $date, $calendarIds),
        ];
    }

    /**
     * @return array{starts: list<array<string, mixed>>, ends: list<array<string, mixed>>}
     */
    private function calendar(?User $user, ?Span $personalSpan, Carbon $date, int $daysAhead = 30, int $limit = 6): array
    {
        $familyIds = $personalSpan
            ? $this->echoes->familyCircle($personalSpan)->pluck('id')
            : collect();

        $moments = $this->visibleMoments($user)
            ->whereColumn('d_min', 'd_max')
            ->whereDate('d_min', '<=', $date->toDateString())
            ->where(function (Builder $window) use ($date, $daysAhead) {
                for ($offset = 0; $offset <= $daysAhead; $offset++) {
                    $candidate = $date->copy()->startOfDay()->addDays($offset);
                    $window->orWhere(function (Builder $day) use ($candidate) {
                        $day->whereMonth('d_min', $candidate->month)
                            ->whereDay('d_min', $candidate->day);
                    });
                }
            })
            ->get();

        $rows = [];
        foreach ($moments as $moment) {
            $occurrence = $this->nextOccurrence($moment, $date, $daysAhead);
            if (! $occurrence) {
                continue;
            }

            if ($moment->relation === 'birth' && ! $this->isLivingBirthday($moment, $occurrence['on_date'])) {
                continue;
            }

            $payload = $this->payload($moment, $date);
            $payload['edge'] = $moment->edge;
            $payload['days_until'] = $occurrence['days_until'];
            $payload['on_date'] = $occurrence['on_date'];
            $payload['sentence'] = HomeMomentCopy::calendarSentence($moment, $occurrence['on_date']);
            $payload['family'] = $familyIds->contains($moment->subject_id);
            $payload['collapse_key'] = $this->collapseKey($moment);
            $rows[] = $payload;
        }

        $ranked = collect($rows)
            ->sortBy(fn (array $row) => [
                $row['days_until'],
                $row['family'] ? 0 : 1,
                $this->relationRank($row['relation']),
                $row['sentence'],
            ])
            ->unique('collapse_key')
            ->values();

        return [
            'starts' => $ranked
                ->filter(fn (array $row) => ($row['edge'] ?? 'start') !== 'end')
                ->take($limit)
                ->values()
                ->all(),
            'ends' => $ranked
                ->filter(fn (array $row) => ($row['edge'] ?? '') === 'end')
                ->take($limit)
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, string>  $excludeIds
     * @return list<array<string, mixed>>
     */
    private function atYourAge(?User $user, ?Span $personalSpan, Carbon $date, Collection $excludeIds, int $limit = 6): array
    {
        if (! $personalSpan?->start_min) {
            return [];
        }

        $ageDays = Carbon::parse($personalSpan->start_min)->diffInDays($date);
        $window = 365;

        $moments = $this->visibleMoments($user)
            ->where('is_public', true)
            ->where('subject_id', '!=', $personalSpan->id)
            ->whereNotNull('age_days')
            ->whereBetween('age_days', [$ageDays - $window, $ageDays + $window])
            ->whereNotIn('relation', ['birth', 'death'])
            ->when($excludeIds->isNotEmpty(), fn (Builder $query) => $query->whereNotIn('id', $excludeIds->all()))
            ->orderByRaw('ABS(age_days - ?) ASC', [$ageDays])
            ->limit(200)
            ->get();

        $ranked = $moments
            ->sortBy(fn (Moment $moment) => [
                abs(($moment->age_days ?? 0) - $ageDays),
                $this->relationRank($moment->relation),
                $moment->id,
            ])
            ->unique(fn (Moment $moment) => $this->collapseKey($moment))
            ->values();

        $picked = collect();
        foreach ($ranked->pluck('relation')->unique() as $relation) {
            $choice = $ranked->first(fn (Moment $moment) => $moment->relation === $relation);
            if ($choice) {
                $picked->push($choice);
            }
            if ($picked->count() >= $limit) {
                break;
            }
        }

        if ($picked->count() < $limit) {
            $picked = $picked->concat(
                $ranked->reject(fn (Moment $moment) => $picked->contains(fn (Moment $chosen) => $chosen->id === $moment->id))
                    ->take($limit - $picked->count())
            );
        }

        return $picked
            ->take($limit)
            ->map(fn (Moment $moment) => $this->payload($moment, $date))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, string>  $excludeIds
     * @return list<array<string, mixed>>
     */
    private function furtherAfield(?User $user, Carbon $date, Collection $excludeIds, int $limit = 8): array
    {
        $seed = $date->toDateString();
        $picked = collect();

        foreach (self::DISCOVERY_RELATIONS as $relation) {
            $choice = $this->discoveryQuery($user, $excludeIds, $picked)
                ->where('relation', $relation)
                ->orderByRaw('md5(? || id::text)', [$seed.'|'.$relation])
                ->first();
            if ($choice) {
                $picked->push($choice);
            }
        }

        if ($picked->count() < $limit) {
            $extra = $this->discoveryQuery($user, $excludeIds, $picked)
                ->whereIn('relation', self::DISCOVERY_RELATIONS)
                ->orderByRaw('md5(? || id::text)', [$seed.'|extra'])
                ->limit($limit - $picked->count())
                ->get();
            $picked = $picked->concat($extra);
        }

        return $picked
            ->unique(fn (Moment $moment) => $this->collapseKey($moment))
            ->take($limit)
            ->map(fn (Moment $moment) => $this->payload($moment, $date))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, string>  $excludeIds
     * @param  Collection<int, Moment>  $picked
     */
    private function discoveryQuery(?User $user, Collection $excludeIds, Collection $picked): Builder
    {
        $skipIds = $excludeIds->concat($picked->pluck('id'))->unique()->values();

        return $this->visibleMoments($user)
            ->where('is_public', true)
            ->when($skipIds->isNotEmpty(), fn (Builder $query) => $query->whereNotIn('id', $skipIds->all()));
    }

    private function visibleMoments(?User $user): Builder
    {
        $moments = Moment::query()
            ->with(['subject', 'eventSpan', 'otherSpan', 'phraseSpan', 'viaSpan', 'connectionSpan']);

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

    private function isLivingBirthday(Moment $moment, Carbon $onDate): bool
    {
        $subject = $moment->subject;
        if (! $subject instanceof Span || $subject->end_year) {
            return false;
        }

        if (! $moment->d_min) {
            return false;
        }

        return Carbon::parse($moment->d_min)->diffInYears($onDate) <= AnniversaryHelper::MAX_PLAUSIBLE_LIVING_AGE;
    }

    /**
     * @return array{days_until: int, on_date: Carbon}|null
     */
    private function nextOccurrence(Moment $moment, Carbon $date, int $daysAhead): ?array
    {
        if (! $moment->d_min) {
            return null;
        }

        $historical = Carbon::parse($moment->d_min)->startOfDay();
        if ($historical->gt($date)) {
            return null;
        }

        for ($offset = 0; $offset <= $daysAhead; $offset++) {
            $candidate = $date->copy()->startOfDay()->addDays($offset);
            if ((int) $historical->month === (int) $candidate->month && (int) $historical->day === (int) $candidate->day) {
                return [
                    'days_until' => $offset,
                    'on_date' => $candidate,
                ];
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Moment $moment, Carbon $date): array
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
            'relation' => $moment->relation,
            'edge' => $moment->edge,
            'sentence' => MomentSentence::sentence($moment),
            'span' => $named,
            'subject' => $subject,
            'url' => $anchor
                ? route('spans.at-date', ['span' => $subjectKey, 'date' => $anchor])
                : route('spans.show', $subjectKey),
            'days_until' => null,
            'on_date' => $date,
            'family' => false,
        ];
    }

    private function collapseKey(Moment $moment): string
    {
        $day = $moment->d_min?->toDateString() ?? '';

        if (in_array($moment->relation, ['birth', 'family'], true)) {
            return 'birth|'.($moment->event_span_id ?: $moment->subject_id).'|'.$day;
        }

        if (in_array($moment->relation, ['created', 'band_created'], true)) {
            return 'release|'.($moment->event_span_id ?: $moment->id).'|'.$day;
        }

        if ($moment->relation === 'relationship' && $moment->connection_id) {
            return 'relationship|'.$moment->connection_id.'|'.$moment->edge.'|'.$day;
        }

        return $moment->relation.'|'.$moment->id;
    }

    private function relationRank(string $relation): int
    {
        return match ($relation) {
            'birth' => 0,
            'death' => 1,
            'created', 'band_created' => 2,
            'family' => 3,
            default => 4,
        };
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

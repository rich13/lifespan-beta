<?php

namespace App\Services;

use App\Helpers\DateHelper;
use App\Models\Connection;
use App\Models\Moment;
use App\Models\StoredEcho;
use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EchoService
{
    public const LISTEN_FAMILY = 'family';

    public const LISTEN_PERSONAL = 'personal';

    public const LISTEN_PUBLIC = 'public';

    public const LISTEN_LINKED = 'linked';

    public const LISTEN_CURRENT = 'current';

    public function __construct(
        private MomentRebuildService $moments,
        private EchoCollectionService $echoCollection,
    ) {
    }

    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $listenCache = [];

    /** @var array<string, Collection<int, Span>> */
    private array $familyCircleCache = [];

    /** @var array<string, Collection<int, Span>> */
    private array $personalCircleCache = [];

    /** @var array<string, Collection<string, Collection<int, Span>>> */
    private array $familyRelationshipCache = [];

    /** @var array<string, Collection<int, array<string, mixed>>> */
    private array $culturalCache = [];

    private const CONNECTION_EVENT_TYPES = [
        'residence',
        'employment',
        'education',
        'membership',
        'participation',
        'ownership',
        'has_role',
        'travel',
    ];

    private const CONCURRENT_TYPES = [
        'residence',
        'education',
        'employment',
        'membership',
    ];

    public const WORK_SUBTYPES = [
        'album',
        'book',
        'film',
        'programme',
        'series',
        'episode',
        'play',
        'poem',
        'painting',
        'sculpture',
    ];

    private const APPEARANCE_SUBTYPES = [
        'film',
        'programme',
        'series',
        'episode',
        'play',
    ];

    private const NOTABLE_RELATIONS = [
        'created',
        'band_created',
        'features',
        'participation',
    ];

    public const QUESTION_LIMIT = 12;

    public const PLACE_QUESTION_LIMIT = 4;

    public const PERSON_ECHO_LIMIT = 5;

    /**
     * Echoes in the circle around $standingAt, as heard by $viewer on $date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listen(?User $viewer, Span $standingAt, Carbon $date, string $listen = self::LISTEN_FAMILY): Collection
    {
        $listen = $this->normaliseListen($listen);
        $key = 'listen|'.$listen.'|'.($viewer?->id ?? 'guest').'|'.$standingAt->id.'|'.$date->toDateString();

        return $this->listenCache[$key] ??= $this->decorateEchoes(
            $this->rawListen($viewer, $standingAt, $date, $listen),
            $viewer,
            $date
        );
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function rawListen(?User $viewer, Span $standingAt, Carbon $date, string $listen = self::LISTEN_FAMILY): Collection
    {
        $listen = $this->normaliseListen($listen);
        $key = 'raw-listen|'.$listen.'|'.($viewer?->id ?? 'guest').'|'.$standingAt->id.'|'.$date->toDateString();
        if (isset($this->listenCache[$key])) {
            return $this->listenCache[$key];
        }

        if ($listen === self::LISTEN_PUBLIC && $viewer) {
            return $this->listenCache[$key] = $this->publicEchoes($viewer, $standingAt, $date);
        }

        $circle = $listen === self::LISTEN_PERSONAL
            ? $this->personalListenCircle($standingAt)
            : $this->circle($standingAt);
        $echoes = $this->listenAmong(
            $viewer,
            $standingAt,
            $date,
            $circle,
            $this->cachedEventsFor($standingAt, $circle),
            null,
            $listen === self::LISTEN_PERSONAL
        );

        if ($listen === self::LISTEN_CURRENT) {
            $echoes = $echoes->concat($this->culturalEchoes($viewer, $standingAt, $date));
        }

        return $this->listenCache[$key] = $echoes
            ->unique(fn (array $echo) => $this->identityKey($echo))
            ->values();
    }

    /**
     * Echoes for a span page: always between the signed-in viewer and the span being viewed.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listenForSpan(User $viewer, Span $standingAt, Carbon $date): Collection
    {
        $key = 'span|'.$viewer->id.'|'.$standingAt->id.'|'.$date->toDateString();

        return $this->listenCache[$key] ??= $this->decorateEchoes(
            $this->rawListenForSpan($viewer, $standingAt, $date),
            $viewer,
            $date
        );
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function rawListenForSpan(User $viewer, Span $standingAt, Carbon $date): Collection
    {
        $you = $viewer->personalSpan;
        if (! $you) {
            return collect();
        }

        if ($standingAt->type_id === 'person' && $standingAt->id !== $you->id) {
            $people = collect([$you, $standingAt]);
        } elseif ($standingAt->type_id === 'person') {
            $people = $this->familyCircle($you);
        } else {
            $people = $this->connectedPeople($standingAt)
                ->merge($this->familyCircle($you))
                ->unique('id')
                ->values();
        }

        $key = 'raw-span|'.$viewer->id.'|'.$standingAt->id.'|'.$date->toDateString();
        if (isset($this->listenCache[$key])) {
            return $this->listenCache[$key];
        }

        return $this->listenCache[$key] = $this->listenAmong($viewer, $standingAt, $date, $people)
            ->filter(function (array $echo) use ($you, $standingAt) {
                $involvesViewer = $echo['now']->id === $you->id || $echo['then']->id === $you->id;
                if (! $involvesViewer) {
                    return false;
                }

                if ($standingAt->type_id === 'person' && $standingAt->id !== $you->id) {
                    return $echo['now']->id === $standingAt->id || $echo['then']->id === $standingAt->id;
                }

                if ($standingAt->type_id !== 'person') {
                    return $this->echoInvolvesSpan($echo, $standingAt);
                }

                return true;
            })
            ->values();
    }

    /**
     * @param  Collection<int, Span>  $circle
     * @param  Collection<int, array<string, mixed>>|null  $events
     * @return Collection<int, array<string, mixed>>
     */
    private function listenAmong(
        ?User $viewer,
        Span $standingAt,
        Carbon $date,
        Collection $circle,
        ?Collection $events = null,
        ?Span $onlyInvolving = null,
        bool $standingAtOnly = false
    ): Collection {
        $people = Span::query()
            ->whereIn('id', $circle->pluck('id'))
            ->where('type_id', 'person')
            ->whereNotNull('start_min')
            ->get()
            ->keyBy('id');

        if ($people->count() < 2) {
            return collect();
        }

        $events ??= $this->cachedEventsFor($standingAt, $people);
        $echoes = collect();

        foreach ($events as $event) {
            $then = $people->get($event['person_id']);
            if (! $then) {
                continue;
            }

            $eventMin = $this->boundDate($event['d_min']);
            $eventMax = $this->boundDate($event['d_max']);
            $thenStartMax = $this->boundDate($then->start_max);
            $thenEndMax = $this->boundDate($then->end_max, true);

            if (! $eventMin || ! $eventMax || ! $thenStartMax) {
                continue;
            }

            if ($eventMin->lte($thenStartMax)) {
                continue;
            }

            if ($thenEndMax && $eventMin->gt($thenEndMax)) {
                continue;
            }

            foreach ($people as $now) {
                if ($now->id === $then->id) {
                    continue;
                }

                if ($onlyInvolving && $now->id !== $onlyInvolving->id && $then->id !== $onlyInvolving->id) {
                    continue;
                }

                if ($standingAtOnly && $now->id !== $standingAt->id && $then->id !== $standingAt->id) {
                    continue;
                }

                $nowStartMin = $this->boundDate($now->start_min);
                $nowStartMax = $this->boundDate($now->start_max);
                $thenStartMin = $this->boundDate($then->start_min);

                if (! $nowStartMin || ! $nowStartMax || ! $thenStartMin) {
                    continue;
                }

                $echoMin = $eventMin->copy()->addDays($thenStartMax->diffInDays($nowStartMin, false));
                $echoMax = $eventMax->copy()->addDays($thenStartMin->diffInDays($nowStartMax, false));

                if ($echoMin->gt($echoMax)) {
                    [$echoMin, $echoMax] = [$echoMax, $echoMin];
                }

                if (! $this->echoFallsWithinLife($now, $echoMin, $echoMax)) {
                    continue;
                }

                $echoDate = $this->midpoint($echoMin, $echoMax);
                $spreadDays = $echoMin->diffInDays($echoMax);

                $echoes->push([
                    'then' => $then,
                    'now' => $now,
                    'relation' => $event['relation'],
                    'edge' => $event['edge'],
                    'event_span' => $event['event_span'],
                    'other_span' => $event['other_span'],
                    'via_span' => $event['via_span'] ?? null,
                    'connection_id' => $event['connection_id'],
                    'connection_span' => $event['connection_span'],
                    'event_min' => $eventMin,
                    'event_max' => $eventMax,
                    'echo_min' => $echoMin,
                    'echo_max' => $echoMax,
                    'echo_date' => $echoDate,
                    'approximate' => $spreadDays > 31,
                    'involves_standing_at' => $then->id === $standingAt->id || $now->id === $standingAt->id,
                    'event_phrase' => $this->partsToText($this->eventPhraseParts($event, $then, $viewer)),
                    'event_span_for_phrase' => $event['phrase_span'],
                ]);
            }
        }

        $viewableIds = $this->viewableIds($viewer, $echoes);

        return $echoes
            ->filter(fn (array $echo) => $this->echoIsViewable($echo, $viewableIds))
            ->map(function (array $echo) use ($date) {
                $echo['group'] = $this->groupFor($echo['echo_date'], $date);

                return $echo;
            })
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array<string, mixed>>
     */
    private function decorateEchoes(Collection $echoes, ?User $viewer, Carbon $date): Collection
    {
        return $echoes
            ->map(fn (array $echo) => $this->decorateEcho($echo, $viewer, $date))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $echo
     * @return array<string, mixed>
     */
    private function decorateEcho(array $echo, ?User $viewer, Carbon $date): array
    {
        if (isset($echo['sentence_parts'], $echo['list_sentence_parts'])) {
            return $echo;
        }

        $echo['group'] ??= $this->groupFor($echo['echo_date'], $date);
        $echo['sentence_parts'] = $this->sentenceParts($echo, $viewer, $date);
        $echo['sentence'] = $this->partsToText($echo['sentence_parts']);
        $echo['age_label'] = $this->ageLabel($echo, $viewer);
        $echo['then_age_label'] = $echo['then']->type_id !== 'person'
            ? null
            : $this->personAgeLabel($echo['then'], $echo['event_min'], $echo['event_max']);
        $echo['now_age_label'] = $this->personAgeLabel($echo['now'], $echo['echo_min'], $echo['echo_max']);
        $echo['event_date_label'] = $this->formatRange($echo['event_min'], $echo['event_max'], $echo['approximate']);
        $echo['echo_date_label'] = $this->formatRange($echo['echo_min'], $echo['echo_max'], $echo['approximate']);
        $echo['list_sentence_parts'] = $this->listSentenceParts($echo, $date);
        $echo['list_sentence'] = $this->partsToText($echo['list_sentence_parts']);

        return $echo;
    }

    /**
     * @param  Collection<int, array{title?: string, person?: Span, is_you?: bool, items: Collection<int, array<string, mixed>>}>  $groups
     * @return Collection<int, array<string, mixed>>
     */
    private function decorateEchoGroups(Collection $groups, ?User $viewer, Carbon $date): Collection
    {
        return $groups
            ->map(function (array $group) use ($viewer, $date) {
                $group['items'] = $this->decorateEchoes($group['items'], $viewer, $date);

                return $group;
            })
            ->values();
    }

    /**
     * People whose echoes can be loaded one slice at a time.
     *
     * @return Collection<int, Span>
     */
    public function pagePeople(Span $standingAt, string $listen = self::LISTEN_FAMILY): Collection
    {
        $listen = $this->normaliseListen($listen);
        $people = match ($listen) {
            self::LISTEN_PERSONAL => $this->personalListenCircle($standingAt),
            self::LISTEN_PUBLIC => collect([$standingAt]),
            default => $this->familyCircle($standingAt),
        };

        return $people
            ->filter(fn (Span $person) => (bool) $person->start_min)
            ->sortBy(fn (Span $person) => ($person->id === $standingAt->id ? '0' : '1').mb_strtolower($person->name))
            ->values();
    }

    /**
     * Echoes that involve one family member, for a single page slice.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function pageSlice(User $viewer, Span $standingAt, Carbon $date, Span $person, string $listen = self::LISTEN_FAMILY): Collection
    {
        return $this->decorateEchoes(
            $this->rememberMany($this->rawSlice($viewer, $standingAt, $date, $person, $listen)),
            $viewer,
            $date
        );
    }

    /**
     * The slice the page actually shows: up to five ranked echoes for each person,
     * including later and earlier dates.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function displaySlice(User $viewer, Span $standingAt, Carbon $date, Span $person, string $listen = self::LISTEN_FAMILY): Collection
    {
        $listen = $this->normaliseListen($listen);
        $echoes = $this->rawSlice($viewer, $standingAt, $date, $person, $listen);
        if ($listen === self::LISTEN_PUBLIC) {
            $echoes = $this->focusPublicEchoes($echoes, $date, $standingAt);
        } else {
            $echoes = $this->focusSliceEchoes($echoes, $date, $standingAt, $person);
        }

        return $this->decorateEchoes(
            $this->rememberMany($echoes),
            $viewer,
            $date
        )->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function rawSlice(User $viewer, Span $standingAt, Carbon $date, Span $person, string $listen = self::LISTEN_FAMILY): Collection
    {
        $listen = $this->normaliseListen($listen);
        $key = 'raw-slice|'.$listen.'|'.$viewer->id.'|'.$standingAt->id.'|'.$person->id.'|'.$date->toDateString();
        if (isset($this->listenCache[$key])) {
            return $this->listenCache[$key];
        }

        if ($listen === self::LISTEN_PUBLIC) {
            $echoes = $this->publicEchoes($viewer, $standingAt, $date);
            if ($person->id !== $standingAt->id) {
                $echoes = $echoes->filter(
                    fn (array $echo) => $echo['now']->id === $person->id || $echo['then']->id === $person->id
                )->values();
            }

            return $this->listenCache[$key] = $echoes;
        }

        $circle = $listen === self::LISTEN_PERSONAL
            ? $this->personalListenCircle($standingAt)
            : $this->circle($standingAt);
        if (! $circle->contains(fn (Span $member) => $member->id === $person->id)) {
            return $this->listenCache[$key] = collect();
        }

        $echoes = $this->listenAmong(
            $viewer,
            $standingAt,
            $date,
            $circle,
            $this->cachedEventsFor($standingAt, $circle),
            $person,
            $listen === self::LISTEN_PERSONAL
        );

        if ($person->id === $standingAt->id && $listen === self::LISTEN_CURRENT) {
            $echoes = $echoes->concat($this->culturalEchoes($viewer, $standingAt, $date));
        }

        return $this->listenCache[$key] = $echoes
            ->unique(fn (array $echo) => $this->identityKey($echo))
            ->values();
    }

    /**
     * Keep up to five ranked echoes for the person this slice is listening to.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array<string, mixed>>
     */
    private function focusSliceEchoes(Collection $echoes, Carbon $date, Span $standingAt, Span $person): Collection
    {
        if ($person->id !== $standingAt->id) {
            return $echoes
                ->sortBy(fn (array $echo) => $this->echoSortKey($echo, $date, $standingAt))
                ->take(self::PERSON_ECHO_LIMIT)
                ->values();
        }

        $kept = collect();
        $counts = [];
        foreach ($echoes->sortBy(fn (array $echo) => $this->echoSortKey($echo, $date, $standingAt)) as $echo) {
            $ids = collect([$echo['now']->id, $echo['then']->id])
                ->reject(fn (string $id) => $id === $standingAt->id)
                ->unique()
                ->values();
            if ($ids->isEmpty()) {
                continue;
            }
            if (! $ids->contains(fn (string $id) => ($counts[$id] ?? 0) < self::PERSON_ECHO_LIMIT)) {
                continue;
            }
            $kept->push($echo);
            foreach ($ids as $id) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $kept->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return array<string, mixed>|null
     */
    public function heroFromEchoes(Collection $echoes, Carbon $date, Span $standingAt): ?array
    {
        $now = $this->presentGroup($echoes, 'now', $date, $standingAt);
        $hero = $now->first();
        if (! $hero) {
            $hero = $echoes
                ->filter(fn (array $echo) => $echo['echo_date']->gte($date->copy()->startOfDay()))
                ->sortBy(fn (array $echo) => sprintf(
                    '%d-%010d',
                    $echo['involves_standing_at'] ? 0 : 1,
                    $echo['echo_date']->timestamp
                ))
                ->first();
        }

        return $hero;
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    public function echoSortKey(array $echo, Carbon $date, Span $standingAt): string
    {
        if (($echo['group'] ?? '') === 'now') {
            return '0-'.sprintf(
                '%d-%03d-%d-%010d',
                $this->echoPriority($echo, $standingAt),
                999 - $this->echoWeight($echo, $standingAt),
                $echo['involves_standing_at'] ? 0 : 1,
                abs($echo['echo_date']->diffInDays($date))
            );
        }

        return sprintf(
            '%d-%03d-%d-%010d',
            $echo['involves_standing_at'] ? 0 : 1,
            999 - $this->echoWeight($echo, $standingAt),
            ($echo['group'] ?? '') === 'coming_up' ? 0 : 1,
            abs($echo['echo_date']->diffInDays($date))
        );
    }

    /**
     * @return array{
     *     hero: ?array<string, mixed>,
     *     now: Collection<int, array<string, mixed>>,
     *     coming_up: Collection<int, array<string, mixed>>,
     *     just_gone: Collection<int, array<string, mixed>>,
     *     later: Collection<int, array<string, mixed>>,
     *     earlier: Collection<int, array<string, mixed>>,
     *     by_person: Collection<int, array<string, mixed>>,
     *     by_family: Collection<int, array<string, mixed>>,
     *     concurrent: Collection<int, array<string, mixed>>,
     *     questions: Collection<int, array<string, mixed>>
     * }
     */
    public function page(?User $viewer, Span $standingAt, Carbon $date, string $listen = self::LISTEN_FAMILY): array
    {
        $listen = $this->normaliseListen($listen);
        $echoes = $this->rememberMany(
            $this->rawListen($viewer, $standingAt, $date, $listen)
        );
        if ($listen === self::LISTEN_PUBLIC) {
            $echoes = $this->focusPublicEchoes($echoes, $date, $standingAt);
        }
        $now = $this->presentGroup($echoes, 'now', $date, $standingAt);
        $comingUp = $this->presentGroup($echoes, 'coming_up', $date, $standingAt);
        $justGone = $this->presentGroup($echoes, 'just_gone', $date, $standingAt);
        $byFamily = $this->groupByFamily($echoes, $standingAt);
        $familyFurther = $byFamily
            ->flatMap(fn (array $group) => $group['items'])
            ->unique(fn (array $echo) => $echo['identity_key'] ?? $this->identityKey($echo))
            ->filter(fn (array $echo) => in_array($echo['group'], ['later', 'earlier'], true))
            ->values();
        $further = in_array($listen, [self::LISTEN_FAMILY, self::LISTEN_PERSONAL, self::LISTEN_PUBLIC], true)
            ? $echoes->filter(fn (array $echo) => in_array($echo['group'], ['later', 'earlier'], true))->values()
            : $familyFurther;
        $displayed = $now->concat($comingUp)->concat($justGone)->concat($further)
            ->unique(fn (array $echo) => $echo['identity_key'] ?? $this->identityKey($echo))
            ->values();
        $byFamily = $this->appendUngroupedDisplayedEchoes($byFamily, $displayed);
        $byPerson = $this->groupByPerson($displayed, $date, $standingAt);
        $later = $further
            ->where('group', 'later')
            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
            ->values();
        $earlier = $further
            ->where('group', 'earlier')
            ->sortByDesc(fn (array $echo) => $echo['echo_date']->timestamp)
            ->values();

        $hero = $now->first();
        if (! $hero) {
            $hero = $echoes
                ->filter(fn (array $echo) => $echo['echo_date']->gte($date->copy()->startOfDay()))
                ->sortBy(fn (array $echo) => sprintf(
                    '%d-%010d',
                    $echo['involves_standing_at'] ? 0 : 1,
                    $echo['echo_date']->timestamp
                ))
                ->first();
        }

        $concurrent = collect();
        if ($hero) {
            $concurrent = $this->concurrentEvents($viewer, $hero);
            $hero = $this->decorateEcho($hero, $viewer, $date);
        }

        return [
            'hero' => $hero,
            'now' => $this->decorateEchoes($now, $viewer, $date),
            'coming_up' => $this->decorateEchoes($comingUp, $viewer, $date),
            'just_gone' => $this->decorateEchoes($justGone, $viewer, $date),
            'later' => $this->decorateEchoes($later, $viewer, $date),
            'earlier' => $this->decorateEchoes($earlier, $viewer, $date),
            'by_person' => $this->decorateEchoGroups($byPerson, $viewer, $date),
            'by_family' => $this->decorateEchoGroups($byFamily, $viewer, $date),
            'concurrent' => $concurrent,
            'questions' => $this->questions($viewer, $standingAt, self::QUESTION_LIMIT, $listen),
        ];
    }

    /**
     * Exact-day echoes whose echo date is $date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function onDate(User $viewer, Span $standingAt, Carbon $date): Collection
    {
        return $this->displayedEchoes($viewer, $standingAt, $date)
            ->filter(fn (array $echo) => $this->echoFallsOnDate($echo, $date))
            ->sortBy(fn (array $echo) => $this->echoSortKey($echo, $date, $standingAt))
            ->values();
    }

    /**
     * Echoes that belong to $month, phrased as on the echoes page.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function inMonth(User $viewer, Span $standingAt, Carbon $month): Collection
    {
        $start = $month->copy()->startOfMonth()->startOfDay();

        return $this->displayedEchoes($viewer, $standingAt, $start)
            ->filter(fn (array $echo) => $this->echoFallsInMonth($echo, $start))
            ->map(fn (array $echo) => $this->redecorateEcho($echo, $viewer, $echo['echo_date']->copy()->startOfDay()))
            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function displayedEchoes(User $viewer, Span $standingAt, Carbon $date): Collection
    {
        $page = $this->page($viewer, $standingAt, $date, self::LISTEN_CURRENT);

        return collect()
            ->concat($page['now'])
            ->concat($page['coming_up'])
            ->concat($page['just_gone'])
            ->concat($page['later'])
            ->concat($page['earlier'])
            ->unique(fn (array $echo) => $echo['identity_key'] ?? $this->identityKey($echo));
    }

    /**
     * @param  array<string, mixed>  $echo
     * @return array<string, mixed>
     */
    private function redecorateEcho(array $echo, User $viewer, Carbon $date): array
    {
        unset(
            $echo['sentence_parts'],
            $echo['sentence'],
            $echo['list_sentence_parts'],
            $echo['list_sentence'],
            $echo['echo_date_label']
        );

        return $this->decorateEcho($echo, $viewer, $date);
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function echoFallsOnDate(array $echo, Carbon $date): bool
    {
        if (! empty($echo['approximate'])) {
            return false;
        }

        if (! $echo['echo_min']->equalTo($echo['echo_max'])) {
            return false;
        }

        return $echo['echo_min']->toDateString() === $date->toDateString();
    }

    /**
     * Exact-day echoes in the month, plus month-level echoes labelled with that month.
     *
     * @param  array<string, mixed>  $echo
     */
    private function echoFallsInMonth(array $echo, Carbon $month): bool
    {
        if (! empty($echo['approximate'])) {
            return false;
        }

        $exactDay = $echo['echo_min']->equalTo($echo['echo_max']);
        if ($exactDay) {
            return $echo['echo_min']->format('Y-m') === $month->format('Y-m');
        }

        if ($echo['echo_min']->diffInDays($echo['echo_max']) > 31) {
            return false;
        }

        return $echo['echo_min']->format('Y-m') === $month->format('Y-m');
    }

    /**
     * @return array{
     *     hero: ?array<string, mixed>,
     *     now: Collection<int, array<string, mixed>>,
     *     coming_up: Collection<int, array<string, mixed>>,
     *     just_gone: Collection<int, array<string, mixed>>,
     *     concurrent: Collection<int, array<string, mixed>>,
     *     questions: Collection<int, array<string, mixed>>
     * }
     */
    public function spanPage(?User $viewer, Span $standingAt, Carbon $date): array
    {
        if (! $viewer?->personalSpan) {
            return [
                'hero' => null,
                'now' => collect(),
                'coming_up' => collect(),
                'just_gone' => collect(),
                'later' => collect(),
                'earlier' => collect(),
                'sections' => collect(),
                'concurrent' => collect(),
                'questions' => collect(),
            ];
        }

        $echoes = $this->rememberMany(
            $this->rawListenForSpan($viewer, $standingAt, $date)
                ->concat($this->culturalEchoes($viewer, $standingAt, $date))
        );
        $now = $this->presentGroup($echoes, 'now', $date, $standingAt);
        $comingUp = $this->presentGroup($echoes, 'coming_up', $date, $standingAt);
        $justGone = $this->presentGroup($echoes, 'just_gone', $date, $standingAt);
        $later = $this->presentGroup($echoes, 'later', $date, $standingAt);
        $earlier = $this->presentGroup($echoes, 'earlier', $date, $standingAt);

        $hero = $now->first();
        if (! $hero) {
            $hero = $echoes
                ->filter(fn (array $echo) => $echo['echo_date']->gte($date->copy()->startOfDay()))
                ->sortBy(fn (array $echo) => sprintf(
                    '%d-%010d',
                    $echo['involves_standing_at'] ? 0 : 1,
                    $echo['echo_date']->timestamp
                ))
                ->first();
        }
        if (! $hero) {
            $hero = $echoes
                ->sortBy(fn (array $echo) => abs($echo['echo_date']->diffInDays($date)))
                ->first();
        }
        $hero = $this->preferNotableHero($hero, $echoes, $now, $date, $standingAt);

        $concurrent = collect();
        if ($hero) {
            $concurrent = $this->concurrentEvents($viewer, $hero);
            $hero = $this->decorateEcho($hero, $viewer, $date);
        }

        $nowEchoes = $this->decorateEchoes($now, $viewer, $date);
        $comingUpEchoes = $this->decorateEchoes($comingUp, $viewer, $date);
        $justGoneEchoes = $this->decorateEchoes($justGone, $viewer, $date);
        $laterEchoes = $this->decorateEchoes($later, $viewer, $date);
        $earlierEchoes = $this->decorateEchoes($earlier, $viewer, $date);
        $listed = collect();
        if ($hero) {
            $listed->push($hero);
        }
        $listed = $listed
            ->concat($nowEchoes)
            ->concat($comingUpEchoes)
            ->concat($justGoneEchoes)
            ->concat($laterEchoes)
            ->concat($earlierEchoes)
            ->unique(fn (array $echo) => $echo['identity_key'] ?? $this->identityKey($echo))
            ->values();

        return [
            'hero' => $hero,
            'now' => $nowEchoes,
            'coming_up' => $comingUpEchoes,
            'just_gone' => $justGoneEchoes,
            'later' => $laterEchoes,
            'earlier' => $earlierEchoes,
            'sections' => $this->spanEchoSections($listed, $date),
            'concurrent' => $concurrent,
            'questions' => $this->spanQuestions($viewer, $standingAt),
        ];
    }

    /**
     * Span Echoes page: past and future, then a card for each moment type.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array{title: string, cards: Collection<int, array{title: string, items: Collection<int, array<string, mixed>>}>}>
     */
    public function spanEchoSections(Collection $echoes, Carbon $date): Collection
    {
        $day = $date->copy()->startOfDay();
        $past = $echoes
            ->filter(fn (array $echo) => $echo['echo_date']->copy()->startOfDay()->lt($day))
            ->values();
        $future = $echoes
            ->filter(fn (array $echo) => $echo['echo_date']->copy()->startOfDay()->gte($day))
            ->values();

        return collect([
            ['title' => 'Past', 'cards' => $this->spanEchoTypeCards($past)],
            ['title' => 'Future', 'cards' => $this->spanEchoTypeCards($future)],
        ])->filter(fn (array $section) => $section['cards']->isNotEmpty())->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array{title: string, items: Collection<int, array<string, mixed>>}>
     */
    private function spanEchoTypeCards(Collection $echoes): Collection
    {
        $order = [
            'family' => 'Births',
            'residence' => 'Places',
            'education' => 'Education',
            'employment' => 'Work',
            'has_role' => 'Roles',
            'membership' => 'Memberships',
            'relationship' => 'Relationships',
            'travel' => 'Travel',
            'created' => 'Works',
            'band_created' => 'Works',
            'features' => 'Appearances',
            'ownership' => 'Belongings',
            'participation' => 'Taking part',
            'death' => 'Deaths',
        ];

        return $echoes
            ->groupBy(fn (array $echo) => $order[$echo['relation'] ?? ''] ?? 'Other')
            ->map(fn (Collection $items, string $title) => [
                'title' => $title,
                'items' => $items->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)->values(),
            ])
            ->sortBy(function (array $card) use ($order) {
                $position = array_search($card['title'], array_values(array_unique($order)), true);

                return $position === false ? 99 : $position;
            })
            ->values();
    }

    /**
     * Recompute one stored echo for this viewer and date.
     *
     * @return array<string, mixed>|null
     */
    public function hear(?User $viewer, StoredEcho $stored, Carbon $date): ?array
    {
        $now = $stored->nowSpan;
        $then = $stored->thenSpan;
        if (! $now || ! $then) {
            return null;
        }

        $this->moments->ensurePeople(collect([$now, $then]));

        $echo = $this->listenAmong($viewer, $now, $date, collect([$now, $then]))
            ->first(fn (array $item) => $this->identityKey($item) === $stored->identity_key);

        if (! $echo && $viewer?->personalSpan) {
            $you = $viewer->personalSpan;
            $echo = $this->listenAmong(
                $viewer,
                $you,
                $date,
                $this->personalListenCircle($you),
                null,
                null,
                true
            )->first(fn (array $item) => $this->identityKey($item) === $stored->identity_key);
        }

        if (! $echo && $viewer?->personalSpan) {
            $echo = $this->publicEchoes($viewer, $viewer->personalSpan, $date)
                ->first(fn (array $item) => $this->identityKey($item) === $stored->identity_key);
        }

        if (! $echo && $viewer?->personalSpan) {
            $echo = $this->culturalEchoes($viewer, $viewer->personalSpan, $date)
                ->first(fn (array $item) => $this->identityKey($item) === $stored->identity_key);
        }

        if (! $echo) {
            return null;
        }

        $echo = $this->decorateEcho($echo, $viewer, $date);
        $echo['short_id'] = $stored->short_id;

        return $echo;
    }

    /**
     * Give each echo a stable short id, creating the stored row if needed.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array<string, mixed>>
     */
    public function rememberMany(Collection $echoes): Collection
    {
        if ($echoes->isEmpty()) {
            return $echoes;
        }

        $keyed = $echoes->map(function (array $echo) {
            $echo['identity_key'] = $this->identityKey($echo);

            return $echo;
        });

        $existing = StoredEcho::query()
            ->whereIn('identity_key', $keyed->pluck('identity_key')->unique()->all())
            ->get()
            ->keyBy('identity_key');

        $missing = $keyed
            ->unique('identity_key')
            ->reject(fn (array $echo) => $existing->has($echo['identity_key']));

        if ($missing->isNotEmpty()) {
            $this->insertMissing($missing);
            $existing = StoredEcho::query()
                ->whereIn('identity_key', $keyed->pluck('identity_key')->unique()->all())
                ->get()
                ->keyBy('identity_key');
        }

        return $keyed->map(function (array $echo) use ($existing) {
            $stored = $existing->get($echo['identity_key']);
            $echo['short_id'] = $stored?->short_id;

            return $echo;
        });
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    public function identityKey(array $echo): string
    {
        return implode('|', [
            $echo['now']->id,
            $echo['then']->id,
            $echo['relation'],
            $echo['edge'],
            $echo['event_span']?->id ?? '',
            $echo['via_span']?->id ?? '',
            $echo['connection_id'] ?? '',
        ]);
    }

    /**
     * @return Collection<int, Span>
     */
    public function circle(Span $standingAt): Collection
    {
        if ($standingAt->type_id !== 'person') {
            return $this->connectedPeople($standingAt);
        }

        return $this->familyCircle($standingAt);
    }

    /**
     * The same people as the family card, plus relationship partners.
     *
     * @return Collection<int, Span>
     */
    public function familyCircle(Span $standingAt): Collection
    {
        if (isset($this->familyCircleCache[$standingAt->id])) {
            return $this->familyCircleCache[$standingAt->id];
        }

        $people = collect([$standingAt]);
        $people = $people->merge($standingAt->ancestors(3)->pluck('span'));
        $people = $people->merge($standingAt->descendants(3)->pluck('span'));
        $people = $people->merge($standingAt->siblings());
        $people = $people->merge($standingAt->stepParents());
        $people = $people->merge($standingAt->unclesAndAunts());
        $people = $people->merge($standingAt->cousins());
        $people = $people->merge($standingAt->nephewsAndNieces());
        $people = $people->merge($standingAt->extraNephewsAndNieces());
        $people = $people->merge($standingAt->inLawsAndOutLaws());
        $people = $people->merge($standingAt->extraInLawsAndOutLaws());
        $people = $people->merge($standingAt->childrenInLawsAndOutLaws());
        $people = $people->merge($standingAt->grandchildrenInLawsAndOutLaws());
        $people = $people->merge($this->otherParentsOfChildren($standingAt));
        $people = $people->merge($this->relationshipPartners($standingAt));

        return $this->familyCircleCache[$standingAt->id] = $people
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
            ->unique('id')
            ->values();
    }

    /**
     * You, plus friends and band members who are not already in the family circle.
     *
     * @return Collection<int, Span>
     */
    public function personalListenCircle(Span $standingAt): Collection
    {
        return collect([$standingAt])
            ->merge($this->personalCircle($standingAt))
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
            ->unique('id')
            ->values();
    }

    /**
     * Friends and band members, excluding family and relationships.
     *
     * @return Collection<int, Span>
     */
    public function personalCircle(Span $standingAt): Collection
    {
        if (isset($this->personalCircleCache[$standingAt->id])) {
            return $this->personalCircleCache[$standingAt->id];
        }

        $familyIds = $this->familyCircle($standingAt)->pluck('id');
        $people = collect()
            ->merge($this->friendsOf($standingAt))
            ->merge($this->bandMembersOf($standingAt));

        return $this->personalCircleCache[$standingAt->id] = $people
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
            ->reject(fn (Span $span) => $familyIds->contains($span->id) || $span->id === $standingAt->id)
            ->unique('id')
            ->values();
    }

    /**
     * Family-page relationship groups, in the same order as the family card.
     *
     * @return Collection<string, Collection<int, Span>>
     */
    public function familyRelationshipGroups(Span $standingAt): Collection
    {
        if (isset($this->familyRelationshipCache[$standingAt->id])) {
            return $this->familyRelationshipCache[$standingAt->id];
        }

        $ancestors = $standingAt->ancestors(3);
        $descendants = $standingAt->descendants(3);

        $groups = collect([
            'Great-Grandparents' => $ancestors->where('generation', 3)->pluck('span'),
            'Grandparents' => $ancestors->where('generation', 2)->pluck('span'),
            'Parents' => $ancestors->where('generation', 1)->pluck('span'),
            'Step-parents' => $standingAt->stepParents(),
            'Uncles & Aunts' => $standingAt->unclesAndAunts(),
            'Partners & Children' => $this->relationshipPartners($standingAt)
                ->merge($this->otherParentsOfChildren($standingAt))
                ->merge($descendants->where('generation', 1)->pluck('span')),
            'Siblings' => $standingAt->siblings(),
            'In-laws & out-laws' => $standingAt->inLawsAndOutLaws(),
            'Extra In-laws & out-laws' => $standingAt->extraInLawsAndOutLaws(),
            'Cousins' => $standingAt->cousins(),
            'Nephews & Nieces' => $standingAt->nephewsAndNieces(),
            'Extra Nephews & Nieces' => $standingAt->extraNephewsAndNieces(),
            'Children-in/out-law' => $standingAt->childrenInLawsAndOutLaws(),
            'Grandchildren' => $descendants->where('generation', 2)->pluck('span'),
            'Grandchildren-in/out-law' => $standingAt->grandchildrenInLawsAndOutLaws(),
            'Great-Grandchildren' => $descendants->where('generation', 3)->pluck('span'),
        ])
            ->map(fn (Collection $members) => $members
                ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
                ->unique('id')
                ->values())
            ->filter(fn (Collection $members) => $members->isNotEmpty());

        return $this->familyRelationshipCache[$standingAt->id] = $groups;
    }

    /**
     * @param  array<string, mixed>  $hero
     * @return Collection<int, array<string, mixed>>
     */
    public function concurrentEvents(?User $viewer, array $hero): Collection
    {
        if (($hero['then']->type_id ?? null) !== 'person') {
            return collect();
        }

        $from = $hero['event_min']->toDateString();
        $to = $hero['event_max']->toDateString();

        $connections = Connection::query()
            ->where('parent_id', $hero['then']->id)
            ->whereIn('type_id', self::CONCURRENT_TYPES)
            ->with(['connectionSpan', 'child', 'parent', 'type'])
            ->get();

        $ids = $connections->flatMap(function (Connection $connection) {
            return array_filter([
                $connection->connection_span_id,
                $connection->child_id,
            ]);
        })->unique()->values();

        $viewable = Span::viewableBy($viewer)->whereIn('id', $ids)->pluck('id')->all();
        $viewable = array_flip($viewable);

        return $connections
            ->filter(function (Connection $connection) use ($hero, $from, $to, $viewable) {
                if ($connection->id === $hero['connection_id']) {
                    return false;
                }

                $span = $connection->connectionSpan;
                if (! $span || ! isset($viewable[$span->id]) || ! isset($viewable[$connection->child_id])) {
                    return false;
                }

                $startMin = $this->boundDate($span->start_min);
                $endMax = $this->boundDate($span->end_max, true) ?? Carbon::parse('9999-12-31');

                return $startMin && $startMin->lte(Carbon::parse($to)) && $endMax->gte(Carbon::parse($from));
            })
            ->map(function (Connection $connection) use ($from, $to) {
                $span = $connection->connectionSpan;
                $startMax = $this->boundDate($span->start_max);
                $endMin = $this->boundDate($span->end_min, true);
                $definitely = $startMax
                    && $startMax->lte(Carbon::parse($from))
                    && ($endMin === null || $endMin->gte(Carbon::parse($to)));

                return [
                    'connection' => $connection,
                    'span' => $connection->child,
                    'url' => $this->connectionUrl($connection),
                    'answer' => $definitely ? 'definitely' : 'possibly',
                    'label' => $this->concurrentLabel($connection),
                ];
            })
            ->values();
    }

    /**
     * Missing or year-only start dates that would unlock or sharpen echoes around $standingAt.
     *
     * @return Collection<int, array{question: string, span: Span, edge: string, can_answer: bool, start_year: ?int, start_month: ?int, start_day: ?int}>
     */
    public function questions(?User $viewer, Span $standingAt, int $limit = self::QUESTION_LIMIT, ?string $listen = null): Collection
    {
        $candidates = collect();
        $seen = [];
        $you = $viewer?->personalSpan;
        $aboutViewer = $this->questionsAreAboutViewer($you, $standingAt);
        $listen = $listen !== null ? $this->normaliseListen($listen) : null;
        $people = $listen !== null && $aboutViewer
            ? $this->questionPeopleForListen($viewer, $standingAt, $listen)
            : $this->questionPeople($viewer, $standingAt);

        $this->pushStandingQuestion($candidates, $seen, $viewer, $standingAt);
        if ($aboutViewer) {
            $this->pushBirthDayQuestion($candidates, $seen, $viewer, $you);
        }

        if ($you && $standingAt->type_id !== 'person' && $standingAt->type_id !== 'connection') {
            $this->pushViewerConnectionQuestions($candidates, $seen, $viewer, $you, $standingAt);
        }

        foreach ($people as $person) {
            $this->pushQuestion(
                $candidates,
                $seen,
                $person,
                $this->isViewer($viewer, $person)
                    ? 'When were you born?'
                    : 'When was '.$person->name.' born?',
                $this->questionRank($viewer, $standingAt, $person, 'birth'),
                [$person]
            );
        }

        $personIds = $people->pluck('id')->filter()->unique()->values();
        if ($personIds->isNotEmpty()) {
            $connections = Connection::query()
                ->where(function ($query) use ($personIds) {
                    $query->whereIn('parent_id', $personIds)
                        ->orWhereIn('child_id', $personIds);
                })
                ->whereIn('type_id', array_merge(self::CONNECTION_EVENT_TYPES, [
                    'relationship',
                    'created',
                    'features',
                ]))
                ->with(['connectionSpan', 'parent', 'child'])
                ->get();

            foreach ($connections as $connection) {
                $this->pushConnectionQuestion($candidates, $seen, $viewer, $standingAt, $connection, $personIds);
            }
        }

        $viewableIds = $this->viewableQuestionSpanIds($viewer, $candidates);

        $dateQuestions = $candidates
            ->filter(fn (array $question) => $this->questionSpansAreViewable($question, $viewableIds))
            ->sortBy('rank')
            ->values()
            ->take($limit)
            ->map(function (array $question) use ($viewer) {
                $span = $question['span'];
                $needsDay = $span->start_year && $span->start_month && ! $span->start_day;

                return [
                    'key' => $span->id.'|'.$question['question'],
                    'kind' => 'date',
                    'question' => $question['question'],
                    'span' => $span,
                    'edge' => 'start',
                    'can_answer' => $viewer !== null && $viewer->can('update', $span) && ($this->needsStartAnswer($span) || $needsDay),
                    'start_year' => $span->start_year,
                    'start_month' => $span->start_month,
                    'start_day' => $span->start_day,
                    'save_url' => url('/api/spans/'.$span->id.'/start-date'),
                ];
            })
            ->values();

        if (! $aboutViewer) {
            return $dateQuestions;
        }

        return $dateQuestions
            ->concat($this->placeQuestions($viewer, $standingAt, $listen ?? self::LISTEN_FAMILY))
            ->values();
    }

    /**
     * @return Collection<int, array{question: string, span: Span, edge: string, can_answer: bool, start_year: ?int, start_month: ?int, start_day: ?int}>
     */
    public function spanQuestions(User $viewer, Span $standingAt): Collection
    {
        if (! $viewer->personalSpan) {
            return collect();
        }

        return $this->questions($viewer, $standingAt);
    }

    /**
     * @return Collection<int, Span>
     */
    private function questionPeople(?User $viewer, Span $standingAt): Collection
    {
        $people = $this->circle($standingAt);
        $you = $viewer?->personalSpan;
        $aboutViewer = $this->questionsAreAboutViewer($you, $standingAt);

        if ($standingAt->type_id === 'person') {
            $people = $people->prepend($standingAt);
        }

        if ($aboutViewer && $you) {
            $people = $people->prepend($you);
        }

        return $people
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
            ->filter(fn (Span $span) => $this->viewerCanViewSpan($viewer, $span))
            ->reject(fn (Span $span) => ! $aboutViewer && $you && $span->id === $you->id)
            ->unique('id')
            ->values();
    }

    /**
     * People whose missing dates belong on this Echoes listen.
     *
     * @return Collection<int, Span>
     */
    private function questionPeopleForListen(?User $viewer, Span $standingAt, string $listen): Collection
    {
        $listen = $this->normaliseListen($listen);
        $you = $viewer?->personalSpan;
        $people = match ($listen) {
            self::LISTEN_PERSONAL => $this->personalListenCircle($standingAt),
            self::LISTEN_PUBLIC => $this->publicQuestionPeople($standingAt),
            default => $this->familyCircle($standingAt),
        };

        if ($you) {
            $people = $people->prepend($you);
        }

        return $people
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
            ->filter(fn (Span $span) => $this->viewerCanViewSpan($viewer, $span))
            ->unique('id')
            ->values();
    }

    /**
     * Collected public people, excluding Family and Personal, plus the viewer.
     *
     * @return Collection<int, Span>
     */
    private function publicQuestionPeople(Span $standingAt): Collection
    {
        $excludedIds = $this->familyCircle($standingAt)->pluck('id')
            ->merge($this->personalCircle($standingAt)->pluck('id'))
            ->push($standingAt->id)
            ->unique();

        return $this->echoCollection->people()
            ->filter(fn (Span $span) => $span->access_level === 'public')
            ->reject(fn (Span $span) => $excludedIds->contains($span->id))
            ->values();
    }

    private function questionsAreAboutViewer(?Span $you, Span $standingAt): bool
    {
        return $you !== null && $standingAt->id === $you->id;
    }

    /**
     * @param  Collection<int, array{question: string, span: Span, rank: int}>  $candidates
     * @param  array<string, true>  $seen
     */
    private function pushStandingQuestion(Collection $candidates, array &$seen, ?User $viewer, Span $standingAt): void
    {
        if (! $this->needsStartAnswer($standingAt)) {
            return;
        }

        if ($standingAt->type_id === 'person') {
            $this->pushQuestion(
                $candidates,
                $seen,
                $standingAt,
                $this->isViewer($viewer, $standingAt)
                    ? 'When were you born?'
                    : 'When was '.$standingAt->name.' born?',
                0,
                [$standingAt]
            );

            return;
        }

        if ($standingAt->type_id === 'connection') {
            $connection = Connection::query()
                ->where('connection_span_id', $standingAt->id)
                ->with(['parent', 'child'])
                ->first();
            $this->pushQuestion(
                $candidates,
                $seen,
                $standingAt,
                'When did this begin?',
                0,
                array_filter([$standingAt, $connection?->parent, $connection?->child])
            );

            return;
        }

        if ($this->isEchoWork($standingAt) || $standingAt->type_id === 'event') {
            $this->pushQuestion(
                $candidates,
                $seen,
                $standingAt,
                $standingAt->type_id === 'event'
                    ? 'When did '.$standingAt->name.' begin?'
                    : 'When did '.$standingAt->name.' come out?',
                0,
                [$standingAt]
            );
        }
    }

    /**
     * @param  Collection<int, array{question: string, span: Span, rank: int}>  $candidates
     * @param  array<string, true>  $seen
     */
    private function pushViewerConnectionQuestions(
        Collection $candidates,
        array &$seen,
        ?User $viewer,
        Span $you,
        Span $standingAt
    ): void {
        $connections = Connection::query()
            ->where('parent_id', $you->id)
            ->where('child_id', $standingAt->id)
            ->whereIn('type_id', self::CONNECTION_EVENT_TYPES)
            ->with(['connectionSpan', 'child'])
            ->get();

        foreach ($connections as $connection) {
            if (! $connection->connectionSpan || ! $this->needsStartAnswer($connection->connectionSpan)) {
                continue;
            }
            if ($this->datedStayAlreadyCoversEcholocation(app(EcholocationService::class), $you, $connection->connectionSpan)) {
                continue;
            }

            $question = $standingAt->type_id === 'place'
                ? 'When did you come to '.$standingAt->name.'?'
                : $this->connectionStartQuestion($viewer, $you, $connection);

            if (! $question) {
                continue;
            }

            $this->pushQuestion(
                $candidates,
                $seen,
                $connection->connectionSpan,
                $question,
                1,
                [$connection->connectionSpan, $you, $standingAt]
            );
        }
    }

    /**
     * @param  Collection<int, array{question: string, span: Span, rank: int}>  $candidates
     * @param  array<string, true>  $seen
     * @param  Collection<int, string>  $personIds
     */
    private function pushConnectionQuestion(
        Collection $candidates,
        array &$seen,
        ?User $viewer,
        Span $standingAt,
        Connection $connection,
        Collection $personIds
    ): void {
        if (! $this->connectionEndsAreViewable($viewer, $connection)) {
            return;
        }

        if (in_array($connection->type_id, self::CONNECTION_EVENT_TYPES, true)) {
            if (! $personIds->contains($connection->parent_id) || ! $connection->connectionSpan || ! $this->needsStartAnswer($connection->connectionSpan)) {
                return;
            }
            if (! $connection->parent || ! $connection->child) {
                return;
            }
            if ($connection->type_id === 'residence'
                && $this->isViewer($viewer, $connection->parent)
                && $this->datedStayAlreadyCoversEcholocation(app(EcholocationService::class), $connection->parent, $connection->connectionSpan)) {
                return;
            }

            $question = $this->connectionStartQuestion($viewer, $connection->parent, $connection);
            if (! $question) {
                return;
            }

            $this->pushQuestion(
                $candidates,
                $seen,
                $connection->connectionSpan,
                $question,
                $this->questionRank($viewer, $standingAt, $connection->connectionSpan, 'connection', $connection->parent),
                [$connection->connectionSpan, $connection->parent, $connection->child]
            );

            return;
        }

        if ($connection->type_id === 'relationship') {
            if (! $connection->connectionSpan || ! $this->needsStartAnswer($connection->connectionSpan)) {
                return;
            }
            if (! $personIds->contains($connection->parent_id) && ! $personIds->contains($connection->child_id)) {
                return;
            }

            $person = $personIds->contains($connection->parent_id) ? $connection->parent : $connection->child;
            $other = $person && $person->id === $connection->parent_id ? $connection->child : $connection->parent;
            if (! $person || ! $other) {
                return;
            }

            $question = $this->isViewer($viewer, $person)
                ? 'When did your relationship with '.$other->name.' begin?'
                : 'When did '.$person->name.'\'s relationship with '.$other->name.' begin?';

            $this->pushQuestion(
                $candidates,
                $seen,
                $connection->connectionSpan,
                $question,
                $this->questionRank($viewer, $standingAt, $connection->connectionSpan, 'connection', $person),
                [$connection->connectionSpan, $person, $other]
            );

            return;
        }

        if ($connection->type_id === 'created' && $personIds->contains($connection->parent_id) && $connection->child) {
            if (! $this->isEchoWork($connection->child) || ! $this->needsStartAnswer($connection->child)) {
                return;
            }

            $this->pushQuestion(
                $candidates,
                $seen,
                $connection->child,
                'When did '.$connection->child->name.' come out?',
                $this->questionRank($viewer, $standingAt, $connection->child, 'work', $connection->parent),
                [$connection->child, $connection->parent]
            );

            return;
        }

        if ($connection->type_id === 'features' && $personIds->contains($connection->child_id) && $connection->parent) {
            $work = $connection->parent;
            $subtype = $work->metadata['subtype'] ?? null;
            if ($work->type_id !== 'thing' || ! in_array($subtype, self::APPEARANCE_SUBTYPES, true) || ! $this->needsStartAnswer($work)) {
                return;
            }

            $this->pushQuestion(
                $candidates,
                $seen,
                $work,
                'When did '.$work->name.' come out?',
                $this->questionRank($viewer, $standingAt, $work, 'work', $connection->child),
                [$work, $connection->child]
            );
        }
    }

    private function connectionStartQuestion(?User $viewer, Span $person, Connection $connection): ?string
    {
        $other = $connection->child;
        if (! $other) {
            return null;
        }

        $you = $this->isViewer($viewer, $person);
        $who = $you ? 'you' : $person->name;

        return match ($connection->type_id) {
            'residence' => $you
                ? 'When did you move to '.$other->name.'?'
                : 'When did '.$person->name.' move to '.$other->name.'?',
            'employment', 'education' => 'When did '.$who.' start at '.$other->name.'?',
            'membership' => 'When did '.$who.' join '.$other->name.'?',
            'participation' => 'When did '.$who.' take part in '.$other->name.'?',
            'ownership' => 'When did '.$who.' get '.$other->name.'?',
            'has_role' => 'When did '.$who.' start as '.$other->name.'?',
            'travel' => $you
                ? 'When did you travel to '.$other->name.'?'
                : 'When did '.$person->name.' travel to '.$other->name.'?',
            default => 'When did this begin?',
        };
    }

    private function questionRank(
        ?User $viewer,
        Span $standingAt,
        Span $target,
        string $kind,
        ?Span $person = null
    ): int {
        if ($target->id === $standingAt->id) {
            return 0;
        }

        if ($person && $this->isViewer($viewer, $person)) {
            return 1;
        }

        if ($kind === 'birth' && $this->isViewer($viewer, $target)) {
            return 1;
        }

        if ($kind === 'birth') {
            return 2;
        }

        if ($kind === 'connection') {
            return 3;
        }

        return 4;
    }

    /**
     * @param  Collection<int, array{question: string, span: Span, rank: int}>  $candidates
     * @param  array<string, true>  $seen
     */
    private function pushQuestion(
        Collection $candidates,
        array &$seen,
        Span $target,
        string $question,
        int $rank,
        array $related = []
    ): void {
        if (isset($seen[$target->id]) || ! $this->needsStartAnswer($target)) {
            return;
        }

        if ($target->start_year && ! $target->start_month) {
            $question = $this->precisionQuestion($question, (int) $target->start_year);
            $rank += 10;
        }

        $relatedIds = collect($related)
            ->filter(fn ($span) => $span instanceof Span)
            ->pluck('id')
            ->push($target->id)
            ->unique()
            ->values()
            ->all();

        $seen[$target->id] = true;
        $candidates->push([
            'question' => $question,
            'span' => $target,
            'rank' => $rank,
            'related_ids' => $relatedIds,
        ]);
    }

    private function needsStartAnswer(Span $span): bool
    {
        return ! $span->start_year || ! $span->start_month;
    }

    private function precisionQuestion(string $question, int $year): string
    {
        if (str_starts_with($question, 'When ')) {
            return 'When in '.$year.' '.substr($question, 5);
        }

        return $question;
    }

    /**
     * @param  Collection<int, array{question: string, span: Span, rank: int}>  $candidates
     * @return array<string, true>
     */
    private function viewableQuestionSpanIds(?User $viewer, Collection $candidates): array
    {
        $ids = $candidates
            ->flatMap(fn (array $question) => $question['related_ids'] ?? [$question['span']->id])
            ->filter()
            ->unique()
            ->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return Span::viewableBy($viewer)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->flip()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $question
     * @param  array<string, true>  $viewableIds
     */
    private function questionSpansAreViewable(array $question, array $viewableIds): bool
    {
        foreach ($question['related_ids'] ?? [$question['span']->id] as $id) {
            if (! isset($viewableIds[$id])) {
                return false;
            }
        }

        return true;
    }

    private function viewerCanViewSpan(?User $viewer, ?Span $span): bool
    {
        return $span instanceof Span && $span->isAccessibleBy($viewer);
    }

    private function connectionEndsAreViewable(?User $viewer, Connection $connection): bool
    {
        return $this->viewerCanViewSpan($viewer, $connection->parent)
            && $this->viewerCanViewSpan($viewer, $connection->child)
            && $this->viewerCanViewSpan($viewer, $connection->connectionSpan);
    }

    private function isEchoWork(Span $span): bool
    {
        $subtype = $span->metadata['subtype'] ?? $span->subtype ?? null;

        return $span->type_id === 'thing' && in_array($subtype, self::WORK_SUBTYPES, true);
    }

    /**
     * @param  Collection<int, Span>|Collection<string, Span>  $circle
     * @return Collection<int, array<string, mixed>>
     */
    private function cachedEventsFor(Span $standingAt, Collection $circle): Collection
    {
        $people = $circle->contains(fn ($person) => $person instanceof Span)
            ? $circle->filter(fn ($person) => $person instanceof Span)->keyBy('id')
            : $circle;
        $this->moments->ensurePeople($people);

        return $this->storedEventsFor($people);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function serializeEvents(Collection $events): array
    {
        return $events->map(function (array $event) {
            return [
                'person_id' => $event['person_id'],
                'relation' => $event['relation'],
                'edge' => $event['edge'],
                'event_span_id' => $event['event_span']?->id,
                'other_span_id' => $event['other_span']?->id,
                'phrase_span_id' => $event['phrase_span']?->id,
                'via_span_id' => ($event['via_span'] ?? null)?->id,
                'connection_id' => $event['connection_id'],
                'connection_span_id' => $event['connection_span']?->id,
                'd_min' => $event['d_min'] instanceof Carbon ? $event['d_min']->toDateString() : $event['d_min'],
                'd_max' => $event['d_max'] instanceof Carbon ? $event['d_max']->toDateString() : $event['d_max'],
            ];
        })->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $payload
     * @return Collection<int, array<string, mixed>>
     */
    private function hydrateEvents(array $payload): Collection
    {
        $ids = collect($payload)->flatMap(function (array $event) {
            return array_filter([
                $event['event_span_id'] ?? null,
                $event['other_span_id'] ?? null,
                $event['phrase_span_id'] ?? null,
                $event['via_span_id'] ?? null,
                $event['connection_span_id'] ?? null,
            ]);
        })->unique()->values();

        $spans = $ids->isEmpty()
            ? collect()
            : Span::query()->whereIn('id', $ids)->get()->keyBy('id');

        return collect($payload)->map(function (array $event) use ($spans) {
            $eventSpan = $spans->get($event['event_span_id'] ?? '');
            $otherSpan = $spans->get($event['other_span_id'] ?? '');
            $phraseSpan = $spans->get($event['phrase_span_id'] ?? '');
            if (! $eventSpan || ! $otherSpan || ! $phraseSpan) {
                return null;
            }

            return [
                'person_id' => $event['person_id'],
                'relation' => $event['relation'],
                'edge' => $event['edge'],
                'event_span' => $eventSpan,
                'other_span' => $otherSpan,
                'phrase_span' => $phraseSpan,
                'via_span' => $spans->get($event['via_span_id'] ?? ''),
                'connection_id' => $event['connection_id'],
                'connection_span' => $spans->get($event['connection_span_id'] ?? ''),
                'd_min' => $event['d_min'],
                'd_max' => $event['d_max'],
            ];
        })->filter()->values();
    }

    /**
     * @param  Collection<string, Span>  $people
     * @return Collection<int, array<string, mixed>>
     */
    public function liveEventsFor(Collection $people): Collection
    {
        $ids = $people->keys();
        $events = collect();

        $connections = Connection::query()
            ->where(function ($query) use ($ids) {
                $query->whereIn('parent_id', $ids)->orWhereIn('child_id', $ids);
            })
            ->whereIn('type_id', array_merge(self::CONNECTION_EVENT_TYPES, [
                'relationship',
                'family',
                'created',
                'features',
            ]))
            ->with(['connectionSpan', 'parent', 'child'])
            ->get();

        $memberships = collect();

        foreach ($connections as $connection) {
            if (in_array($connection->type_id, self::CONNECTION_EVENT_TYPES, true)) {
                if (! $ids->contains($connection->parent_id) || ! $connection->connectionSpan) {
                    continue;
                }
                $events->push($this->connectionEvent($connection, $connection->parent_id, 'start'));
                if ($connection->type_id === 'membership' && in_array($connection->child?->type_id, ['band', 'organisation'], true)) {
                    $memberships->push($connection);
                }
                continue;
            }

            if ($connection->type_id === 'relationship') {
                foreach ([$connection->parent_id, $connection->child_id] as $personId) {
                    if (! $ids->contains($personId) || ! $connection->connectionSpan) {
                        continue;
                    }
                    $other = $personId === $connection->parent_id ? $connection->child : $connection->parent;
                    $events->push($this->connectionEvent($connection, $personId, 'start', $other));
                    if ($connection->connectionSpan->end_year) {
                        $events->push($this->connectionEvent($connection, $personId, 'end', $other));
                    }
                }
                continue;
            }

            if ($connection->type_id === 'family' && $ids->contains($connection->parent_id) && $connection->child) {
                $events->push([
                    'person_id' => $connection->parent_id,
                    'relation' => 'family',
                    'edge' => 'start',
                    'event_span' => $connection->child,
                    'other_span' => $connection->child,
                    'phrase_span' => $connection->child,
                    'connection_id' => $connection->id,
                    'connection_span' => $connection->connectionSpan,
                    'd_min' => $connection->child->start_min,
                    'd_max' => $connection->child->start_max,
                ]);
                continue;
            }

            if ($connection->type_id === 'created' && $ids->contains($connection->parent_id) && $connection->child) {
                $subtype = $connection->child->metadata['subtype'] ?? null;
                if ($connection->child->type_id !== 'thing' || ! in_array($subtype, self::WORK_SUBTYPES, true)) {
                    continue;
                }
                $events->push([
                    'person_id' => $connection->parent_id,
                    'relation' => 'created',
                    'edge' => 'start',
                    'event_span' => $connection->child,
                    'other_span' => $connection->child,
                    'phrase_span' => $connection->child,
                    'via_span' => null,
                    'connection_id' => $connection->id,
                    'connection_span' => $connection->connectionSpan,
                    'd_min' => $connection->child->start_min,
                    'd_max' => $connection->child->start_max,
                ]);
                continue;
            }

            if ($connection->type_id === 'features' && $ids->contains($connection->child_id) && $connection->parent) {
                $appearanceEvent = $this->appearanceEvent($connection);
                if ($appearanceEvent) {
                    $events->push($appearanceEvent);
                }
            }
        }

        $events = $events->merge($this->bandAlbumEvents($memberships, $events));
        $events = $events->merge($this->siblingBirthEvents($people));

        foreach ($people as $person) {
            if ($person->start_min && $person->start_max) {
                $events->push([
                    'person_id' => $person->id,
                    'relation' => 'birth',
                    'edge' => 'start',
                    'event_span' => $person,
                    'other_span' => $person,
                    'phrase_span' => $person,
                    'connection_id' => null,
                    'connection_span' => null,
                    'd_min' => $person->start_min,
                    'd_max' => $person->start_max,
                ]);
            }

            if (! $person->end_year) {
                continue;
            }
            $events->push([
                'person_id' => $person->id,
                'relation' => 'death',
                'edge' => 'end',
                'event_span' => $person,
                'other_span' => $person,
                'phrase_span' => $person,
                'connection_id' => null,
                'connection_span' => null,
                'd_min' => $person->end_min,
                'd_max' => $person->end_max,
            ]);
        }

        return $events->filter(fn (array $event) => $event['d_min'] && $event['d_max'])->values();
    }

    /**
     * @param  Collection<int, Span>|Collection<string, Span>  $people
     * @return Collection<int, array<string, mixed>>
     */
    private function storedEventsFor(Collection $people): Collection
    {
        $ids = $people->pluck('id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }

        $moments = Moment::query()
            ->whereIn('subject_id', $ids)
            ->get();

        return $this->eventsFromMoments($moments);
    }

    /**
     * @param  Collection<int, Moment>  $moments
     * @return Collection<int, array<string, mixed>>
     */
    private function eventsFromMoments(Collection $moments): Collection
    {
        $ids = $moments->flatMap(function (Moment $moment) {
            return array_filter([
                $moment->event_span_id,
                $moment->other_span_id,
                $moment->phrase_span_id,
                $moment->via_span_id,
                $moment->connection_span_id,
            ]);
        })->unique()->values();

        $spans = $ids->isEmpty()
            ? collect()
            : Span::query()->whereIn('id', $ids)->get()->keyBy('id');

        return $moments->map(function (Moment $moment) use ($spans) {
            $eventSpan = $spans->get($moment->event_span_id ?? '');
            $otherSpan = $spans->get($moment->other_span_id ?? '');
            $phraseSpan = $spans->get($moment->phrase_span_id ?? '');
            if (! $eventSpan || ! $otherSpan || ! $phraseSpan) {
                return null;
            }

            return [
                'person_id' => $moment->subject_id,
                'relation' => $moment->relation,
                'edge' => $moment->edge,
                'event_span' => $eventSpan,
                'other_span' => $otherSpan,
                'phrase_span' => $phraseSpan,
                'via_span' => $spans->get($moment->via_span_id ?? ''),
                'connection_id' => $moment->connection_id,
                'connection_span' => $spans->get($moment->connection_span_id ?? ''),
                'd_min' => $moment->d_min?->toDateString() ?? (string) $moment->d_min,
                'd_max' => $moment->d_max?->toDateString() ?? (string) $moment->d_max,
                'is_public' => $moment->is_public,
                'is_first' => $moment->is_first,
            ];
        })->filter()->values();
    }

    /**
     * Public relative echoes for collected people, landed on the viewer's life.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function publicEchoes(User $viewer, Span $standingAt, Carbon $date): Collection
    {
        $you = $viewer->personalSpan;
        if (! $you || $standingAt->id !== $you->id || ! $this->isAlive($you)) {
            return collect();
        }

        $key = 'public|'.$viewer->id.'|'.$you->id.'|'.$date->toDateString();
        if (isset($this->listenCache[$key])) {
            return $this->listenCache[$key];
        }

        $excludedIds = $this->familyCircle($you)->pluck('id')
            ->merge($this->personalCircle($you)->pluck('id'))
            ->push($you->id)
            ->unique()
            ->values();

        $collectionPeopleIds = $this->echoCollection->people()->pluck('id');
        $publicPeople = Span::query()
            ->where('type_id', 'person')
            ->where('access_level', 'public')
            ->whereNotNull('start_min')
            ->whereIn('id', $collectionPeopleIds)
            ->whereNotIn('id', $excludedIds)
            ->get();
        $this->moments->ensurePeople($publicPeople);

        $moments = $publicPeople->isEmpty()
            ? collect()
            : Moment::query()
                ->where('is_public', true)
                ->whereIn('subject_id', $publicPeople->pluck('id'))
                ->get();

        $events = $this->eventsFromMoments($moments);
        $thenPeople = $publicPeople->keyBy('id');
        $linkedIds = $this->linkedSpanIds($viewer, $you)->flip();

        $echoes = collect();
        foreach ($events as $event) {
            $then = $thenPeople->get($event['person_id']);
            if (! $then || $excludedIds->contains($then->id)) {
                continue;
            }

            $paired = $this->pairEvent($event, $then, $you, $standingAt, $viewer, $date);
            if ($paired) {
                $paired['linked_public'] = $this->echoTouchesLinkedSpans($paired, $linkedIds);
                $echoes->push($paired);
            }
        }

        $viewableIds = $this->viewableIds($viewer, $echoes);

        return $this->listenCache[$key] = $echoes
            ->filter(fn (array $echo) => $this->echoIsViewable($echo, $viewableIds))
            ->unique(fn (array $echo) => $this->identityKey($echo))
            ->values();
    }

    /**
     * Keep up to five relative echoes for each collected person.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array<string, mixed>>
     */
    private function focusPublicEchoes(Collection $echoes, Carbon $date, Span $standingAt): Collection
    {
        return $echoes
            ->groupBy(fn (array $echo) => $echo['then']->id === $standingAt->id ? $echo['now']->id : $echo['then']->id)
            ->flatMap(function (Collection $personEchoes) use ($date, $standingAt) {
                return $personEchoes
                    ->sortBy(fn (array $echo) => $this->echoSortKey($echo, $date, $standingAt))
                    ->take(self::PERSON_ECHO_LIMIT)
                    ->values();
            })
            ->unique(fn (array $echo) => $this->identityKey($echo))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $echo
     * @param  Collection<string, int>  $linkedIds
     */
    private function echoTouchesLinkedSpans(array $echo, Collection $linkedIds): bool
    {
        foreach ([
            $echo['then']->id ?? null,
            $echo['event_span']?->id,
            $echo['other_span']?->id,
            $echo['via_span']?->id,
            $echo['connection_span']?->id,
        ] as $id) {
            if ($id && $linkedIds->has($id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Family, connected sets, and places, organisations, and bands the viewer is connected to.
     *
     * @return Collection<int, string>
     */
    private function linkedSpanIds(User $viewer, Span $you): Collection
    {
        $ids = $this->familyCircle($you)->pluck('id');

        $direct = Connection::query()
            ->where(function ($query) use ($you) {
                $query->where('parent_id', $you->id)->orWhere('child_id', $you->id);
            })
            ->with(['parent', 'child'])
            ->get();

        foreach ($direct as $connection) {
            foreach ([$connection->parent, $connection->child] as $related) {
                if (! $related instanceof Span || $related->id === $you->id) {
                    continue;
                }
                if (in_array($related->type_id, ['place', 'organisation', 'band', 'set', 'person'], true)) {
                    $ids->push($related->id);
                }
            }
        }

        $setIds = $direct
            ->flatMap(fn (Connection $connection) => [$connection->parent, $connection->child])
            ->filter(fn ($related) => $related instanceof Span && $related->type_id === 'set')
            ->pluck('id')
            ->unique()
            ->values();

        if ($setIds->isNotEmpty()) {
            $ids = $ids->merge($setIds);
            $ids = $ids->merge(
                Connection::query()
                    ->whereIn('parent_id', $setIds)
                    ->where('type_id', 'contains')
                    ->pluck('child_id')
            );
        }

        return $ids->filter()->unique()->values();
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>|null
     */
    private function pairEvent(array $event, Span $then, Span $now, Span $standingAt, ?User $viewer, Carbon $date): ?array
    {
        $eventMin = $this->boundDate($event['d_min']);
        $eventMax = $this->boundDate($event['d_max']);
        $thenStartMax = $this->boundDate($then->start_max);
        $thenEndMax = $this->boundDate($then->end_max, true);

        if (! $eventMin || ! $eventMax || ! $thenStartMax) {
            return null;
        }

        if ($eventMin->lte($thenStartMax)) {
            return null;
        }

        if ($thenEndMax && $eventMin->gt($thenEndMax)) {
            return null;
        }

        $nowStartMin = $this->boundDate($now->start_min);
        $nowStartMax = $this->boundDate($now->start_max);
        $thenStartMin = $this->boundDate($then->start_min);

        if (! $nowStartMin || ! $nowStartMax || ! $thenStartMin) {
            return null;
        }

        $echoMin = $eventMin->copy()->addDays($thenStartMax->diffInDays($nowStartMin, false));
        $echoMax = $eventMax->copy()->addDays($thenStartMin->diffInDays($nowStartMax, false));

        if ($echoMin->gt($echoMax)) {
            [$echoMin, $echoMax] = [$echoMax, $echoMin];
        }

        if (! $this->echoFallsWithinLife($now, $echoMin, $echoMax)) {
            return null;
        }

        $echoDate = $this->midpoint($echoMin, $echoMax);
        $spreadDays = $echoMin->diffInDays($echoMax);

        return [
            'then' => $then,
            'now' => $now,
            'relation' => $event['relation'],
            'edge' => $event['edge'],
            'event_span' => $event['event_span'],
            'other_span' => $event['other_span'],
            'via_span' => $event['via_span'] ?? null,
            'connection_id' => $event['connection_id'],
            'connection_span' => $event['connection_span'],
            'event_min' => $eventMin,
            'event_max' => $eventMax,
            'echo_min' => $echoMin,
            'echo_max' => $echoMax,
            'echo_date' => $echoDate,
            'approximate' => $spreadDays > 31,
            'involves_standing_at' => $then->id === $standingAt->id || $now->id === $standingAt->id,
            'event_phrase' => $this->partsToText($this->eventPhraseParts($event, $then, $viewer)),
            'event_span_for_phrase' => $event['phrase_span'],
            'group' => $this->groupFor($echoDate, $date),
        ];
    }

    public function normaliseListen(?string $listen): string
    {
        return match ($listen) {
            self::LISTEN_PERSONAL => self::LISTEN_PERSONAL,
            self::LISTEN_PUBLIC, self::LISTEN_LINKED => self::LISTEN_PUBLIC,
            self::LISTEN_CURRENT => self::LISTEN_CURRENT,
            default => self::LISTEN_FAMILY,
        };
    }

    /**
     * Albums a band released while this person was a member.
     *
     * @param  Collection<int, Connection>  $memberships
     * @param  Collection<int, array<string, mixed>>  $events
     * @return Collection<int, array<string, mixed>>
     */
    private function bandAlbumEvents(Collection $memberships, Collection $events): Collection
    {
        if ($memberships->isEmpty()) {
            return collect();
        }

        $alreadyCreated = $events
            ->filter(fn (array $event) => $event['relation'] === 'created')
            ->map(fn (array $event) => $event['person_id'].':'.$event['event_span']->id)
            ->flip();

        $bandIds = $memberships->pluck('child_id')->unique()->values();
        $releases = Connection::query()
            ->whereIn('parent_id', $bandIds)
            ->where('type_id', 'created')
            ->with(['parent', 'child', 'connectionSpan'])
            ->get()
            ->groupBy('parent_id');

        $albumEvents = collect();
        $seen = [];

        foreach ($memberships as $membership) {
            $band = $membership->child;
            $personId = $membership->parent_id;
            if (! $band || ! $membership->connectionSpan) {
                continue;
            }

            foreach ($releases->get($band->id, collect()) as $release) {
                $album = $release->child;
                if (! $album) {
                    continue;
                }

                $subtype = $album->metadata['subtype'] ?? null;
                if ($album->type_id !== 'thing' || ! in_array($subtype, self::WORK_SUBTYPES, true)) {
                    continue;
                }

                $key = $personId.':'.$album->id;
                if (isset($seen[$key]) || isset($alreadyCreated[$key])) {
                    continue;
                }

                if (! $this->membershipCoversWork($membership->connectionSpan, $album)) {
                    continue;
                }

                $seen[$key] = true;
                $albumEvents->push([
                    'person_id' => $personId,
                    'relation' => 'band_created',
                    'edge' => 'start',
                    'event_span' => $album,
                    'other_span' => $band,
                    'phrase_span' => $album,
                    'via_span' => $band,
                    'connection_id' => $release->id,
                    'connection_span' => $release->connectionSpan,
                    'd_min' => $album->start_min,
                    'd_max' => $album->start_max,
                ]);
            }
        }

        return $albumEvents;
    }

    /**
     * A sibling's birth, stored on each brother or sister.
     *
     * @param  Collection<string, Span>  $people
     * @return Collection<int, array<string, mixed>>
     */
    private function siblingBirthEvents(Collection $people): Collection
    {
        $ids = $people->keys();
        $parentLinks = Connection::query()
            ->where('type_id', 'family')
            ->whereIn('child_id', $ids)
            ->orderBy('parent_id')
            ->get();

        if ($parentLinks->isEmpty()) {
            return collect();
        }

        $siblingLinks = Connection::query()
            ->where('type_id', 'family')
            ->whereIn('parent_id', $parentLinks->pluck('parent_id')->unique()->values())
            ->with(['child', 'connectionSpan'])
            ->orderBy('parent_id')
            ->orderBy('id')
            ->get();

        $parentsByChild = $parentLinks->groupBy('child_id');
        $childrenByParent = $siblingLinks->groupBy('parent_id');
        $events = collect();
        $seen = [];

        foreach ($people as $person) {
            $parentIds = $parentsByChild->get($person->id, collect())->pluck('parent_id')->unique()->sort()->values();
            foreach ($parentIds as $parentId) {
                foreach ($childrenByParent->get($parentId, collect()) as $link) {
                    $sibling = $link->child;
                    if (! $sibling || $sibling->id === $person->id || $sibling->type_id !== 'person') {
                        continue;
                    }

                    $key = $person->id.':'.$sibling->id;
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;

                    $events->push([
                        'person_id' => $person->id,
                        'relation' => 'family',
                        'edge' => 'start',
                        'event_span' => $sibling,
                        'other_span' => $sibling,
                        'phrase_span' => $sibling,
                        'via_span' => null,
                        'connection_id' => $link->id,
                        'connection_span' => $link->connectionSpan,
                        'd_min' => $sibling->start_min,
                        'd_max' => $sibling->start_max,
                    ]);
                }
            }
        }

        return $events;
    }

    /**
     * Works this person appeared in. Features connections are often undated,
     * so the work's own release date is used.
     *
     * @return array<string, mixed>|null
     */
    private function appearanceEvent(Connection $connection): ?array
    {
        $work = $connection->parent;
        $subtype = $work?->metadata['subtype'] ?? null;
        if (! $work || $work->type_id !== 'thing' || ! in_array($subtype, self::APPEARANCE_SUBTYPES, true)) {
            return null;
        }

        $connectionSpan = $connection->connectionSpan;
        $datedConnection = $connectionSpan && $connectionSpan->start_year !== null;

        return [
            'person_id' => $connection->child_id,
            'relation' => 'features',
            'edge' => 'start',
            'event_span' => $work,
            'other_span' => $work,
            'phrase_span' => $work,
            'via_span' => null,
            'connection_id' => $connection->id,
            'connection_span' => $connectionSpan,
            'd_min' => $datedConnection ? $connectionSpan->start_min : $work->start_min,
            'd_max' => $datedConnection ? $connectionSpan->start_max : $work->start_max,
        ];
    }

    private function membershipCoversWork(Span $membershipSpan, Span $work): bool
    {
        $memberMin = $this->boundDate($membershipSpan->start_min);
        $memberMax = $this->boundDate($membershipSpan->end_max, true);
        $workMin = $this->boundDate($work->start_min);
        $workMax = $this->boundDate($work->start_max);

        if (! $memberMin || ! $workMin || ! $workMax) {
            return false;
        }

        if ($memberMin->gt($workMax)) {
            return false;
        }

        return ! $memberMax || $memberMax->gte($workMin);
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array{text: string, span: ?Span}  $named
     * @return list<array{text: string, span: ?Span}>
     */
    private function bandCreatedPhraseParts(array $event, array $named): array
    {
        $band = $event['via_span'] ?? null;
        if (! $band instanceof Span) {
            return [$named, $this->textPart(' came out')];
        }

        return [
            $this->spanPart($band, $band->name),
            $this->textPart(' released '),
            $named,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function connectionEvent(Connection $connection, string $personId, string $edge, ?Span $other = null): array
    {
        $span = $connection->connectionSpan;
        $eventSpan = $other ?: $connection->child;

        return [
            'person_id' => $personId,
            'relation' => $connection->type_id,
            'edge' => $edge,
            'event_span' => $eventSpan,
            'other_span' => $other ?: $connection->child,
            'phrase_span' => $other ?: $connection->child,
            'connection_id' => $connection->id,
            'connection_span' => $span,
            'd_min' => $edge === 'end' ? $span->end_min : $span->start_min,
            'd_max' => $edge === 'end' ? $span->end_max : $span->start_max,
        ];
    }

    /**
     * @return Collection<int, Span>
     */
    /**
     * @return Collection<int, Span>
     */
    private function connectedPeople(Span $span): Collection
    {
        if ($span->type_id === 'connection') {
            $connection = Connection::query()
                ->where('connection_span_id', $span->id)
                ->with(['parent', 'child'])
                ->first();

            return collect([$connection?->parent, $connection?->child])
                ->filter(fn ($related) => $related instanceof Span && $related->type_id === 'person')
                ->unique('id')
                ->values();
        }

        $connections = Connection::query()
            ->where(function ($query) use ($span) {
                $query->where('parent_id', $span->id)
                    ->orWhere('child_id', $span->id);
            })
            ->whereIn('type_id', array_merge(self::CONNECTION_EVENT_TYPES, [
                'relationship',
                'family',
                'created',
                'features',
            ]))
            ->with(['parent', 'child'])
            ->get();

        $people = $connections
            ->flatMap(fn (Connection $connection) => [$connection->parent, $connection->child])
            ->filter(fn ($related) => $related instanceof Span && $related->type_id === 'person');

        $groups = $connections
            ->flatMap(fn (Connection $connection) => [$connection->parent, $connection->child])
            ->filter(fn ($related) => $related instanceof Span && in_array($related->type_id, ['band', 'organisation'], true))
            ->unique('id');

        foreach ($groups as $group) {
            $people = $people->merge($this->membersOf($group));
        }

        return $people->unique('id')->values();
    }

    /**
     * @return Collection<int, Span>
     */
    private function membersOf(Span $group): Collection
    {
        return Connection::query()
            ->where('child_id', $group->id)
            ->whereIn('type_id', ['membership', 'employment', 'education'])
            ->with('parent')
            ->get()
            ->pluck('parent')
            ->filter(fn ($related) => $related instanceof Span && $related->type_id === 'person')
            ->unique('id')
            ->values();
    }

    private function otherParentsOfChildren(Span $standingAt): Collection
    {
        $childIds = $standingAt->descendants(1)->pluck('span')->pluck('id')->filter()->all();
        if ($childIds === []) {
            return collect();
        }

        return Connection::query()
            ->where('type_id', 'family')
            ->whereIn('child_id', $childIds)
            ->where('parent_id', '!=', $standingAt->id)
            ->with('parent')
            ->get()
            ->pluck('parent')
            ->filter();
    }

    /**
     * @return Collection<int, Span>
     */
    private function friendsOf(Span $you): Collection
    {
        return Connection::query()
            ->where('type_id', 'friend')
            ->where(function ($query) use ($you) {
                $query->where('parent_id', $you->id)->orWhere('child_id', $you->id);
            })
            ->with(['parent', 'child'])
            ->get()
            ->map(fn (Connection $connection) => $connection->parent_id === $you->id
                ? $connection->child
                : $connection->parent)
            ->filter(fn ($span) => $span instanceof Span);
    }

    /**
     * @return Collection<int, Span>
     */
    private function bandMembersOf(Span $you): Collection
    {
        $bandIds = Connection::query()
            ->where('type_id', 'membership')
            ->where('parent_id', $you->id)
            ->whereHas('child', fn ($query) => $query->where('type_id', 'band'))
            ->pluck('child_id')
            ->filter()
            ->unique()
            ->values();

        if ($bandIds->isEmpty()) {
            return collect();
        }

        return Connection::query()
            ->where('type_id', 'membership')
            ->whereIn('child_id', $bandIds)
            ->where('parent_id', '!=', $you->id)
            ->with('parent')
            ->get()
            ->pluck('parent')
            ->filter(fn ($span) => $span instanceof Span);
    }

    private function relationshipPartners(Span $standingAt): Collection
    {
        $connections = Connection::query()
            ->where('type_id', 'relationship')
            ->where(function ($query) use ($standingAt) {
                $query->where('parent_id', $standingAt->id)
                    ->orWhere('child_id', $standingAt->id);
            })
            ->with(['parent', 'child'])
            ->get();

        return $connections->map(function (Connection $connection) use ($standingAt) {
            return $connection->parent_id === $standingAt->id
                ? $connection->child
                : $connection->parent;
        })->filter();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return array<string, true>
     */
    private function viewableIds(?User $viewer, Collection $echoes): array
    {
        $ids = $echoes->flatMap(function (array $echo) {
            return array_filter([
                $echo['then']->id,
                $echo['now']->id,
                $echo['event_span']?->id,
                $echo['other_span']?->id,
                $echo['via_span']?->id,
                $echo['connection_span']?->id,
            ]);
        })->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return Span::viewableBy($viewer)
            ->whereIn('id', $ids)
            ->pluck('id')
            ->flip()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $echo
     * @param  array<string, true>  $viewableIds
     */
    private function echoIsViewable(array $echo, array $viewableIds): bool
    {
        foreach ([$echo['then']->id, $echo['now']->id, $echo['event_span']?->id, $echo['other_span']?->id, $echo['via_span']?->id, $echo['connection_span']?->id] as $id) {
            if ($id && ! isset($viewableIds[$id])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array<string, mixed>>
     */
    private function presentGroup(Collection $echoes, string $group, Carbon $date, Span $standingAt): Collection
    {
        return $echoes
            ->where('group', $group)
            ->sortBy(function (array $echo) use ($date, $standingAt) {
                return sprintf(
                    '%d-%03d-%d-%010d',
                    $this->echoPriority($echo, $standingAt),
                    999 - $this->echoWeight($echo, $standingAt),
                    $echo['involves_standing_at'] ? 0 : 1,
                    abs($echo['echo_date']->diffInDays($date))
                );
            })
            ->values();
    }

    /**
     * Group the echoes already chosen for the page by person.
     * The signed-in user is omitted, because each of their echoes already appears
     * under the other person. Each person keeps the top few ranked echoes.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array{person: Span, is_you: bool, items: Collection<int, array<string, mixed>>}>
     */
    private function groupByPerson(Collection $echoes, Carbon $date, Span $standingAt): Collection
    {
        $people = $echoes
            ->flatMap(fn (array $echo) => [$echo['now'], $echo['then']])
            ->unique('id')
            ->reject(fn (Span $person) => $person->id === $standingAt->id)
            ->values();

        return $people
            ->map(function (Span $person) use ($echoes, $date, $standingAt) {
                $items = $echoes
                    ->filter(fn (array $echo) => $echo['now']->id === $person->id || $echo['then']->id === $person->id)
                    ->sortBy(fn (array $echo) => $this->echoSortKey($echo, $date, $standingAt))
                    ->take(self::PERSON_ECHO_LIMIT)
                    ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
                    ->values();

                return [
                    'person' => $person,
                    'is_you' => false,
                    'items' => $items,
                ];
            })
            ->filter(fn (array $group) => $group['items']->isNotEmpty())
            ->sortBy(function (array $group) use ($date) {
                $closest = $group['items']
                    ->map(fn (array $echo) => abs($echo['echo_date']->diffInDays($date)))
                    ->min();

                return sprintf(
                    '%010d-%s',
                    $closest ?? 0,
                    mb_strtolower($group['person']->name)
                );
            })
            ->values();
    }

    /**
     * Group echoes by family-page relationship type.
     * Types with no echo in the current window use the nearest later and earlier echoes.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array{title: string, items: Collection<int, array<string, mixed>>}>
     */
    private function groupByFamily(Collection $echoes, Span $standingAt): Collection
    {
        $window = ['now', 'coming_up', 'just_gone'];

        return $this->familyRelationshipGroups($standingAt)
            ->map(function (Collection $members, string $title) use ($echoes, $window) {
                $ids = $members->pluck('id');
                $involving = $echoes
                    ->filter(fn (array $echo) => $ids->contains($echo['now']->id) || $ids->contains($echo['then']->id))
                    ->values();

                $current = $involving
                    ->filter(fn (array $echo) => in_array($echo['group'], $window, true))
                    ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
                    ->values();

                $coveredIds = $current
                    ->flatMap(fn (array $echo) => [$echo['now']->id, $echo['then']->id])
                    ->unique();

                $further = $members
                    ->reject(fn (Span $member) => $coveredIds->contains($member->id))
                    ->flatMap(function (Span $member) use ($involving) {
                        $memberEchoes = $involving->filter(
                            fn (array $echo) => $echo['now']->id === $member->id || $echo['then']->id === $member->id
                        );
                        $later = $memberEchoes
                            ->where('group', 'later')
                            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
                            ->first();
                        $earlier = $memberEchoes
                            ->where('group', 'earlier')
                            ->sortByDesc(fn (array $echo) => $echo['echo_date']->timestamp)
                            ->first();

                        return [$earlier, $later];
                    })
                    ->filter()
                    ->unique(fn (array $echo) => $echo['identity_key'] ?? $this->identityKey($echo))
                    ->values();

                return [
                    'title' => $title,
                    'items' => $current->concat($further)->values(),
                ];
            })
            ->filter(fn (array $group) => $group['items']->isNotEmpty())
            ->values();
    }

    /**
     * Keep every displayed echo in the family view, including people outside the family groups.
     *
     * @param  Collection<int, array{title: string, items: Collection<int, array<string, mixed>>}>  $byFamily
     * @param  Collection<int, array<string, mixed>>  $displayed
     * @return Collection<int, array{title: string, items: Collection<int, array<string, mixed>>}>
     */
    private function appendUngroupedDisplayedEchoes(Collection $byFamily, Collection $displayed): Collection
    {
        $included = $byFamily
            ->flatMap(fn (array $group) => $group['items'])
            ->map(fn (array $echo) => $echo['identity_key'] ?? $this->identityKey($echo))
            ->unique();

        $remaining = $displayed
            ->reject(fn (array $echo) => $included->contains($echo['identity_key'] ?? $this->identityKey($echo)))
            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
            ->values();

        if ($remaining->isEmpty()) {
            return $byFamily;
        }

        return $byFamily->concat([[
            'title' => 'Others',
            'items' => $remaining,
        ]])->values();
    }

    /**
     * @param  array<string, mixed>|null  $hero
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @param  Collection<int, array<string, mixed>>  $now
     * @return array<string, mixed>|null
     */
    private function preferNotableHero(?array $hero, Collection $echoes, Collection $now, Carbon $date, Span $standingAt): ?array
    {
        if (! $hero || $this->isNotableEcho($hero, $standingAt)) {
            return $hero;
        }

        $notable = $echoes->filter(fn (array $echo) => $this->isNotableEcho($echo, $standingAt));
        if ($notable->isEmpty()) {
            return $hero;
        }

        $nowNotable = $now->first(fn (array $echo) => $this->isNotableEcho($echo, $standingAt));
        if ($nowNotable) {
            return $nowNotable;
        }

        $futureNotable = $notable
            ->filter(fn (array $echo) => $echo['echo_date']->gte($date->copy()->startOfDay()))
            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
            ->first();
        if ($futureNotable) {
            return $futureNotable;
        }

        return $notable
            ->sortBy(fn (array $echo) => abs($echo['echo_date']->diffInDays($date)))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function echoPriority(array $echo, Span $standingAt): int
    {
        if ($this->isNotableEcho($echo, $standingAt)) {
            return 0;
        }

        if ($this->isFamilyLifeEcho($echo, $standingAt)) {
            return 2;
        }

        if (! empty($echo['cultural'])) {
            return 3;
        }

        return 1;
    }

    /**
     * Rank an echo by distance, loudness, resonance, and clarity.
     *
     * @param  array<string, mixed>  $echo
     */
    public function echoWeight(array $echo, Span $standingAt): int
    {
        $distance = ! empty($echo['involves_standing_at']) ? 30 : 20;
        if (! empty($echo['linked_public']) || ! empty($echo['cultural'])) {
            $distance = 10;
        }

        $loudness = 10;
        if (in_array($echo['relation'] ?? '', self::NOTABLE_RELATIONS, true)) {
            $loudness = 20;
        } elseif (in_array($echo['relation'] ?? '', ['family', 'relationship', 'death'], true)) {
            $loudness = 5;
        }

        $resonance = ! empty($echo['linked_public']) ? 10 : 0;
        $clarity = ! empty($echo['approximate']) ? 5 : 10;

        return $distance + $loudness + $resonance + $clarity;
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function isNotableEcho(array $echo, Span $standingAt): bool
    {
        return $standingAt->type_id === 'person'
            && $echo['then']->id === $standingAt->id
            && in_array($echo['relation'], self::NOTABLE_RELATIONS, true);
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function isFamilyLifeEcho(array $echo, Span $standingAt): bool
    {
        return $standingAt->type_id === 'person'
            && $echo['then']->id === $standingAt->id
            && in_array($echo['relation'], ['family', 'relationship'], true);
    }

    private function groupFor(Carbon $echoDate, Carbon $date): string
    {
        $day = $date->copy()->startOfDay();
        $echoDay = $echoDate->copy()->startOfDay();
        $delta = $day->diffInDays($echoDay, false);

        if (abs($delta) <= 30) {
            return 'now';
        }

        if ($delta > 30 && $delta <= 395) {
            return 'coming_up';
        }

        if ($delta < -30 && $delta >= -395) {
            return 'just_gone';
        }

        return $delta > 0 ? 'later' : 'earlier';
    }

    /**
     * @param  array<string, mixed>  $event
     * @return list<array{text: string, span: ?Span}>
     */
    private function eventPhraseParts(array $event, Span $then, ?User $viewer): array
    {
        $you = $this->isViewer($viewer, $then);
        $they = $you
            ? $this->textPart('you')
            : $this->textPart('they');
        $their = $you ? 'your' : 'their';
        $named = $event['phrase_span']
            ? $this->spanPart($event['phrase_span'], $event['phrase_span']->name)
            : $this->textPart('someone');

        return match ($event['relation']) {
            'residence' => [$they, $this->textPart(' moved to '), $named],
            'employment', 'education' => [$they, $this->textPart(' started at '), $named],
            'membership' => [$they, $this->textPart(' joined '), $named],
            'family' => [$named, $this->textPart(' was born')],
            'birth' => [$they, $this->textPart(' were born')],
            'created' => [$named, $this->textPart(' came out')],
            'band_created' => $this->bandCreatedPhraseParts($event, $named),
            'features' => [$they, $this->textPart(' appeared in '), $named],
            'relationship' => $event['edge'] === 'end'
                ? [$this->textPart($their.' relationship with '), $named, $this->textPart(' ended')]
                : [$this->textPart($their.' relationship with '), $named, $this->textPart(' began')],
            'death' => [$they, $this->textPart(' died')],
            'has_role' => [$they, $this->textPart(' started as '), $named],
            'travel' => [$they, $this->textPart(' travelled to '), $named],
            'participation' => [$they, $this->textPart(' took part in '), $named],
            'ownership' => [$they, $this->textPart(' got '), $named],
            default => [
                $they,
                $this->textPart(' began: '),
                $event['connection_span']
                    ? $this->spanPart($event['connection_span'], $event['connection_span']->name)
                    : $named,
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $echo
     * @return list<array{text: string, span: ?Span}>
     */
    private function sentenceParts(array $echo, ?User $viewer, Carbon $date): array
    {
        $nowIsYou = $this->isViewer($viewer, $echo['now']);
        $thenIsYou = $this->isViewer($viewer, $echo['then']);
        $now = $nowIsYou
            ? $this->textPart('You')
            : $this->spanPart($echo['now'], $echo['now']->name);
        $then = $thenIsYou
            ? $this->textPart('you')
            : $this->spanPart($echo['then'], $echo['then']->name);
        $age = $echo['approximate'] ? 'about the age' : 'the age';
        $thenVerb = $thenIsYou ? 'were' : 'was';
        $event = $this->eventPhraseParts(
            [
                'relation' => $echo['relation'],
                'edge' => $echo['edge'],
                'phrase_span' => $echo['event_span_for_phrase'],
                'via_span' => $echo['via_span'] ?? null,
                'connection_span' => $echo['connection_span'],
            ],
            $echo['then'],
            $viewer
        );

        $echoDay = $echo['echo_date']->copy()->startOfDay();
        $day = $date->copy()->startOfDay();
        $lead = match (true) {
            $echoDay->gt($day) => [$now, $this->textPart(' will be '.$age.' '), $then, $this->textPart(' '.$thenVerb.' when ')],
            $echoDay->lt($day) => [$now, $this->textPart(' '.($nowIsYou ? 'were' : 'was').' '.$age.' '), $then, $this->textPart(' '.$thenVerb.' when ')],
            default => [$now, $this->textPart(' '.($nowIsYou ? 'are' : 'is').' now '.$age.' '), $then, $this->textPart(' '.$thenVerb.' when ')],
        };

        return array_merge($lead, $event);
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function ageLabel(array $echo, ?User $viewer): ?string
    {
        $thenBirth = $this->boundDate($echo['then']->start_min);
        $nowBirth = $this->boundDate($echo['now']->start_min);
        if (! $thenBirth || ! $nowBirth) {
            return null;
        }

        $thenAge = $thenBirth->diff($echo['event_min']);
        $nowAge = $nowBirth->diff($echo['echo_date']);

        if ($thenAge->y === $nowAge->y && $thenAge->m === $nowAge->m) {
            return 'Both aged '.$thenAge->y.' years, '.$thenAge->m.' months';
        }

        $thenLabel = $this->isViewer($viewer, $echo['then']) ? 'You' : $echo['then']->name;

        return $thenLabel.' '.($thenLabel === 'You' ? 'were' : 'was').' '.$thenAge->y.' years, '.$thenAge->m.' months';
    }

    private function personAgeLabel(Span $person, Carbon $min, Carbon $max): ?string
    {
        return $person->ageDuringLabel(new Span([
            'start_year' => $min->year,
            'start_month' => $min->month,
            'start_day' => $min->day,
            'end_year' => $max->year,
            'end_month' => $max->month,
            'end_day' => $max->day,
        ]));
    }

    private function concurrentLabel(Connection $connection): string
    {
        $name = $connection->child?->name ?? 'something';

        return match ($connection->type_id) {
            'residence' => 'living in '.$name,
            'education' => 'studying at '.$name,
            'employment' => 'working at '.$name,
            'membership' => 'in '.$name,
            default => $name,
        };
    }

    public function connectionPageUrl(?string $connectionId): ?string
    {
        if (! $connectionId) {
            return null;
        }

        $connection = Connection::query()
            ->with(['parent', 'child', 'type', 'connectionSpan'])
            ->find($connectionId);

        return $connection ? $this->connectionUrl($connection) : null;
    }

    private function connectionUrl(Connection $connection): ?string
    {
        $connectionSpan = $connection->connectionSpan;
        $parent = $connection->parent;
        $child = $connection->child;
        $type = $connection->type;

        if (! $connectionSpan || ! $parent || ! $child || ! $type) {
            return null;
        }

        $predicate = str_replace(' ', '-', $type->forward_predicate);

        if (! empty($connectionSpan->short_id) && Str::length($connectionSpan->short_id) === 8) {
            return route('spans.connection.by-id', [
                'subject' => $parent,
                'predicate' => $predicate,
                'object' => $child,
                'shortId' => $connectionSpan->short_id,
            ]);
        }

        return route('spans.connection', [
            'subject' => $parent,
            'predicate' => $predicate,
            'object' => $child,
        ]);
    }

    /**
     * @param  array<string, mixed>  $echo
     * @return list<array{text: string, span: ?Span}>
     */
    private function listSentenceParts(array $echo, Carbon $date): array
    {
        $exactDay = ! $echo['approximate'] && $echo['echo_min']->equalTo($echo['echo_max']);
        $monthLevel = ! $exactDay && $echo['echo_min']->diffInDays($echo['echo_max']) <= 31;
        $when = match (true) {
            $exactDay => 'On '.$echo['echo_date_label'],
            $monthLevel => 'Around '.$echo['echo_min']->format('F Y'),
            default => $this->listWhenLabel($echo['echo_date_label'], $date),
        };

        $parts = $echo['sentence_parts'];
        if (($parts[0]['text'] ?? null) === 'You') {
            $parts[0]['text'] = 'you';
        }

        return array_merge([$this->textPart($when), $this->textPart(', ')], $parts);
    }

    /**
     * @return array{text: string, span: ?Span}
     */
    private function textPart(string $text): array
    {
        return ['text' => $text, 'span' => null];
    }

    /**
     * @return array{text: string, span: Span}
     */
    private function spanPart(Span $span, string $text): array
    {
        return ['text' => $text, 'span' => $span];
    }

    /**
     * @param  list<array{text: string, span: ?Span}>  $parts
     */
    private function partsToText(array $parts): string
    {
        return implode('', array_column($parts, 'text'));
    }

    private function listWhenLabel(string $label, Carbon $date): string
    {
        $year = $this->listDateLabel($label);
        if ($year === $date->format('Y')) {
            return 'This year';
        }

        return 'In '.$year;
    }

    private function listDateLabel(string $label): string
    {
        if (preg_match('/^(\d{4})–\d{4}$/u', $label, $matches)) {
            return $matches[1];
        }

        return $label;
    }

    private function formatRange(Carbon $min, Carbon $max, bool $approximate): string
    {
        if (! $approximate && $min->equalTo($max)) {
            return $min->format('j F Y');
        }

        if ($min->diffInDays($max) > 183) {
            return $min->format('Y') === $max->format('Y')
                ? $min->format('Y')
                : $min->format('Y').'–'.$max->format('Y');
        }

        if ($min->format('F Y') === $max->format('F Y')) {
            return $min->format('F Y');
        }

        return $min->format('F Y').' – '.$max->format('F Y');
    }

    private function midpoint(Carbon $min, Carbon $max): Carbon
    {
        return $min->copy()->addDays((int) floor($min->diffInDays($max) / 2));
    }

    private function isAlive(Span $person): bool
    {
        return $person->end_year === null;
    }

    /**
     * A relative echo can land on a dead person's life. Keep it when the echo
     * window overlaps the years they were alive.
     */
    private function echoFallsWithinLife(Span $person, Carbon $echoMin, Carbon $echoMax): bool
    {
        $birth = $this->boundDate($person->start_min);
        if ($birth && $echoMax->lt($birth)) {
            return false;
        }

        $death = $this->boundDate($person->end_max, true);

        return ! $death || $echoMin->lte($death);
    }

    private function isViewer(?User $viewer, Span $person): bool
    {
        return $viewer?->personalSpan && $viewer->personalSpan->id === $person->id;
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function echoInvolvesSpan(array $echo, Span $span): bool
    {
        if ($span->type_id === 'connection') {
            return $echo['connection_span']?->id === $span->id;
        }

        return in_array($span->id, array_filter([
            $echo['event_span']?->id,
            $echo['other_span']?->id,
            $echo['via_span']?->id,
            $echo['event_span_for_phrase']?->id,
        ]), true);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $missing
     */
    private function insertMissing(Collection $missing): void
    {
        $now = now();
        $used = StoredEcho::query()->pluck('short_id')->flip();
        $rows = [];

        foreach ($missing as $echo) {
            $shortId = $this->nextShortId($used);
            $used[$shortId] = true;
            $rows[] = [
                'id' => (string) Str::uuid(),
                'short_id' => $shortId,
                'identity_key' => $echo['identity_key'],
                'now_span_id' => $echo['now']->id,
                'then_span_id' => $echo['then']->id,
                'event_span_id' => $echo['event_span']?->id,
                'via_span_id' => $echo['via_span']?->id,
                'connection_id' => $echo['connection_id'],
                'relation' => $echo['relation'],
                'edge' => $echo['edge'],
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        try {
            StoredEcho::query()->insert($rows);
        } catch (UniqueConstraintViolationException) {
            foreach ($missing as $echo) {
                StoredEcho::query()->firstOrCreate(
                    ['identity_key' => $echo['identity_key']],
                    [
                        'short_id' => StoredEcho::generateUniqueShortId(),
                        'now_span_id' => $echo['now']->id,
                        'then_span_id' => $echo['then']->id,
                        'event_span_id' => $echo['event_span']?->id,
                        'via_span_id' => $echo['via_span']?->id,
                        'connection_id' => $echo['connection_id'],
                        'relation' => $echo['relation'],
                        'edge' => $echo['edge'],
                    ]
                );
            }
        }
    }

    /**
     * @param  Collection<string, mixed>  $used
     */
    private function nextShortId(Collection $used): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';

        for ($attempt = 0; $attempt < 100; $attempt++) {
            $id = '';
            for ($i = 0; $i < 8; $i++) {
                $id .= $alphabet[random_int(0, 61)];
            }
            if (! $used->has($id)) {
                return $id;
            }
        }

        throw new \RuntimeException('Could not generate unique echo short_id after 100 attempts');
    }

    /**
     * Same-age starter moments, landed on the viewer's life.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function culturalEchoes(?User $viewer, Span $standingAt, Carbon $date): Collection
    {
        $key = 'cultural|'.($viewer?->id ?? 'guest').'|'.$standingAt->id.'|'.$date->toDateString();
        if (isset($this->culturalCache[$key])) {
            return $this->culturalCache[$key];
        }

        $you = $viewer?->personalSpan;
        if (! $you || $standingAt->id !== $you->id || ! $this->isAlive($you)) {
            return $this->culturalCache[$key] = collect();
        }

        if (! $you->start_year || ! $you->start_month || ! $you->start_day) {
            return $this->culturalCache[$key] = collect();
        }

        $birth = Carbon::createFromDate((int) $you->start_year, (int) $you->start_month, (int) $you->start_day)->startOfDay();
        $today = $date->copy()->startOfDay();
        $latestLanding = $today->copy()->addYears(80);
        $echolocation = app(EcholocationService::class);

        $echoes = $echolocation->starterMoments()
            ->filter(fn (array $moment) => ($moment['kind'] ?? '') === 'same_age')
            ->map(function (array $moment) use ($echolocation, $birth, $today, $latestLanding, $you, $standingAt, $viewer, $date) {
                $landed = $echolocation->landMoment($moment, $birth, $today, $latestLanding, true);
                if (! $landed) {
                    return null;
                }

                $connectionSpan = $moment['span'] ?? null;
                if (! $connectionSpan instanceof Span) {
                    return null;
                }

                $connection = Connection::query()
                    ->where('connection_span_id', $connectionSpan->id)
                    ->with(['parent', 'child', 'connectionSpan'])
                    ->first();
                if (! $connection?->parent || ! $connection->child) {
                    return null;
                }

                $then = $connection->parent;
                $work = $connection->child;
                $created = $connection->type_id === 'created';
                $edge = str_contains((string) $moment['key'], ':end') ? 'end' : 'start';
                $eventMin = $landed['kind'] === 'same_age' && ! empty($moment['year'])
                    ? ($this->momentEventBound($moment, false) ?? $landed['window_from'])
                    : $landed['window_from'];
                $eventMax = $this->momentEventBound($moment, true) ?? $landed['window_to'];
                $echoMin = $landed['window_from'] instanceof Carbon ? $landed['window_from'] : Carbon::parse($landed['window_from']);
                $echoMax = $landed['window_to'] instanceof Carbon ? $landed['window_to'] : Carbon::parse($landed['window_to']);
                $echoDate = $landed['landing'] instanceof Carbon ? $landed['landing'] : Carbon::parse($landed['landing']);
                $eventSpan = $created ? $work : $work;
                $relation = $created ? 'created' : $connection->type_id;

                $echo = [
                    'then' => $then,
                    'now' => $you,
                    'relation' => $relation,
                    'edge' => $edge,
                    'event_span' => $eventSpan,
                    'other_span' => $work,
                    'via_span' => null,
                    'connection_id' => $connection->id,
                    'connection_span' => $connection->connectionSpan,
                    'event_min' => $eventMin instanceof Carbon ? $eventMin : Carbon::parse($eventMin),
                    'event_max' => $eventMax instanceof Carbon ? $eventMax : Carbon::parse($eventMax),
                    'echo_min' => $echoMin,
                    'echo_max' => $echoMax,
                    'echo_date' => $echoDate,
                    'approximate' => $echoMin->diffInDays($echoMax) > 31,
                    'involves_standing_at' => true,
                    'cultural' => true,
                    'phrase_span' => $eventSpan,
                    'event_span_for_phrase' => $eventSpan,
                ];
                $echo['event_phrase'] = $this->partsToText($this->eventPhraseParts($echo, $then, $viewer));
                $echo['group'] = $this->groupFor($echo['echo_date'], $date);
                $echo['sentence_parts'] = $this->sentenceParts($echo, $viewer, $date);
                $echo['sentence'] = $this->partsToText($echo['sentence_parts']);
                $echo['age_label'] = $this->ageLabel($echo, $viewer);
                $echo['then_age_label'] = $this->personAgeLabel($echo['then'], $echo['event_min'], $echo['event_max']);
                $echo['now_age_label'] = $this->personAgeLabel($echo['now'], $echo['echo_min'], $echo['echo_max']);
                $echo['event_date_label'] = $this->formatRange($echo['event_min'], $echo['event_max'], $echo['approximate']);
                $echo['echo_date_label'] = $this->formatRange($echo['echo_min'], $echo['echo_max'], $echo['approximate']);
                $echo['list_sentence_parts'] = $this->listSentenceParts($echo, $date);
                $echo['list_sentence'] = $this->partsToText($echo['list_sentence_parts']);

                return $echo;
            })
            ->filter()
            ->values();

        $viewableIds = $this->viewableIds($viewer, $echoes);

        return $this->culturalCache[$key] = $echoes
            ->filter(fn (array $echo) => $this->echoIsViewable($echo, $viewableIds))
            ->values();
    }

    /**
     * @param  Collection<int, array{question: string, span: Span, rank: int}>  $candidates
     * @param  array<string, true>  $seen
     */
    private function pushBirthDayQuestion(Collection $candidates, array &$seen, ?User $viewer, ?Span $you): void
    {
        if (! $you || isset($seen[$you->id]) || ! $you->start_year || ! $you->start_month || $you->start_day) {
            return;
        }

        $monthLabel = Carbon::createFromDate((int) $you->start_year, (int) $you->start_month, 1)->format('F Y');
        $seen[$you->id] = true;
        $candidates->push([
            'question' => 'What day in '.$monthLabel.' were you born?',
            'span' => $you,
            'rank' => 11,
            'related_ids' => [$you->id],
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function placeQuestions(?User $viewer, Span $standingAt, string $listen = self::LISTEN_FAMILY): Collection
    {
        $you = $viewer?->personalSpan;
        if (! $viewer || ! $you) {
            return collect();
        }

        $echolocation = app(EcholocationService::class);
        $questions = collect();

        foreach ($echolocation->stayQuestions($viewer, $you) as $stay) {
            $span = Span::query()->find($stay['connection_span_id']);
            if (! $span || $this->datedStayAlreadyCoversEcholocation($echolocation, $you, $span)) {
                continue;
            }

            $questions->push([
                'key' => $span->id.'|'.$stay['side'].'|'.$stay['question'],
                'kind' => 'stay',
                'question' => $stay['question'],
                'span' => $span,
                'edge' => $stay['side'] === 'before' ? 'start' : 'end',
                'side' => $stay['side'],
                'can_answer' => true,
                'start_year' => $span->start_year,
                'start_month' => $span->start_month,
                'start_day' => $span->start_day,
                'save_url' => url('/api/echo-questions/stays/'.$span->id),
            ]);
        }

        $date = DateHelper::getCurrentDate();
        $echoes = $standingAt->id === $you->id
            ? $this->pageSlice($viewer, $standingAt, $date, $you, $listen)
            : $this->rawListenForSpan($viewer, $standingAt, $date);

        $seenWindows = [];
        $seenGaps = [];
        foreach ($echoes as $echo) {
            $window = $this->viewerWindowForEcho($echo, $you, $date);
            if (! $window) {
                continue;
            }

            $windowKey = $window['from']->toDateString().'|'.$window['to']->toDateString();
            if (isset($seenWindows[$windowKey])) {
                continue;
            }
            $seenWindows[$windowKey] = true;

            foreach ($echolocation->uncoveredResidenceGaps($you, $window['from'], $window['to']) as $gap) {
                $gapKey = $gap['from']->toDateString().'|'.$gap['to']->toDateString();
                if (isset($seenGaps[$gapKey])) {
                    continue;
                }
                $seenGaps[$gapKey] = true;

                $when = $this->formatRange($gap['from'], $gap['to'], $gap['from']->diffInDays($gap['to']) > 31);
                $question = $gap['from']->equalTo($gap['to'])
                    ? 'Where were you living on '.$when.'?'
                    : 'Where were you living in '.$when.'?';

                $questions->push([
                    'key' => $you->id.'|'.$gapKey.'|'.$question,
                    'kind' => 'place',
                    'question' => $question,
                    'span' => $you,
                    'edge' => 'start',
                    'can_answer' => true,
                    'start_year' => $you->start_year,
                    'start_month' => $you->start_month,
                    'start_day' => $you->start_day,
                    'save_url' => url('/api/echo-questions/residence'),
                    'window_from' => $gap['from']->toDateString(),
                    'window_to' => $gap['to']->toDateString(),
                    'via' => $echo['connection_id'] ?? $echo['event_span']?->id ?? 'echo',
                ]);
            }
        }

        return $questions->take(self::PLACE_QUESTION_LIMIT)->values();
    }

    /**
     * @param  array<string, mixed>  $echo
     * @return array{from: Carbon, to: Carbon}|null
     */
    private function viewerWindowForEcho(array $echo, Span $you, Carbon $date): ?array
    {
        $today = $date->copy()->startOfDay();

        if (($echo['then']->id ?? null) === $you->id) {
            $from = $echo['event_min']->copy()->startOfDay();
            $to = $echo['event_max']->copy()->startOfDay();
        } elseif (($echo['now']->id ?? null) === $you->id) {
            $from = $echo['echo_min']->copy()->startOfDay();
            $to = $echo['echo_max']->copy()->startOfDay();
        } else {
            return null;
        }

        if ($from->gt($today)) {
            return null;
        }

        if ($to->gt($today)) {
            $to = $today->copy();
        }

        if ($from->gt($to)) {
            return null;
        }

        return ['from' => $from, 'to' => $to];
    }

    private function datedStayAlreadyCoversEcholocation(EcholocationService $echolocation, Span $you, Span $connectionSpan): bool
    {
        if ($connectionSpan->start_year || $connectionSpan->end_year) {
            return false;
        }

        $known = $echolocation->knownStayWindowForSpan($connectionSpan);
        if (! $known) {
            return false;
        }

        return $echolocation->datedResidenceKnownForWindow($you, $known['from'], $known['to']);
    }

    private function momentEventBound(array $moment, bool $end): ?Carbon
    {
        if ($end) {
            if (! empty($moment['window_to'])) {
                return Carbon::parse($moment['window_to'])->startOfDay();
            }
        } elseif (! empty($moment['window_from'])) {
            return Carbon::parse($moment['window_from'])->startOfDay();
        }

        if (empty($moment['year'])) {
            return null;
        }

        $month = (int) ($moment['month'] ?? ($end ? 12 : 1));
        $day = (int) ($moment['day'] ?? ($end ? 28 : 1));

        return Carbon::createFromDate((int) $moment['year'], $month, min($day, 28))->startOfDay();
    }

    private function boundDate(mixed $value, bool $allowInfinity = false): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        $value = (string) $value;
        if ($value === 'infinity' || $value === '-infinity') {
            return $allowInfinity ? null : null;
        }

        return Carbon::parse($value)->startOfDay();
    }
}

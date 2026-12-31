<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\StoredEcho;
use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EchoService
{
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

    private const WORK_SUBTYPES = [
        'album',
        'book',
        'film',
        'programme',
        'play',
        'poem',
        'painting',
        'sculpture',
    ];

    /**
     * Echoes in the circle around $standingAt, as heard by $viewer on $date.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listen(?User $viewer, Span $standingAt, Carbon $date): Collection
    {
        return $this->listenAmong($viewer, $standingAt, $date, $this->circle($standingAt));
    }

    /**
     * Echoes for a span page: always between the signed-in viewer and the span being viewed.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function listenForSpan(User $viewer, Span $standingAt, Carbon $date): Collection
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

        return $this->listenAmong($viewer, $standingAt, $date, $people)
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
        ?Collection $events = null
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

        $events ??= $this->eventsFor($people);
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

                if (! $this->isAlive($now)) {
                    continue;
                }

                $nowStartMin = $this->boundDate($now->start_min);
                $nowStartMax = $this->boundDate($now->start_max);
                $thenStartMin = $this->boundDate($then->start_min);

                if (! $nowStartMin || ! $nowStartMax || ! $thenStartMin) {
                    continue;
                }

                if ($nowStartMin->lte($thenStartMax)) {
                    continue;
                }

                $echoMin = $eventMin->copy()->addDays($thenStartMax->diffInDays($nowStartMin));
                $echoMax = $eventMax->copy()->addDays($thenStartMin->diffInDays($nowStartMax));

                if ($echoMin->gt($echoMax)) {
                    [$echoMin, $echoMax] = [$echoMax, $echoMin];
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
            ->map(function (array $echo) use ($date, $viewer) {
                $echo['group'] = $this->groupFor($echo['echo_date'], $date);
                $echo['sentence_parts'] = $this->sentenceParts($echo, $viewer, $date);
                $echo['sentence'] = $this->partsToText($echo['sentence_parts']);
                $echo['age_label'] = $this->ageLabel($echo, $viewer);
                $echo['event_date_label'] = $this->formatRange($echo['event_min'], $echo['event_max'], $echo['approximate']);
                $echo['echo_date_label'] = $this->formatRange($echo['echo_min'], $echo['echo_max'], $echo['approximate']);
                $echo['list_sentence_parts'] = $this->listSentenceParts($echo, $date);
                $echo['list_sentence'] = $this->partsToText($echo['list_sentence_parts']);

                return $echo;
            })
            ->values();
    }

    /**
     * @return array{
     *     hero: ?array<string, mixed>,
     *     now: Collection<int, array<string, mixed>>,
     *     coming_up: Collection<int, array<string, mixed>>,
     *     just_gone: Collection<int, array<string, mixed>>,
     *     by_person: Collection<int, array<string, mixed>>,
     *     concurrent: Collection<int, array<string, mixed>>,
     *     questions: Collection<int, array<string, mixed>>
     * }
     */
    public function page(?User $viewer, Span $standingAt, Carbon $date): array
    {
        $echoes = $this->rememberMany($this->listen($viewer, $standingAt, $date));
        $now = $this->presentGroup($echoes, 'now', $date, $standingAt);
        $comingUp = $this->presentGroup($echoes, 'coming_up', $date, $standingAt);
        $justGone = $this->presentGroup($echoes, 'just_gone', $date, $standingAt);
        $byPerson = $this->groupByPerson($now->concat($comingUp)->concat($justGone), $date, $standingAt);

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
        }

        return [
            'hero' => $hero,
            'now' => $now,
            'coming_up' => $comingUp,
            'just_gone' => $justGone,
            'by_person' => $byPerson,
            'concurrent' => $concurrent,
            'questions' => $this->questions($viewer, $standingAt),
        ];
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
                'concurrent' => collect(),
                'questions' => collect(),
            ];
        }

        $echoes = $this->rememberMany($this->listenForSpan($viewer, $standingAt, $date));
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
        $hero = $this->preferWorkHero($hero, $echoes, $now, $date, $standingAt);

        $concurrent = collect();
        if ($hero) {
            $concurrent = $this->concurrentEvents($viewer, $hero);
        }

        return [
            'hero' => $hero,
            'now' => $now,
            'coming_up' => $comingUp,
            'just_gone' => $justGone,
            'later' => $later,
            'earlier' => $earlier,
            'concurrent' => $concurrent,
            'questions' => $this->spanQuestions($viewer, $standingAt),
        ];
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

        $echo = $this->listenAmong($viewer, $now, $date, collect([$now, $then]))
            ->first(fn (array $item) => $this->identityKey($item) === $stored->identity_key);

        if (! $echo) {
            return null;
        }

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

        return $people
            ->filter(fn ($span) => $span instanceof Span && $span->type_id === 'person')
            ->unique('id')
            ->values();
    }

    /**
     * @param  array<string, mixed>  $hero
     * @return Collection<int, array<string, mixed>>
     */
    public function concurrentEvents(?User $viewer, array $hero): Collection
    {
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
     * @return Collection<int, array{question: string, span: Span}>
     */
    public function questions(?User $viewer, Span $standingAt): Collection
    {
        $questions = collect();
        $standingIsViewer = $this->isViewer($viewer, $standingAt);

        if ($standingAt->type_id === 'person' && ! $standingAt->start_year) {
            return collect([[
                'question' => $standingIsViewer
                    ? 'When were you born?'
                    : 'When was '.$standingAt->name.' born?',
                'span' => $standingAt,
            ]]);
        }

        foreach ($this->circle($standingAt) as $person) {
            if ($person->id === $standingAt->id || $person->start_year) {
                continue;
            }
            if (! Span::viewableBy($viewer)->where('id', $person->id)->exists()) {
                continue;
            }
            $questions->push([
                'question' => 'When was '.$person->name.' born?',
                'span' => $person,
            ]);
        }

        if ($standingAt->type_id === 'person') {
            $residences = Connection::query()
                ->where('parent_id', $standingAt->id)
                ->where('type_id', 'residence')
                ->with(['connectionSpan', 'child'])
                ->get();

            foreach ($residences as $residence) {
                if ($residence->connectionSpan && $residence->connectionSpan->start_year) {
                    continue;
                }
                if (! $residence->child) {
                    continue;
                }
                $questions->push([
                    'question' => $standingIsViewer
                        ? 'When did you move to '.$residence->child->name.'?'
                        : 'When did '.$standingAt->name.' move to '.$residence->child->name.'?',
                    'span' => $residence->connectionSpan ?: $residence->child,
                ]);
            }

            $relationships = Connection::query()
                ->where('type_id', 'relationship')
                ->where(function ($query) use ($standingAt) {
                    $query->where('parent_id', $standingAt->id)
                        ->orWhere('child_id', $standingAt->id);
                })
                ->with(['connectionSpan', 'parent', 'child'])
                ->get();

            foreach ($relationships as $relationship) {
                if ($relationship->connectionSpan && $relationship->connectionSpan->start_year) {
                    continue;
                }
                $other = $relationship->parent_id === $standingAt->id
                    ? $relationship->child
                    : $relationship->parent;
                if (! $other) {
                    continue;
                }
                $questions->push([
                    'question' => $standingIsViewer
                        ? 'When did your relationship with '.$other->name.' begin?'
                        : 'When did '.$standingAt->name.'\'s relationship with '.$other->name.' begin?',
                    'span' => $relationship->connectionSpan ?: $other,
                ]);
            }
        }

        return $questions->take(3)->values();
    }

    /**
     * @return Collection<int, array{question: string, span: Span}>
     */
    public function spanQuestions(User $viewer, Span $standingAt): Collection
    {
        $you = $viewer->personalSpan;
        if (! $you) {
            return collect();
        }

        if ($standingAt->type_id === 'person' && $standingAt->id === $you->id) {
            return $this->questions($viewer, $you);
        }

        if ($standingAt->type_id === 'person') {
            return $this->questions($viewer, $standingAt)
                ->filter(function (array $question) use ($you, $standingAt) {
                    return in_array($question['span']->id, [$you->id, $standingAt->id], true)
                        || $question['span']->type_id === 'connection';
                })
                ->take(3)
                ->values();
        }

        if ($standingAt->type_id === 'connection') {
            $connection = Connection::query()
                ->where('connection_span_id', $standingAt->id)
                ->first();
            if ($connection && ! $standingAt->start_year) {
                return collect([[
                    'question' => 'When did this begin?',
                    'span' => $standingAt,
                ]]);
            }

            return collect();
        }

        $missing = Connection::query()
            ->where('parent_id', $you->id)
            ->where('child_id', $standingAt->id)
            ->whereIn('type_id', self::CONNECTION_EVENT_TYPES)
            ->with('connectionSpan')
            ->get()
            ->first(fn (Connection $connection) => $connection->connectionSpan && ! $connection->connectionSpan->start_year);

        if (! $missing) {
            return collect();
        }

        return collect([[
            'question' => 'When did you come to '.$standingAt->name.'?',
            'span' => $missing->connectionSpan ?: $standingAt,
        ]]);
    }

    /**
     * @param  Collection<string, Span>  $people
     * @return Collection<int, array<string, mixed>>
     */
    private function eventsFor(Collection $people): Collection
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
                if ($connection->type_id === 'membership' && $connection->child?->type_id === 'band') {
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
            }
        }

        $events = $events->merge($this->bandAlbumEvents($memberships, $events));

        foreach ($people as $person) {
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
                    '%d-%d-%010d',
                    $this->echoPriority($echo, $standingAt),
                    $echo['involves_standing_at'] ? 0 : 1,
                    abs($echo['echo_date']->diffInDays($date))
                );
            })
            ->values();
    }

    /**
     * Group the echoes already chosen for the page by person.
     * The signed-in user comes first, with every echo that involves them.
     * Everyone else is grouped by the person whose age is coming round.
     *
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @return Collection<int, array{person: Span, is_you: bool, items: Collection<int, array<string, mixed>>}>
     */
    private function groupByPerson(Collection $echoes, Carbon $date, Span $standingAt): Collection
    {
        $groups = $echoes
            ->groupBy(fn (array $echo) => $echo['now']->id)
            ->reject(fn (Collection $items, string $personId) => $personId === $standingAt->id)
            ->map(function (Collection $items) {
                $person = $items->first()['now'];

                return [
                    'person' => $person,
                    'is_you' => false,
                    'items' => $items
                        ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
                        ->values(),
                ];
            })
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

        $yours = $echoes
            ->filter(fn (array $echo) => $echo['now']->id === $standingAt->id || $echo['then']->id === $standingAt->id)
            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
            ->values();

        if ($yours->isEmpty()) {
            return $groups;
        }

        return collect([[
            'person' => $standingAt,
            'is_you' => true,
            'items' => $yours,
        ]])->concat($groups)->values();
    }

    /**
     * @param  array<string, mixed>|null  $hero
     * @param  Collection<int, array<string, mixed>>  $echoes
     * @param  Collection<int, array<string, mixed>>  $now
     * @return array<string, mixed>|null
     */
    private function preferWorkHero(?array $hero, Collection $echoes, Collection $now, Carbon $date, Span $standingAt): ?array
    {
        if (! $hero || ! $this->isFamilyLifeEcho($hero, $standingAt)) {
            return $hero;
        }

        $works = $echoes->filter(fn (array $echo) => $this->isWorkEcho($echo, $standingAt));
        if ($works->isEmpty()) {
            return $hero;
        }

        $nowWork = $now->first(fn (array $echo) => $this->isWorkEcho($echo, $standingAt));
        if ($nowWork) {
            return $nowWork;
        }

        $futureWork = $works
            ->filter(fn (array $echo) => $echo['echo_date']->gte($date->copy()->startOfDay()))
            ->sortBy(fn (array $echo) => $echo['echo_date']->timestamp)
            ->first();
        if ($futureWork) {
            return $futureWork;
        }

        return $works
            ->sortBy(fn (array $echo) => abs($echo['echo_date']->diffInDays($date)))
            ->first();
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function echoPriority(array $echo, Span $standingAt): int
    {
        if ($this->isWorkEcho($echo, $standingAt)) {
            return 0;
        }

        if ($this->isFamilyLifeEcho($echo, $standingAt)) {
            return 2;
        }

        return 1;
    }

    /**
     * @param  array<string, mixed>  $echo
     */
    private function isWorkEcho(array $echo, Span $standingAt): bool
    {
        return $standingAt->type_id === 'person'
            && $echo['then']->id === $standingAt->id
            && in_array($echo['relation'], ['created', 'band_created'], true);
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
            'created' => [$named, $this->textPart(' came out')],
            'band_created' => $this->bandCreatedPhraseParts($event, $named),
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
        $when = $exactDay
            ? 'On '.$echo['echo_date_label']
            : $this->listWhenLabel($echo['echo_date_label'], $date);

        $parts = $echo['sentence_parts'];
        if (($parts[0]['text'] ?? null) === 'You') {
            $parts[0]['text'] = 'you';
        }

        return array_merge([$this->textPart($when.', ')], $parts);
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

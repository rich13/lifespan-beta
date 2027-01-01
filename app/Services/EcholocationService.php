<?php

namespace App\Services;

use App\Helpers\DateHelper;
use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EcholocationService
{
    public function page(User $user, Span $personalSpan, bool $continue = false): array
    {
        $birth = $this->fullBirthDate($personalSpan);
        if ($continue && $birth) {
            $this->resumeDeferredStays($user, $personalSpan);
        }

        $answers = $this->answers($user, $personalSpan, $birth);
        $answer = $this->latestAnswer($user, $personalSpan, $birth);
        $edge = $birth ? $this->currentEdgeQuestion($user, $personalSpan, $birth) : null;
        $bounces = $birth ? $this->offeredBounces($user, $personalSpan, $birth) : collect();
        $bounce = $birth ? $this->nextBounce($user, $personalSpan, $birth) : null;

        return [
            'personalSpan' => $personalSpan,
            'birth' => $birth,
            'bounce' => $bounce,
            'bounces' => $bounces,
            'edge' => $edge,
            'answer' => $answer,
            'answers' => $answers,
            'deferred' => ($birth && ! $edge && $bounces->isEmpty()) ? $this->deferredStayOffer($user, $personalSpan) : null,
            'needs_birth_date' => $birth === null,
        ];
    }

    public function nextBounce(User $user, Span $personalSpan, ?Carbon $birth = null): ?array
    {
        $candidates = $this->candidateBounces($user, $personalSpan, $birth);

        $sameDate = $candidates
            ->filter(fn (array $bounce) => $bounce['kind'] === 'same_date' && $bounce['age_years'] >= 10 && $bounce['age_years'] <= 30)
            ->sortBy(fn (array $bounce) => abs($bounce['age_years'] - 20))
            ->values();

        if ($sameDate->isNotEmpty()) {
            return $sameDate->first();
        }

        $sameAge = $candidates
            ->filter(fn (array $bounce) => $bounce['kind'] === 'same_age' && $bounce['age_years'] >= 10 && $bounce['age_years'] <= 30)
            ->sortBy(fn (array $bounce) => abs($bounce['age_years'] - 20))
            ->values();

        if ($sameAge->isNotEmpty()) {
            return $sameAge->first();
        }

        return $candidates
            ->sortBy(fn (array $bounce) => abs($bounce['age_years'] - 20))
            ->first();
    }

    /**
     * Every unused moment that can still land in this life, in the order they land.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function offeredBounces(User $user, Span $personalSpan, ?Carbon $birth = null): Collection
    {
        return $this->candidateBounces($user, $personalSpan, $birth)
            ->sortBy(fn (array $bounce) => $bounce['landing']->timestamp)
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function candidateBounces(User $user, Span $personalSpan, ?Carbon $birth = null): Collection
    {
        $birth ??= $this->fullBirthDate($personalSpan);
        if (! $birth) {
            return collect();
        }

        $today = DateHelper::getCurrentDate()->copy()->startOfDay();
        $latestLanding = $today->copy()->subYear();
        $used = $this->usedKeys($user);
        $skipped = $this->skippedKeys($user);
        $blocked = array_values(array_unique(array_merge($used, $skipped)));

        return $this->starterMoments()
            ->map(fn (array $moment) => $this->landMoment($moment, $birth, $today, $latestLanding))
            ->filter()
            ->reject(fn (array $bounce) => in_array($bounce['key'], $blocked, true))
            ->reject(fn (array $bounce) => $this->residenceKnownForWindow($personalSpan, $bounce['window_from'], $bounce['window_to']))
            ->values();
    }

    public function starterMoments(): Collection
    {
        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', config('echolocation.starter_collection'))
            ->where('access_level', 'public')
            ->first();

        if (! $collection) {
            return collect();
        }

        return Connection::query()
            ->where('parent_id', $collection->id)
            ->where('type_id', 'contains')
            ->whereHas('child', fn ($query) => $query->where('access_level', 'public'))
            ->with(['child.type', 'connectionSpan'])
            ->get()
            ->map(function (Connection $connection) {
                $edge = $connection->connectionSpan?->metadata['echolocation_edge'] ?? 'start';
                $kind = $connection->connectionSpan?->metadata['echolocation_kind'] ?? null;

                return $this->momentFromSpan($connection->child, $edge, $kind);
            })
            ->filter()
            ->values();
    }

    public function momentFromSpan(?Span $span, string $edge = 'start', ?string $kind = null): ?array
    {
        if (! $span) {
            return null;
        }

        if ($span->type_id === 'connection') {
            return $this->momentFromConnectionSpan($span, $edge, $kind);
        }

        if (! $span->start_year || ! $span->start_month || ! $span->start_day) {
            return null;
        }

        $date = Carbon::createFromDate((int) $span->start_year, (int) $span->start_month, (int) $span->start_day);
        $verb = $span->type_id === 'event' ? 'happened' : 'came out';

        return [
            'key' => $span->id,
            'kind' => 'same_date',
            'label' => $span->name,
            'sentence' => 'On '.$date->format('j F Y').' '.$span->name.' '.$verb.'.',
            'year' => (int) $span->start_year,
            'month' => (int) $span->start_month,
            'day' => (int) $span->start_day,
            'window_from' => $date->toDateString(),
            'window_to' => $date->toDateString(),
            'span' => $span,
        ];
    }

    public function momentFromConnection(Connection $connection, string $edge = 'start', ?string $kind = null): ?array
    {
        $connection->loadMissing(['parent', 'child', 'connectionSpan']);
        $connectionSpan = $connection->connectionSpan;
        if (! $connectionSpan || ! $connection->parent || ! $connection->child) {
            return null;
        }

        if ($connection->type_id === 'created') {
            return $this->sameAgeMomentFromCreatedConnection($connection, $connectionSpan);
        }

        return $this->lifeMomentFromConnection($connection, $connectionSpan, $edge, $kind ?: 'same_age');
    }

    private function momentFromConnectionSpan(Span $connectionSpan, string $edge, ?string $kind): ?array
    {
        $connection = Connection::query()
            ->where('connection_span_id', $connectionSpan->id)
            ->with(['parent', 'child', 'connectionSpan'])
            ->first();

        if (! $connection) {
            return null;
        }

        return $this->momentFromConnection($connection, $edge, $kind);
    }

    private function sameAgeMomentFromCreatedConnection(Connection $connection, Span $connectionSpan): ?array
    {
        $person = $connection->parent;
        $work = $connection->child;
        if ($person->type_id !== 'person') {
            return null;
        }

        if (! $person->start_year || ! $person->start_month || ! $person->start_day) {
            return null;
        }

        $dated = $this->fullDateParts($connectionSpan) ?? $this->fullDateParts($work);
        if (! $dated) {
            return null;
        }

        $eventDate = Carbon::createFromDate($dated['year'], $dated['month'], $dated['day'])->startOfDay();
        $otherBirth = Carbon::createFromDate(
            (int) $person->start_year,
            (int) $person->start_month,
            (int) $person->start_day
        )->startOfDay();
        if ($eventDate->lte($otherBirth)) {
            return null;
        }

        $verb = $work->type_id === 'event' ? 'happened' : 'came out';

        return [
            'key' => $connectionSpan->id,
            'kind' => 'same_age',
            'label' => $work->name,
            'person_name' => $person->name,
            'sentence' => $person->name.' was '.$otherBirth->diff($eventDate)->y.' when '.$work->name.' '.$verb.'.',
            'year' => $dated['year'],
            'month' => $dated['month'],
            'day' => $dated['day'],
            'window_from' => $eventDate->toDateString(),
            'window_to' => $eventDate->toDateString(),
            'birth_year' => (int) $person->start_year,
            'birth_month' => (int) $person->start_month,
            'birth_day' => (int) $person->start_day,
            'span' => $connectionSpan,
        ];
    }

    private function lifeMomentFromConnection(Connection $connection, Span $connectionSpan, string $edge, string $kind): ?array
    {
        $person = $connection->parent;
        $other = $connection->child;
        if ($person->type_id !== 'person' || ! in_array($connection->type_id, ['education', 'employment', 'membership', 'has_role', 'participation', 'residence'], true)) {
            return null;
        }

        $window = $this->connectionDateWindow($connectionSpan, $edge);
        if (! $window) {
            return null;
        }

        $when = $this->windowLabel($window['from'], $window['to'], $window['precision']);
        $phrase = $this->lifePhrase($connection->type_id, $edge, $other->name);
        $sentence = $person->name.' '.$phrase.' '.$when.'.';
        $ageLabel = null;

        if ($kind === 'same_age') {
            if (! $person->start_year || ! $person->start_month || ! $person->start_day) {
                return null;
            }

            $otherBirth = Carbon::createFromDate(
                (int) $person->start_year,
                (int) $person->start_month,
                (int) $person->start_day
            )->startOfDay();
            if ($window['to']->lte($otherBirth)) {
                return null;
            }

            $ageFrom = $otherBirth->diff($window['from']->lt($otherBirth) ? $otherBirth : $window['from'])->y;
            $ageTo = $otherBirth->diff($window['to'])->y;
            $ageLabel = $ageFrom === $ageTo ? (string) $ageFrom : $ageFrom.' or '.$ageTo;
            $sentence .= ' '.$person->name.' was '.$ageLabel.'.';
        }

        return [
            'key' => $connectionSpan->id.':'.$edge,
            'kind' => $kind === 'same_date' ? 'same_date' : 'same_age',
            'label' => $other->name,
            'person_name' => $person->name,
            'sentence' => $sentence,
            'year' => (int) $window['from']->year,
            'month' => $window['precision'] === 'year' ? null : (int) $window['from']->month,
            'day' => $window['precision'] === 'day' ? (int) $window['from']->day : null,
            'window_from' => $window['from']->toDateString(),
            'window_to' => $window['to']->toDateString(),
            'age_label' => $ageLabel,
            'birth_year' => $person->start_year ? (int) $person->start_year : null,
            'birth_month' => $person->start_month ? (int) $person->start_month : null,
            'birth_day' => $person->start_day ? (int) $person->start_day : null,
            'span' => $connectionSpan,
        ];
    }

    private function fullDateParts(Span $span): ?array
    {
        if (! $span->start_year || ! $span->start_month || ! $span->start_day) {
            return null;
        }

        return [
            'year' => (int) $span->start_year,
            'month' => (int) $span->start_month,
            'day' => (int) $span->start_day,
        ];
    }

    public function landMoment(array $moment, Carbon $birth, Carbon $today, Carbon $latestLanding, bool $allowUpcoming = false): ?array
    {
        $precise = $this->momentHasFullDate($moment);
        $window = $this->momentWindow($moment);
        if (! $precise && ! $window) {
            return null;
        }

        if (($moment['kind'] ?? '') === 'same_age') {
            if (! $this->momentHasFullBirthDate($moment)) {
                return null;
            }

            $otherBirth = Carbon::createFromDate(
                (int) $moment['birth_year'],
                (int) $moment['birth_month'],
                (int) $moment['birth_day']
            )->startOfDay();

            if ($precise) {
                $eventDate = $this->momentDate($moment);
                if ($eventDate->lte($otherBirth)) {
                    return null;
                }

                $age = $otherBirth->diff($eventDate);
                $landing = $this->addExactAge($birth, $age->y, $age->m, $age->d);
                $windowFrom = $landing->copy();
                $windowTo = $landing->copy();
            } else {
                if ($window['to']->lte($otherBirth)) {
                    return null;
                }

                $ageFrom = $otherBirth->diff($window['from']->lt($otherBirth) ? $otherBirth : $window['from'])->y;
                $ageTo = $otherBirth->diff($window['to'])->y;
                $windowFrom = $birth->copy()->addYearsNoOverflow($ageFrom);
                $windowTo = $birth->copy()->addYearsNoOverflow($ageTo + 1)->subDay();
                $landing = $windowFrom->copy()->addDays((int) floor($windowFrom->diffInDays($windowTo) / 2));
                $age = $birth->diff($landing);
            }
        } else {
            if (! $precise) {
                return null;
            }

            $landing = $this->momentDate($moment);
            $windowFrom = $landing->copy();
            $windowTo = $landing->copy();
            $age = $birth->diff($landing);
        }

        if ($precise) {
            if ($landing->lt($birth) || $landing->gt($latestLanding) || (! $allowUpcoming && $landing->gte($today))) {
                return null;
            }
        } else {
            if ($windowFrom->lt($birth)) {
                $windowFrom = $birth->copy();
            }
            if ($windowTo->gt($latestLanding)) {
                $windowTo = $latestLanding->copy();
            }
            if ($windowFrom->gt($windowTo)) {
                return null;
            }
            $landing = $windowFrom->copy()->addDays((int) floor($windowFrom->diffInDays($windowTo) / 2));
            $age = $birth->diff($landing);
        }

        $lineStart = $birth->copy();
        $lineEnd = $today->copy();
        $spanDays = max(1, $lineStart->diffInDays($lineEnd));
        $landingDays = $lineStart->diffInDays($landing);
        $ageFrom = $birth->diff($windowFrom)->y;
        $ageTo = $birth->diff($windowTo)->y;
        $ageLabel = $ageFrom === $ageTo ? (string) $ageFrom : $ageFrom.' or '.$ageTo;
        $wide = $windowFrom->ne($windowTo);

        return [
            'key' => $moment['key'],
            'kind' => $moment['kind'],
            'label' => $moment['label'],
            'sentence' => $moment['sentence'],
            'person_name' => $moment['person_name'] ?? null,
            'event_date' => $precise ? $this->momentDate($moment) : $window['from'],
            'event_date_label' => $precise ? $this->momentDate($moment)->format('j F Y') : $this->windowLabel($window['from'], $window['to'], $this->windowPrecision($window['from'], $window['to'])),
            'landing' => $landing,
            'landing_label' => $wide ? $windowFrom->format('j F Y').' to '.$windowTo->format('j F Y') : $landing->format('j F Y'),
            'landing_month_label' => $landing->format('F Y'),
            'window_from' => $windowFrom,
            'window_to' => $windowTo,
            'window' => $wide,
            'age_years' => $age->y,
            'age_months' => $age->m,
            'age_label' => $ageLabel,
            'when_label' => $wide ? 'When you were '.$ageLabel.'.' : 'In '.$landing->format('F Y').', when you were '.$age->y.'.',
            'question' => 'Where were you living?',
            'line_percent' => min(100, max(0, ($landingDays / $spanDays) * 100)),
        ];
    }

    public function addExactAge(Carbon $birth, int $years, int $months, int $days): Carbon
    {
        return $birth->copy()->startOfDay()
            ->addYearsNoOverflow($years)
            ->addMonthsNoOverflow($months)
            ->addDays($days);
    }

    public function answer(User $user, Span $personalSpan, array $input): Span
    {
        $bounce = $this->offeredBounces($user, $personalSpan)
            ->first(fn (array $offered) => $offered['key'] === ($input['moment_key'] ?? null));
        if (! $bounce) {
            throw new \InvalidArgumentException('That moment is no longer available.');
        }

        $place = $this->resolvePlace($user, $input['place_id'] ?? null, (string) ($input['place_name'] ?? ''));
        $windowFrom = $bounce['window_from']->toDateString();
        $windowTo = $bounce['window_to']->toDateString();

        $connectionSpan = DB::transaction(function () use ($user, $personalSpan, $place, $bounce, $windowFrom, $windowTo) {
            $connectionSpan = Span::create([
                'name' => $personalSpan->name.' lived in '.$place->name,
                'type_id' => 'connection',
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'access_level' => 'private',
                'state' => 'placeholder',
                'metadata' => [
                    'echolocation' => [
                        'there' => [[
                            'from' => $windowFrom,
                            'to' => $windowTo,
                            'via' => $bounce['key'],
                        ]],
                        'not_there' => [],
                        'start' => null,
                        'end' => null,
                        'always' => false,
                        'still' => false,
                        'start_left' => false,
                        'end_left' => false,
                    ],
                ],
            ]);

            Connection::create([
                'type_id' => 'residence',
                'parent_id' => $personalSpan->id,
                'child_id' => $place->id,
                'connection_span_id' => $connectionSpan->id,
            ]);

            $this->rememberUsed($user, $bounce['key']);

            return $connectionSpan;
        });

        return $connectionSpan->fresh(['connectionsAsSubject']);
    }

    public function skip(User $user, Span $personalSpan, string $momentKey): void
    {
        $bounce = $this->offeredBounces($user, $personalSpan)
            ->first(fn (array $offered) => $offered['key'] === $momentKey);
        if (! $bounce) {
            throw new \InvalidArgumentException('That moment is no longer available.');
        }

        $this->rememberSkipped($user, $momentKey);
    }

    /**
     * Record that the viewer was living somewhere during a known window.
     *
     * @param  array{place_id?: ?string, place_name?: string, window_from: string, window_to?: string, via?: string}  $input
     */
    public function recordStay(User $user, Span $personalSpan, array $input): Span
    {
        $place = $this->resolvePlace($user, $input['place_id'] ?? null, (string) ($input['place_name'] ?? ''));
        $windowFrom = Carbon::parse($input['window_from'])->toDateString();
        $windowTo = Carbon::parse($input['window_to'] ?? $input['window_from'])->toDateString();
        $via = (string) ($input['via'] ?? 'echo');

        $connectionSpan = DB::transaction(function () use ($user, $personalSpan, $place, $windowFrom, $windowTo, $via) {
            $connectionSpan = Span::create([
                'name' => $personalSpan->name.' lived in '.$place->name,
                'type_id' => 'connection',
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'access_level' => 'private',
                'state' => 'placeholder',
                'metadata' => [
                    'echolocation' => [
                        'there' => [[
                            'from' => $windowFrom,
                            'to' => $windowTo,
                            'via' => $via,
                        ]],
                        'not_there' => [],
                        'start' => null,
                        'end' => null,
                        'always' => false,
                        'still' => false,
                        'start_left' => false,
                        'end_left' => false,
                    ],
                ],
            ]);

            Connection::create([
                'type_id' => 'residence',
                'parent_id' => $personalSpan->id,
                'child_id' => $place->id,
                'connection_span_id' => $connectionSpan->id,
            ]);

            return $connectionSpan;
        });

        return $connectionSpan->fresh(['connectionsAsSubject']);
    }

    /**
     * Open start and end questions for unfinished stays.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function stayQuestions(User $user, Span $personalSpan): Collection
    {
        $birth = $this->fullBirthDate($personalSpan);
        if (! $birth) {
            return collect();
        }

        return Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with(['child', 'connectionSpan'])
            ->oldest('created_at')
            ->get()
            ->flatMap(function (Connection $connection) use ($birth) {
                $meta = $this->stayMeta($connection->connectionSpan);
                $questions = collect();

                if ($this->startIsOpen($meta) || $this->startWasLeftUnfinished($meta)) {
                    $question = $this->edgeQuestionForStay($connection, $birth, ! $this->startIsOpen($meta));
                    if ($question && $question['side'] === 'before') {
                        $questions->push($question);
                    }
                }

                if (! $this->startIsOpen($meta) && ($this->endIsOpen($meta) || $this->endWasLeftUnfinished($meta))) {
                    $known = $this->knownStayLabel($meta);
                    $placeName = $connection->child?->name ?? 'that place';
                    $questions->push([
                        'kind' => 'date',
                        'side' => 'after',
                        'connection_span_id' => $connection->connection_span_id,
                        'place_name' => $placeName,
                        'question' => 'You were living in '.$placeName.' on '.$known.'. When did you leave?',
                        'known' => $known,
                    ]);
                }

                return $questions;
            })
            ->values();
    }

    /**
     * @param  array{year?: mixed, month?: mixed, day?: mixed, still?: mixed}  $input
     */
    public function answerStay(User $user, Span $personalSpan, Span $connectionSpan, string $side, array $input): void
    {
        $birth = $this->fullBirthDate($personalSpan);
        if (! $birth) {
            throw new \InvalidArgumentException('A full date of birth is needed to save this stay.');
        }

        $connection = Connection::query()
            ->where('connection_span_id', $connectionSpan->id)
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->with(['connectionSpan', 'child', 'parent'])
            ->first();

        if (! $connection?->connectionSpan || $connection->connectionSpan->owner_id !== $user->id) {
            throw new \InvalidArgumentException('That stay could not be found.');
        }

        $span = $connection->connectionSpan;
        $meta = $this->stayMeta($span);
        $today = DateHelper::getCurrentDate()->copy()->startOfDay();

        if (! empty($input['still']) && $side === 'after') {
            $meta['still'] = true;
        } else {
            $date = $this->parseEdgeDate($input);
            $this->assertEdgeDateFits($date, $side, $meta, $birth, $today);
            $meta[$side === 'before' ? 'start' : 'end'] = $date;
        }

        $metadata = $span->metadata ?? [];
        $metadata['echolocation'] = $meta;
        $span->metadata = $metadata;
        $span->save();

        $this->writeIdentifiedDates($span->fresh(), $connection->fresh(['parent', 'connectionSpan']), $birth, $today);
    }

    public function answers(User $user, Span $personalSpan, ?Carbon $birth = null): Collection
    {
        $birth ??= $this->fullBirthDate($personalSpan);

        $connections = Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with(['child', 'connectionSpan'])
            ->get();

        $momentIds = $connections
            ->map(fn (Connection $connection) => $this->momentSpanId($connection->connectionSpan?->metadata['echolocation']['there'][0]['via'] ?? null))
            ->filter()
            ->unique()
            ->values();

        $moments = $momentIds->isEmpty()
            ? collect()
            : Span::query()->whereIn('id', $momentIds)->get()->keyBy('id');

        return $connections
            ->map(fn (Connection $connection) => $this->formatAnswer($connection, $birth, $moments))
            ->filter()
            ->sortBy(fn (array $answer) => $answer['landing']->timestamp)
            ->values();
    }

    public function latestAnswer(User $user, Span $personalSpan, ?Carbon $birth = null): ?array
    {
        $connection = Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with(['child', 'connectionSpan'])
            ->latest('created_at')
            ->first();

        return $this->formatAnswer($connection, $birth ?? $this->fullBirthDate($personalSpan));
    }

    private function formatAnswer(?Connection $connection, ?Carbon $birth, ?Collection $moments = null): ?array
    {
        if (! $connection || ! $connection->child || ! $connection->connectionSpan) {
            return null;
        }

        $there = $connection->connectionSpan->metadata['echolocation']['there'][0] ?? null;
        if (! $there || empty($there['from'])) {
            return null;
        }

        $from = Carbon::parse($there['from'])->startOfDay();
        $to = Carbon::parse($there['to'] ?? $there['from'])->startOfDay();
        $today = DateHelper::getCurrentDate()->copy()->startOfDay();
        $linePercent = 50;
        $ageYears = null;
        if ($birth) {
            $spanDays = max(1, $birth->diffInDays($today));
            $linePercent = min(100, max(0, ($birth->diffInDays($from) / $spanDays) * 100));
            $ageYears = $birth->diff($from)->y;
        }

        $thereLabel = $from->equalTo($to)
            ? $from->format('F Y')
            : $from->format('F Y').' to '.$to->format('F Y');

        $via = $there['via'] ?? null;
        $moment = null;
        $momentId = $this->momentSpanId($via);
        if ($momentId) {
            $moment = $moments?->get($momentId) ?? Span::query()->find($momentId);
        }

        return [
            'place' => $connection->child,
            'connection_span' => $connection->connectionSpan,
            'landing' => $from,
            'landing_label' => $from->format('j F Y'),
            'landing_month_label' => $from->format('F Y'),
            'line_percent' => $linePercent,
            'age_years' => $ageYears,
            'moment_name' => $moment?->name,
            'summary' => 'Lived in '.$connection->child->name.' (there in '.$thereLabel.')',
        ];
    }

    public function searchPlaces(User $user, string $query): Collection
    {
        $query = trim($query);
        if ($query === '') {
            return collect();
        }

        return Span::query()
            ->viewableBy($user)
            ->where('type_id', 'place')
            ->where('name', 'ilike', '%'.$query.'%')
            ->orderByRaw('case when owner_id = ? then 0 else 1 end', [$user->id])
            ->orderBy('name')
            ->limit(8)
            ->get(['id', 'name', 'owner_id', 'access_level']);
    }

    private function resolvePlace(User $user, ?string $placeId, string $placeName): Span
    {
        $placeName = trim($placeName);
        if ($placeId) {
            $place = Span::query()->viewableBy($user)->where('id', $placeId)->where('type_id', 'place')->first();
            if (! $place) {
                throw new \InvalidArgumentException('That place could not be found.');
            }

            return $place;
        }

        if ($placeName === '') {
            throw new \InvalidArgumentException('Please name a place.');
        }

        $existing = Span::query()
            ->viewableBy($user)
            ->where('type_id', 'place')
            ->whereRaw('lower(name) = ?', [mb_strtolower($placeName)])
            ->orderByRaw('case when owner_id = ? then 0 else 1 end', [$user->id])
            ->first();

        if ($existing) {
            return $existing;
        }

        return Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
            'metadata' => ['timeless' => true],
        ]);
    }

    public function nextEdgeQuestion(User $user, Span $personalSpan, ?Carbon $birth = null): ?array
    {
        $birth ??= $this->fullBirthDate($personalSpan);
        if (! $birth) {
            return null;
        }

        $connection = $this->openStay($user, $personalSpan);
        if (! $connection) {
            return null;
        }

        return $this->edgeQuestionForStay($connection, $birth, false);
    }

    public function currentEdgeQuestion(User $user, Span $personalSpan, ?Carbon $birth = null): ?array
    {
        $birth ??= $this->fullBirthDate($personalSpan);
        if (! $birth) {
            return null;
        }

        $open = $this->nextEdgeQuestion($user, $personalSpan, $birth);
        if ($open) {
            return $open;
        }

        if ($this->nextBounce($user, $personalSpan, $birth)) {
            return null;
        }

        $connection = $this->deferredStay($user, $personalSpan);
        if (! $connection) {
            return null;
        }

        return $this->edgeQuestionForStay($connection, $birth, true);
    }

    public function answerEdge(User $user, Span $personalSpan, array $input): void
    {
        $birth = $this->fullBirthDate($personalSpan);
        $question = $this->currentEdgeQuestion($user, $personalSpan, $birth);
        if (! $question || $question['connection_span_id'] !== ($input['connection_span_id'] ?? null) || $question['side'] !== ($input['side'] ?? null)) {
            throw new \InvalidArgumentException('That date question is no longer current.');
        }

        $connection = Connection::query()
            ->where('connection_span_id', $question['connection_span_id'])
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->with(['connectionSpan', 'child', 'parent'])
            ->first();

        if (! $connection?->connectionSpan || $connection->connectionSpan->owner_id !== $user->id) {
            throw new \InvalidArgumentException('That stay could not be found.');
        }

        $span = $connection->connectionSpan;
        $meta = $this->stayMeta($span);
        $side = $question['side'];
        $answer = $input['answer'];
        $today = DateHelper::getCurrentDate()->copy()->startOfDay();

        if ($answer === 'leave') {
            $leftKey = $side === 'before' ? 'start_left' : 'end_left';
            $deferredKey = $side === 'before' ? 'start_deferred_left' : 'end_deferred_left';
            if (! empty($meta[$leftKey])) {
                $meta[$deferredKey] = true;
            }
            $meta[$leftKey] = true;
        } elseif ($answer === 'still' && $side === 'after') {
            $meta['still'] = true;
        } elseif ($answer === 'date') {
            $date = $this->parseEdgeDate($input);
            $this->assertEdgeDateFits($date, $side, $meta, $birth, $today);
            $meta[$side === 'before' ? 'start' : 'end'] = $date;
        } else {
            throw new \InvalidArgumentException('That answer does not fit this date.');
        }

        $metadata = $span->metadata ?? [];
        $metadata['echolocation'] = $meta;
        $span->metadata = $metadata;
        $span->save();

        $this->writeIdentifiedDates($span->fresh(), $connection->fresh(['parent', 'connectionSpan']), $birth, $today);
    }

    public function residenceKnownForWindow(Span $personalSpan, Carbon $from, Carbon $to): bool
    {
        if ($from->copy()->startOfDay()->gt($to->copy()->startOfDay())) {
            return false;
        }

        return $this->uncoveredResidenceGaps($personalSpan, $from, $to)->isEmpty();
    }

    public function datedResidenceKnownForWindow(Span $personalSpan, Carbon $from, Carbon $to): bool
    {
        if ($from->copy()->startOfDay()->gt($to->copy()->startOfDay())) {
            return false;
        }

        return $this->uncoveredResidenceGaps($personalSpan, $from, $to, true)->isEmpty();
    }

    /**
     * Contiguous days in the window that no stay covers.
     *
     * @return Collection<int, array{from: Carbon, to: Carbon}>
     */
    public function uncoveredResidenceGaps(Span $personalSpan, Carbon $from, Carbon $to, bool $datedOnly = false): Collection
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->startOfDay();
        if ($from->gt($to)) {
            return collect();
        }

        $connections = Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->with('connectionSpan')
            ->get();

        $gaps = collect();
        $gapStart = null;
        $day = $from->copy();

        while ($day->lte($to)) {
            $covered = $connections->contains(
                fn (Connection $connection) => $this->residenceCoversDate($connection, $day, $datedOnly)
            );

            if (! $covered) {
                $gapStart ??= $day->copy();
            } elseif ($gapStart) {
                $gaps->push([
                    'from' => $gapStart,
                    'to' => $day->copy()->subDay(),
                ]);
                $gapStart = null;
            }

            $day->addDay();
        }

        if ($gapStart) {
            $gaps->push([
                'from' => $gapStart,
                'to' => $to->copy(),
            ]);
        }

        return $gaps;
    }

    public function knownStayWindowForSpan(Span $connectionSpan): ?array
    {
        return $this->knownStayWindow($this->stayMeta($connectionSpan));
    }

    private function residenceCoversDate(Connection $connection, Carbon $date, bool $datedOnly = false): bool
    {
        $span = $connection->connectionSpan;
        if (! $span) {
            return false;
        }

        if ($span->start_year || $span->end_year) {
            return $connection->isActiveAt($date);
        }

        if ($datedOnly) {
            return false;
        }

        return $connection->echolocationActiveAt($date) === true;
    }

    private function openStay(User $user, Span $personalSpan): ?Connection
    {
        return Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with(['child', 'connectionSpan'])
            ->latest('created_at')
            ->get()
            ->first(function (Connection $connection) {
                $meta = $this->stayMeta($connection->connectionSpan);

                return $this->startIsOpen($meta) || $this->endIsOpen($meta);
            });
    }

    private function deferredStay(User $user, Span $personalSpan): ?Connection
    {
        return Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with(['child', 'connectionSpan'])
            ->oldest('created_at')
            ->get()
            ->first(function (Connection $connection) {
                return $this->deferredSide($this->stayMeta($connection->connectionSpan)) !== null;
            });
    }

    private function deferredStayOffer(User $user, Span $personalSpan): ?array
    {
        $connection = Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with(['child', 'connectionSpan'])
            ->oldest('created_at')
            ->get()
            ->first(function (Connection $connection) {
                $meta = $this->stayMeta($connection->connectionSpan);

                return $this->startWasLeftUnfinished($meta) || $this->endWasLeftUnfinished($meta);
            });

        if (! $connection?->child) {
            return null;
        }

        return [
            'place_name' => $connection->child->name,
            'connection_span_id' => $connection->connection_span_id,
        ];
    }

    private function resumeDeferredStays(User $user, Span $personalSpan): void
    {
        Connection::query()
            ->where('parent_id', $personalSpan->id)
            ->where('type_id', 'residence')
            ->whereHas('connectionSpan', function ($query) use ($user) {
                $query->where('owner_id', $user->id)
                    ->whereNotNull('metadata->echolocation');
            })
            ->with('connectionSpan')
            ->get()
            ->each(function (Connection $connection) {
                $span = $connection->connectionSpan;
                if (! $span) {
                    return;
                }

                $meta = $this->stayMeta($span);
                if (empty($meta['start_deferred_left']) && empty($meta['end_deferred_left'])) {
                    return;
                }

                $meta['start_deferred_left'] = false;
                $meta['end_deferred_left'] = false;
                $metadata = $span->metadata ?? [];
                $metadata['echolocation'] = $meta;
                $span->metadata = $metadata;
                $span->save();
            });
    }

    private function edgeQuestionForStay(Connection $connection, Carbon $birth, bool $deferred): ?array
    {
        $meta = $this->stayMeta($connection->connectionSpan);
        $today = DateHelper::getCurrentDate()->copy()->startOfDay();
        $placeName = $connection->child->name;
        $known = $this->knownStayLabel($meta);
        $landing = $this->thereDates($meta)->first() ?? $birth;
        $side = $deferred ? $this->deferredSide($meta) : ($this->startIsOpen($meta) ? 'before' : ($this->endIsOpen($meta) ? 'after' : null));

        if (! $side) {
            return null;
        }

        return $this->edgeDateQuestion($connection, $side, $placeName, $known, $birth, $today, $landing);
    }

    private function deferredSide(array $meta): ?string
    {
        if ($this->startWasLeftUnfinished($meta) && empty($meta['start_deferred_left'])) {
            return 'before';
        }

        if ($this->endWasLeftUnfinished($meta) && empty($meta['end_deferred_left'])) {
            return 'after';
        }

        return null;
    }

    private function startWasLeftUnfinished(array $meta): bool
    {
        return empty($meta['always']) && empty($meta['start']) && ! empty($meta['start_left']);
    }

    private function endWasLeftUnfinished(array $meta): bool
    {
        return empty($meta['still']) && empty($meta['end']) && ! empty($meta['end_left']);
    }

    private function edgeDateQuestion(Connection $connection, string $side, string $placeName, string $known, Carbon $birth, Carbon $today, Carbon $landing): array
    {
        return [
            'kind' => 'date',
            'side' => $side,
            'connection_span_id' => $connection->connection_span_id,
            'place_name' => $placeName,
            'question' => $side === 'before'
                ? 'You were living in '.$placeName.' on '.$known.'. When did you move there?'
                : 'You were living in '.$placeName.' on '.$known.'. When did you leave?',
            'known' => $known,
            'line_percent' => $this->linePercent($birth, $today, $landing),
        ];
    }

    private function parseEdgeDate(array $input): array
    {
        $year = $this->nullableInt($input['year'] ?? null);
        $month = $this->nullableInt($input['month'] ?? null);
        $day = $this->nullableInt($input['day'] ?? null);

        if ($year === null) {
            if ($month !== null || $day !== null) {
                throw new \InvalidArgumentException('Year is needed when you give a month or day.');
            }

            throw new \InvalidArgumentException('Please give a year, or leave this date for now.');
        }

        if ($day !== null && $month === null) {
            throw new \InvalidArgumentException('Month is needed when you give a day.');
        }

        if (! DateHelper::isValidDate($year, $month, $day)) {
            throw new \InvalidArgumentException('That date is not valid.');
        }

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
        ];
    }

    private function assertEdgeDateFits(array $date, string $side, array $meta, Carbon $birth, Carbon $today): void
    {
        $range = $this->partialDateRange($date);
        $known = $this->knownStayWindow($meta);

        if (! $known) {
            throw new \InvalidArgumentException('That stay has no known date.');
        }

        if ($side === 'before') {
            if ($range['to']->lt($birth) || $range['from']->gt($known['to'])) {
                throw new \InvalidArgumentException('The move-in date needs to fall between your birth and the time we already know you were there.');
            }

            if ($date['day'] && ($range['from']->lt($birth) || $range['to']->gt($known['to']))) {
                throw new \InvalidArgumentException('The move-in date needs to fall between your birth and the time we already know you were there.');
            }

            return;
        }

        if ($range['to']->lt($known['from']) || $range['from']->gt($today)) {
            throw new \InvalidArgumentException('The leaving date needs to fall between the time we already know you were there and today.');
        }

        if ($date['day'] && ($range['from']->lt($known['from']) || $range['to']->gt($today))) {
            throw new \InvalidArgumentException('The leaving date needs to fall between the time we already know you were there and today.');
        }

        if (! empty($meta['start']['year'])) {
            $startRange = $this->partialDateRange($meta['start']);
            if ($range['to']->lt($startRange['from'])) {
                throw new \InvalidArgumentException('The leaving date needs to be on or after the move-in date.');
            }
        }
    }

    /**
     * @param  array{year: int, month: int|null, day: int|null}  $date
     * @return array{from: Carbon, to: Carbon}
     */
    private function partialDateRange(array $date): array
    {
        $year = (int) $date['year'];
        $month = $date['month'] ?? null;
        $day = $date['day'] ?? null;

        if ($month && $day) {
            $point = Carbon::createFromDate($year, (int) $month, (int) $day)->startOfDay();

            return ['from' => $point, 'to' => $point->copy()];
        }

        if ($month) {
            $from = Carbon::createFromDate($year, (int) $month, 1)->startOfDay();

            return ['from' => $from, 'to' => $from->copy()->endOfMonth()->startOfDay()];
        }

        $from = Carbon::createFromDate($year, 1, 1)->startOfDay();

        return ['from' => $from, 'to' => Carbon::createFromDate($year, 12, 31)->startOfDay()];
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        return (int) $value;
    }

    private function writeIdentifiedDates(Span $span, Connection $connection, Carbon $birth, Carbon $today): void
    {
        $meta = $this->stayMeta($span);
        if (! $this->startIsIdentified($meta, $birth) || ! $this->endIsIdentified($meta, $today)) {
            return;
        }

        if (! empty($meta['always'])) {
            $span->start_year = (int) $birth->year;
            $span->start_month = (int) $birth->month;
            $span->start_day = (int) $birth->day;
        } else {
            $span->start_year = $meta['start']['year'] ?? null;
            $span->start_month = $meta['start']['month'] ?? null;
            $span->start_day = $meta['start']['day'] ?? null;
        }

        if (empty($meta['still'])) {
            $span->end_year = $meta['end']['year'] ?? null;
            $span->end_month = $meta['end']['month'] ?? null;
            $span->end_day = $meta['end']['day'] ?? null;
        }

        $span->save();
    }

    private function stayMeta(?Span $span): array
    {
        $meta = $span?->metadata['echolocation'] ?? [];

        return array_merge([
            'there' => [],
            'not_there' => [],
            'start' => null,
            'end' => null,
            'always' => false,
            'still' => false,
            'start_left' => false,
            'end_left' => false,
            'start_deferred_left' => false,
            'end_deferred_left' => false,
        ], is_array($meta) ? $meta : []);
    }

    private function startIsOpen(array $meta): bool
    {
        return empty($meta['always']) && empty($meta['start']) && empty($meta['start_left']);
    }

    private function endIsOpen(array $meta): bool
    {
        return empty($meta['still']) && empty($meta['end']) && empty($meta['end_left']);
    }

    private function startIsIdentified(array $meta, Carbon $birth): bool
    {
        return ! empty($meta['always']) || ! empty($meta['start']['year']);
    }

    private function endIsIdentified(array $meta, Carbon $today): bool
    {
        return ! empty($meta['still']) || ! empty($meta['end']['year']);
    }

    private function thereDates(array $meta): Collection
    {
        return collect($meta['there'] ?? [])
            ->filter(fn ($point) => ! empty($point['from']))
            ->map(fn ($point) => Carbon::parse($point['from'])->startOfDay())
            ->sort()
            ->values();
    }

    private function knownStayWindow(array $meta): ?array
    {
        $points = collect($meta['there'] ?? [])
            ->filter(fn ($point) => ! empty($point['from']));

        if ($points->isEmpty()) {
            return null;
        }

        return [
            'from' => Carbon::parse($points->min('from'))->startOfDay(),
            'to' => Carbon::parse($points->max(fn ($point) => $point['to'] ?? $point['from']))->startOfDay(),
        ];
    }

    private function knownStayLabel(array $meta): string
    {
        $window = $this->knownStayWindow($meta);
        if (! $window) {
            return '';
        }

        if ($window['from']->equalTo($window['to'])) {
            return $window['from']->format('j F Y');
        }

        return $window['from']->format('j F Y').' to '.$window['to']->format('j F Y');
    }

    private function linePercent(Carbon $birth, Carbon $today, Carbon $date): float
    {
        $spanDays = max(1, $birth->diffInDays($today));

        return min(100, max(0, ($birth->diffInDays($date) / $spanDays) * 100));
    }

    private function fullBirthDate(Span $personalSpan): ?Carbon
    {
        if (! $personalSpan->start_year || ! $personalSpan->start_month || ! $personalSpan->start_day) {
            return null;
        }

        return Carbon::createFromDate(
            (int) $personalSpan->start_year,
            (int) $personalSpan->start_month,
            (int) $personalSpan->start_day
        )->startOfDay();
    }

    private function connectionDateWindow(Span $span, string $edge): ?array
    {
        $year = $edge === 'end' ? $span->end_year : $span->start_year;
        $month = $edge === 'end' ? $span->end_month : $span->start_month;
        $day = $edge === 'end' ? $span->end_day : $span->start_day;
        if (! $year) {
            return null;
        }

        $from = Carbon::createFromDate((int) $year, $month ? (int) $month : 1, $day ? (int) $day : 1)->startOfDay();
        if ($day) {
            $to = $from->copy();
            $precision = 'day';
        } elseif ($month) {
            $to = $from->copy()->endOfMonth()->startOfDay();
            $precision = 'month';
        } else {
            $to = Carbon::createFromDate((int) $year, 12, 31)->startOfDay();
            $precision = 'year';
        }

        return [
            'from' => $from,
            'to' => $to,
            'precision' => $precision,
        ];
    }

    private function lifePhrase(string $relation, string $edge, string $otherName): string
    {
        return match ($relation) {
            'education', 'employment' => ($edge === 'end' ? 'left ' : 'started at ').$otherName,
            'membership' => ($edge === 'end' ? 'left ' : 'joined ').$otherName,
            'has_role' => ($edge === 'end' ? 'stopped being ' : 'started as ').$otherName,
            'participation' => 'took part in '.$otherName,
            'residence' => ($edge === 'end' ? 'left ' : 'moved to ').$otherName,
            default => 'was connected to '.$otherName,
        };
    }

    private function momentWindow(array $moment): ?array
    {
        if (empty($moment['window_from']) || empty($moment['window_to'])) {
            return null;
        }

        return [
            'from' => Carbon::parse($moment['window_from'])->startOfDay(),
            'to' => Carbon::parse($moment['window_to'])->startOfDay(),
        ];
    }

    private function windowPrecision(Carbon $from, Carbon $to): string
    {
        if ($from->equalTo($to)) {
            return 'day';
        }

        if ($from->isSameMonth($to)) {
            return 'month';
        }

        return 'year';
    }

    private function windowLabel(Carbon $from, Carbon $to, string $precision): string
    {
        if ($precision === 'day') {
            return 'on '.$from->format('j F Y');
        }

        if ($precision === 'month') {
            return 'in '.$from->format('F Y');
        }

        if ($from->year === $to->year) {
            return 'in '.$from->year;
        }

        return 'between '.$from->year.' and '.$to->year;
    }

    private function momentSpanId(mixed $via): ?string
    {
        if (! is_string($via) || $via === '') {
            return null;
        }

        $id = explode(':', $via)[0];

        return preg_match('/^[0-9a-f-]{36}$/i', $id) ? $id : null;
    }

    private function momentHasFullDate(array $moment): bool
    {
        return ! empty($moment['year']) && ! empty($moment['month']) && ! empty($moment['day']);
    }

    private function momentHasFullBirthDate(array $moment): bool
    {
        return ! empty($moment['birth_year']) && ! empty($moment['birth_month']) && ! empty($moment['birth_day']);
    }

    private function momentDate(array $moment): Carbon
    {
        return Carbon::createFromDate(
            (int) $moment['year'],
            (int) $moment['month'],
            (int) $moment['day']
        )->startOfDay();
    }

    private function usedKeys(User $user): array
    {
        return array_values($user->metadata['echolocation']['used'] ?? []);
    }

    private function skippedKeys(User $user): array
    {
        return array_values($user->metadata['echolocation']['skipped'] ?? []);
    }

    private function rememberUsed(User $user, string $key): void
    {
        $metadata = $user->metadata ?? [];
        $metadata['echolocation']['used'] = array_values(array_unique(array_merge($this->usedKeys($user), [$key])));
        $user->metadata = $metadata;
        $user->save();
    }

    private function rememberSkipped(User $user, string $key): void
    {
        $metadata = $user->metadata ?? [];
        $metadata['echolocation']['skipped'] = array_values(array_unique(array_merge($this->skippedKeys($user), [$key])));
        $user->metadata = $metadata;
        $user->save();
    }
}

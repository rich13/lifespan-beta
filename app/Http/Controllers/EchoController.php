<?php

namespace App\Http\Controllers;

use App\Helpers\DateHelper;
use App\Models\Span;
use App\Models\StoredEcho;
use App\Services\EchoService;
use App\Support\SpanShowLookups;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class EchoController extends Controller
{
    public function __construct(private EchoService $echoes)
    {
    }

    public function index(): View
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $people = $this->echoes->pagePeople($personalSpan);
        $familyGroups = $this->echoes->familyRelationshipGroups($personalSpan)
            ->map(fn ($members, string $title) => [
                'title' => $title,
                'member_ids' => $members->pluck('id')->all(),
            ])
            ->values()
            ->push([
                'title' => 'Others',
                'member_ids' => [],
            ]);

        return view('echoes.index', [
            'personalSpan' => $personalSpan,
            'people' => $people,
            'familyGroups' => $familyGroups,
            'personPhotoUrls' => SpanShowLookups::firstFeaturedPhotoUrlBySpanId(
                $people->pluck('id')->all()
            ),
        ]);
    }

    public function slice(Span $person): JsonResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $date = DateHelper::getCurrentDate();
        $echoes = $this->echoes->displaySlice($user, $personalSpan, $date, $person);
        if ($echoes->isEmpty() && ! $this->echoes->pagePeople($personalSpan)->contains(fn (Span $member) => $member->id === $person->id)) {
            abort(404);
        }

        $hero = $this->echoes->heroFromEchoes($echoes, $date, $personalSpan);
        $photoUrls = SpanShowLookups::firstFeaturedPhotoUrlBySpanId(
            $echoes->flatMap(fn (array $echo) => [$echo['now']->id, $echo['then']->id])->unique()->values()->all()
        );

        return response()->json([
            'person' => [
                'id' => $person->id,
                'name' => $person->name,
                'slug' => $person->slug,
                'is_you' => $person->id === $personalSpan->id,
                'url' => route('spans.show', $person),
            ],
            'echoes' => $echoes->map(function (array $echo) use ($date, $personalSpan, $photoUrls) {
                return [
                    'identity_key' => $echo['identity_key'] ?? $this->echoes->identityKey($echo),
                    'group' => $echo['group'],
                    'sort' => $this->echoes->echoSortKey($echo, $date, $personalSpan),
                    'echo_timestamp' => $echo['echo_date']->timestamp,
                    'now_id' => $echo['now']->id,
                    'then_id' => $echo['then']->id,
                    'now' => $this->slicePerson($echo['now'], $personalSpan, $photoUrls),
                    'then' => $this->slicePerson($echo['then'], $personalSpan, $photoUrls),
                    'short_id' => $echo['short_id'] ?? null,
                    'html' => view('explore.partials.echo-item', ['echo' => $echo])->render(),
                ];
            })->values(),
            'hero' => $hero ? [
                'identity_key' => $hero['identity_key'] ?? $this->echoes->identityKey($hero),
                'sort' => $this->echoes->echoSortKey($hero, $date, $personalSpan),
                'short_id' => $hero['short_id'] ?? null,
                'html' => view('explore.partials.echo-hero', [
                    'hero' => $hero,
                    'personalSpan' => $personalSpan,
                ])->render(),
            ] : null,
        ]);
    }

    public function questions(): View
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        return view('explore.partials.echo-questions', [
            'questions' => $this->echoes->questions($user, $personalSpan),
        ]);
    }

    public function concurrent(StoredEcho $storedEcho): View
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $date = DateHelper::getCurrentDate();
        $heard = $this->echoes->hear($user, $storedEcho, $date);
        if (! $heard) {
            abort(404);
        }

        return view('explore.partials.echo-concurrent', [
            'personalSpan' => $personalSpan,
            'hero' => $heard,
            'concurrent' => $this->echoes->concurrentEvents($user, $heard),
        ]);
    }

    public function forDate(string $date): View
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        if (preg_match('/^\d{4}-\d{2}$/', $date) === 1) {
            $month = Carbon::createFromFormat('!Y-m', $date);
            if (! $month || $month->format('Y-m') !== $date) {
                abort(404);
            }

            return view('explore.partials.date-echoes', [
                'echoes' => $this->echoes->inMonth($user, $personalSpan, $month->startOfDay()),
                'dated' => true,
            ]);
        }

        $day = Carbon::createFromFormat('Y-m-d', $date);
        if (! $day || $day->format('Y-m-d') !== $date) {
            abort(404);
        }

        return view('explore.partials.date-echoes', [
            'echoes' => $this->echoes->onDate($user, $personalSpan, $day->startOfDay()),
            'dated' => false,
        ]);
    }

    public function show(StoredEcho $storedEcho): View
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $date = DateHelper::getCurrentDate();
        $heard = $this->echoes->hear($user, $storedEcho, $date);

        if (! $heard) {
            abort(404);
        }

        $photoUrls = SpanShowLookups::firstFeaturedPhotoUrlBySpanId(array_filter([
            $heard['now']->id,
            $heard['then']->id,
            $heard['event_span']?->id,
            $heard['connection_span']?->id,
        ]));

        $placeMap = null;
        $eventSpan = $heard['event_span'] ?? null;
        if ($eventSpan && $eventSpan->type_id === 'place') {
            $coordinates = $eventSpan->getCoordinates();
            if ($coordinates && isset($coordinates['latitude'], $coordinates['longitude'])) {
                $placeMap = [
                    'latitude' => $coordinates['latitude'],
                    'longitude' => $coordinates['longitude'],
                    'name' => $eventSpan->name,
                ];
            }
        }

        return view('echoes.show', [
            'personalSpan' => $personalSpan,
            'echo' => $heard,
            'connectionUrl' => $this->echoes->connectionPageUrl($heard['connection_id'] ?? null),
            'placeMap' => $placeMap,
            'concurrent' => $this->echoes->concurrentEvents($user, $heard),
            'photoUrls' => $photoUrls,
        ]);
    }

    /**
     * @param  \Illuminate\Support\Collection<string, string>  $photoUrls
     * @return array{id: string, name: string, url: string, isYou: bool, photo: string}
     */
    private function slicePerson(Span $person, Span $standingAt, \Illuminate\Support\Collection $photoUrls): array
    {
        $photo = $photoUrls->get($person->id);

        return [
            'id' => (string) $person->id,
            'name' => $person->name,
            'url' => route('spans.show', $person),
            'isYou' => $person->id === $standingAt->id,
            'photo' => is_string($photo) ? $photo : '',
        ];
    }
}

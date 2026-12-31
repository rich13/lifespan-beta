<?php

namespace App\Http\Controllers;

use App\Helpers\DateHelper;
use App\Models\StoredEcho;
use App\Services\EchoService;
use App\Support\SpanShowLookups;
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

        $date = DateHelper::getCurrentDate();
        $page = $this->echoes->page($user, $personalSpan, $date);

        return view('explore.echo', [
            'personalSpan' => $personalSpan,
            'hero' => $page['hero'],
            'now' => $page['now'],
            'comingUp' => $page['coming_up'],
            'justGone' => $page['just_gone'],
            'byPerson' => $page['by_person'],
            'personPhotoUrls' => SpanShowLookups::firstFeaturedPhotoUrlBySpanId(
                $page['by_person']->pluck('person.id')->all()
            ),
            'concurrent' => $page['concurrent'],
            'questions' => $page['questions'],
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
}

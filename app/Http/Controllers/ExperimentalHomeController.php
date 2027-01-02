<?php

namespace App\Http\Controllers;

use App\Helpers\DateHelper;
use App\Services\EchoService;
use App\Services\HomeMomentFeedService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ExperimentalHomeController extends Controller
{
    public function __construct(
        private HomeMomentFeedService $feed,
        private EchoService $echoes,
    ) {
    }

    public function show(): View|RedirectResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;
        if (! $user || ! $personalSpan) {
            return redirect()->route('home');
        }

        $date = DateHelper::getCurrentDate();
        $feeds = $this->feed->page($user, $personalSpan, $date);

        return view('home-experimental', [
            'personalSpan' => $personalSpan,
            'currentDate' => $date,
            'calendarStartMoments' => $feeds['calendar_starts'],
            'calendarEndMoments' => $feeds['calendar_ends'],
            'atYourAgeMoments' => $feeds['at_your_age'],
            'furtherAfieldMoments' => $feeds['further_afield'],
        ]);
    }

    public function echoes(): View|RedirectResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;
        if (! $user || ! $personalSpan) {
            abort(403);
        }

        $date = DateHelper::getCurrentDate();
        $page = $this->echoes->page($user, $personalSpan, $date, EchoService::LISTEN_FAMILY);

        return view('components.home.experimental-echoes', [
            'now' => $page['now']->take(5),
            'comingUp' => $page['coming_up']->take(4),
            'justGone' => $page['just_gone']->take(4),
        ]);
    }
}

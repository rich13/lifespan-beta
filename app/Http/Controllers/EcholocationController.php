<?php

namespace App\Http\Controllers;

use App\Services\EcholocationService;
use App\Services\SpanTimelineSeedService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class EcholocationController extends Controller
{
    public function __construct(private EcholocationService $echolocation)
    {
    }

    public function index(Request $request): View
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $seeds = app(SpanTimelineSeedService::class)->seedsForSpanAndViewer($personalSpan, $personalSpan);

        return view('explore.echolocation', $this->echolocation->page(
            $user,
            $personalSpan,
            $request->boolean('continue')
        ) + [
            'timelineSeed' => $seeds['timelineSeed'],
        ]);
    }

    public function answer(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $validated = $request->validate([
            'moment_key' => ['required', 'string', 'max:80'],
            'place_name' => ['required', 'string', 'max:255'],
            'place_id' => ['nullable', 'uuid', 'exists:spans,id'],
        ]);

        try {
            $this->echolocation->answer($user, $personalSpan, $validated);
        } catch (\InvalidArgumentException $e) {
            return redirect()
                ->route('explore.echolocation')
                ->withErrors(['place_name' => $e->getMessage()]);
        }

        return redirect()->route('explore.echolocation');
    }

    public function edge(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $validated = $request->validate([
            'connection_span_id' => ['required', 'uuid', 'exists:spans,id'],
            'side' => ['required', 'in:before,after'],
            'answer' => ['required', 'in:date,still,leave'],
            'day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'year' => ['nullable', 'integer', 'min:1'],
        ]);

        try {
            $this->echolocation->answerEdge($user, $personalSpan, $validated);
        } catch (\InvalidArgumentException $e) {
            return redirect()
                ->route('explore.echolocation')
                ->withErrors(['edge' => $e->getMessage()]);
        }

        return redirect()->route('explore.echolocation');
    }

    public function skip(Request $request): RedirectResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;

        if (! $user || ! $personalSpan) {
            abort(403, 'You must have a personal span to view this page.');
        }

        $validated = $request->validate([
            'moment_key' => ['required', 'string', 'max:80'],
        ]);

        try {
            $this->echolocation->skip($user, $personalSpan, $validated['moment_key']);
        } catch (\InvalidArgumentException $e) {
            return redirect()
                ->route('explore.echolocation')
                ->withErrors(['place_name' => $e->getMessage()]);
        }

        return redirect()->route('explore.echolocation');
    }

    public function places(Request $request): JsonResponse
    {
        $user = Auth::user();
        if (! $user) {
            abort(403);
        }

        $places = $this->echolocation->searchPlaces($user, (string) $request->get('q', ''));

        return response()->json([
            'places' => $places->map(fn ($place) => [
                'id' => $place->id,
                'name' => $place->name,
            ])->values(),
        ]);
    }
}

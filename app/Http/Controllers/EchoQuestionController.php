<?php

namespace App\Http\Controllers;

use App\Models\Span;
use App\Services\EcholocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EchoQuestionController extends Controller
{
    public function __construct(private EcholocationService $echolocation)
    {
    }

    public function storeResidence(Request $request): JsonResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;
        if (! $user || ! $personalSpan) {
            abort(403);
        }

        $validated = $request->validate([
            'place_name' => ['required', 'string', 'max:255'],
            'place_id' => ['nullable', 'uuid', 'exists:spans,id'],
            'window_from' => ['required', 'date'],
            'window_to' => ['nullable', 'date'],
            'via' => ['nullable', 'string', 'max:80'],
        ]);

        try {
            $stay = $this->echolocation->recordStay($user, $personalSpan, $validated);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Place saved.',
            'connection_span_id' => $stay->id,
        ]);
    }

    public function updateStay(Request $request, Span $span): JsonResponse
    {
        $user = Auth::user();
        $personalSpan = $user?->personalSpan;
        if (! $user || ! $personalSpan) {
            abort(403);
        }

        $validated = $request->validate([
            'side' => ['required', 'in:before,after'],
            'year' => ['nullable', 'integer', 'min:1'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
            'day' => ['nullable', 'integer', 'min:1', 'max:31'],
            'still' => ['nullable', 'boolean'],
        ]);

        try {
            $this->echolocation->answerStay($user, $personalSpan, $span, $validated['side'], $validated);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Date saved.',
        ]);
    }
}

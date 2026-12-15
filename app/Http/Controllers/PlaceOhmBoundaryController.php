<?php

namespace App\Http\Controllers;

use App\Models\Span;
use App\Services\PlaceGeometryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

class PlaceOhmBoundaryController extends Controller
{
    public function index(Span $span, PlaceGeometryService $geometry): JsonResponse
    {
        $this->authorizeAdmin($span);

        try {
            $choices = $geometry->earlierBoundaryChoices($span);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 502);
        }

        return response()->json([
            'success' => true,
            'boundaries' => $choices['boundaries'],
            'skipped' => $choices['skipped'],
        ]);
    }

    public function store(Request $request, Span $span, PlaceGeometryService $geometry): JsonResponse
    {
        $this->authorizeAdmin($span);

        $payload = $request->validate([
            'relation_ids' => 'required|array|min:1|max:20',
            'relation_ids.*' => 'integer',
        ]);

        try {
            $result = $geometry->importEarlierBoundaries($span, $payload['relation_ids']);
        } catch (InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 502);
        } catch (\Throwable $e) {
            Log::error('OpenHistoricalMap boundary import failed', [
                'span_id' => $span->id,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['success' => false, 'message' => 'The boundaries could not be imported.'], 500);
        }

        return response()->json([
            'success' => true,
            'message' => $result['message'],
        ]);
    }

    private function authorizeAdmin(Span $span): void
    {
        $user = Auth::user();
        if (!$user || !$user->getEffectiveAdminStatus()) {
            abort(403, 'Unauthorized');
        }

        if ($span->type_id !== 'place') {
            abort(404);
        }
    }
}

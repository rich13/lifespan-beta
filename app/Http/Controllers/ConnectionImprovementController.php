<?php

namespace App\Http\Controllers;

use App\Models\Span;
use App\Services\Ai\ConnectionWikipediaExcerpt;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConnectionImprovementController extends Controller
{
    public function __construct(private readonly ConnectionWikipediaExcerpt $excerpts) {}

    public function research(Request $request, Span $span): JsonResponse
    {
        $this->authoriseConnection($span);

        $result = $this->excerpts->research($span);

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    public function apply(Request $request, Span $span): JsonResponse
    {
        $this->authoriseConnection($span);

        $result = $this->excerpts->apply($span);

        return response()->json($result, ($result['success'] ?? false) ? 200 : 422);
    }

    private function authoriseConnection(Span $span): void
    {
        $this->authorize('update', $span);

        if ($span->type_id !== 'connection') {
            abort(404);
        }
    }
}

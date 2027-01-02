<?php

namespace App\Http\Controllers;

use App\Services\MomentSearchService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class MomentSearchController extends Controller
{
    /**
     * Search for moments (JSON API for the desktop nav Moments tab).
     */
    public function search(Request $request, MomentSearchService $momentSearch): JsonResponse
    {
        $limit = $request->integer('limit', 30);
        if ($limit < 1) {
            $limit = 30;
        }
        $limit = min($limit, 30);

        return response()->json([
            'moments' => $momentSearch->search($request, Auth::user(), $limit),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TourProgressController extends Controller
{
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'introDismissed' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
            'completed' => ['sometimes', 'boolean'],
            'index' => ['sometimes', 'integer', 'min:0'],
        ]);

        $user = $request->user();
        $tourId = config('tours.user.id');
        $state = array_merge(
            $user->getMeta('tours.'.$tourId, []),
            $validated
        );

        $user->setMeta('tours.'.$tourId, $state);
        $user->save();

        return response()->json([
            'state' => $state,
        ]);
    }
}

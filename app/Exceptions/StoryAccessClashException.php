<?php

namespace App\Exceptions;

use Illuminate\Http\Request;
use RuntimeException;

class StoryAccessClashException extends RuntimeException
{
    public function render(Request $request)
    {
        if (
            $request->expectsJson()
            || $request->ajax()
            || $request->wantsJson()
            || str_contains($request->path(), 'access-level')
            || str_contains($request->path(), 'group-permissions')
            || str_contains($request->path(), 'stories')
        ) {
            return response()->json([
                'success' => false,
                'message' => $this->getMessage(),
            ], 422);
        }

        return back()
            ->withErrors(['access_level' => $this->getMessage()])
            ->with('error', $this->getMessage());
    }
}

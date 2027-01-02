<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\ProgrammeImportService;
use App\Services\TvmazeProgrammeSource;
use Illuminate\Http\Request;

class ProgrammeImportController extends Controller
{
    public function __construct(
        private readonly ProgrammeImportService $programmeImportService,
    ) {
        $this->middleware(['auth', 'admin']);
    }

    public function index()
    {
        return view('admin.import.programme.index');
    }

    public function search(Request $request)
    {
        $validated = $request->validate([
            'query' => 'required|string|min:1|max:200',
            'source' => 'nullable|string|in:' . TvmazeProgrammeSource::KEY,
        ]);

        try {
            $shows = $this->programmeImportService->search(
                $validated['query'],
                $validated['source'] ?? TvmazeProgrammeSource::KEY
            );

            return response()->json([
                'success' => true,
                'shows' => $shows,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 502);
        }
    }

    public function preview(Request $request)
    {
        $validated = $request->validate([
            'source_id' => 'required|string|max:50',
            'source' => 'nullable|string|in:' . TvmazeProgrammeSource::KEY,
        ]);

        try {
            $preview = $this->programmeImportService->preview(
                $validated['source_id'],
                $validated['source'] ?? TvmazeProgrammeSource::KEY
            );

            return response()->json([
                'success' => true,
                'preview' => $preview,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 502);
        }
    }

    public function import(Request $request)
    {
        $validated = $request->validate([
            'source_id' => 'required|string|max:50',
            'source' => 'nullable|string|in:' . TvmazeProgrammeSource::KEY,
            'episode_ids' => 'nullable|array',
            'episode_ids.*' => 'string|max:50',
            'import_all' => 'nullable|boolean',
            'parent_span_id' => 'nullable|uuid',
            'parent_subtype' => 'nullable|string|in:programme,series',
        ]);

        $importAll = (bool) ($validated['import_all'] ?? false);
        $episodeIds = $importAll ? null : ($validated['episode_ids'] ?? []);

        if (!$importAll && $episodeIds === []) {
            return response()->json([
                'success' => false,
                'message' => 'Select at least one episode to import.',
            ], 422);
        }

        try {
            $result = $this->programmeImportService->import(
                $validated['source_id'],
                $request->user(),
                $episodeIds,
                $validated['parent_span_id'] ?? null,
                $validated['parent_subtype'] ?? 'programme',
                $validated['source'] ?? TvmazeProgrammeSource::KEY
            );

            return response()->json([
                'success' => true,
                'result' => $result,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 502);
        }
    }
}

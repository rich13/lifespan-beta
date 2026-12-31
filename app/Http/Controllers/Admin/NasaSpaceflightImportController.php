<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportNasaSpaceflightProgrammeJob;
use App\Models\ImportProgress;
use App\Services\NasaSpaceflightImportService;
use App\Services\WikidataSpaceflightService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class NasaSpaceflightImportController extends Controller
{
    public function __construct(
        private readonly NasaSpaceflightImportService $importer,
        private readonly WikidataSpaceflightService $wikidata,
    ) {
        $this->middleware(['auth', 'admin']);
    }

    public function index()
    {
        return view('admin.import.nasa.index', [
            'programmes' => $this->importer->catalogue(),
        ]);
    }

    public function programme(Request $request)
    {
        $validated = $request->validate([
            'programme_id' => 'required|string',
        ]);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->importer->previewProgramme($validated['programme_id']),
            ]);
        } catch (\Throwable $e) {
            Log::error('NASA programme preview failed', [
                'programme_id' => $validated['programme_id'],
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function mission(Request $request)
    {
        $validated = $request->validate([
            'mission_id' => 'required|string',
        ]);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->importer->previewMission($validated['mission_id']),
            ]);
        } catch (\Throwable $e) {
            Log::error('NASA mission preview failed', [
                'mission_id' => $validated['mission_id'],
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function importMission(Request $request)
    {
        $validated = $request->validate([
            'mission_id' => 'required|string',
            'programme_id' => 'nullable|string',
        ]);

        try {
            $result = $this->importer->importMission(
                $request->user(),
                $validated['mission_id'],
                $validated['programme_id'] ?? null
            );

            return response()->json([
                'success' => true,
                'message' => 'Imported '.$result['journey']->name.'.',
                'journey' => [
                    'id' => $result['journey']->id,
                    'name' => $result['journey']->name,
                    'url' => route('spans.show', $result['journey']),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error('NASA mission import failed', [
                'mission_id' => $validated['mission_id'],
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function importProgramme(Request $request)
    {
        $validated = $request->validate([
            'programme_id' => 'required|string',
        ]);

        if (! $this->wikidata->isCuratedProgramme($validated['programme_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'That programme is not in the curated NASA crewed list.',
            ], 422);
        }

        $userId = (string) $request->user()->id;
        $existing = ImportProgress::forNasaSpaceflight($userId);
        if ($existing && $existing->status === 'running') {
            return response()->json([
                'success' => true,
                'message' => 'A NASA programme import is already running.',
            ]);
        }

        ImportProgress::where('import_type', ImportNasaSpaceflightProgrammeJob::IMPORT_TYPE)
            ->where('user_id', $userId)
            ->delete();

        ImportNasaSpaceflightProgrammeJob::dispatch($userId, $validated['programme_id']);

        return response()->json([
            'success' => true,
            'message' => 'Programme import started in the background.',
        ]);
    }

    public function status(Request $request)
    {
        $progress = ImportProgress::forNasaSpaceflight((string) $request->user()->id);
        $payload = [
            'success' => true,
            'is_importing' => false,
        ];

        if ($progress && in_array($progress->status, ['running', 'completed', 'failed', 'cancelled', 'pending'], true)) {
            $payload['is_importing'] = in_array($progress->status, ['running', 'pending'], true);
            $payload['job_status'] = $progress->status;
            $payload['job_progress'] = $progress->toJobProgressArray();
        }

        return response()->json($payload);
    }

    public function cancel(Request $request)
    {
        $progress = ImportProgress::forNasaSpaceflight((string) $request->user()->id);
        if ($progress) {
            $progress->mergeProgress([
                'cancel_requested' => true,
                'status' => 'cancelled',
                'cancelled_at' => now()->toIso8601String(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'NASA programme import cancelled. If it was running, it will stop after the current mission.',
        ]);
    }
}

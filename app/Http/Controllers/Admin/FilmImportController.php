<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportFilmJob;
use App\Models\Connection;
use App\Models\ImportProgress;
use App\Models\Span;
use App\Services\FilmImportService;
use App\Services\WikidataFilmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FilmImportController extends Controller
{
    public function __construct(
        private readonly WikidataFilmService $wikidataFilmService,
        private readonly FilmImportService $filmImportService,
    ) {
        $this->middleware(['auth', 'admin']);
    }

    public function index()
    {
        $films = Span::where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'film')
            ->orderBy('name')
            ->get();

        return view('admin.import.film.index', compact('films'));
    }

    /**
     * Search for films on Wikidata
     */
    public function search(Request $request)
    {
        $request->validate([
            'query' => 'nullable|string|min:1',
            'person_id' => 'nullable|string',
            'role' => 'nullable|string|in:director,actor',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:500',
        ]);

        try {
            if ($request->has('person_id') && $request->has('role')) {
                $personId = $request->input('person_id');
                $role = $request->input('role');
                $page = $request->input('page', 1);
                $perPage = $request->input('per_page', $role === 'actor' ? 100 : 50);

                Log::info('Searching Wikidata for films by person', [
                    'person_id' => $personId,
                    'role' => $role,
                    'page' => $page,
                    'per_page' => $perPage,
                ]);

                $result = $this->wikidataFilmService->searchFilmsByPerson($personId, $role, $page, $perPage);

                $films = $this->filmImportService->annotateSearchResults($result['films'] ?? []);
                $hasMore = $result['has_more'] ?? false;

                Log::info('Films by person search results', [
                    'person_id' => $personId,
                    'role' => $role,
                    'page' => $page,
                    'per_page' => $perPage,
                    'results_count' => count($films),
                    'has_more' => $hasMore,
                ]);

                return response()->json([
                    'success' => true,
                    'films' => $films,
                    'page' => $page,
                    'per_page' => $perPage,
                    'has_more' => $hasMore,
                ])->header('Cache-Control', 'no-cache, no-store, must-revalidate')
                  ->header('Pragma', 'no-cache')
                  ->header('Expires', '0');
            }

            $query = $request->input('query');
            if (! $query) {
                return response()->json([
                    'success' => false,
                    'error' => 'Query or person_id is required',
                ], 400);
            }

            Log::info('Searching Wikidata for film', [
                'query' => $query,
            ]);

            $films = $this->filmImportService->annotateSearchResults(
                $this->wikidataFilmService->searchFilm($query)
            );

            Log::info('Film search results', [
                'query' => $query,
                'results_count' => count($films),
            ]);

            return response()->json([
                'success' => true,
                'films' => $films,
            ])->header('Cache-Control', 'no-cache, no-store, must-revalidate')
              ->header('Pragma', 'no-cache')
              ->header('Expires', '0');
        } catch (\Exception $e) {
            Log::error('Wikidata search error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Failed to search Wikidata: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get detailed film information including cast and crew
     */
    public function getDetails(Request $request)
    {
        $request->validate([
            'film_id' => 'required|string',
        ]);

        try {
            $entityId = $request->input('film_id');

            Log::info('Fetching film details from Wikidata', [
                'entity_id' => $entityId,
            ]);

            $filmDetails = $this->wikidataFilmService->getFilmDetails($entityId);

            $existingFilm = $this->filmImportService->findExistingFilm($entityId);

            $filmDetails['exists'] = $existingFilm !== null;
            $filmDetails['span_id'] = $existingFilm ? $existingFilm->id : null;

            if (isset($filmDetails['directors']) && is_array($filmDetails['directors'])) {
                foreach ($filmDetails['directors'] as &$director) {
                    $directorExists = $this->filmImportService->checkPersonExists($director['id'], $director['name']);
                    $director['exists'] = $directorExists['exists'];
                    $director['span_id'] = $directorExists['span_id'];
                    $director['state'] = $directorExists['state'] ?? null;

                    $director['connection_exists'] = false;
                    if ($existingFilm && $directorExists['span_id']) {
                        $director['connection_exists'] = Connection::where('parent_id', $directorExists['span_id'])
                            ->where('child_id', $existingFilm->id)
                            ->where('type_id', 'created')
                            ->exists();
                    }
                }
                if (! empty($filmDetails['directors'])) {
                    $filmDetails['director'] = $filmDetails['directors'][0];
                }
            } elseif ($filmDetails['director']) {
                $directorExists = $this->filmImportService->checkPersonExists($filmDetails['director']['id'], $filmDetails['director']['name']);
                $filmDetails['director']['exists'] = $directorExists['exists'];
                $filmDetails['director']['span_id'] = $directorExists['span_id'];
                $filmDetails['director']['state'] = $directorExists['state'] ?? null;

                $filmDetails['director']['connection_exists'] = false;
                if ($existingFilm && $directorExists['span_id']) {
                    $filmDetails['director']['connection_exists'] = Connection::where('parent_id', $directorExists['span_id'])
                        ->where('child_id', $existingFilm->id)
                        ->where('type_id', 'created')
                        ->exists();
                }
            }

            foreach ($filmDetails['actors'] as &$actor) {
                $actorExists = $this->filmImportService->checkPersonExists($actor['id'], $actor['name']);
                $actor['exists'] = $actorExists['exists'];
                $actor['span_id'] = $actorExists['span_id'];
                $actor['state'] = $actorExists['state'] ?? null;

                $actor['connection_exists'] = false;
                if ($existingFilm && $actorExists['span_id']) {
                    $actor['connection_exists'] = Connection::where('parent_id', $existingFilm->id)
                        ->where('child_id', $actorExists['span_id'])
                        ->where('type_id', 'features')
                        ->exists();
                }
            }

            Log::info('Retrieved film details with existence checks', [
                'entity_id' => $entityId,
                'film_title' => $filmDetails['title'],
                'film_exists' => $filmDetails['exists'],
                'has_director' => ! empty($filmDetails['director']),
                'director_exists' => $filmDetails['director']['exists'] ?? false,
                'actors_count' => count($filmDetails['actors']),
            ]);

            return response()->json([
                'success' => true,
                'film' => $filmDetails,
            ])->header('Cache-Control', 'no-cache, no-store, must-revalidate')
              ->header('Pragma', 'no-cache')
              ->header('Expires', '0');
        } catch (\Exception $e) {
            Log::error('Wikidata film details error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Failed to fetch film details: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Import a film as a span
     */
    public function import(Request $request)
    {
        $request->validate([
            'film_id' => 'required|string',
        ]);

        try {
            $entityId = $request->input('film_id');
            $user = $request->user();

            Log::info('Importing film from Wikidata', [
                'entity_id' => $entityId,
                'user_id' => $user->id,
            ]);

            return response()->json(
                $this->filmImportService->importFilm($entityId, (string) $user->id)
            );
        } catch (\Exception $e) {
            Log::error('Film import error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'Failed to import film: '.$e->getMessage(),
            ], 500);
        }
    }

    /**
     * Queue one or more films to import in the background.
     */
    public function importBackground(Request $request)
    {
        $validated = $request->validate([
            'film_id' => 'required_without:film_ids|string',
            'film_ids' => 'required_without:film_id|array|min:1|max:100',
            'film_ids.*' => 'string',
            'title' => 'nullable|string',
            'titles' => 'nullable|array',
            'titles.*' => 'nullable|string',
        ]);

        $userId = (string) $request->user()->id;
        $filmIds = $validated['film_ids'] ?? [$validated['film_id']];
        $titles = $validated['titles'] ?? [];
        if (! empty($validated['film_id']) && ! empty($validated['title'])) {
            $titles[$validated['film_id']] = $validated['title'];
        }

        $queued = [];
        $alreadyRunning = [];

        foreach (array_values(array_unique($filmIds)) as $filmId) {
            $existing = ImportProgress::forFilm($userId, $filmId);
            if ($existing && $existing->status === 'running') {
                $alreadyRunning[] = $filmId;
                continue;
            }

            $title = $titles[$filmId] ?? null;

            ImportProgress::updateOrCreate(
                [
                    'import_type' => ImportFilmJob::IMPORT_TYPE,
                    'plaque_type' => $filmId,
                    'user_id' => $userId,
                ],
                [
                    'total_items' => 1,
                    'processed_items' => 0,
                    'created_items' => 0,
                    'skipped_items' => 0,
                    'error_count' => 0,
                    'status' => 'running',
                    'started_at' => now(),
                    'completed_at' => null,
                    'error_message' => null,
                    'metadata' => [
                        'film_id' => $filmId,
                        'title' => $title,
                        'phase' => 'queued',
                        'last_activity' => now()->toIso8601String(),
                    ],
                ]
            );

            ImportFilmJob::dispatch($userId, $filmId, $title);
            $queued[] = $filmId;
        }

        $queuedCount = count($queued);
        $message = $queuedCount === 1
            ? 'Film import started in the background.'
            : $queuedCount.' film imports started in the background.';

        if ($alreadyRunning !== []) {
            $message .= ' '.count($alreadyRunning).' already running.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'queued' => $queued,
            'already_running' => $alreadyRunning,
        ]);
    }

    public function status(Request $request)
    {
        $userId = (string) $request->user()->id;

        $imports = ImportProgress::where('import_type', ImportFilmJob::IMPORT_TYPE)
            ->where('user_id', $userId)
            ->where('updated_at', '>=', now()->subDay())
            ->orderByDesc('updated_at')
            ->get()
            ->map(function (ImportProgress $progress) {
                $meta = $progress->metadata ?? [];

                return [
                    'film_id' => $progress->plaque_type,
                    'title' => $meta['title'] ?? $progress->plaque_type,
                    'status' => $progress->status,
                    'phase' => $meta['phase'] ?? $progress->status,
                    'span_id' => $meta['span_id'] ?? null,
                    'action' => $meta['action'] ?? null,
                    'message' => $meta['message'] ?? $progress->error_message,
                    'error' => $progress->error_message,
                    'updated_at' => optional($progress->updated_at)?->toIso8601String(),
                ];
            })
            ->values();

        $importedFilms = Span::where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'film')
            ->orderBy('name')
            ->get()
            ->map(function (Span $film) {
                return [
                    'id' => $film->id,
                    'name' => $film->name,
                    'start_year' => $film->start_year,
                    'wikidata_id' => $film->metadata['wikidata_id'] ?? null,
                ];
            })
            ->values();

        return response()->json([
            'success' => true,
            'imports' => $imports,
            'imported_films' => $importedFilms,
            'is_importing' => $imports->contains(fn (array $import) => $import['status'] === 'running'),
        ]);
    }
}

<?php

namespace App\Http\Controllers;

use App\Models\Span;
use App\Services\AppleMusicPlaylistImportService;
use App\Services\MusicPlaylistService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;

class AppleMusicPlaylistImportController extends Controller
{
    public function __construct(
        private readonly MusicPlaylistService $playlists,
        private readonly AppleMusicPlaylistImportService $importer,
    ) {
        $this->middleware(['auth']);
    }

    public function index()
    {
        return view('settings.import.apple-music.index', [
            'sets' => $this->importer->editableSets(Auth::user()),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'required|url|max:500',
        ]);

        try {
            $playlist = $this->playlists->fetchPlaylist($validated['url']);
            $this->rememberPlaylist($request, $playlist, $validated['url']);

            return response()->json([
                'success' => true,
                'playlist' => $playlist,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Could not preview that playlist: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function start(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'required|url|max:500',
            'set_mode' => 'required|in:none,existing,new',
            'set_id' => 'nullable|uuid',
            'set_name' => 'nullable|string|max:255',
        ]);

        try {
            $playlist = $this->cachedPlaylist($request, $validated['url'])
                ?? $this->playlists->fetchPlaylist($validated['url']);
            $this->rememberPlaylist($request, $playlist, $validated['url']);

            $set = $this->importer->resolveTargetSet(
                $request->user(),
                $validated['set_mode'],
                $validated['set_id'] ?? null,
                $validated['set_name'] ?? ($playlist['name'] ?? null)
            );

            return response()->json([
                'success' => true,
                'playlist' => $playlist,
                'set' => $set ? [
                    'id' => $set->id,
                    'name' => $set->name,
                    'url' => route('spans.show', $set),
                ] : null,
            ]);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Could not start the import: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function importTrack(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'url' => 'required|url|max:500',
            'position' => 'required|integer|min:1',
            'set_id' => 'nullable|uuid',
        ]);

        try {
            $playlist = $this->cachedPlaylist($request, $validated['url'])
                ?? $this->playlists->fetchPlaylist($validated['url']);
            $this->rememberPlaylist($request, $playlist, $validated['url']);

            $track = collect($playlist['tracks'])->firstWhere('position', $validated['position']);
            if (!$track) {
                return response()->json([
                    'success' => false,
                    'message' => 'That track is not on the playlist preview.',
                ], 422);
            }

            $set = null;
            if (!empty($validated['set_id'])) {
                $set = Span::query()->where('id', $validated['set_id'])->where('type_id', 'set')->first();
                if (!$set || !$set->isEditableBy($request->user())) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Choose a set you can edit.',
                    ], 422);
                }
            }

            $result = $this->importer->importTrack($track, $request->user(), $set);
            if (empty($result['success']) && $this->isRetryableMusicBrainzError((string) ($result['error'] ?? ''))) {
                $result['retryable'] = true;
            }

            return response()->json($result, $result['success'] ? 200 : 422);
        } catch (InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Could not import that track: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @param  array<string, mixed>  $playlist
     */
    private function rememberPlaylist(Request $request, array $playlist, ?string $requestedUrl = null): void
    {
        $identities = array_filter([
            $requestedUrl,
            $playlist['url'] ?? null,
            $playlist['id'] ?? null,
        ]);

        foreach (array_unique($identities) as $identity) {
            Cache::put($this->cacheKey($request, (string) $identity), $playlist, now()->addMinutes(30));
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cachedPlaylist(Request $request, string $url): ?array
    {
        $cached = Cache::get($this->cacheKey($request, $url));
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $parsed = $this->playlists->parsePlaylistUrl($url);
        } catch (InvalidArgumentException) {
            return null;
        }

        $cached = Cache::get($this->cacheKey($request, $parsed['url']));
        if (is_array($cached)) {
            return $cached;
        }

        $cached = Cache::get($this->cacheKey($request, $parsed['id']));

        return is_array($cached) ? $cached : null;
    }

    private function cacheKey(Request $request, string $identity): string
    {
        return 'apple_music_playlist:' . $request->user()->id . ':' . sha1($identity);
    }

    private function isRetryableMusicBrainzError(string $message): bool
    {
        $message = strtolower($message);

        return str_contains($message, 'musicbrainz')
            && (
                str_contains($message, 'failed to search')
                || str_contains($message, 'failed to fetch')
                || str_contains($message, 'failed to look up')
                || str_contains($message, 'busy')
            );
    }
}

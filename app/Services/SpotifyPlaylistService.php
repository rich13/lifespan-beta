<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class SpotifyPlaylistService
{
    /**
     * @return array{id: string, url: string}
     */
    public function parsePlaylistUrl(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);

        if (($parts['scheme'] ?? '') === '' || ($parts['host'] ?? '') === '') {
            throw new InvalidArgumentException('Please paste a full Spotify playlist URL.');
        }

        $host = strtolower($parts['host']);
        if (!in_array($host, ['open.spotify.com', 'play.spotify.com', 'www.spotify.com', 'spotify.com'], true)) {
            throw new InvalidArgumentException('That URL is not a Spotify playlist.');
        }

        $path = $parts['path'] ?? '';
        if (!preg_match('#/(?:intl-[a-z]{2}(?:-[a-z]{2})?/)?(?:embed/)?playlist/([A-Za-z0-9]+)/?$#i', $path, $matches)) {
            throw new InvalidArgumentException('Please paste a Spotify playlist URL, such as https://open.spotify.com/playlist/…');
        }

        $playlistId = $matches[1];

        return [
            'id' => $playlistId,
            'url' => 'https://open.spotify.com/playlist/' . $playlistId,
        ];
    }

    /**
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}
     */
    public function fetchPlaylist(string $url): array
    {
        $parsed = $this->parsePlaylistUrl($url);
        $embedUrl = 'https://open.spotify.com/embed/playlist/' . $parsed['id'];

        $response = Http::timeout(20)
            ->connectTimeout(8)
            ->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml',
                'Accept-Language' => 'en-GB,en;q=0.9',
            ])
            ->get($embedUrl);

        if (!$response->successful()) {
            Log::warning('Spotify playlist fetch failed', [
                'url' => $embedUrl,
                'status' => $response->status(),
            ]);
            throw new InvalidArgumentException('Could not load that Spotify playlist. Check the URL is public and try again.');
        }

        return $this->parsePlaylistHtml($response->body(), $parsed['url'], $parsed['id']);
    }

    /**
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}
     */
    public function parsePlaylistHtml(string $html, string $url, ?string $playlistId = null): array
    {
        if (!preg_match('/<script[^>]*id="__NEXT_DATA__"[^>]*>(.*?)<\/script>/s', $html, $matches)) {
            throw new InvalidArgumentException('No tracks were found on that Spotify playlist.');
        }

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true);
        $entity = $payload['props']['pageProps']['state']['data']['entity'] ?? null;
        if (!is_array($entity)) {
            throw new InvalidArgumentException('No tracks were found on that Spotify playlist.');
        }

        $tracks = [];
        foreach ($entity['trackList'] ?? [] as $item) {
            if (!is_array($item) || ($item['entityType'] ?? 'track') !== 'track') {
                continue;
            }

            $title = trim((string) ($item['title'] ?? ''));
            $artistName = $this->primaryArtist((string) ($item['subtitle'] ?? ''));
            if ($title === '' || $artistName === '') {
                continue;
            }

            $spotifyId = null;
            if (!empty($item['uri']) && preg_match('/spotify:track:([A-Za-z0-9]+)/', (string) $item['uri'], $idMatch)) {
                $spotifyId = $idMatch[1];
            }

            $tracks[] = [
                'position' => count($tracks) + 1,
                'spotify_id' => $spotifyId,
                'title' => $title,
                'artist_name' => $artistName,
                'album_name' => null,
                'duration_ms' => isset($item['duration']) ? (int) $item['duration'] : null,
                'url' => $spotifyId ? 'https://open.spotify.com/track/' . $spotifyId : null,
            ];
        }

        if ($tracks === []) {
            throw new InvalidArgumentException('No tracks were found on that Spotify playlist.');
        }

        $curator = $entity['subtitle'] ?? null;

        return [
            'id' => (string) ($entity['id'] ?? $playlistId),
            'name' => (string) ($entity['name'] ?? $entity['title'] ?? 'Spotify playlist'),
            'curator' => is_string($curator) && $curator !== '' ? $curator : null,
            'url' => $url,
            'track_count' => count($tracks),
            'tracks' => $tracks,
        ];
    }

    public function albumNameForTrack(?string $spotifyId): ?string
    {
        $spotifyId = trim((string) $spotifyId);
        if ($spotifyId === '' || !preg_match('/^[A-Za-z0-9]+$/', $spotifyId)) {
            return null;
        }

        $cacheKey = 'spotify_track_album:' . $spotifyId;
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $albumName = $this->fetchAlbumNameForTrack($spotifyId);
        if ($albumName) {
            Cache::put($cacheKey, $albumName, now()->addDay());
        }

        return $albumName;
    }

    public function albumNameFromTrackHtml(string $html): ?string
    {
        if (preg_match('/<meta[^>]+property="og:description"[^>]+content="([^"]*)"/i', $html, $matches)
            || preg_match('/<meta[^>]+content="([^"]*)"[^>]+property="og:description"/i', $html, $matches)) {
            $albumName = $this->albumNameFromDescription(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5));
            if ($albumName) {
                return $albumName;
            }
        }

        return null;
    }

    private function fetchAlbumNameForTrack(string $spotifyId): ?string
    {
        try {
            $response = Http::timeout(12)
                ->connectTimeout(8)
                ->withHeaders([
                    'User-Agent' => config('app.user_agent'),
                    'Accept' => 'text/html,application/xhtml+xml',
                    'Accept-Language' => 'en-GB,en;q=0.9',
                ])
                ->get('https://open.spotify.com/track/' . $spotifyId);
        } catch (\Throwable $e) {
            Log::warning('Spotify track album lookup failed', [
                'spotify_id' => $spotifyId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (!$response->successful()) {
            Log::warning('Spotify track album lookup returned an error', [
                'spotify_id' => $spotifyId,
                'status' => $response->status(),
            ]);

            return null;
        }

        return $this->albumNameFromTrackHtml($response->body());
    }

    private function albumNameFromDescription(string $description): ?string
    {
        $parts = array_values(array_filter(array_map('trim', explode(' · ', $description)), fn ($part) => $part !== ''));
        if (count($parts) < 3) {
            return null;
        }

        $kind = mb_strtolower($parts[count($parts) - 2]);
        if (!in_array($kind, ['song', 'single', 'ep', 'album'], true)) {
            return null;
        }

        $albumName = $parts[1] ?? '';

        return $albumName !== '' ? $albumName : null;
    }

    private function primaryArtist(string $subtitle): string
    {
        $subtitle = trim($subtitle);
        if ($subtitle === '') {
            return '';
        }

        $parts = preg_split('/\s*(?:,|&|feat\.|featuring|ft\.)\s*/i', $subtitle) ?: [];
        $primary = trim((string) ($parts[0] ?? ''));

        return $primary !== '' ? $primary : $subtitle;
    }
}

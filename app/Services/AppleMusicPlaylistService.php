<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class AppleMusicPlaylistService
{
    /**
     * @return array{storefront: ?string, id: string, url: string}
     */
    public function parsePlaylistUrl(string $url): array
    {
        $url = trim($url);
        $parts = parse_url($url);

        if (($parts['scheme'] ?? '') === '' || ($parts['host'] ?? '') === '') {
            throw new InvalidArgumentException('Please paste a full Apple Music playlist URL.');
        }

        $host = strtolower($parts['host']);
        if (!in_array($host, ['music.apple.com', 'www.music.apple.com'], true)) {
            throw new InvalidArgumentException('That URL is not an Apple Music playlist.');
        }

        $path = $parts['path'] ?? '';
        if (!preg_match('#/(?:([a-z]{2})/)?playlist/(?:[^/]+/)?(pl\.[A-Za-z0-9-]+)/?$#i', $path, $matches)) {
            throw new InvalidArgumentException('Please paste an Apple Music playlist URL, such as https://music.apple.com/gb/playlist/name/pl.u-…');
        }

        $storefront = $matches[1] !== '' ? strtolower($matches[1]) : null;
        $playlistId = $matches[2];
        $canonical = $storefront
            ? "https://music.apple.com/{$storefront}/playlist/{$playlistId}"
            : "https://music.apple.com/playlist/{$playlistId}";

        return [
            'storefront' => $storefront,
            'id' => $playlistId,
            'url' => $canonical,
        ];
    }

    /**
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}
     */
    public function fetchPlaylist(string $url): array
    {
        $parsed = $this->parsePlaylistUrl($url);
        $fetchUrl = rtrim($url, '/');

        $response = Http::timeout(20)
            ->connectTimeout(8)
            ->withHeaders([
                'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
                'Accept' => 'text/html,application/xhtml+xml',
                'Accept-Language' => 'en-GB,en;q=0.9',
            ])
            ->get($fetchUrl);

        if (!$response->successful()) {
            Log::warning('Apple Music playlist fetch failed', [
                'url' => $fetchUrl,
                'status' => $response->status(),
            ]);
            throw new InvalidArgumentException('Could not load that Apple Music playlist. Check the URL is public and try again.');
        }

        return $this->parsePlaylistHtml($response->body(), $parsed['url'], $parsed['id']);
    }

    /**
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}
     */
    public function parsePlaylistHtml(string $html, string $url, ?string $playlistId = null): array
    {
        $playlistId = $playlistId ?: ($this->parsePlaylistUrl($url)['id'] ?? null);
        $fromJson = $this->parseSerializedServerData($html, $url, $playlistId);
        if ($fromJson !== null && $fromJson['tracks'] !== []) {
            return $fromJson;
        }

        $fromMeta = $this->parseMetaSongList($html, $url, $playlistId);
        if ($fromMeta['tracks'] === []) {
            throw new InvalidArgumentException('No tracks were found on that Apple Music playlist.');
        }

        return $fromMeta;
    }

    /**
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}|null
     */
    private function parseSerializedServerData(string $html, string $url, ?string $playlistId): ?array
    {
        if (!preg_match('/<script[^>]*id="serialized-server-data"[^>]*>(.*?)<\/script>/s', $html, $matches)) {
            return null;
        }

        $payload = json_decode(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5), true);
        if (!is_array($payload)) {
            return null;
        }

        $page = $payload['data'][0]['data'] ?? null;
        if (!is_array($page)) {
            return null;
        }

        $name = 'Apple Music playlist';
        $curator = null;
        $tracks = [];

        foreach ($page['sections'] ?? [] as $section) {
            if (!is_array($section)) {
                continue;
            }

            $sectionId = (string) ($section['id'] ?? '');
            $items = $section['items'] ?? [];
            if (!is_array($items)) {
                continue;
            }

            if (str_starts_with($sectionId, 'playlist-detail-header-section') && isset($items[0]) && is_array($items[0])) {
                $header = $items[0];
                $name = (string) ($header['title'] ?? $name);
                $curator = $header['subtitleLinks'][0]['title'] ?? $curator;
                $playlistId = $header['contentDescriptor']['identifiers']['storeAdamID'] ?? $playlistId;
            }

            if (str_starts_with($sectionId, 'track-list')) {
                foreach ($items as $index => $item) {
                    if (!is_array($item) || empty($item['title'])) {
                        continue;
                    }

                    $appleId = (string) ($item['contentDescriptor']['identifiers']['storeAdamID'] ?? '');
                    $albumName = $item['tertiaryLinks'][0]['title'] ?? null;
                    $albumId = $item['tertiaryLinks'][0]['segue']['destination']['contentDescriptor']['identifiers']['storeAdamID'] ?? null;
                    $artistName = (string) ($item['artistName'] ?? ($item['subtitleLinks'][0]['title'] ?? ''));

                    $tracks[] = [
                        'position' => $index + 1,
                        'apple_id' => $appleId !== '' ? $appleId : null,
                        'title' => (string) $item['title'],
                        'artist_name' => $artistName,
                        'album_name' => is_string($albumName) ? $albumName : null,
                        'album_apple_id' => is_string($albumId) ? $albumId : null,
                        'duration_ms' => isset($item['duration']) ? (int) $item['duration'] : null,
                        'url' => $item['contentDescriptor']['url'] ?? null,
                    ];
                }
            }
        }

        if ($tracks === []) {
            return null;
        }

        return [
            'id' => (string) $playlistId,
            'name' => $name,
            'curator' => is_string($curator) ? $curator : null,
            'url' => $url,
            'track_count' => count($tracks),
            'tracks' => $tracks,
        ];
    }

    /**
     * Fallback when Apple only exposes song URLs in page metadata.
     *
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}
     */
    private function parseMetaSongList(string $html, string $url, ?string $playlistId): array
    {
        $name = 'Apple Music playlist';
        if (preg_match('/<meta[^>]*name="apple:title"[^>]*content="([^"]+)"/i', $html, $matches)) {
            $name = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
        } elseif (preg_match('/<meta[^>]*property="og:title"[^>]*content="([^"]+)"/i', $html, $matches)) {
            $name = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5);
            $name = preg_replace('/\s+on Apple Music$/i', '', $name) ?: $name;
        }

        preg_match_all('/<meta[^>]*property="music:song"[^>]*content="([^"]+)"/i', $html, $songMatches);
        $songUrls = $songMatches[1] ?? [];
        $songIds = [];
        foreach ($songUrls as $songUrl) {
            if (preg_match('#/song/[^/]+/(\d+)#', html_entity_decode($songUrl, ENT_QUOTES | ENT_HTML5), $idMatch)) {
                $songIds[] = $idMatch[1];
            }
        }

        $lookups = $this->lookupSongs($songIds, $this->storefrontFromUrl($url));
        $tracks = [];
        foreach ($songIds as $index => $songId) {
            $lookup = $lookups[$songId] ?? null;
            $tracks[] = [
                'position' => $index + 1,
                'apple_id' => $songId,
                'title' => $lookup['trackName'] ?? ('Track ' . ($index + 1)),
                'artist_name' => $lookup['artistName'] ?? '',
                'album_name' => $lookup['collectionName'] ?? null,
                'album_apple_id' => isset($lookup['collectionId']) ? (string) $lookup['collectionId'] : null,
                'duration_ms' => isset($lookup['trackTimeMillis']) ? (int) $lookup['trackTimeMillis'] : null,
                'url' => $lookup['trackViewUrl'] ?? $songUrls[$index] ?? null,
            ];
        }

        return [
            'id' => (string) $playlistId,
            'name' => $name,
            'curator' => null,
            'url' => $url,
            'track_count' => count($tracks),
            'tracks' => $tracks,
        ];
    }

    /**
     * @param  list<string>  $songIds
     * @return array<string, array<string, mixed>>
     */
    private function lookupSongs(array $songIds, ?string $storefront): array
    {
        if ($songIds === []) {
            return [];
        }

        $results = [];
        foreach (array_chunk($songIds, 50) as $chunk) {
            $response = Http::timeout(15)
                ->connectTimeout(8)
                ->withHeaders([
                    'User-Agent' => config('app.user_agent'),
                ])
                ->get('https://itunes.apple.com/lookup', [
                    'id' => implode(',', $chunk),
                    'country' => $storefront ?: 'gb',
                    'entity' => 'song',
                ]);

            if (!$response->successful()) {
                continue;
            }

            foreach ($response->json('results') ?? [] as $result) {
                if (($result['wrapperType'] ?? '') !== 'track' || empty($result['trackId'])) {
                    continue;
                }
                $results[(string) $result['trackId']] = $result;
            }
        }

        return $results;
    }

    private function storefrontFromUrl(string $url): ?string
    {
        try {
            return $this->parsePlaylistUrl($url)['storefront'];
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}

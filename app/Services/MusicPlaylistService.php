<?php

namespace App\Services;

use InvalidArgumentException;

class MusicPlaylistService
{
    public function __construct(
        private readonly AppleMusicPlaylistService $appleMusic,
        private readonly SpotifyPlaylistService $spotify,
    ) {
    }

    /**
     * @return array{id: string, url: string}
     */
    public function parsePlaylistUrl(string $url): array
    {
        return $this->serviceFor($url)->parsePlaylistUrl($url);
    }

    /**
     * @return array{id: string, name: string, curator: ?string, url: string, track_count: int, tracks: list<array<string, mixed>>}
     */
    public function fetchPlaylist(string $url): array
    {
        return $this->serviceFor($url)->fetchPlaylist($url);
    }

    private function serviceFor(string $url): AppleMusicPlaylistService|SpotifyPlaylistService
    {
        $host = strtolower((string) (parse_url(trim($url), PHP_URL_HOST) ?? ''));

        if (in_array($host, ['music.apple.com', 'www.music.apple.com'], true)) {
            return $this->appleMusic;
        }

        if (in_array($host, ['open.spotify.com', 'play.spotify.com', 'www.spotify.com', 'spotify.com'], true)) {
            return $this->spotify;
        }

        throw new InvalidArgumentException('Please paste an Apple Music or Spotify playlist URL.');
    }
}

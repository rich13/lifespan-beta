<?php

namespace Tests\Unit\Services;

use App\Services\SpotifyPlaylistService;
use InvalidArgumentException;
use Tests\TestCase;

class SpotifyPlaylistServiceTest extends TestCase
{
    public function test_parses_spotify_playlist_urls(): void
    {
        $service = new SpotifyPlaylistService();

        $parsed = $service->parsePlaylistUrl('https://open.spotify.com/playlist/6S9DWcyLb7SvGaYGUxgrvF?si=otPLOZMyQqe4e2SmqP5CPg');

        $this->assertSame('6S9DWcyLb7SvGaYGUxgrvF', $parsed['id']);
        $this->assertSame('https://open.spotify.com/playlist/6S9DWcyLb7SvGaYGUxgrvF', $parsed['url']);
    }

    public function test_rejects_non_playlist_urls(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new SpotifyPlaylistService())->parsePlaylistUrl('https://open.spotify.com/track/74rS628M7SR9SV8iOZK23l');
    }

    public function test_parses_tracks_from_embed_html(): void
    {
        $html = file_get_contents(base_path('tests/Fixtures/spotify-playlist.html'));
        $playlist = (new SpotifyPlaylistService())->parsePlaylistHtml(
            $html,
            'https://open.spotify.com/playlist/6S9DWcyLb7SvGaYGUxgrvF',
            '6S9DWcyLb7SvGaYGUxgrvF'
        );

        $this->assertSame('Space + Time', $playlist['name']);
        $this->assertSame('Richard Northover', $playlist['curator']);
        $this->assertCount(2, $playlist['tracks']);
        $this->assertSame("People's Faces - Streatham Version", $playlist['tracks'][0]['title']);
        $this->assertSame('Kae Tempest', $playlist['tracks'][0]['artist_name']);
        $this->assertSame('The Staves', $playlist['tracks'][1]['artist_name']);
        $this->assertSame('74rS628M7SR9SV8iOZK23l', $playlist['tracks'][0]['spotify_id']);
    }

    public function test_reads_the_album_name_from_a_spotify_track_page(): void
    {
        $html = '<meta property="og:description" content="Kae Tempest · People&#x27;s Faces (Streatham Version) · Song · 2019"/>';

        $albumName = (new SpotifyPlaylistService())->albumNameFromTrackHtml($html);

        $this->assertSame("People's Faces (Streatham Version)", $albumName);
    }
}

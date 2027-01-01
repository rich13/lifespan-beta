<?php

namespace Tests\Unit\Services;

use App\Services\AppleMusicPlaylistService;
use InvalidArgumentException;
use Tests\TestCase;

class AppleMusicPlaylistServiceTest extends TestCase
{
    public function test_parses_apple_music_playlist_urls(): void
    {
        $service = new AppleMusicPlaylistService();

        $parsed = $service->parsePlaylistUrl('https://music.apple.com/gb/playlist/desert-island-discs/pl.u-0zAT29LGG');

        $this->assertSame('gb', $parsed['storefront']);
        $this->assertSame('pl.u-0zAT29LGG', $parsed['id']);
    }

    public function test_rejects_non_playlist_urls(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new AppleMusicPlaylistService())->parsePlaylistUrl('https://music.apple.com/gb/album/gish/1');
    }

    public function test_parses_tracks_from_playlist_html(): void
    {
        $html = file_get_contents(base_path('tests/Fixtures/apple-music-playlist.html'));
        $playlist = (new AppleMusicPlaylistService())->parsePlaylistHtml(
            $html,
            'https://music.apple.com/gb/playlist/pl.u-0zAT29LGG',
            'pl.u-0zAT29LGG'
        );

        $this->assertSame('Desert Island Discs', $playlist['name']);
        $this->assertSame('Richard Northover', $playlist['curator']);
        $this->assertCount(1, $playlist['tracks']);
        $this->assertSame('Landslide', $playlist['tracks'][0]['title']);
        $this->assertSame('The Smashing Pumpkins', $playlist['tracks'][0]['artist_name']);
        $this->assertSame('Gish', $playlist['tracks'][0]['album_name']);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Support\YoutubeVideoUrl;
use PHPUnit\Framework\TestCase;

final class YoutubeVideoUrlTest extends TestCase
{
    public function test_reads_ids_from_common_youtube_urls(): void
    {
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('https://www.youtube.com/watch?v=PvHroaq76jk'));
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('https://youtu.be/PvHroaq76jk'));
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('https://www.youtube.com/embed/PvHroaq76jk'));
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('https://www.youtube.com/shorts/PvHroaq76jk'));
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('https://m.youtube.com/watch?v=PvHroaq76jk&t=12s'));
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('youtube.com/watch?v=PvHroaq76jk'));
        $this->assertSame('PvHroaq76jk', YoutubeVideoUrl::videoId('PvHroaq76jk'));
    }

    public function test_rejects_non_youtube_links(): void
    {
        $this->assertNull(YoutubeVideoUrl::videoId('https://vimeo.com/123456'));
        $this->assertNull(YoutubeVideoUrl::videoId('https://www.youtube.com/watch?v=short'));
        $this->assertNull(YoutubeVideoUrl::videoId(''));
        $this->assertNull(YoutubeVideoUrl::videoId(null));
    }

    public function test_canonical_url_uses_the_watch_link(): void
    {
        $this->assertSame(
            'https://www.youtube.com/watch?v=PvHroaq76jk',
            YoutubeVideoUrl::canonicalUrl('PvHroaq76jk')
        );
    }

    public function test_embed_url_uses_the_youtube_embed_link(): void
    {
        $this->assertSame(
            'https://www.youtube.com/embed/PvHroaq76jk',
            YoutubeVideoUrl::embedUrl('PvHroaq76jk')
        );
    }
}

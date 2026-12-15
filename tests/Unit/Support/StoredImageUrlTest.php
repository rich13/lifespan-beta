<?php

namespace Tests\Unit\Support;

use App\Models\Span;
use App\Services\ImageStorageService;
use App\Support\StoredImageUrl;
use Tests\TestCase;

class StoredImageUrlTest extends TestCase
{
    public function test_external_photo_urls_are_left_unchanged(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => 'https://live.staticflickr.com/1/photo_s.jpg',
                'large_url' => 'https://live.staticflickr.com/1/photo_l.jpg',
            ],
        ]);

        $this->assertSame(
            'https://live.staticflickr.com/1/photo_s.jpg',
            StoredImageUrl::forSpan($photo, 'thumbnail')
        );
        $this->assertSame(
            'https://live.staticflickr.com/1/photo_l.jpg',
            StoredImageUrl::forSpan($photo, 'large')
        );
    }

    public function test_uploaded_photos_use_the_proxy_even_when_a_signed_url_is_stored(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
                'filename' => 'abc.jpg',
                'thumbnail_url' => 'https://example.r2.cloudflarestorage.com/photos/thumbnail/abc.jpg?X-Amz-Algorithm=AWS4-HMAC-SHA256&X-Amz-Expires=3600&X-Amz-Signature=dead',
            ],
        ]);

        $url = StoredImageUrl::forSpan($photo, 'thumbnail');

        $this->assertStringContainsString('/images/'.$photo->id.'/thumbnail', $url);
        $this->assertStringNotContainsString('X-Amz-Signature', $url);
    }

    public function test_a_saved_proxy_url_on_the_wrong_host_is_rebuilt(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'filename' => 'abc.jpg',
                'thumbnail_url' => 'http://localhost/images/00000000-0000-0000-0000-000000000000/thumbnail',
            ],
        ]);

        $url = StoredImageUrl::forSpan($photo, 'medium');

        $this->assertStringContainsString('/images/'.$photo->id.'/medium', $url);
        $this->assertStringNotContainsString('00000000-0000-0000-0000-000000000000', $url);
    }

    public function test_refresh_rewrites_stored_urls_to_the_proxy(): void
    {
        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
                'filename' => 'abc.jpg',
                'thumbnail_url' => 'https://example.r2.cloudflarestorage.com/photos/thumbnail/abc.jpg?X-Amz-Signature=dead',
                'large_url' => 'https://example.r2.cloudflarestorage.com/photos/large/abc.jpg?X-Amz-Signature=dead',
            ],
        ]);

        app(ImageStorageService::class)->refreshSpanUrls($photo->fresh());
        $photo->refresh();

        $this->assertStringContainsString('/images/'.$photo->id.'/thumbnail', $photo->metadata['thumbnail_url']);
        $this->assertStringContainsString('/images/'.$photo->id.'/large', $photo->metadata['large_url']);
        $this->assertStringNotContainsString('X-Amz-Signature', $photo->metadata['thumbnail_url']);
    }
}

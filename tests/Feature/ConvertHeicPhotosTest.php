<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Services\HeicConverter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConvertHeicPhotosTest extends TestCase
{
    public function test_heic_detection_accepts_iphone_uploads(): void
    {
        $converter = new HeicConverter();

        $this->assertTrue($converter->isHeic('image/heic', 'heic'));
        $this->assertTrue($converter->isHeic('application/octet-stream', 'HEIC'));
        $this->assertTrue($converter->isHeic('image/heif', 'heif'));
        $this->assertFalse($converter->isHeic('image/jpeg', 'jpg'));
        $this->assertSame('photo.jpg', $converter->jpegFilename('photo.HEIC'));
    }

    public function test_command_replaces_a_stored_heic_with_jpeg_derivatives(): void
    {
        Storage::fake('r2');
        $this->app->instance(HeicConverter::class, new FakeHeicConverter());

        $photo = Span::factory()->create([
            'type_id' => 'thing',
            'name' => 'Phone snap',
            'metadata' => [
                'subtype' => 'photo',
                'upload_source' => 'direct_upload',
                'filename' => 'abc.heic',
                'mime_type' => 'image/heic',
                'file_size' => 20,
            ],
        ]);

        Storage::disk('r2')->put('photos/original/abc.heic', 'not-a-real-heic');
        Storage::disk('r2')->put('photos/thumbnail/abc.heic', 'not-a-real-heic');

        $this->artisan('photos:convert-heic', ['--span-id' => $photo->id])
            ->expectsOutputToContain('Converted 1')
            ->assertSuccessful();

        $photo->refresh();

        $this->assertSame('abc.jpg', $photo->metadata['filename']);
        $this->assertSame('image/jpeg', $photo->metadata['mime_type']);
        $this->assertSame('image/heic', $photo->metadata['original_mime_type']);
        $this->assertFalse(Storage::disk('r2')->exists('photos/original/abc.heic'));
        $this->assertFalse(Storage::disk('r2')->exists('photos/thumbnail/abc.heic'));
        $this->assertTrue(Storage::disk('r2')->exists('photos/original/abc.jpg'));
        $this->assertTrue(Storage::disk('r2')->exists('photos/thumbnail/abc.jpg'));
        $this->assertStringStartsWith("\xFF\xD8", Storage::disk('r2')->get('photos/thumbnail/abc.jpg'));
    }
}

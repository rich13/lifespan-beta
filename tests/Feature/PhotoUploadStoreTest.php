<?php

namespace Tests\Feature;

use App\Exceptions\ImageStorageException;
use App\Models\Span;
use App\Models\User;
use App\Services\ImageStorageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhotoUploadStoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('filesystems.disks.r2.key', 'testing-key');
        Config::set('filesystems.disks.r2.secret', 'testing-secret');
        Storage::fake('r2');
    }

    public function test_a_successful_upload_creates_a_photo_with_readable_files(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->post(route('settings.upload.photos.store'), [
            'photos' => [UploadedFile::fake()->image('holiday.jpg', 400, 300)],
            'access_level' => 'private',
        ]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $photo = Span::query()
            ->where('owner_id', $user->id)
            ->where('type_id', 'thing')
            ->first();

        $this->assertNotNull($photo);
        $this->assertSame('photo', $photo->metadata['subtype'] ?? null);

        $filename = $photo->metadata['filename'] ?? null;
        $this->assertNotEmpty($filename);

        foreach (['original', 'large', 'medium', 'thumbnail'] as $size) {
            $this->assertTrue(Storage::disk('r2')->exists('photos/'.$size.'/'.$filename));
        }
    }

    public function test_a_failed_store_does_not_create_a_photo_record(): void
    {
        $user = User::factory()->create();

        $this->mock(ImageStorageService::class, function ($mock) {
            $mock->shouldReceive('storeImage')
                ->once()
                ->andThrow(new ImageStorageException('The photo could not be saved to image storage.'));
        });

        $response = $this->actingAs($user)->post(route('settings.upload.photos.store'), [
            'photos' => [UploadedFile::fake()->image('holiday.jpg', 400, 300)],
            'access_level' => 'private',
        ]);

        $response->assertStatus(500);
        $response->assertJson([
            'success' => false,
            'message' => 'Failed to upload holiday.jpg: The photo could not be saved to image storage.',
        ]);

        $this->assertSame(
            0,
            Span::query()
                ->where('owner_id', $user->id)
                ->where('type_id', 'thing')
                ->count()
        );
    }
}

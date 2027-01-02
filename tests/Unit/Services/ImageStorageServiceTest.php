<?php

namespace Tests\Unit\Services;

use App\Exceptions\ImageStorageException;
use App\Services\ImageStorageService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToCheckFileExistence;
use Mockery;
use Tests\TestCase;

class ImageStorageServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Config::set('filesystems.disks.r2.key', 'testing-key');
        Config::set('filesystems.disks.r2.secret', 'testing-secret');
        Storage::fake('r2');
    }

    public function test_store_image_writes_every_size_that_the_proxy_will_read(): void
    {
        $file = UploadedFile::fake()->image('holiday.jpg', 400, 300);

        $stored = app(ImageStorageService::class)->storeImage($file, 'holiday.jpg');

        $this->assertSame('holiday.jpg', $stored['filename']);

        foreach (['original', 'large', 'medium', 'thumbnail'] as $size) {
            $this->assertTrue(
                Storage::disk('r2')->exists('photos/'.$size.'/holiday.jpg'),
                "Expected photos/{$size}/holiday.jpg to be stored"
            );
        }
    }

    public function test_store_image_throws_when_r2_rejects_the_original_write(): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->andReturn(false);
        $disk->shouldReceive('put')->never();
        Storage::shouldReceive('disk')->with('r2')->andReturn($disk);

        $file = UploadedFile::fake()->image('holiday.jpg', 400, 300);

        $this->expectException(ImageStorageException::class);
        $this->expectExceptionMessage('The photo could not be saved to image storage.');

        app(ImageStorageService::class)->storeImage($file, 'holiday.jpg');
    }

    public function test_store_image_throws_when_r2_cannot_confirm_the_written_file(): void
    {
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->andReturn('photos/original/holiday.jpg');
        $disk->shouldReceive('exists')->andThrow(
            UnableToCheckFileExistence::forLocation('photos/original/holiday.jpg')
        );
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::shouldReceive('disk')->with('r2')->andReturn($disk);

        $file = UploadedFile::fake()->image('holiday.jpg', 400, 300);

        $this->expectException(ImageStorageException::class);
        $this->expectExceptionMessage('The photo could not be confirmed in image storage.');

        app(ImageStorageService::class)->storeImage($file, 'holiday.jpg');
    }

    public function test_store_image_throws_when_r2_rejects_a_resized_copy(): void
    {
        $written = [];

        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->andReturnUsing(function ($directory, $file, $name) use (&$written) {
            $path = $directory.'/'.$name;
            $written[$path] = true;

            return $path;
        });
        $disk->shouldReceive('put')->andReturn(false);
        $disk->shouldReceive('exists')->andReturnUsing(function ($path) use (&$written) {
            return isset($written[$path]);
        });
        $disk->shouldReceive('delete')->andReturn(true);
        Storage::shouldReceive('disk')->with('r2')->andReturn($disk);

        $file = UploadedFile::fake()->image('holiday.jpg', 400, 300);

        $this->expectException(ImageStorageException::class);
        $this->expectExceptionMessage('The photo could not be saved to image storage.');

        app(ImageStorageService::class)->storeImage($file, 'holiday.jpg');
    }
}

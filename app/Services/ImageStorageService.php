<?php

namespace App\Services;

use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\ImageManager;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;

class ImageStorageService
{
    protected $disk;
    protected $basePath;
    protected $imageManager;

    public function __construct(private HeicConverter $heicConverter = new HeicConverter())
    {
        $this->disk = 'r2'; // Use R2 for image storage
        $this->basePath = 'photos';
        $this->imageManager = new ImageManager(new GdDriver());
    }

    /**
     * Store an uploaded image and generate thumbnails
     */
    public function storeImage(UploadedFile $file, string $filename = null): array
    {
        // Verify R2 configuration when actually storing images
        if (!config('filesystems.disks.r2.key') || !config('filesystems.disks.r2.secret')) {
            throw new \Exception('R2 configuration is missing. Please set R2_ACCESS_KEY_ID and R2_SECRET_ACCESS_KEY in your .env file.');
        }
        
        $temporaryJpeg = null;

        try {
            $prepared = $this->ensureJpeg($file);
            $file = $prepared['file'];
            $temporaryJpeg = $prepared['temporary'];
            $sourceMime = $prepared['source_mime'];

            $filename = $filename ?: $this->generateFilename($file);
            $originalPath = $this->basePath . '/original/' . $filename;

            \Log::info('Storing image', [
                'filename' => $filename,
                'original_path' => $originalPath,
                'disk' => $this->disk,
                'original_mime_type' => $sourceMime,
            ]);

            $originalUrl = Storage::disk($this->disk)->putFileAs(
                dirname($originalPath),
                $file,
                basename($originalPath)
            );

            \Log::info('Original file stored', ['url' => $originalUrl]);

            // Derivatives are stored beside the original. Display URLs are the
            // image proxy, built once the span id exists, so nothing expiring
            // is written onto the span.
            $this->generateImageSizes($file, $filename);

            return [
                'filename' => $filename,
                'file_size' => $file->getSize(),
                'mime_type' => $file->getMimeType() ?: 'image/jpeg',
                'original_mime_type' => $sourceMime,
            ];
        } catch (\Exception $e) {
            \Log::error('Image storage failed', [
                'filename' => $file->getClientOriginalName(),
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            throw $e;
        } finally {
            if (is_string($temporaryJpeg) && is_file($temporaryJpeg)) {
                @unlink($temporaryJpeg);
            }
        }
    }

    /**
     * Replace a stored HEIC photo with JPEG original and resized copies.
     *
     * @return array{filename: string, file_size: int, mime_type: string}
     */
    public function replaceHeicWithJpeg(string $filename): array
    {
        $disk = Storage::disk($this->disk);
        $originalPath = $this->basePath.'/original/'.$filename;

        if (! $disk->exists($originalPath)) {
            throw new \RuntimeException("Original HEIC file was not found at {$originalPath}");
        }

        $tempHeic = tempnam(sys_get_temp_dir(), 'heic-src-');
        $jpegPath = null;

        try {
            file_put_contents($tempHeic, $disk->get($originalPath));
            $jpegPath = $this->heicConverter->convertToJpeg($tempHeic);
            $newFilename = $this->heicConverter->jpegFilename($filename);
            $jpegSize = filesize($jpegPath) ?: 0;

            $disk->putFileAs(
                $this->basePath.'/original',
                new File($jpegPath),
                $newFilename
            );

            $uploaded = new UploadedFile($jpegPath, $newFilename, 'image/jpeg', null, true);
            $this->generateImageSizes($uploaded, $newFilename);

            return [
                'filename' => $newFilename,
                'file_size' => $jpegSize,
                'mime_type' => 'image/jpeg',
            ];
        } finally {
            if (is_string($tempHeic) && is_file($tempHeic)) {
                @unlink($tempHeic);
            }
            if (is_string($jpegPath) && is_file($jpegPath)) {
                @unlink($jpegPath);
            }
        }
    }

    /**
     * A JPEG already stored for this HEIC filename, when the photo record has not caught up.
     *
     * @return array{filename: string, file_size: int, mime_type: string}|null
     */
    public function existingJpegFor(string $filename): ?array
    {
        $jpegName = $this->heicConverter->jpegFilename($filename);
        $path = $this->basePath.'/original/'.$jpegName;
        $disk = Storage::disk($this->disk);

        if (! $disk->exists($path)) {
            return null;
        }

        $size = $disk->size($path);

        return [
            'filename' => $jpegName,
            'file_size' => is_int($size) ? $size : 0,
            'mime_type' => 'image/jpeg',
        ];
    }

    public function originalExists(string $filename): bool
    {
        return Storage::disk($this->disk)->exists($this->basePath.'/original/'.$filename);
    }

    /**
     * @return array{file: UploadedFile, source_mime: string, temporary: ?string}
     */
    private function ensureJpeg(UploadedFile $file): array
    {
        $sourceMime = $file->getMimeType() ?: ($file->getClientMimeType() ?: 'application/octet-stream');

        if (! $this->heicConverter->isHeic($sourceMime, $file->getClientOriginalExtension())) {
            return [
                'file' => $file,
                'source_mime' => $sourceMime,
                'temporary' => null,
            ];
        }

        $jpegPath = $this->heicConverter->convertToJpeg($file->getRealPath());
        $jpegName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME).'.jpg';

        return [
            'file' => new UploadedFile($jpegPath, $jpegName, 'image/jpeg', null, true),
            'source_mime' => $sourceMime !== '' ? $sourceMime : 'image/heic',
            'temporary' => $jpegPath,
        ];
    }

    /**
     * Generate different image sizes
     */
    protected function generateImageSizes(UploadedFile $file, string $filename): void
    {
        try {
            \Log::info('Generating image sizes', ['filename' => $filename]);
            
            // Check if GD functions are available
            if (!function_exists('imagecreatefromjpeg')) {
                \Log::warning('GD functions not available, storing original image only');
                $this->storeOriginalOnly($file, $filename);

                return;
            }
            
            $image = $this->imageManager->read($file);
            
            $sizes = [
                'large' => [1200, 1200],
                'medium' => [600, 600],
                'thumbnail' => [200, 200],
            ];

            foreach ($sizes as $size => $dimensions) {
                \Log::info('Processing size', ['size' => $size, 'dimensions' => $dimensions]);

                $resized = $image->scaleDown($dimensions[0], $dimensions[1]);

                $path = $this->basePath . '/' . $size . '/' . $filename;
                Storage::disk($this->disk)->put($path, $resized->encode());

                \Log::info('Size processed', ['size' => $size, 'path' => $path]);
            }
        } catch (\Exception $e) {
            \Log::error('Image size generation failed', [
                'filename' => $filename,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
            
            // Fallback to storing original only
            \Log::info('Falling back to storing original image only');
            $this->storeOriginalOnly($file, $filename);
        }
    }

    protected function storeOriginalOnly(UploadedFile $file, string $filename): void
    {
        $sizes = ['large', 'medium', 'thumbnail'];

        foreach ($sizes as $size) {
            $path = $this->basePath . '/' . $size . '/' . $filename;
            Storage::disk($this->disk)->putFileAs(
                dirname($path),
                $file,
                basename($path)
            );
        }
    }

    /**
     * Generate a unique filename
     */
    protected function generateFilename(UploadedFile $file): string
    {
        $extension = $file->getClientOriginalExtension();
        return Str::uuid() . '.' . $extension;
    }

    /**
     * Delete an image and all its variants
     */
    public function deleteImage(string $filename): bool
    {
        $sizes = ['original', 'large', 'medium', 'thumbnail'];
        $deleted = true;

        foreach ($sizes as $size) {
            $path = $this->basePath . '/' . $size . '/' . $filename;
            if (Storage::disk($this->disk)->exists($path)) {
                $deleted = $deleted && Storage::disk($this->disk)->delete($path);
            }
        }

        return $deleted;
    }

    /**
     * Get the storage disk being used
     */
    public function getDisk(): string
    {
        return $this->disk;
    }

    /**
     * Point a stored photo at the image proxy.
     *
     * The proxy reads the file from R2 on each request, so the URL does not
     * expire and does not depend on a signed R2 link saved in metadata.
     */
    public function refreshSpanUrls(\App\Models\Span $span): void
    {
        $metadata = $span->metadata ?? [];
        $filename = $metadata['filename'] ?? null;

        if (!$filename) {
            \Log::warning('No filename found in span metadata for URL refresh', [
                'span_id' => $span->id,
                'span_name' => $span->name
            ]);
            return;
        }

        foreach (['original', 'large', 'medium', 'thumbnail'] as $size) {
            $metadata[$size . '_url'] = route('images.proxy', [
                'spanId' => $span->id,
                'size' => $size,
            ]);
        }

        $span->metadata = $metadata;
        $span->save();

        \Log::info('Rewrote photo URLs to the image proxy', [
            'span_id' => $span->id,
            'filename' => $filename
        ]);
    }
}

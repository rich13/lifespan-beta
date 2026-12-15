<?php

namespace App\Services;

use App\Models\Span;
use Illuminate\Support\Collection;

class HeicPhotoConversion
{
    public function __construct(
        private ImageStorageService $images,
        private HeicConverter $converter,
    ) {}

    /**
     * @return Collection<int, Span>
     */
    public function pending(?string $spanId = null): Collection
    {
        return Span::query()
            ->where('type_id', 'thing')
            ->whereJsonContains('metadata->upload_source', 'direct_upload')
            ->where(function ($query) {
                $query->where('metadata->mime_type', 'image/heic')
                    ->orWhere('metadata->mime_type', 'image/heif')
                    ->orWhere('metadata->mime_type', 'image/heic-sequence')
                    ->orWhere('metadata->mime_type', 'image/heif-sequence');
            })
            ->when($spanId, fn ($query) => $query->where('id', $spanId))
            ->orderBy('name')
            ->get();
    }

    /**
     * @return Collection<int, array{span: Span, filename: string, action: string, jpeg_filename: ?string}>
     */
    public function plan(?string $spanId = null): Collection
    {
        return $this->pending($spanId)->map(function (Span $photo) {
            $filename = $photo->metadata['filename'] ?? '';
            $filename = is_string($filename) ? $filename : '';
            $existing = $filename !== '' ? $this->images->existingJpegFor($filename) : null;
            $heicExists = $filename !== '' && $this->images->originalExists($filename);

            $action = match (true) {
                $existing !== null => 'relink',
                $heicExists => 'convert',
                default => 'missing',
            };

            return [
                'span' => $photo,
                'filename' => $filename,
                'action' => $action,
                'jpeg_filename' => $existing['filename'] ?? ($filename !== '' ? $this->converter->jpegFilename($filename) : null),
            ];
        });
    }

    /**
     * @return array{converted: int, relinked: int, failed: int, errors: list<string>}
     */
    public function apply(?string $spanId = null): array
    {
        $converted = 0;
        $relinked = 0;
        $failed = 0;
        $errors = [];

        foreach ($this->plan($spanId) as $row) {
            $photo = $row['span'];
            $filename = $row['filename'];

            if ($filename === '' || $row['action'] === 'missing') {
                $failed++;
                $errors[] = "{$photo->name} has no HEIC file in storage.";

                continue;
            }

            try {
                $replacement = $row['action'] === 'relink'
                    ? $this->images->existingJpegFor($filename)
                    : $this->images->replaceHeicWithJpeg($filename);

                if ($replacement === null) {
                    throw new \RuntimeException('JPEG replacement was not found.');
                }

                $metadata = $photo->metadata ?? [];
                $metadata['original_mime_type'] = $metadata['original_mime_type'] ?? ($metadata['mime_type'] ?? 'image/heic');
                $metadata['filename'] = $replacement['filename'];
                $metadata['mime_type'] = $replacement['mime_type'];
                $metadata['file_size'] = $replacement['file_size'];
                $photo->metadata = $metadata;
                $photo->save();

                if ($replacement['filename'] !== $filename) {
                    $this->images->deleteImage($filename);
                }

                if ($row['action'] === 'relink') {
                    $relinked++;
                } else {
                    $converted++;
                }
            } catch (\Throwable $exception) {
                $failed++;
                $errors[] = "{$photo->name}: {$exception->getMessage()}";
            }
        }

        return compact('converted', 'relinked', 'failed', 'errors');
    }
}

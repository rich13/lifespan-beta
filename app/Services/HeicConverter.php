<?php

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Process;

class HeicConverter
{
    public function isHeic(?string $mimeType, ?string $extension): bool
    {
        $extension = strtolower(ltrim((string) $extension, '.'));
        $mimeType = strtolower((string) $mimeType);

        return in_array($extension, ['heic', 'heif'], true)
            || in_array($mimeType, [
                'image/heic',
                'image/heif',
                'image/heic-sequence',
                'image/heif-sequence',
            ], true);
    }

    /**
     * Decode a HEIC or HEIF file to a temporary JPEG.
     *
     * The caller deletes the returned file when it has been stored.
     */
    public function convertToJpeg(string $sourcePath): string
    {
        $destination = sys_get_temp_dir().'/'.uniqid('heic-', true).'.jpg';

        $process = new Process([
            'heif-convert',
            '--quiet',
            '--quality',
            '90',
            $sourcePath,
            $destination,
        ]);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful() || ! is_file($destination)) {
            @unlink($destination);

            throw new RuntimeException(
                'HEIC conversion failed. heif-convert (libheif-examples) must be installed. '
                .trim($process->getErrorOutput()."\n".$process->getOutput())
            );
        }

        return $destination;
    }

    public function jpegFilename(string $filename): string
    {
        return pathinfo($filename, PATHINFO_FILENAME).'.jpg';
    }
}

<?php

namespace App\Support;

use App\Models\Span;

/**
 * Display URL for a span image.
 *
 * Files we uploaded live in R2 and are served by the image proxy. Those proxy
 * URLs are built when the page renders, so a saved link cannot expire or point
 * at an old host. External images (Flickr, Wikimedia, and so on) keep the URL
 * stored on the span.
 */
final class StoredImageUrl
{
    public const SIZES = ['original', 'large', 'medium', 'thumbnail'];

    public static function forSpan(?Span $span, string $size = 'thumbnail'): ?string
    {
        if (! $span) {
            return null;
        }

        $metadata = is_array($span->metadata) ? $span->metadata : [];
        $size = in_array($size, self::SIZES, true) ? $size : 'medium';

        if (self::isR2Backed($metadata)) {
            return route('images.proxy', ['spanId' => $span->id, 'size' => $size]);
        }

        $stored = self::storedUrl($metadata, $size);
        if ($stored) {
            return $stored;
        }

        if (self::filename($metadata) !== null) {
            return route('images.proxy', ['spanId' => $span->id, 'size' => $size]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function isR2Backed(array $metadata): bool
    {
        if (self::filename($metadata) === null) {
            return false;
        }

        if (($metadata['upload_source'] ?? null) === 'direct_upload') {
            return true;
        }

        foreach (['original_url', 'large_url', 'medium_url', 'thumbnail_url'] as $key) {
            $url = $metadata[$key] ?? null;
            if (is_string($url) && $url !== '' && self::isUnstableStoredUrl($url)) {
                return true;
            }
        }

        return false;
    }

    public static function isUnstableStoredUrl(string $url): bool
    {
        if (! preg_match('#^https?://#i', $url)) {
            return true;
        }

        if (str_contains($url, 'X-Amz-Signature')
            || str_contains($url, 'X-Amz-Algorithm')
            || str_contains($url, 'X-Amz-Expires')) {
            return true;
        }

        $path = parse_url($url, PHP_URL_PATH) ?? '';

        return (bool) preg_match(
            '#/images/[0-9a-fA-F-]{36}/(original|large|medium|thumbnail)/?$#',
            $path
        );
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function storedUrl(array $metadata, string $size): ?string
    {
        $order = match ($size) {
            'original' => ['original_url', 'large_url', 'medium_url', 'thumbnail_url', 'image_url'],
            'large' => ['large_url', 'original_url', 'medium_url', 'thumbnail_url', 'image_url'],
            'medium' => ['medium_url', 'large_url', 'thumbnail_url', 'original_url', 'image_url'],
            default => ['thumbnail_url', 'medium_url', 'large_url', 'original_url', 'image_url'],
        };

        foreach ($order as $key) {
            $url = $metadata[$key] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function filename(array $metadata): ?string
    {
        $filename = $metadata['filename'] ?? null;

        return is_string($filename) && $filename !== '' ? $filename : null;
    }
}

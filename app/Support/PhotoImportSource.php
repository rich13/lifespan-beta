<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Span;

/**
 * Origin and original page URL for an imported photo.
 */
final class PhotoImportSource
{
    /**
     * @return array{
     *     label: ?string,
     *     url: ?string,
     *     extra_links: list<array{label: string, url: string}>
     * }
     */
    public static function forSpan(?Span $span): array
    {
        if (! $span) {
            return self::empty();
        }

        $metadata = is_array($span->metadata) ? $span->metadata : [];
        $sources = is_array($span->sources) ? $span->sources : [];

        $url = self::originalUrl($metadata, $sources);
        $label = self::label($metadata, $url);
        $extraLinks = self::extraLinks($sources, $url);

        return [
            'label' => $label,
            'url' => $url,
            'extra_links' => $extraLinks,
        ];
    }

    public static function hasImportDetails(?Span $span): bool
    {
        $source = self::forSpan($span);

        return $source['label'] !== null
            || $source['url'] !== null
            || $source['extra_links'] !== [];
    }

    public static function isDirectUpload(?Span $span): bool
    {
        if (! $span) {
            return false;
        }

        $metadata = is_array($span->metadata) ? $span->metadata : [];

        return ($metadata['upload_source'] ?? null) === 'direct_upload';
    }

    public static function uploaderSpan(?Span $span): ?Span
    {
        if (! $span) {
            return null;
        }

        $metadata = is_array($span->metadata) ? $span->metadata : [];
        $creatorId = self::nullableString($metadata['creator'] ?? null);
        if ($creatorId !== null) {
            $creator = Span::query()->find($creatorId);
            if ($creator) {
                return $creator;
            }
        }

        $span->loadMissing('owner.personalSpan');

        return $span->owner?->personalSpan;
    }

    public static function uploaderName(?Span $span): ?string
    {
        $uploader = self::uploaderSpan($span);
        if ($uploader) {
            return self::nullableString($uploader->name);
        }

        $span?->loadMissing('owner');

        return self::nullableString($span?->owner?->name);
    }

    /**
     * @return array{
     *     label: ?string,
     *     url: ?string,
     *     extra_links: list<array{label: string, url: string}>
     * }
     */
    private static function empty(): array
    {
        return [
            'label' => null,
            'url' => null,
            'extra_links' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private static function label(array $metadata, ?string $url): ?string
    {
        if (self::filled($metadata['flickr_id'] ?? null) || self::filled($metadata['flickr_url'] ?? null)) {
            return 'Flickr';
        }

        if (self::filled($metadata['wikimedia_id'] ?? null) || (($metadata['source'] ?? null) === 'Wikimedia Commons')) {
            return 'Wikimedia Commons';
        }

        $source = self::nullableString($metadata['source'] ?? null);
        if ($source !== null && $source !== 'direct_upload') {
            return $source;
        }

        if ($url !== null) {
            return self::labelFromUrl($url);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @param  list<mixed>  $sources
     */
    private static function originalUrl(array $metadata, array $sources): ?string
    {
        foreach (['flickr_url', 'description_url', 'source_url'] as $key) {
            $url = self::httpUrl($metadata[$key] ?? null);
            if ($url !== null) {
                return $url;
            }
        }

        foreach ($sources as $source) {
            $url = self::sourceUrl($source);
            if ($url !== null) {
                return $url;
            }
        }

        $flickrId = self::nullableString($metadata['flickr_id'] ?? null);
        if ($flickrId !== null) {
            return 'https://www.flickr.com/photo.gne?id='.rawurlencode($flickrId);
        }

        return null;
    }

    /**
     * @param  list<mixed>  $sources
     * @return list<array{label: string, url: string}>
     */
    private static function extraLinks(array $sources, ?string $originalUrl): array
    {
        $links = [];
        $seen = [];

        if ($originalUrl !== null) {
            $seen[$originalUrl] = true;
        }

        foreach ($sources as $source) {
            $url = self::sourceUrl($source);
            if ($url === null || isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;
            $links[] = [
                'label' => self::sourceLabel($source) ?? $url,
                'url' => $url,
            ];
        }

        return $links;
    }

    private static function sourceUrl(mixed $source): ?string
    {
        if (is_string($source)) {
            return self::httpUrl($source);
        }

        if (is_array($source)) {
            return self::httpUrl($source['url'] ?? null);
        }

        return null;
    }

    private static function sourceLabel(mixed $source): ?string
    {
        if (! is_array($source)) {
            return null;
        }

        foreach (['title', 'label', 'name'] as $key) {
            $label = self::nullableString($source[$key] ?? null);
            if ($label !== null) {
                return $label;
            }
        }

        return null;
    }

    private static function labelFromUrl(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || $host === '') {
            return null;
        }

        $host = strtolower($host);

        if (str_contains($host, 'flickr.com')) {
            return 'Flickr';
        }

        if (str_contains($host, 'wikimedia.org') || str_contains($host, 'wikipedia.org')) {
            return 'Wikimedia Commons';
        }

        return $host;
    }

    private static function httpUrl(mixed $value): ?string
    {
        $url = self::nullableString($value);
        if ($url === null) {
            return null;
        }

        if (! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        return $url;
    }

    private static function filled(mixed $value): bool
    {
        return self::nullableString($value) !== null;
    }

    private static function nullableString(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}

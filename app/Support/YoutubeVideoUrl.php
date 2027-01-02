<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Read a YouTube video ID from the common watch, share, embed, Shorts, and live URLs.
 */
final class YoutubeVideoUrl
{
    private const ID_PATTERN = '/^[-_0-9A-Za-z]{11}$/';

    /** @var list<string> */
    private const HOSTS = [
        'youtube.com',
        'www.youtube.com',
        'm.youtube.com',
        'music.youtube.com',
        'youtu.be',
        'www.youtu.be',
    ];

    public static function videoId(?string $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        if (preg_match(self::ID_PATTERN, $value) === 1) {
            return $value;
        }

        if (! preg_match('#^https?://#i', $value)) {
            $value = 'https://'.$value;
        }

        $parts = parse_url($value);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $host = strtolower((string) $parts['host']);
        if (! in_array($host, self::HOSTS, true)) {
            return null;
        }

        $path = trim((string) ($parts['path'] ?? ''), '/');
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        if ($host === 'youtu.be' || $host === 'www.youtu.be') {
            return self::normaliseId(explode('/', $path)[0] ?? null);
        }

        if (isset($query['v'])) {
            return self::normaliseId(is_string($query['v']) ? $query['v'] : null);
        }

        $segments = $path === '' ? [] : explode('/', $path);
        $prefix = $segments[0] ?? '';
        if (in_array($prefix, ['embed', 'shorts', 'live', 'v'], true)) {
            return self::normaliseId($segments[1] ?? null);
        }

        return null;
    }

    public static function canonicalUrl(string $videoId): string
    {
        return 'https://www.youtube.com/watch?v='.$videoId;
    }

    public static function embedUrl(string $videoId): string
    {
        return 'https://www.youtube.com/embed/'.$videoId;
    }

    private static function normaliseId(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return preg_match(self::ID_PATTERN, $value) === 1 ? $value : null;
    }
}

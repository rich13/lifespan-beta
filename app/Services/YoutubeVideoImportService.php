<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Span;
use App\Models\User;
use App\Support\YoutubeVideoUrl;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class YoutubeVideoImportService
{
    public function __construct(
        private readonly YoutubeVideoDateGuesser $dateGuesser,
    ) {}

    /**
     * Look up a YouTube video without saving a span.
     *
     * @return array{
     *     youtube_id: string,
     *     youtube_url: string,
     *     title: string,
     *     channel_name: ?string,
     *     channel_url: ?string,
     *     thumbnail_url: ?string,
     *     description: string,
     *     youtube_uploaded_at: ?string,
     *     youtube_uploaded_label: ?string,
     *     guessed_year: int|null,
     *     guessed_month: int|null,
     *     guessed_day: int|null,
     *     guessed_date_label: string|null,
     *     guessed_date_source: string|null,
     *     guessed_date_source_label: string|null,
     *     existing_span: ?array{
     *         id: string,
     *         name: string,
     *         url: string,
     *         start_year: int|null,
     *         can_update: bool,
     *         can_apply_guessed_date: bool
     *     }
     * }
     */
    public function preview(string $url, User $user): array
    {
        $videoId = YoutubeVideoUrl::videoId($url);
        if ($videoId === null) {
            throw new InvalidArgumentException('Paste a YouTube video link.');
        }

        $metadata = $this->fetchOembed($videoId);
        $watch = $this->fetchWatchMetadata($videoId);
        $guess = $this->dateGuesser->guess(
            $watch['recording_date'],
            $metadata['title'],
            $watch['description'],
            $watch['uploaded_at']
        );
        $existing = $this->findViewableSpan($videoId, $user);
        $canUpdate = $existing !== null && $user->can('update', $existing);
        $canApplyGuessedDate = $canUpdate
            && $existing?->start_year === null
            && $guess['year'] !== null;

        return [
            'youtube_id' => $videoId,
            'youtube_url' => YoutubeVideoUrl::canonicalUrl($videoId),
            'title' => $metadata['title'],
            'channel_name' => $metadata['channel_name'],
            'channel_url' => $metadata['channel_url'],
            'thumbnail_url' => $metadata['thumbnail_url'],
            'description' => $watch['description'],
            'youtube_uploaded_at' => $watch['uploaded_at'],
            'youtube_uploaded_label' => $this->formatUploadedLabel($watch['uploaded_at']),
            'guessed_year' => $guess['year'],
            'guessed_month' => $guess['month'],
            'guessed_day' => $guess['day'],
            'guessed_date_label' => $guess['label'] !== null ? (string) $guess['label'] : null,
            'guessed_date_source' => $guess['source'],
            'guessed_date_source_label' => $this->dateSourceLabel($guess['source']),
            'existing_span' => $existing ? [
                'id' => $existing->id,
                'name' => $existing->name,
                'url' => route('spans.show', $existing),
                'start_year' => $existing->start_year,
                'can_update' => $canUpdate,
                'can_apply_guessed_date' => $canApplyGuessedDate,
            ] : null,
        ];
    }

    /**
     * Create a video span from a YouTube link, or return the existing viewable span.
     * An existing undated video can receive the guessed capture date on re-import.
     */
    public function import(string $url, User $user, ?string $name = null): Span
    {
        $preview = $this->preview($url, $user);

        if ($preview['existing_span'] !== null) {
            $existing = Span::find($preview['existing_span']['id']);
            if ($existing) {
                $this->refreshExistingSpan($existing, $preview, $user);

                return $existing->fresh() ?? $existing;
            }
        }

        $spanName = trim((string) $name);
        if ($spanName === '') {
            $spanName = $preview['title'];
        }
        $spanName = Str::limit($spanName, 255, '');

        $span = new Span([
            'name' => $spanName,
            'type_id' => 'thing',
            'state' => 'placeholder',
            'start_year' => $preview['guessed_year'],
            'start_month' => $preview['guessed_month'],
            'start_day' => $preview['guessed_day'],
            'metadata' => $this->metadataFromPreview($preview),
            'sources' => [
                $preview['youtube_url'],
            ],
        ]);
        $span->owner_id = $user->id;
        $span->updater_id = $user->id;
        $span->access_level = 'private';
        $span->save();

        return $span;
    }

    /**
     * @return array{title: string, channel_name: ?string, channel_url: ?string, thumbnail_url: ?string}
     */
    private function fetchOembed(string $videoId): array
    {
        $canonicalUrl = YoutubeVideoUrl::canonicalUrl($videoId);

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('app.user_agent'),
            ])->timeout(10)->get('https://www.youtube.com/oembed', [
                'url' => $canonicalUrl,
                'format' => 'json',
            ]);
        } catch (\Throwable $e) {
            Log::warning('YouTube oEmbed lookup failed', [
                'youtube_id' => $videoId,
                'error' => $e->getMessage(),
            ]);

            throw new InvalidArgumentException('YouTube could not be reached. Please try again.');
        }

        if (! $response->successful()) {
            throw new InvalidArgumentException('YouTube did not return that video.');
        }

        $payload = $response->json();
        $title = trim((string) ($payload['title'] ?? ''));
        if ($title === '') {
            throw new InvalidArgumentException('YouTube did not return a title for that video.');
        }

        $channelName = trim((string) ($payload['author_name'] ?? ''));
        $channelUrl = trim((string) ($payload['author_url'] ?? ''));
        $thumbnailUrl = trim((string) ($payload['thumbnail_url'] ?? ''));

        return [
            'title' => Str::limit($title, 255, ''),
            'channel_name' => $channelName !== '' ? $channelName : null,
            'channel_url' => $channelUrl !== '' ? $channelUrl : null,
            'thumbnail_url' => $thumbnailUrl !== '' ? $thumbnailUrl : null,
        ];
    }

    /**
     * @return array{description: string, uploaded_at: ?string, recording_date: ?string}
     */
    private function fetchWatchMetadata(string $videoId): array
    {
        $empty = [
            'description' => '',
            'uploaded_at' => null,
            'recording_date' => null,
        ];

        try {
            $response = Http::withHeaders([
                'User-Agent' => config('app.user_agent'),
                'Accept-Language' => 'en-GB,en;q=0.9',
            ])->timeout(10)->get(YoutubeVideoUrl::canonicalUrl($videoId));
        } catch (\Throwable $e) {
            Log::warning('YouTube watch page lookup failed', [
                'youtube_id' => $videoId,
                'error' => $e->getMessage(),
            ]);

            return $empty;
        }

        if (! $response->successful()) {
            Log::warning('YouTube watch page lookup returned an error', [
                'youtube_id' => $videoId,
                'status' => $response->status(),
            ]);

            return $empty;
        }

        $html = $response->body();
        $description = $this->jsonStringField($html, 'shortDescription')
            ?? $this->metaContent($html, 'description')
            ?? '';
        $uploadedAt = $this->jsonStringField($html, 'uploadDate')
            ?? $this->itempropContent($html, 'uploadDate');
        $recordingDate = $this->jsonStringField($html, 'recordingDate');

        return [
            'description' => trim($description),
            'uploaded_at' => $uploadedAt !== null && $uploadedAt !== '' ? $uploadedAt : null,
            'recording_date' => $recordingDate !== null && $recordingDate !== '' ? $recordingDate : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array<string, mixed>
     */
    private function metadataFromPreview(array $preview, array $existing = []): array
    {
        $metadata = $existing;
        $metadata['subtype'] = 'video';
        $metadata['youtube_id'] = $preview['youtube_id'];
        $metadata['youtube_url'] = $preview['youtube_url'];
        $metadata['youtube_channel'] = $preview['channel_name'];
        $metadata['youtube_channel_url'] = $preview['channel_url'];
        $metadata['thumbnail_url'] = $preview['thumbnail_url'];

        if (($preview['description'] ?? '') !== '') {
            $metadata['youtube_description'] = Str::limit((string) $preview['description'], 5000, '');
        }
        if (! empty($preview['youtube_uploaded_at'])) {
            $metadata['youtube_uploaded_at'] = $preview['youtube_uploaded_at'];
        }
        if (! empty($preview['guessed_date_source'])) {
            $metadata['youtube_date_source'] = $preview['guessed_date_source'];
        }

        return $metadata;
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function refreshExistingSpan(Span $span, array $preview, User $user): void
    {
        if (! $user->can('update', $span)) {
            return;
        }

        $span->metadata = $this->metadataFromPreview($preview, $span->metadata ?? []);
        $span->updater_id = $user->id;

        $sources = is_array($span->sources) ? $span->sources : [];
        if (! in_array($preview['youtube_url'], $sources, true)) {
            $sources[] = $preview['youtube_url'];
            $span->sources = $sources;
        }

        if ($span->start_year === null && $preview['guessed_year'] !== null) {
            $span->start_year = $preview['guessed_year'];
            $span->start_month = $preview['guessed_month'];
            $span->start_day = $preview['guessed_day'];
        }

        $span->save();
    }

    private function findViewableSpan(string $videoId, User $user): ?Span
    {
        $candidates = Span::query()
            ->where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'video')
            ->whereJsonContains('metadata->youtube_id', $videoId)
            ->orderBy('created_at')
            ->get();

        foreach ($candidates as $span) {
            if ($user->can('view', $span)) {
                return $span;
            }
        }

        return null;
    }

    private function jsonStringField(string $html, string $field): ?string
    {
        $needle = '"'.$field.'":"';
        $pos = strpos($html, $needle);
        if ($pos === false) {
            return null;
        }

        $index = $pos + strlen($needle);
        $length = strlen($html);
        $raw = '';

        while ($index < $length) {
            $char = $html[$index];
            if ($char === '\\') {
                $raw .= $char.($html[$index + 1] ?? '');
                $index += 2;

                continue;
            }
            if ($char === '"') {
                break;
            }
            $raw .= $char;
            $index++;
        }

        $decoded = json_decode('"'.$raw.'"');

        return is_string($decoded) ? $decoded : null;
    }

    private function metaContent(string $html, string $name): ?string
    {
        if (! preg_match('/<meta[^>]+name="'.preg_quote($name, '/').'"[^>]+content="([^"]*)"/i', $html, $matches)
            && ! preg_match('/<meta[^>]+content="([^"]*)"[^>]+name="'.preg_quote($name, '/').'"/i', $html, $matches)) {
            return null;
        }

        $value = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $value !== '' ? $value : null;
    }

    private function itempropContent(string $html, string $name): ?string
    {
        if (! preg_match('/<meta[^>]+itemprop="'.preg_quote($name, '/').'"[^>]+content="([^"]*)"/i', $html, $matches)
            && ! preg_match('/<meta[^>]+content="([^"]*)"[^>]+itemprop="'.preg_quote($name, '/').'"/i', $html, $matches)) {
            return null;
        }

        $value = html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return $value !== '' ? $value : null;
    }

    private function formatUploadedLabel(?string $uploadedAt): ?string
    {
        $uploadedAt = trim((string) $uploadedAt);
        if ($uploadedAt === '') {
            return null;
        }

        try {
            return Carbon::parse($uploadedAt)->utc()->format('j F Y');
        } catch (\Throwable) {
            return null;
        }
    }

    private function dateSourceLabel(?string $source): ?string
    {
        return match ($source) {
            'recording' => 'YouTube recording date',
            'title' => 'the title',
            'description' => 'the description',
            default => null,
        };
    }
}

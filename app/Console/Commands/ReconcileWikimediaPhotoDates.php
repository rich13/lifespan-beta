<?php

namespace App\Console\Commands;

use App\Models\Span;
use App\Services\WikimediaCommonsApiService;
use App\Services\WikimediaPhotoDateParser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class ReconcileWikimediaPhotoDates extends Command
{
    protected $signature = 'wikimedia:reconcile-photo-dates {--dry-run : Show what would be updated without making changes}';

    protected $description = 'Set Wikimedia and Wikipedia photo span dates from Commons taken-date metadata';

    public function handle(WikimediaPhotoDateParser $parser, WikimediaCommonsApiService $commons): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $images = Span::query()
            ->where('type_id', 'thing')
            ->whereJsonContains('metadata->subtype', 'photo')
            ->where(function ($query) {
                $query->whereJsonContains('metadata->source', 'Wikimedia Commons')
                    ->orWhereJsonContains('metadata->source', 'Wikipedia');
            })
            ->get();

        $this->info("Checking {$images->count()} Wikimedia photo(s)");

        $updatedCount = 0;

        foreach ($images as $image) {
            $resolved = $this->resolveDate($image, $parser, $commons);

            if ($resolved['year'] === null) {
                continue;
            }

            if (
                (int) $image->start_year === $resolved['year']
                && $resolved['month'] === null
                && $image->start_month
            ) {
                continue;
            }

            if (
                (int) $image->start_year === $resolved['year']
                && $image->start_month === $resolved['month']
                && $image->start_day === $resolved['day']
            ) {
                continue;
            }

            $from = $this->formatDate($image->start_year, $image->start_month, $image->start_day);
            $to = $this->formatDate($resolved['year'], $resolved['month'], $resolved['day']);
            $this->line("{$image->slug}: {$from} → {$to}");

            if (! $dryRun) {
                $image->start_year = $resolved['year'];
                $image->start_month = $resolved['month'];
                $image->start_day = $resolved['day'];
                $image->end_year = $resolved['year'];
                $image->end_month = $resolved['month'];
                $image->end_day = $resolved['day'];
                if ($image->state === 'placeholder') {
                    $image->state = 'complete';
                }
                if ($resolved['metadata'] !== []) {
                    $image->metadata = array_merge($image->metadata ?? [], $resolved['metadata']);
                }
                if ($resolved['description_url'] !== null) {
                    $image->sources = $this->mergeCommonsSource($image->sources ?? [], $resolved['description_url']);
                }
                $image->save();
            }

            $updatedCount++;
        }

        $verb = $dryRun ? 'Would update' : 'Updated';
        $this->info("{$verb} {$updatedCount} photo(s)");

        return self::SUCCESS;
    }

    /**
     * @return array{
     *     year: int|null,
     *     month: int|null,
     *     day: int|null,
     *     metadata: array<string, mixed>,
     *     description_url: string|null
     * }
     */
    private function resolveDate(Span $image, WikimediaPhotoDateParser $parser, WikimediaCommonsApiService $commons): array
    {
        $metadata = $image->metadata ?? [];
        $wikimediaId = $metadata['wikimedia_id'] ?? null;
        $originalUrl = $metadata['original_url'] ?? null;

        $remote = null;
        if ($wikimediaId) {
            Cache::forget('wikimedia_image_'.$wikimediaId);
            $remote = $commons->getImage((string) $wikimediaId);
            $this->pauseAfterRemoteRequest();
        } elseif (is_string($originalUrl) && $originalUrl !== '') {
            $remote = $commons->getImageByUploadUrl($originalUrl);
            if (is_array($remote) || $commons->fileTitleFromUploadUrl($originalUrl) !== null) {
                $this->pauseAfterRemoteRequest();
            }
        }

        if (is_array($remote)) {
            $resolved = $parser->resolveFromCommonsImage($remote);
            $remoteMetadata = is_array($remote['metadata'] ?? null) ? $remote['metadata'] : [];

            return [
                'year' => $resolved['year'],
                'month' => $resolved['month'],
                'day' => $resolved['day'],
                'description_url' => is_string($remote['description_url'] ?? null) ? $remote['description_url'] : null,
                'metadata' => array_filter([
                    'wikimedia_id' => $remote['id'] ?? null,
                    'title' => $remote['title'] ?? null,
                    'date' => $remoteMetadata['date'] ?? null,
                    'taken_on' => $remoteMetadata['taken_on'] ?? null,
                    'uploaded_at' => $remote['timestamp'] ?? null,
                    'categories' => $remoteMetadata['categories'] ?? null,
                    'description_url' => $remote['description_url'] ?? null,
                ], function ($value) {
                    return $value !== null && $value !== '' && $value !== [];
                }),
            ];
        }

        $resolved = $parser->resolveFromSources([
            'date' => $metadata['date'] ?? '',
            'title' => $metadata['title'] ?? $image->name,
            'description' => $metadata['description'] ?? '',
            'uploaded_at' => $metadata['uploaded_at'] ?? '',
            'categories' => $metadata['categories'] ?? [],
            'taken_on' => $metadata['taken_on'] ?? '',
        ]);

        return [
            'year' => $resolved['year'],
            'month' => $resolved['month'],
            'day' => $resolved['day'],
            'metadata' => [],
            'description_url' => null,
        ];
    }

    /**
     * @param  list<mixed>  $sources
     * @return list<mixed>
     */
    private function mergeCommonsSource(array $sources, string $url): array
    {
        foreach ($sources as $source) {
            if (is_string($source) && $source === $url) {
                return $sources;
            }
            if (is_array($source) && ($source['url'] ?? null) === $url) {
                return $sources;
            }
        }

        $sources[] = [
            'title' => 'Wikimedia Commons',
            'url' => $url,
            'type' => 'web',
            'added_by' => 'wikimedia_photo_date_reconcile',
        ];

        return $sources;
    }

    private function pauseAfterRemoteRequest(): void
    {
        if (app()->runningUnitTests()) {
            return;
        }

        usleep(250000);
    }

    private function formatDate(?int $year, ?int $month, ?int $day): string
    {
        if (! $year) {
            return '(none)';
        }
        if (! $month) {
            return (string) $year;
        }
        if (! $day) {
            return sprintf('%04d-%02d', $year, $month);
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}

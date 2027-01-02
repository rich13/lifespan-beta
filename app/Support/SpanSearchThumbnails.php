<?php

namespace App\Support;

use App\Models\Connection;
use App\Models\Span;
use Illuminate\Support\Collection;

/**
 * Batch-loads a thumbnail URL for each span in a search result set.
 *
 * Featured photo, then collection cover, then a stored thumbnail or image URL.
 */
final class SpanSearchThumbnails
{
    /**
     * @param  Collection<int, Span>  $spans
     * @return array<string, string|null>
     */
    public static function urlsBySpanId(Collection $spans): array
    {
        if ($spans->isEmpty()) {
            return [];
        }

        $spanIds = $spans->pluck('id')->all();
        $featuredUrls = SpanShowLookups::firstFeaturedPhotoUrlBySpanId($spanIds);

        $collectionIds = $spans
            ->filter(fn (Span $span) => $span->isCollection())
            ->pluck('id')
            ->all();
        $coverUrls = self::coverPhotoUrlsByCollectionId($collectionIds);

        $urls = [];
        foreach ($spans as $span) {
            $urls[$span->id] = $featuredUrls->get($span->id)
                ?? $coverUrls[$span->id]
                ?? self::metadataUrl($span);
        }

        return $urls;
    }

    /**
     * @param  list<string>  $collectionIds
     * @return array<string, string>
     */
    private static function coverPhotoUrlsByCollectionId(array $collectionIds): array
    {
        $collectionIds = array_values(array_filter(array_unique($collectionIds)));
        if ($collectionIds === []) {
            return [];
        }

        $urls = [];

        $forward = Connection::query()
            ->where('type_id', 'features')
            ->whereIn('child_id', $collectionIds)
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing')
                    ->whereJsonContains('metadata->subtype', 'photo');
            })
            ->with('parent')
            ->get()
            ->groupBy('child_id');

        foreach ($forward as $collectionId => $connections) {
            $url = StoredImageUrl::forSpan($connections->first()?->parent, 'thumbnail');
            if ($url) {
                $urls[$collectionId] = $url;
            }
        }

        $missingIds = array_values(array_diff($collectionIds, array_keys($urls)));
        if ($missingIds === []) {
            return $urls;
        }

        $backwards = Connection::query()
            ->where('type_id', 'features')
            ->whereIn('parent_id', $missingIds)
            ->whereHas('child', function ($query) {
                $query->where('type_id', 'thing')
                    ->whereJsonContains('metadata->subtype', 'photo');
            })
            ->with('child')
            ->get()
            ->groupBy('parent_id');

        foreach ($backwards as $collectionId => $connections) {
            $url = StoredImageUrl::forSpan($connections->first()?->child, 'thumbnail');
            if ($url) {
                $urls[$collectionId] = $url;
            }
        }

        return $urls;
    }

    private static function metadataUrl(Span $span): ?string
    {
        $metadata = is_array($span->metadata) ? $span->metadata : [];

        foreach (['thumbnail_url', 'image_url'] as $key) {
            $url = $metadata[$key] ?? null;
            if (is_string($url) && $url !== '') {
                return $url;
            }
        }

        return null;
    }
}

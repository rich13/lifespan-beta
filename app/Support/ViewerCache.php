<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Per-viewer cache keys end with the viewer's id. User ids are UUIDs, so
 * sweeping integer ids 1–1000 never hits a real entry. On the file cache
 * that sweep is tens of thousands of disk lookups per connection.
 */
class ViewerCache
{
    /**
     * Guest, plus the signed-in user when there is one.
     *
     * @return list<string>
     */
    public static function currentViewerIds(): array
    {
        $ids = ['guest'];

        if (auth()->check()) {
            $ids[] = (string) auth()->id();
        }

        return array_values(array_unique($ids));
    }

    /**
     * Guest, the signed-in user, and every user id stored in the database.
     * For commands that must drop every viewer's copy of a key.
     *
     * @return list<string>
     */
    public static function everyViewerId(): array
    {
        $ids = self::currentViewerIds();

        foreach (User::query()->pluck('id') as $id) {
            $ids[] = (string) $id;
        }

        return array_values(array_unique($ids));
    }

    /**
     * Forget `{keyWithoutViewer}_{viewerId}` for each viewer.
     *
     * @param list<string>|null $viewerIds
     */
    public static function forget(string $keyWithoutViewer, ?array $viewerIds = null): void
    {
        foreach ($viewerIds ?? self::currentViewerIds() as $viewerId) {
            Cache::forget($keyWithoutViewer.'_'.$viewerId);
        }
    }
}

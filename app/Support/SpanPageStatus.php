<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Span;

/**
 * Resolves the span whose status belongs in the secondary topnav.
 *
 * Shown on pages that render a span directly, including specialised
 * place, photo, story, and connection views.
 */
final class SpanPageStatus
{
    /**
     * @param  array{span?: mixed, photo?: mixed, story?: mixed}  $viewData
     * @return array{span: Span, accessUrl: ?string, groupsUrl: ?string}|null
     */
    public static function fromViewData(array $viewData): ?array
    {
        if (request()->routeIs(
            'spans.show',
            'spans.experimental.show',
            'spans.at-date',
            'spans.connection',
            'spans.connection.by-id',
            'photos.connection',
            'places.show',
        )) {
            $span = $viewData['span'] ?? null;

            return $span instanceof Span
                ? self::payload($span)
                : null;
        }

        if (request()->routeIs('photos.show', 'photos.edit')) {
            $photo = $viewData['photo'] ?? null;

            return $photo instanceof Span
                ? self::payload($photo)
                : null;
        }

        if (request()->routeIs('stories.show', 'stories.edit')) {
            $story = $viewData['story'] ?? null;

            if (! $story instanceof Span) {
                return null;
            }

            return self::payload(
                $story,
                route('stories.access-level.update', $story),
                route('stories.group-permissions.get', $story),
            );
        }

        return null;
    }

    /**
     * @return array{span: Span, accessUrl: ?string, groupsUrl: ?string}
     */
    private static function payload(Span $span, ?string $accessUrl = null, ?string $groupsUrl = null): array
    {
        return [
            'span' => $span,
            'accessUrl' => $accessUrl,
            'groupsUrl' => $groupsUrl,
        ];
    }
}

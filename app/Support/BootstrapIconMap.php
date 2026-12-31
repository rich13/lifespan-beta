<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Bootstrap Icons suffixes (the part after "bi-") for span types, connections, subtypes, etc.
 * Single source for the x-icon Blade component and client-side scripts.
 *
 * Subtype icons are keyed by span type first, so the same subtype name can mean
 * different things on different types (for example thing/programme vs a later
 * project/programme).
 */
final class BootstrapIconMap
{
    private const DEFAULT_SPAN = 'box';

    private const DEFAULT_CONNECTION = 'link-45deg';

    private const DEFAULT_SUBTYPE = 'tag';

    private const DEFAULT_STATUS = 'circle';

    private const DEFAULT_ACTION = 'gear';

    /** @var array<string, string> */
    private const SPAN = [
        'person' => 'person-fill',
        'organisation' => 'building',
        'place' => 'geo-alt-fill',
        'event' => 'calendar-event-fill',
        'band' => 'cassette',
        'thing' => 'box',
        'connection' => 'link-45deg',
        'role' => 'person-badge',
        'note' => 'sticky',
        'collection' => 'collection',
        'story' => 'book',
        'set' => 'archive',
        'phase' => 'hourglass-split',
        'name' => 'type',
        'geometry' => 'pentagon',
        'animal' => 'bug',
        'project' => 'bullseye',
        'journey' => 'signpost-split',
    ];

    /** @var array<string, string> */
    private const CONNECTION = [
        'education' => 'mortarboard-fill',
        'employment' => 'briefcase-fill',
        'work' => 'briefcase-fill',
        'member_of' => 'people-fill',
        'membership' => 'people-fill',
        'residence' => 'house-fill',
        'family' => 'people-fill',
        'friend' => 'person-plus',
        'relationship' => 'person-heart',
        'created' => 'node-plus-fill',
        'contains' => 'box-seam',
        'travel' => 'airplane',
        'participation' => 'calendar-event',
        'ownership' => 'key-fill',
        'part_of' => 'diagram-3',
        'has_role' => 'person-badge',
        'at_organisation' => 'building',
        'features' => 'box-arrow-in-down-right',
        'located' => 'geo-alt',
        'run_by' => 'building-check',
        'aboard' => 'truck',
    ];

    /**
     * @var array<string, array<string, string>>
     */
    private const SUBTYPE = [
        'thing' => [
            'track' => 'music-note-beamed',
            'album' => 'disc',
            'film' => 'camera-video',
            'programme' => 'tv',
            'play' => 'theater',
            'book' => 'book',
            'poem' => 'file-text',
            'photo' => 'image',
            'sculpture' => 'gem',
            'painting' => 'palette',
            'performance' => 'mic',
            'video' => 'camera-video',
            'article' => 'file-text',
            'paper' => 'file-earmark-text',
            'product' => 'box',
            'vehicle' => 'car-front',
            'tool' => 'wrench',
            'device' => 'cpu',
            'artifact' => 'archive',
            'plaque' => 'award',
            'series' => 'collection',
            'episode' => 'tv',
            'other' => 'box',
        ],
        'organisation' => [
            'broadcaster' => 'broadcast',
            'educational' => 'mortarboard',
            'government' => 'building',
            'military' => 'shield',
            'museum' => 'building',
            'gallery' => 'image',
            'theatre' => 'theater',
            'hospital' => 'heart-pulse',
            'tech company' => 'cpu',
            'law firm' => 'scale',
            'union' => 'people',
            'newspaper' => 'newspaper',
            'web platform' => 'globe',
            'transport' => 'truck',
        ],
        'role' => [
            'professional' => 'briefcase',
            'creative' => 'palette',
            'military' => 'shield',
        ],
        'person' => [
            'musicians' => 'music-note',
            'public_figure' => 'person-badge',
            'private_individual' => 'person',
        ],
        'project' => [
            'programme' => 'rocket-takeoff',
        ],
        'journey' => [
            'voyage' => 'water',
            'overland' => 'signpost',
            'flight' => 'airplane',
            'spaceflight' => 'rocket',
        ],
        'place' => [
            'celestial_body' => 'moon-stars',
        ],
    ];

    /** @var array<string, string> */
    private const STATUS = [
        'personal' => 'star',
        'owner' => 'person',
        'created' => 'calendar-plus',
        'updated' => 'calendar-check',
        'public' => 'globe',
        'private' => 'lock',
        'shared' => 'people',
        'placeholder' => 'dash-circle',
        'draft' => 'pencil-circle',
        'complete' => 'check-circle-fill',
        'all' => 'check-circle',
    ];

    /** @var array<string, string> */
    private const ACTION = [
        'add' => 'plus',
        'edit' => 'pencil',
        'delete' => 'trash',
        'view' => 'eye',
        'search' => 'search',
        'clear' => 'x-circle',
        'import' => 'box-arrow-in-down',
        'export' => 'box-arrow-up',
        'download' => 'download',
        'upload' => 'upload',
        'save' => 'check',
        'cancel' => 'x',
        'no_subtype' => 'x',
        'back' => 'arrow-left',
        'forward' => 'arrow-right',
        'home' => 'house',
        'profile' => 'person-circle',
        'logout' => 'box-arrow-right',
        'shield' => 'shield',
        'shield-lock' => 'shield-lock',
        'shield-fill-check' => 'shield-fill-check',
    ];

    public static function suffix(string $category, ?string $type, ?string $spanType = null): string
    {
        $normalised = self::normaliseType($type);
        $normalisedSpanType = self::normaliseType($spanType);

        return match ($category) {
            'span' => $normalised === null
                ? self::DEFAULT_SPAN
                : (self::SPAN[$normalised] ?? self::DEFAULT_SPAN),
            'connection' => $normalised === null
                ? self::DEFAULT_CONNECTION
                : (self::CONNECTION[$normalised] ?? self::DEFAULT_CONNECTION),
            'subtype' => self::subtypeSuffix($normalised, $normalisedSpanType),
            'status' => $normalised === null
                ? self::DEFAULT_STATUS
                : (self::STATUS[$normalised] ?? self::DEFAULT_STATUS),
            'action' => $normalised === null
                ? self::DEFAULT_ACTION
                : (self::ACTION[$normalised] ?? self::DEFAULT_ACTION),
            default => 'circle',
        };
    }

    /**
     * Payload for {@see window.LifespanBootstrapIcons} (span / connection / subtype lookups in JS).
     *
     * @return array<string, mixed>
     */
    public static function forClient(): array
    {
        return [
            'span' => self::SPAN,
            'connection' => self::CONNECTION,
            'subtype' => self::SUBTYPE,
            'subtypeFallback' => self::uniqueSubtypeFallbacks(),
            'status' => self::STATUS,
            'action' => self::ACTION,
            'defaults' => [
                'span' => self::DEFAULT_SPAN,
                'connection' => self::DEFAULT_CONNECTION,
                'subtype' => self::DEFAULT_SUBTYPE,
                'status' => self::DEFAULT_STATUS,
                'action' => self::DEFAULT_ACTION,
            ],
        ];
    }

    public static function biClass(string $category, ?string $type, ?string $spanType = null): string
    {
        return 'bi-'.self::suffix($category, $type, $spanType);
    }

    private static function subtypeSuffix(?string $subtype, ?string $spanType): string
    {
        if ($subtype === null) {
            return self::DEFAULT_SUBTYPE;
        }

        if ($spanType !== null) {
            return self::SUBTYPE[$spanType][$subtype] ?? self::DEFAULT_SUBTYPE;
        }

        return self::uniqueSubtypeFallbacks()[$subtype] ?? self::DEFAULT_SUBTYPE;
    }

    /**
     * Subtype names that map to one icon across every span type.
     *
     * @return array<string, string>
     */
    private static function uniqueSubtypeFallbacks(): array
    {
        $iconsBySubtype = [];
        $ambiguous = [];

        foreach (self::SUBTYPE as $icons) {
            foreach ($icons as $subtype => $icon) {
                if (isset($ambiguous[$subtype])) {
                    continue;
                }
                if (isset($iconsBySubtype[$subtype]) && $iconsBySubtype[$subtype] !== $icon) {
                    unset($iconsBySubtype[$subtype]);
                    $ambiguous[$subtype] = true;
                    continue;
                }
                $iconsBySubtype[$subtype] = $icon;
            }
        }

        return $iconsBySubtype;
    }

    private static function normaliseType(?string $type): ?string
    {
        if ($type === null || $type === '') {
            return null;
        }

        return (string) $type;
    }
}

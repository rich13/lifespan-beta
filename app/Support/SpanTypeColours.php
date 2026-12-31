<?php

namespace App\Support;

/**
 * Stable colours for span types, shared by the admin info charts and ontology diagram.
 */
class SpanTypeColours
{
    /** @var array<string, string> */
    private const KNOWN = [
        'person' => '#2563eb',
        'organisation' => '#7c3aed',
        'place' => '#059669',
        'event' => '#d97706',
        'band' => '#db2777',
        'thing' => '#0891b2',
        'connection' => '#64748b',
        'animal' => '#65a30d',
        'collection' => '#9333ea',
        'story' => '#b45309',
        'geometry' => '#0f766e',
        'name' => '#ca8a04',
        'note' => '#ea580c',
        'phase' => '#4f46e5',
        'role' => '#be123c',
        'set' => '#0369a1',
        'project' => '#4338ca',
        'journey' => '#0e7490',
    ];

    /** @var list<string> */
    private const FALLBACK = [
        '#0ea5e9',
        '#8b5cf6',
        '#14b8a6',
        '#f59e0b',
        '#e11d48',
        '#6366f1',
        '#84cc16',
        '#06b6d4',
    ];

    public static function forType(string $typeId, int $fallbackIndex = 0): string
    {
        if (isset(self::KNOWN[$typeId])) {
            return self::KNOWN[$typeId];
        }

        $count = count(self::FALLBACK);

        return self::FALLBACK[$fallbackIndex % $count];
    }
}

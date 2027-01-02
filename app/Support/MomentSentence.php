<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Moment;
use App\Models\Span;
use Carbon\Carbon;

/**
 * Turns a stored moment into the sentence used in search and on dated span pages.
 */
final class MomentSentence
{
    public static function sentence(Moment $moment): string
    {
        $person = $moment->subject?->name ?: 'Someone';
        $named = self::namedSpanName($moment);
        $when = self::whenLabel($moment);

        $sentence = match ($moment->relation) {
            'residence' => $named
                ? $person.' moved to '.$named
                : $person.' moved',
            'employment', 'education' => $named
                ? $person.' started at '.$named
                : $person.' started',
            'membership' => $named
                ? $person.' joined '.$named
                : $person.' joined',
            'family' => ($named ?: 'Someone').' was born',
            'birth' => $person.' was born',
            'created' => ($named ?: 'Something').' came out',
            'band_created' => $moment->viaSpan instanceof Span
                ? $moment->viaSpan->name.' released '.($named ?: 'something')
                : (($named ?: 'Something').' came out'),
            'features' => $named
                ? $person.' appeared in '.$named
                : $person.' appeared',
            'relationship' => $moment->edge === 'end'
                ? $person."'s relationship with ".($named ?: 'someone').' ended'
                : $person."'s relationship with ".($named ?: 'someone').' began',
            'death' => $person.' died',
            'has_role' => $named
                ? $person.' started as '.$named
                : $person.' started a role',
            'travel' => $named
                ? $person.' travelled to '.$named
                : $person.' travelled',
            'participation' => $named
                ? $person.' took part in '.$named
                : $person.' took part',
            'ownership' => $named
                ? $person.' got '.$named
                : $person.' got something',
            default => $named
                ? $person.' began: '.$named
                : $person.' began',
        };

        return trim($sentence.' '.$when);
    }

    public static function namedSpan(Moment $moment): ?Span
    {
        foreach ([$moment->phraseSpan, $moment->eventSpan, $moment->otherSpan, $moment->connectionSpan] as $span) {
            if ($span instanceof Span && is_string($span->name) && $span->name !== '') {
                return $span;
            }
        }

        return null;
    }

    public static function namedSpanName(Moment $moment): ?string
    {
        return self::namedSpan($moment)?->name;
    }

    public static function whenLabel(Moment $moment): string
    {
        if (! $moment->d_min) {
            return '';
        }

        $min = Carbon::parse($moment->d_min)->startOfDay();
        $max = $moment->d_max ? Carbon::parse($moment->d_max)->startOfDay() : $min->copy();

        if ($min->equalTo($max)) {
            return 'on '.$min->format('j F Y');
        }

        if ($min->year === $max->year && $min->month === $max->month) {
            return 'in '.$min->format('F Y');
        }

        if ($min->year === $max->year) {
            return 'in '.$min->year;
        }

        return 'between '.$min->format('j F Y').' and '.$max->format('j F Y');
    }
}

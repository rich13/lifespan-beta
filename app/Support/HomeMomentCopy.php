<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Moment;
use App\Models\Span;
use Carbon\Carbon;

/**
 * Homepage phrasing for a stored moment, including years-since on calendar days.
 */
final class HomeMomentCopy
{
    public static function calendarSentence(Moment $moment, Carbon $onDate): string
    {
        $historical = $moment->d_min ? Carbon::parse($moment->d_min)->startOfDay() : null;
        $years = $historical ? $historical->diffInYears($onDate) : 0;
        $when = $historical ? $historical->format('j F Y') : '';
        $person = $moment->subject?->name ?: 'Someone';
        $named = MomentSentence::namedSpanName($moment);

        if ($moment->relation === 'birth' && $historical) {
            $age = (int) $historical->diffInYears($onDate);
            if ($age === 0) {
                return $person.' was born on '.$when.'.';
            }

            if ($moment->subject?->end_year) {
                return $person.' would have turned '.$age.', born on '.$when.'.';
            }

            return $person.' turns '.$age.', born on '.$when.'.';
        }

        if ($moment->relation === 'death' && $historical) {
            $prefix = $years > 0 ? $years.' '.\Illuminate\Support\Str::plural('year', $years).' since ' : '';

            return $prefix.$person.' died on '.$when.'.';
        }

        if (in_array($moment->relation, ['created', 'band_created'], true) && $historical) {
            $work = $named ?: 'something';
            $who = $moment->viaSpan instanceof Span ? $moment->viaSpan->name : $person;
            $prefix = $years > 0 ? $years.' '.\Illuminate\Support\Str::plural('year', $years).' since ' : '';
            if ($moment->relation === 'created') {
                return $prefix.$work.' came out on '.$when.'.';
            }

            return $prefix.$who.' released '.$work.' on '.$when.'.';
        }

        return MomentSentence::sentence($moment);
    }
}

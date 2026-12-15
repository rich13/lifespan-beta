<?php

namespace App\Helpers;

use Carbon\Carbon;
use Illuminate\Support\Str;

class DateHelper
{
    public static function formatDate($year, $month = null, $day = null, $precision = 'day')
    {
        if ($precision === 'year' || !$month) {
            return $year;
        }
        
        if ($precision === 'month' || !$day) {
            return Carbon::createFromDate($year, $month)->format('F Y');
        }
        
        return Carbon::createFromDate($year, $month, $day)->format('F j, Y');
    }

    public static function calculateAge($startYear, $endYear = null)
    {
        $endYear = $endYear ?? Carbon::now()->year;
        return $endYear - $startYear;
    }

    public static function formatDateRange($startYear, $startMonth = null, $startDay = null, 
                                         $endYear = null, $endMonth = null, $endDay = null,
                                         $startPrecision = 'day', $endPrecision = 'day')
    {
        $start = self::formatDate($startYear, $startMonth, $startDay, $startPrecision);
        
        if (!$endYear) {
            return $start . ' - Present';
        }
        
        $end = self::formatDate($endYear, $endMonth, $endDay, $endPrecision);
        return $start . ' - ' . $end;
    }

    /**
     * Parse YYYY, YYYY-MM, or YYYY-MM-DD.
     * Missing parts stay null. A zero month or day means that part is unknown.
     *
     * @return array{year: int, month: int|null, day: int|null}|null
     */
    public static function parsePartialDate(string|int|null $dateStr): ?array
    {
        if ($dateStr === null || $dateStr === '') {
            return null;
        }

        $dateStr = trim((string) $dateStr);
        if (!preg_match('/^(\d{4})(?:-(\d{1,2})(?:-(\d{1,2}))?)?$/', $dateStr, $matches)) {
            return null;
        }

        $year = (int) $matches[1];
        $month = isset($matches[2]) ? (int) $matches[2] : null;
        $day = isset($matches[3]) ? (int) $matches[3] : null;

        if ($year < 1 || $year > 9999) {
            return null;
        }

        if ($month === 0) {
            $month = null;
            $day = null;
        }

        if ($day === 0) {
            $day = null;
        }

        if ($month !== null && ($month < 1 || $month > 12)) {
            return null;
        }

        if ($day !== null && !checkdate($month, $day, $year)) {
            return null;
        }

        return [
            'year' => $year,
            'month' => $month,
            'day' => $day,
        ];
    }

    public static function formatPartialDate(?int $year, ?int $month = null, ?int $day = null): ?string
    {
        if (!$year) {
            return null;
        }

        $formatted = sprintf('%04d', $year);
        if ($month) {
            $formatted .= sprintf('-%02d', $month);
            if ($day) {
                $formatted .= sprintf('-%02d', $day);
            }
        }

        return $formatted;
    }

    public static function isValidDate($year, $month = null, $day = null)
    {
        if (!is_numeric($year) || $year < 0) {
            return false;
        }
        
        if ($month !== null) {
            if (!is_numeric($month) || $month < 1 || $month > 12) {
                return false;
            }
            
            if ($day !== null) {
                return checkdate($month, $day, $year);
            }
        }
        
        return true;
    }

    public static function currentYear()
    {
        return Carbon::now()->year;
    }

    public static function formatDuration($duration)
    {
        $parts = [];
        if ($duration['years'] > 0) {
            $parts[] = $duration['years'] . ' ' . Str::plural('year', $duration['years']);
        }
        if ($duration['months'] > 0) {
            $parts[] = $duration['months'] . ' ' . Str::plural('month', $duration['months']);
        }
        if ($duration['days'] > 0) {
            $parts[] = $duration['days'] . ' ' . Str::plural('day', $duration['days']);
        }
        return implode(', ', $parts);
    }

    /**
     * Get the current date, respecting time travel mode if active
     * 
     * @return Carbon
     */
    public static function getCurrentDate()
    {
        // First, check if we're on a date exploration route - if so, use that date
        $route = request()->route();
        if ($route && $route->hasParameter('date')) {
            $routeName = $route->getName();
            if (in_array($routeName, ['date.explore', 'spans.at-date'])) {
                try {
                    $dateParam = $route->parameter('date');
                    // Parse the date parameter (could be YYYY, YYYY-MM, or YYYY-MM-DD)
                    $dateParts = explode('-', $dateParam);
                    $year = (int) $dateParts[0];
                    $month = isset($dateParts[1]) ? (int) $dateParts[1] : 1;
                    $day = isset($dateParts[2]) ? (int) $dateParts[2] : 1;
                    
                    return Carbon::createFromDate($year, $month, $day);
                } catch (\Exception $e) {
                    // If parsing fails, fall back to time travel or current date
                }
            }
        }
        
        // Check for time travel cookie
        $timeTravelDate = request()->cookie('time_travel_date');
        
        if ($timeTravelDate) {
            try {
                return Carbon::parse($timeTravelDate);
            } catch (\Exception $e) {
                // If parsing fails, fall back to current date
                return Carbon::now();
            }
        }
        
        return Carbon::now();
    }
}
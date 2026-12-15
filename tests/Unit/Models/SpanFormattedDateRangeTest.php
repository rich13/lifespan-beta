<?php

declare(strict_types=1);

namespace Tests\Unit\Models;

use App\Models\Span;
use PHPUnit\Framework\TestCase;

final class SpanFormattedDateRangeTest extends TestCase
{
    public function test_identical_year_only_range_is_single_value(): void
    {
        $span = new Span([
            'start_year' => 1999,
            'end_year' => 1999,
        ]);
        $this->assertTrue($span->hasIdenticalStartAndEndDates());
        $this->assertSame('1999', $span->formatted_date_range);
    }

    public function test_different_years_use_en_dash_range(): void
    {
        $span = new Span([
            'start_year' => 1999,
            'end_year' => 2001,
        ]);
        $this->assertFalse($span->hasIdenticalStartAndEndDates());
        $this->assertSame('1999 – 2001', $span->formatted_date_range);
    }

    public function test_identical_full_dates_collapsed(): void
    {
        $span = new Span([
            'start_year' => 2000,
            'start_month' => 6,
            'start_day' => 15,
            'end_year' => 2000,
            'end_month' => 6,
            'end_day' => 15,
        ]);
        $this->assertTrue($span->hasIdenticalStartAndEndDates());
        $this->assertSame('2000-06-15', $span->formatted_date_range);
    }

    public function test_from_when_only_start(): void
    {
        $span = new Span([
            'start_year' => 2010,
            'start_month' => 3,
        ]);
        $this->assertSame('from 2010-03', $span->formatted_date_range);
    }

    public function test_year_range_drops_month_and_day(): void
    {
        $span = new Span([
            'start_year' => 2000,
            'start_month' => 1,
            'start_day' => 1,
            'end_year' => 2010,
            'end_month' => 12,
            'end_day' => 31,
        ]);
        $this->assertSame('2000 – 2010', $span->formatted_year_range);
    }

    public function test_year_range_collapses_same_year(): void
    {
        $span = new Span([
            'start_year' => 2023,
            'start_month' => 7,
            'end_year' => 2023,
            'end_month' => 12,
        ]);
        $this->assertSame('2023', $span->formatted_year_range);
    }

    public function test_year_range_open_start_is_from_year(): void
    {
        $span = new Span([
            'start_year' => 2023,
            'start_month' => 7,
        ]);
        $this->assertSame('from 2023', $span->formatted_year_range);
    }

    public function test_year_range_open_end_is_until_year(): void
    {
        $span = new Span([
            'end_year' => 2010,
            'end_month' => 3,
            'end_day' => 1,
        ]);
        $this->assertSame('until 2010', $span->formatted_year_range);
    }

    public function test_year_range_is_null_without_years(): void
    {
        $this->assertNull((new Span)->formatted_year_range);
    }

}

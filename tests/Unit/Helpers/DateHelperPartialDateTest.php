<?php

namespace Tests\Unit\Helpers;

use App\Helpers\DateHelper;
use Tests\TestCase;

class DateHelperPartialDateTest extends TestCase
{
    public function test_year_only_keeps_month_and_day_empty(): void
    {
        $this->assertSame(
            ['year' => 1859, 'month' => null, 'day' => null],
            DateHelper::parsePartialDate('1859')
        );
    }

    public function test_year_and_month_keeps_day_empty(): void
    {
        $this->assertSame(
            ['year' => 1859, 'month' => 3, 'day' => null],
            DateHelper::parsePartialDate('1859-03')
        );
    }

    public function test_full_date_keeps_every_part(): void
    {
        $this->assertSame(
            ['year' => 1859, 'month' => 1, 'day' => 1],
            DateHelper::parsePartialDate('1859-01-01')
        );
    }

    public function test_zero_month_and_day_mean_unknown(): void
    {
        $this->assertSame(
            ['year' => 1980, 'month' => null, 'day' => null],
            DateHelper::parsePartialDate('1980-00-00')
        );
    }

    public function test_format_partial_date_omits_unknown_parts(): void
    {
        $this->assertSame('1859', DateHelper::formatPartialDate(1859, null, null));
        $this->assertSame('1859-03', DateHelper::formatPartialDate(1859, 3, null));
        $this->assertSame('1859-01-01', DateHelper::formatPartialDate(1859, 1, 1));
    }
}

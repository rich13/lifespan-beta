<?php

namespace Tests\Unit;

use App\Models\Span;
use Carbon\Carbon;
use Tests\TestCase;

class SpanWasAliveOnTest extends TestCase
{
    public function test_person_who_died_later_was_alive_on_the_travel_date(): void
    {
        $span = new Span([
            'start_year' => 1850,
            'start_month' => 3,
            'start_day' => 15,
            'end_year' => 1901,
            'end_month' => 3,
            'end_day' => 15,
            'start_precision' => 'day',
            'end_precision' => 'day',
        ]);

        $this->assertTrue($span->wasAliveOn(Carbon::parse('1881-01-01')));
        $this->assertFalse($span->wasAliveOn(Carbon::parse('1840-01-01')));
        $this->assertFalse($span->wasAliveOn(Carbon::parse('1902-01-01')));
    }

    public function test_person_who_died_earlier_that_year_was_not_alive(): void
    {
        $span = new Span([
            'start_year' => 1800,
            'start_month' => 1,
            'start_day' => 1,
            'end_year' => 1881,
            'end_month' => 1,
            'end_day' => 1,
            'start_precision' => 'day',
            'end_precision' => 'day',
        ]);

        $this->assertTrue($span->wasAliveOn(Carbon::parse('1881-01-01')));
        $this->assertFalse($span->wasAliveOn(Carbon::parse('1881-01-02')));
    }

    public function test_missing_death_date_counts_as_still_alive(): void
    {
        $span = new Span([
            'start_year' => 1850,
            'start_month' => 1,
            'start_day' => 1,
            'start_precision' => 'day',
        ]);

        $this->assertTrue($span->wasAliveOn(Carbon::parse('1881-01-01')));
    }
}

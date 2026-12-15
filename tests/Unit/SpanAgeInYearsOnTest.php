<?php

namespace Tests\Unit;

use App\Models\Span;
use Tests\TestCase;

class SpanAgeInYearsOnTest extends TestCase
{
    public function test_year_only_dates_subtract_the_years(): void
    {
        $person = new Span([
            'start_year' => 1950,
        ]);

        $this->assertSame(34, $person->ageInYearsOn(1984));
        $this->assertSame('34 years old', $person->ageOnLabel(1984));
    }

    public function test_full_dates_wait_for_the_birthday(): void
    {
        $person = new Span([
            'start_year' => 1950,
            'start_month' => 12,
            'start_day' => 1,
        ]);

        $this->assertSame(33, $person->ageInYearsOn(1984, 6, 8));
        $this->assertSame(34, $person->ageInYearsOn(1984, 12, 1));
    }

    public function test_missing_or_impossible_dates_have_no_age(): void
    {
        $person = new Span([
            'start_year' => 1950,
        ]);
        $unborn = new Span([]);
        $later = new Span([
            'start_year' => 1990,
        ]);

        $this->assertNull($person->ageInYearsOn(null));
        $this->assertNull($unborn->ageInYearsOn(1984));
        $this->assertNull($later->ageInYearsOn(1984));
        $this->assertNull($person->ageOnLabel(1940));
    }

    public function test_age_is_hidden_when_they_had_already_died(): void
    {
        $person = new Span([
            'start_year' => 1920,
            'start_month' => 1,
            'start_day' => 1,
            'end_year' => 1984,
            'end_month' => 3,
            'end_day' => 1,
        ]);

        $this->assertNull($person->ageInYearsOn(1984, 6, 8));
        $this->assertSame(64, $person->ageInYearsOn(1984, 2, 1));
        $this->assertNull($person->ageInYearsOn(1985));
    }

    public function test_a_birth_year_with_no_finer_dates_can_be_under_a_year(): void
    {
        $person = new Span([
            'start_year' => 1984,
        ]);

        $this->assertSame(0, $person->ageInYearsOn(1984));
        $this->assertSame('under a year old', $person->ageOnLabel(1984));
        $this->assertSame('1 year old', $person->ageOnLabel(1985));
    }

    public function test_age_during_a_period_is_a_range_under_the_years(): void
    {
        $person = new Span([
            'start_year' => 1970,
        ]);
        $period = new Span([
            'start_year' => 2000,
            'start_month' => 1,
            'start_day' => 1,
            'end_year' => 2010,
            'end_month' => 12,
            'end_day' => 31,
        ]);

        $this->assertSame('30 – 40 years old', $person->ageDuringLabel($period));
    }

    public function test_age_during_one_year_is_a_single_age(): void
    {
        $person = new Span([
            'start_year' => 1970,
        ]);
        $period = new Span([
            'start_year' => 2000,
            'end_year' => 2000,
        ]);

        $this->assertSame('30 years old', $person->ageDuringLabel($period));
    }

    public function test_age_during_an_open_period_uses_the_known_end(): void
    {
        $person = new Span([
            'start_year' => 1970,
        ]);

        $this->assertSame('53 years old', $person->ageDuringLabel(new Span([
            'start_year' => 2023,
            'start_month' => 7,
        ])));
        $this->assertSame('40 years old', $person->ageDuringLabel(new Span([
            'end_year' => 2010,
        ])));
        $this->assertNull($person->ageDuringLabel(null));
        $this->assertNull($person->ageDuringLabel(new Span));
    }

    public function test_age_during_a_period_after_death_is_hidden(): void
    {
        $person = new Span([
            'start_year' => 1815,
            'end_year' => 1852,
        ]);
        $period = new Span([
            'start_year' => 2000,
            'end_year' => 2010,
        ]);

        $this->assertNull($person->ageDuringLabel($period));
    }
}

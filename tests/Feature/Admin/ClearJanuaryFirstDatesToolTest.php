<?php

namespace Tests\Feature\Admin;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class ClearJanuaryFirstDatesToolTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    public function test_the_tool_is_listed_on_the_data_quality_section(): void
    {
        $response = $this->actingAs($this->admin)->get('/admin');

        $response->assertOk();
        $response->assertSee('id="data-quality"', false);
        $response->assertSee('Clear 1 January dates');
        $response->assertSee(route('admin.tools.clear-january-first-dates'), false);
    }

    public function test_non_admin_cannot_open_the_tool(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)
            ->get(route('admin.tools.clear-january-first-dates'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.tools.clear-january-first-dates-action'), ['dry_run' => '0'])
            ->assertForbidden();
    }

    public function test_dry_run_leaves_dates_unchanged(): void
    {
        $span = $this->span('Dry run person', 1901, 1, 1, 1980, 1, 1);

        $this->actingAs($this->admin)
            ->post(route('admin.tools.clear-january-first-dates-action'), ['dry_run' => '1'])
            ->assertRedirect(route('admin.tools.clear-january-first-dates'));

        $span->refresh();
        $this->assertSame(1, $span->start_month);
        $this->assertSame(1, $span->start_day);
        $this->assertSame(1, $span->end_month);
        $this->assertSame(1, $span->end_day);
    }

    public function test_apply_clears_only_january_first_and_can_be_run_again(): void
    {
        $guessed = $this->span('Guessed person', 1879, 1, 1, 1955, 1, 1);
        $endOnly = $this->span('End only', 1920, 6, 14, 1999, 1, 1);
        $realJanuary = $this->span('Real mid January', 2001, 1, 15, null, null, null);
        $september = $this->span('School start', 1990, 9, 1, 1991, 7, 31);
        $yearOnly = $this->span('Already year only', 1800, null, null, null, null, null);

        $this->actingAs($this->admin)
            ->post(route('admin.tools.clear-january-first-dates-action'), ['dry_run' => '0'])
            ->assertRedirect(route('admin.tools.clear-january-first-dates'));

        $guessed->refresh();
        $this->assertSame(1879, $guessed->start_year);
        $this->assertNull($guessed->start_month);
        $this->assertNull($guessed->start_day);
        $this->assertSame('year', $guessed->start_precision);
        $this->assertSame(1955, $guessed->end_year);
        $this->assertNull($guessed->end_month);
        $this->assertNull($guessed->end_day);
        $this->assertSame('year', $guessed->end_precision);

        $endOnly->refresh();
        $this->assertSame(6, $endOnly->start_month);
        $this->assertSame(14, $endOnly->start_day);
        $this->assertSame('day', $endOnly->start_precision);
        $this->assertNull($endOnly->end_month);
        $this->assertNull($endOnly->end_day);
        $this->assertSame('year', $endOnly->end_precision);

        $realJanuary->refresh();
        $this->assertSame(1, $realJanuary->start_month);
        $this->assertSame(15, $realJanuary->start_day);

        $september->refresh();
        $this->assertSame(9, $september->start_month);
        $this->assertSame(1, $september->start_day);
        $this->assertSame(7, $september->end_month);
        $this->assertSame(31, $september->end_day);

        $yearOnly->refresh();
        $this->assertNull($yearOnly->start_month);
        $this->assertNull($yearOnly->start_day);

        $this->actingAs($this->admin)
            ->get(route('admin.tools.clear-january-first-dates'))
            ->assertOk()
            ->assertSee('Nothing to clear.');
    }

    private function span(
        string $name,
        ?int $startYear,
        ?int $startMonth,
        ?int $startDay,
        ?int $endYear,
        ?int $endMonth,
        ?int $endDay
    ): Span {
        return Span::create([
            'name' => $name,
            'type_id' => 'person',
            'owner_id' => $this->admin->id,
            'updater_id' => $this->admin->id,
            'start_year' => $startYear,
            'start_month' => $startMonth,
            'start_day' => $startDay,
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'end_day' => $endDay,
            'access_level' => 'public',
        ]);
    }
}

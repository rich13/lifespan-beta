<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpanDateBoundColumnsTest extends TestCase
{
    public function test_year_month_and_day_bounds_include_leap_february(): void
    {
        $user = User::factory()->create();

        $year = $this->makeSpan($user, [
            'start_year' => 1968,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1968,
            'end_month' => null,
            'end_day' => null,
        ]);
        $month = $this->makeSpan($user, [
            'start_year' => 1968,
            'start_month' => 3,
            'start_day' => null,
            'end_year' => 1968,
            'end_month' => 3,
            'end_day' => null,
        ]);
        $day = $this->makeSpan($user, [
            'start_year' => 1968,
            'start_month' => 3,
            'start_day' => 12,
            'end_year' => 1968,
            'end_month' => 3,
            'end_day' => 12,
        ]);
        $leap = $this->makeSpan($user, [
            'start_year' => 2020,
            'start_month' => 2,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        $this->assertBound($year, '1968-01-01', '1968-12-31', '1968-01-01', '1968-12-31');
        $this->assertBound($month, '1968-03-01', '1968-03-31', '1968-03-01', '1968-03-31');
        $this->assertBound($day, '1968-03-12', '1968-03-12', '1968-03-12', '1968-03-12');
        $this->assertBound($leap, '2020-02-01', '2020-02-29', null, 'infinity');
    }

    public function test_bounds_follow_month_and_day_when_precision_is_stale(): void
    {
        $user = User::factory()->create();
        $span = $this->makeSpan($user, [
            'name' => 'Ghost Stories',
            'type_id' => 'thing',
            'start_year' => 2024,
            'start_month' => 4,
            'start_day' => 12,
            'end_year' => null,
        ]);

        DB::table('spans')->where('id', $span->id)->update([
            'start_precision' => 'year',
        ]);

        $span->refresh();

        $this->assertSame('2024-04-12', $this->boundValue($span->start_min));
        $this->assertSame('2024-04-12', $this->boundValue($span->start_max));
    }

    public function test_open_end_is_infinity(): void
    {
        $user = User::factory()->create();
        $span = $this->makeSpan($user, [
            'start_year' => 1980,
            'start_month' => 5,
            'start_day' => 4,
            'end_year' => null,
        ]);

        $this->assertSame('infinity', $this->boundValue($span->end_min));
        $this->assertSame('infinity', $this->boundValue($span->end_max));
    }

    private function makeSpan(User $user, array $attributes): Span
    {
        $span = Span::create(array_merge([
            'name' => 'Bound span',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ], $attributes));

        return $span->fresh();
    }

    private function assertBound(Span $span, string $startMin, string $startMax, ?string $endMin, string $endMax): void
    {
        $this->assertSame($startMin, $this->boundValue($span->start_min));
        $this->assertSame($startMax, $this->boundValue($span->start_max));
        if ($endMin !== null) {
            $this->assertSame($endMin, $this->boundValue($span->end_min));
        }
        $this->assertSame($endMax, $this->boundValue($span->end_max));
    }

    private function boundValue(mixed $value): string
    {
        return substr((string) $value, 0, 10) === (string) $value || $value === 'infinity'
            ? (string) $value
            : substr((string) $value, 0, 10);
    }
}

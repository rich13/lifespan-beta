<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Carbon\Carbon;
use Tests\TestCase;

class AtYourAgeTimeTravelTest extends TestCase
{
    public function test_homepage_at_your_age_uses_the_users_age_around_the_travel_date(): void
    {
        $user = User::factory()->create();
        $personalSpan = $user->personalSpan;
        $userAge = Carbon::createFromDate(
            $personalSpan->start_year,
            $personalSpan->start_month ?? 1,
            $personalSpan->start_day ?? 1
        )->diff(Carbon::now());

        $this->person($user, 'Ada Victorian', 'ada-victorian', 1850, 3, 15, 1901, 3, 15);
        $this->person($user, 'Already Gone', 'already-gone', 1800, 3, 3, 1870, 6, 15);
        $this->person($user, 'Later Person', 'later-person', 1920, 1, 1, 1990, 1, 1);
        $this->person($user, 'Died Young', 'died-young', 1845, 6, 1, 1860, 6, 1);

        $adaAtUserAge = Carbon::createFromDate(1850, 3, 15)
            ->addYears($userAge->y)
            ->addMonths($userAge->m)
            ->addDays($userAge->d);

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1881-01-01')
            ->get(route('home'));

        $response->assertOk();
        $response->assertSee('People who were your age around 1 January 1881', false);
        $response->assertSee('Ada Victorian was your age on ' . $adaAtUserAge->format('j F Y'), false);
        $response->assertDontSee('Already Gone', false);
        $response->assertDontSee('Later Person', false);
        $response->assertDontSee('Died Young', false);
    }

    private function person(
        User $user,
        string $name,
        string $slug,
        int $startYear,
        int $startMonth,
        int $startDay,
        int $endYear,
        int $endMonth,
        int $endDay
    ): Span {
        return Span::create([
            'name' => $name,
            'slug' => $slug,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => $startYear,
            'start_month' => $startMonth,
            'start_day' => $startDay,
            'start_precision' => 'day',
            'end_year' => $endYear,
            'end_month' => $endMonth,
            'end_day' => $endDay,
            'end_precision' => 'day',
        ]);
    }
}

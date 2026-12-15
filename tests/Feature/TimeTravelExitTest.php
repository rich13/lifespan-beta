<?php

namespace Tests\Feature;

use Tests\TestCase;

class TimeTravelExitTest extends TestCase
{
    public function test_exit_from_span_at_date_returns_to_that_span_in_the_present(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->get(route('time-travel.toggle', ['return' => '/spans/@1950-06-15/ada-lovelace']));

        $response->assertRedirect('/spans/ada-lovelace');
        $response->assertCookieExpired('time_travel_date');
    }

    public function test_exit_keeps_the_current_page_when_it_is_not_a_dated_span_url(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->get(route('time-travel.toggle', ['return' => '/explore/films?page=2']));

        $response->assertRedirect('/explore/films?page=2');
        $response->assertCookieExpired('time_travel_date');
    }

    public function test_exit_uses_the_referrer_when_no_return_path_is_given(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->withHeader('Referer', url('/spans/ada-lovelace/at/1950-06-15'))
            ->get(route('time-travel.toggle'));

        $response->assertRedirect('/spans/ada-lovelace');
    }

    public function test_exit_from_a_photo_at_date_returns_to_that_photo(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->get(route('time-travel.toggle', ['return' => '/photos/holiday/at/1950-06-15']));

        $response->assertRedirect('/photos/holiday');
    }

    public function test_exit_rejects_an_off_site_return_path(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->get(route('time-travel.toggle', ['return' => 'https://evil.example/steal']));

        $response->assertRedirect(route('home'));
    }

    public function test_exit_rejects_a_protocol_relative_return_path(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->get(route('time-travel.toggle', ['return' => '//evil.example/steal']));

        $response->assertRedirect(route('home'));
    }

    public function test_global_exit_returns_to_the_current_page(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withCookie('time_travel_date', '1950-06-15')
            ->withHeader('Referer', url('/places/london'))
            ->get(route('time-travel.exit'));

        $response->assertRedirect('/places/london');
        $response->assertCookieExpired('time_travel_date');
    }

    public function test_starting_time_travel_stays_on_the_current_page(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)->post(route('time-travel.start'), [
            'travel_day' => 1,
            'travel_month' => 1,
            'travel_year' => 1881,
            'return' => '/notes?tab=my',
        ]);

        $response->assertRedirect('/notes?tab=my');
        $response->assertCookie('time_travel_date', '1881-01-01');
    }

    public function test_starting_time_travel_updates_a_date_already_in_the_page_url(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)->post(route('time-travel.start'), [
            'travel_day' => 1,
            'travel_month' => 1,
            'travel_year' => 1881,
            'return' => '/spans/@1950-06-15/ada-lovelace',
        ]);

        $response->assertRedirect('/spans/@1881-01-01/ada-lovelace');
        $response->assertCookie('time_travel_date', '1881-01-01');
    }

    public function test_starting_time_travel_uses_the_referrer_when_no_return_path_is_given(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)
            ->withHeader('Referer', url('/'))
            ->post(route('time-travel.start'), [
                'travel_day' => 15,
                'travel_month' => 6,
                'travel_year' => 1881,
            ]);

        $response->assertRedirect('/');
        $response->assertCookie('time_travel_date', '1881-06-15');
    }

    public function test_starting_time_travel_rejects_an_off_site_return_path(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $response = $this->actingAs($user)->post(route('time-travel.start'), [
            'travel_day' => 1,
            'travel_month' => 1,
            'travel_year' => 1881,
            'return' => 'https://evil.example/steal',
        ]);

        $response->assertRedirect(route('home'));
    }
}

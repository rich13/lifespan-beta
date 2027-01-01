<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\EchoService;
use Carbon\Carbon;
use Tests\TestCase;

class DateExploreEchoesTest extends TestCase
{
    public function test_guest_date_page_does_not_show_the_echoes_card(): void
    {
        $response = $this->get(route('date.explore', ['date' => '2026-12-29']));

        $response->assertOk();
        $response->assertDontSee('id="date-echoes-card"', false);
    }

    public function test_guest_is_redirected_from_date_echoes(): void
    {
        $this->get(route('date.echoes', ['date' => '2026-12-29']))
            ->assertRedirect(route('login'));
    }

    public function test_guest_month_date_page_does_not_show_the_echoes_card(): void
    {
        $response = $this->get(route('date.explore', ['date' => '2026-12']));

        $response->assertOk();
        $response->assertDontSee('id="date-echoes-card"', false);
    }

    public function test_month_page_includes_the_echoes_card_for_a_signed_in_user(): void
    {
        [$user] = $this->youAndMaya();

        $response = $this->actingAs($user)
            ->get(route('date.explore', ['date' => '2026-12']));

        $response->assertOk();
        $response->assertSee('id="date-echoes-card"', false);
        $response->assertSee(route('date.echoes', ['date' => '2026-12']), false);
    }

    public function test_year_date_page_does_not_show_the_echoes_card(): void
    {
        [$user] = $this->youAndMaya();

        $response = $this->actingAs($user)
            ->get(route('date.explore', ['date' => '2026']));

        $response->assertOk();
        $response->assertDontSee('id="date-echoes-card"', false);
    }

    public function test_day_page_includes_the_echoes_card_for_a_signed_in_user(): void
    {
        [$user] = $this->youAndMaya();

        $response = $this->actingAs($user)
            ->get(route('date.explore', ['date' => '2026-12-29']));

        $response->assertOk();
        $response->assertSee('id="date-echoes-card"', false);
        $response->assertSee(route('date.echoes', ['date' => '2026-12-29']), false);
    }

    public function test_date_echoes_include_an_echo_that_lands_on_that_day(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $echo = app(EchoService::class)->onDate($user, $you, Carbon::parse('2026-12-29'))
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $this->assertNotNull($echo);
        $this->assertNotEmpty($echo['short_id']);

        $response = $this->actingAs($user)
            ->get(route('date.echoes', ['date' => '2026-12-29']));

        $response->assertOk();
        $response->assertSee('data-date-echoes-list', false);
        $response->assertSee(route('echoes.show', $echo['short_id']), false);
        $response->assertSeeText('Maya is now the age you were when you moved to Bristol');
        $response->assertDontSeeText('On 29 December 2026');
    }

    public function test_date_echoes_omit_echoes_from_other_days(): void
    {
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $this->assertTrue(
            app(EchoService::class)->onDate($user, $you, Carbon::parse('2026-12-28'))->isEmpty()
        );

        $response = $this->actingAs($user)
            ->get(route('date.echoes', ['date' => '2026-12-28']));

        $response->assertOk();
        $response->assertDontSee('data-date-echoes-list', false);
        $response->assertDontSeeText('Maya is now the age you were when you moved to Bristol');
    }

    public function test_month_echoes_include_an_echo_that_lands_in_that_month(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $echo = app(EchoService::class)->inMonth($user, $you, Carbon::parse('2026-12-01'))
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $this->assertNotNull($echo);
        $this->assertNotEmpty($echo['short_id']);

        $response = $this->actingAs($user)
            ->get(route('date.echoes', ['date' => '2026-12']));

        $response->assertOk();
        $response->assertSee('data-date-echoes-list', false);
        $response->assertSee(route('echoes.show', $echo['short_id']), false);
        $response->assertSee(route('date.explore', ['date' => '2026-12-29']), false);
        $response->assertSeeText('On 29 December 2026');
        $response->assertSeeText('Maya is now the age you were when you moved to Bristol');
    }

    public function test_month_echoes_omit_echoes_from_other_months(): void
    {
        [$user, $you] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 9, 12);

        $this->assertTrue(
            app(EchoService::class)->inMonth($user, $you, Carbon::parse('2026-11-01'))->isEmpty()
        );

        $response = $this->actingAs($user)
            ->get(route('date.echoes', ['date' => '2026-11']));

        $response->assertOk();
        $response->assertDontSee('data-date-echoes-list', false);
        $response->assertDontSeeText('Maya is now the age you were when you moved to Bristol');
    }

    public function test_month_echoes_include_a_month_level_echo_for_that_month(): void
    {
        [$user, $you, $maya] = $this->youAndMaya();
        $this->residence($user, $you, 'Bristol', 2001, 4, null);

        $heard = app(EchoService::class)->listen($user, $you, Carbon::parse('2026-12-29'))
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $this->assertNotNull($heard);
        $this->assertFalse($heard['echo_min']->equalTo($heard['echo_max']));

        $monthDate = $heard['echo_min']->format('Y-m');
        $echo = app(EchoService::class)->inMonth($user, $you, $heard['echo_min'])
            ->first(fn (array $item) => $item['now']->id === $maya->id && $item['relation'] === 'residence');

        $this->assertNotNull($echo);
        $this->assertFalse($echo['echo_min']->equalTo($echo['echo_max']));

        $response = $this->actingAs($user)
            ->get(route('date.echoes', ['date' => $monthDate]));

        $response->assertOk();
        $response->assertSee('data-date-echoes-list', false);
        $response->assertSeeText('Around '.$echo['echo_min']->format('F Y'));
        $response->assertSeeText('Maya');
    }

    /**
     * @return array{0: User, 1: Span, 2: Span}
     */
    private function youAndMaya(): array
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980, 5, 4);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005, 8, 20);
        $maya->addParent($you);

        return [$user, $you->fresh(), $maya->fresh()];
    }

    private function attachPersonalSpan(User $user, Span $span): void
    {
        $span->update([
            'is_personal_span' => true,
            'owner_id' => $user->id,
            'access_level' => 'private',
        ]);
        $user->personal_span_id = $span->id;
        $user->save();
        $user->unsetRelation('personalSpan');
    }

    private function person(
        User $user,
        string $name,
        int $year,
        ?int $month,
        ?int $day
    ): Span {
        return Span::create([
            'name' => $name,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ])->fresh();
    }

    private function residence(User $user, Span $person, string $placeName, int $year, ?int $month, ?int $day): void
    {
        $place = Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' lived in '.$placeName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        Connection::create([
            'type_id' => 'residence',
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
}

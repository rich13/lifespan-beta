<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SignedInTourTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_homepage_does_not_offer_the_tour(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertDontSee('data-tour-start="welcome"', false);
        $response->assertDontSee('data-tour="main-menu-tour"', false);
        $response->assertDontSee('id="lifespan-user-tour"', false);
        $response->assertDontSee('id="lifespan-guest-tour"', false);
    }

    public function test_signed_in_homepage_offers_the_menu_tour(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/');

        $response->assertOk();
        $response->assertSee('data-tour="main-menu-tour"', false);
        $response->assertSee('data-tour="main-menu"', false);
        $response->assertSee('data-tour="main-menu-toggle"', false);
        $response->assertSee('data-tour="main-menu-home"', false);
        $response->assertSee('data-tour="main-menu-explore"', false);
        $response->assertSee('data-tour="top-menu"', false);
        $response->assertSee('data-tour="user-menu"', false);
        $response->assertSee('data-tour="home-cards"', false);
        $response->assertSee('data-tour="home-events"', false);
        $response->assertSee('data-tour="home-right-column"', false);
        $response->assertSee('data-tour-start="welcome"', false);
        $response->assertSee('id="lifespan-user-tour"', false);
        $response->assertSee('Take the tour any time', false);
        $response->assertSee('Go on the tour', false);
        $response->assertSee('The main menu', false);
        $response->assertSee('The top menu', false);
        $response->assertSee('We will come back to it later.', false);
        $response->assertSee('These cards are examples of the kind of thing that could sit on the homepage.', false);
        $response->assertSee('This column is a collection of things of various kinds to look at', false);
    }

    public function test_signed_in_user_can_dismiss_the_tour_intro(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('tour.progress'), [
            'introDismissed' => true,
            'active' => false,
            'completed' => false,
            'index' => 0,
        ]);

        $response->assertOk();
        $this->assertTrue($user->fresh()->getMeta('tours.welcome.introDismissed'));

        $home = $this->actingAs($user->fresh())->get('/');
        $home->assertOk();
        $home->assertSee('"introDismissed":true', false);
    }

    public function test_guest_cannot_save_tour_progress(): void
    {
        $response = $this->postJson(route('tour.progress'), [
            'introDismissed' => true,
        ]);

        $response->assertUnauthorized();
    }

    public function test_signed_in_tour_starts_at_the_menu_button(): void
    {
        $intro = config('tours.user.intro');
        $steps = config('tours.user.steps');

        $this->assertSame('menu-tour-advert', $intro['id']);
        $this->assertSame('[data-tour="main-menu-tour"]', $intro['element']);
        $this->assertNotEmpty($steps);
        $this->assertSame('main-menu', $steps[0]['id']);
        $this->assertSame('[data-tour="main-menu"]', $steps[0]['element']);
        $this->assertSame('main-menu-minimise', $steps[1]['id']);
        $this->assertSame('main-menu-home', $steps[2]['id']);
        $this->assertSame('main-menu-echoes', $steps[12]['id']);
        $this->assertSame('main-menu-explore', $steps[13]['id']);
        $this->assertSame('main-menu-tour', $steps[14]['id']);
        $this->assertSame('top-menu', $steps[15]['id']);
        $this->assertSame('user-menu', $steps[16]['id']);
        $this->assertTrue($steps[16]['openUserMenu']);
        $this->assertSame('home-cards', $steps[17]['id']);
        $this->assertSame('/', $steps[17]['path']);
        $this->assertSame('home-anniversaries', $steps[18]['id']);
        $this->assertSame('home-right-column', $steps[array_key_last($steps)]['id']);
        $this->assertSame('welcome', config('tours.user.id'));
        $this->assertTrue(config('tours.user.autoStart'));
    }
}

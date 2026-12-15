<?php

namespace Tests\Feature;

use App\Models\Span;
use Tests\TestCase;

class PublicRoutesTest extends TestCase
{

    public function test_home_page_loads(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
        $response->assertViewIs('home');
    }

    public function test_spans_index_loads(): void
    {
        $owner = $this->createUserWithoutPersonalSpan();

        // A thing's creator is sometimes stored as a name. That must not 500 the index.
        Span::factory()->create([
            'name' => 'Index Film Kubrick',
            'type_id' => 'thing',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1964,
            'metadata' => ['subtype' => 'film', 'creator' => 'Stanley Kubrick'],
        ]);

        $this->get('/spans')->assertStatus(200)->assertViewIs('spans.index');

        $response = $this->get('/spans?search='.urlencode('Index Film Kubrick'));
        $response->assertStatus(200);
        $response->assertViewIs('spans.index');
        $response->assertSee('Index Film Kubrick');
    }

    public function test_login_page_loads(): void
    {
        $response = $this->get('/signin');

        $response->assertStatus(200);
        $response->assertViewIs('auth.email-first');
    }

    public function test_email_auth_form_loads(): void
    {
        $response = $this->get('/auth/email');

        $response->assertStatus(302);
        $response->assertRedirect(route('login'));
    }

    public function test_email_auth_submission(): void
    {
        $uniqueEmail = 'test_' . uniqid() . '@example.com';
        $response = $this->post('/auth/email', [
            'email' => $uniqueEmail
        ]);

        $response->assertRedirect(route('register'));
        $response->assertSessionHas('email', $uniqueEmail);
    }
} 
<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PhotoEditRouteTest extends TestCase
{
    public function test_photo_edit_url_opens_the_edit_page(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Thatcher portrait');

        $response = $this->actingAs($user)->get(route('photos.edit', $photo));

        $response->assertOk();
        $response->assertViewIs('photos.edit');
        $response->assertSee('Thatcher portrait');
    }

    public function test_guest_photo_edit_url_asks_for_login(): void
    {
        $photo = $this->photoOwnedBy(User::factory()->create(), 'Guest locked photo');

        $response = $this->get(route('photos.edit', $photo));

        $response->assertRedirect(route('login'));
    }

    public function test_photo_compare_url_renders_comparison_without_redirecting_to_itself(): void
    {
        $user = User::factory()->create();
        $photo = $this->photoOwnedBy($user, 'Compare portrait');

        $fromSpan = $this->actingAs($user)->get(route('spans.compare', $photo));
        $fromSpan->assertRedirect(route('photos.compare', $photo));

        $response = $this->actingAs($user)->get(route('photos.compare', $photo));

        $response->assertOk();
        $response->assertViewIs('spans.compare');
        $response->assertSee('Compare portrait');
    }

    public function test_photo_connection_predicate_is_not_treated_as_a_missing_controller(): void
    {
        $photo = $this->photoOwnedBy(User::factory()->create(), 'Connected portrait', 'public');

        $response = $this->get(route('photos.connections', [
            'photo' => $photo,
            'predicate' => 'not-a-predicate',
        ]));

        $response->assertRedirect(route('spans.show', $photo));
    }

    private function photoOwnedBy(User $user, string $name, string $accessLevel = 'private'): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'thing',
            'metadata' => ['subtype' => 'photo'],
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => $accessLevel,
        ]);
    }
}

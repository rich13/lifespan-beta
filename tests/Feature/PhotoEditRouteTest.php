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
        $response->assertSee('photo-edit-form', false);
        $response->assertSee('photo-edit-page', false);
        $response->assertDontSee('Photo Preview');
        $response->assertDontSee('Photo Details');
        $response->assertDontSee('Back to Photo');
        $response->assertSee('data-span-status-bar', false);
        $response->assertDontSee('id="access_level"', false);
        $response->assertDontSee('id="photographer"', false);
        $response->assertDontSee('id="location"', false);
        $response->assertDontSee('id="tags"', false);
    }

    public function test_photo_edit_save_keeps_the_existing_access_level(): void
    {
        $user = User::factory()->create();
        $photo = $this->datedPhoto($user, 'Shared portrait', 1996, 3, 8);
        $photo->forceFill(['access_level' => 'shared'])->save();

        $this->actingAs($user)
            ->put(route('photos.update', $photo), $this->datePayload($photo, '8', '3', '1996'))
            ->assertRedirect(route('photos.show', $photo));

        $this->assertSame('shared', $photo->fresh()->access_level);
    }

    public function test_photo_edit_save_keeps_import_metadata_that_is_not_on_the_form(): void
    {
        $user = User::factory()->create();
        $photo = $this->datedPhoto($user, 'Imported portrait', 2011, 6, 7);
        $photo->forceFill([
            'metadata' => array_merge($photo->metadata ?? [], [
                'photographer' => 'Studio',
                'location' => 'Lewisham',
                'tags' => ['family', 'visit'],
            ]),
        ])->save();

        $this->actingAs($user)
            ->put(route('photos.update', $photo), $this->datePayload($photo->fresh(), '7', '6', '2011'))
            ->assertRedirect(route('photos.show', $photo));

        $metadata = $photo->fresh()->metadata;
        $this->assertSame('Studio', $metadata['photographer']);
        $this->assertSame('Lewisham', $metadata['location']);
        $this->assertSame(['family', 'visit'], $metadata['tags']);
    }

    public function test_photo_edit_date_fields_follow_the_stored_precision(): void
    {
        $user = User::factory()->create();
        $yearOnly = $this->photoOwnedBy($user, 'Year only photo');
        $yearOnly->forceFill([
            'start_year' => 1881,
            'start_month' => null,
            'start_day' => null,
            'end_year' => 1881,
            'end_month' => null,
            'end_day' => null,
        ])->save();

        $yearOnlyPage = $this->actingAs($user)->get(route('photos.edit', $yearOnly));
        $yearOnlyPage->assertOk();
        $yearOnlyPage->assertDontSee('name="metadata[date_taken]"', false);
        $yearOnlyPage->assertDontSee('id="date_taken"', false);
        $this->assertMatchesRegularExpression('/name="start_day"[^>]*value=""/', $yearOnlyPage->getContent());
        $this->assertMatchesRegularExpression('/name="start_month"[^>]*value=""/', $yearOnlyPage->getContent());
        $this->assertMatchesRegularExpression('/name="start_year"[^>]*value="1881"/', $yearOnlyPage->getContent());

        $fullDate = $this->photoOwnedBy($user, 'Full date photo');
        $fullDate->forceFill([
            'start_year' => 1996,
            'start_month' => 3,
            'start_day' => 8,
            'end_year' => 1996,
            'end_month' => 3,
            'end_day' => 8,
        ])->save();

        $fullDatePage = $this->actingAs($user)->get(route('photos.edit', $fullDate));
        $fullDatePage->assertOk();
        $this->assertMatchesRegularExpression('/name="start_day"[^>]*value="8"/', $fullDatePage->getContent());
        $this->assertMatchesRegularExpression('/name="start_month"[^>]*value="3"/', $fullDatePage->getContent());
        $this->assertMatchesRegularExpression('/name="start_year"[^>]*value="1996"/', $fullDatePage->getContent());
    }

    public function test_photo_date_can_be_saved_at_year_month_or_day_precision(): void
    {
        $user = User::factory()->create();
        $photo = $this->datedPhoto($user, 'Precision photo', 1996, 3, 8);

        $this->actingAs($user)->put(route('photos.update', $photo), $this->datePayload($photo, '', '', '1881'))
            ->assertRedirect(route('photos.show', $photo));

        $photo->refresh();
        $this->assertSame(1881, $photo->start_year);
        $this->assertNull($photo->start_month);
        $this->assertNull($photo->start_day);
        $this->assertSame('year', $photo->start_precision);
        $this->assertSame(1881, $photo->end_year);
        $this->assertNull($photo->end_month);
        $this->assertNull($photo->end_day);
        $this->assertSame('year', $photo->end_precision);
        $this->assertSame('1881', $photo->metadata['date_taken']);
        $this->assertSame('photo', $photo->metadata['subtype']);

        $this->actingAs($user)->put(route('photos.update', $photo), $this->datePayload($photo, '', '6', '1881'))
            ->assertRedirect(route('photos.show', $photo));

        $photo->refresh();
        $this->assertSame(6, $photo->start_month);
        $this->assertNull($photo->start_day);
        $this->assertSame('month', $photo->start_precision);
        $this->assertSame(6, $photo->end_month);
        $this->assertNull($photo->end_day);
        $this->assertSame('month', $photo->end_precision);
        $this->assertSame('1881-06', $photo->metadata['date_taken']);

        $this->actingAs($user)->put(route('photos.update', $photo), $this->datePayload($photo, '8', '6', '1881'))
            ->assertRedirect(route('photos.show', $photo));

        $photo->refresh();
        $this->assertSame(8, $photo->start_day);
        $this->assertSame(6, $photo->start_month);
        $this->assertSame(1881, $photo->start_year);
        $this->assertSame('day', $photo->start_precision);
        $this->assertSame(8, $photo->end_day);
        $this->assertSame(6, $photo->end_month);
        $this->assertSame('day', $photo->end_precision);
        $this->assertSame('1881-06-08', $photo->metadata['date_taken']);
    }

    public function test_photo_date_rejects_a_day_without_a_month(): void
    {
        $user = User::factory()->create();
        $photo = $this->datedPhoto($user, 'Invalid day photo', 1996, 3, 8);

        $response = $this->actingAs($user)
            ->from(route('photos.edit', $photo))
            ->put(route('photos.update', $photo), $this->datePayload($photo, '8', '', '1996'));

        $response->assertRedirect(route('photos.edit', $photo));
        $response->assertSessionHasErrors('start_day');

        $photo->refresh();
        $this->assertSame(1996, $photo->start_year);
        $this->assertSame(3, $photo->start_month);
        $this->assertSame(8, $photo->start_day);
        $this->assertSame('day', $photo->start_precision);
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

    private function datedPhoto(User $user, string $name, int $year, int $month, int $day): Span
    {
        $photo = $this->photoOwnedBy($user, $name);
        $photo->forceFill([
            'state' => 'complete',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
            'end_year' => $year,
            'end_month' => $month,
            'end_day' => $day,
            'metadata' => [
                'subtype' => 'photo',
                'date_taken' => sprintf('%04d-%02d-%02d', $year, $month, $day),
            ],
        ])->save();

        return $photo->fresh();
    }

    /**
     * @return array<string, mixed>
     */
    private function datePayload(Span $photo, string $day, string $month, string $year): array
    {
        return [
            'name' => $photo->name,
            'description' => $photo->description,
            'start_day' => $day,
            'start_month' => $month,
            'start_year' => $year,
            'metadata' => [
                'camera' => 'Leica',
            ],
        ];
    }
}

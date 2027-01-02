<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class SpanNavSearchTest extends TestCase
{
    public function test_search_defaults_to_ten_results_and_keeps_existing_fields(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchLimit'.$this->uniqueToken();
        $this->createPeople($user, $needle, 12);

        $response = $this->getJson('/spans/search?q='.urlencode($needle));

        $response->assertOk()
            ->assertJsonCount(10, 'spans')
            ->assertJsonStructure([
                'spans' => [
                    '*' => [
                        'id',
                        'name',
                        'type_id',
                        'type_name',
                        'state',
                        'subtype',
                        'start_year',
                        'end_year',
                        'thumbnail_url',
                    ],
                ],
            ]);
    }

    public function test_search_accepts_limit_thirty(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchThirty'.$this->uniqueToken();
        $this->createPeople($user, $needle, 32);

        $this->getJson('/spans/search?q='.urlencode($needle).'&limit=30')
            ->assertOk()
            ->assertJsonCount(30, 'spans');
    }

    public function test_search_caps_limit_at_thirty(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchCap'.$this->uniqueToken();
        $this->createPeople($user, $needle, 32);

        $this->getJson('/spans/search?q='.urlencode($needle).'&limit=50')
            ->assertOk()
            ->assertJsonCount(30, 'spans');
    }

    public function test_search_includes_years_and_null_thumbnail_when_none_exist(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchYears'.$this->uniqueToken();
        $span = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 1970,
            'end_year' => 1995,
            'metadata' => null,
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $span->id,
                'start_year' => 1970,
                'end_year' => 1995,
                'thumbnail_url' => null,
            ]);
    }

    public function test_search_uses_featured_photo_thumbnail(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchFeatured'.$this->uniqueToken();
        $person = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 1980,
            'end_year' => null,
        ]);
        $photo = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => 'Portrait of '.$needle,
            'access_level' => 'public',
            'metadata' => [
                'subtype' => 'photo',
                'thumbnail_url' => 'https://example.com/featured-'.$needle.'.jpg',
            ],
        ]);
        Connection::factory()->create([
            'parent_id' => $photo->id,
            'child_id' => $person->id,
            'type_id' => 'features',
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $person->id,
                'start_year' => 1980,
                'thumbnail_url' => 'https://example.com/featured-'.$needle.'.jpg',
            ]);
    }

    public function test_search_uses_stored_thumbnail_url(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $needle = 'NavSearchStored'.$this->uniqueToken();
        $book = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'thing',
            'name' => $needle,
            'access_level' => 'public',
            'start_year' => 2001,
            'end_year' => null,
            'metadata' => [
                'subtype' => 'book',
                'thumbnail_url' => 'https://example.com/book-'.$needle.'.jpg',
            ],
        ]);

        $this->getJson('/spans/search?q='.urlencode($needle))
            ->assertOk()
            ->assertJsonFragment([
                'id' => $book->id,
                'start_year' => 2001,
                'thumbnail_url' => 'https://example.com/book-'.$needle.'.jpg',
            ]);
    }

    private function createPeople(User $user, string $needle, int $count): void
    {
        for ($i = 1; $i <= $count; $i++) {
            Span::factory()->create([
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'type_id' => 'person',
                'name' => $needle.' Person '.$i,
                'access_level' => 'public',
                'start_year' => 1900 + $i,
                'end_year' => 1950 + $i,
            ]);
        }
    }

    private function uniqueToken(): string
    {
        return substr(str_replace('-', '', (string) \Illuminate\Support\Str::uuid()), 0, 12);
    }
}

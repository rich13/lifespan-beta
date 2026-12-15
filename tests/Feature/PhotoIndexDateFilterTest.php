<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PhotoIndexDateFilterTest extends TestCase
{
    public function test_photos_index_can_show_photos_with_or_without_a_date(): void
    {
        $user = User::factory()->create();

        $dated = Span::factory()->create([
            'name' => 'Dated concert photo',
            'type_id' => 'thing',
            'state' => 'complete',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1996,
            'start_month' => 3,
            'start_day' => 8,
            'end_year' => 1996,
            'end_month' => 3,
            'end_day' => 8,
            'metadata' => ['subtype' => 'photo'],
        ]);

        $undated = Span::factory()->create([
            'name' => 'Undated portrait photo',
            'type_id' => 'thing',
            'state' => 'placeholder',
            'access_level' => 'public',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => null,
            'end_year' => null,
            'metadata' => ['subtype' => 'photo'],
        ]);

        $this->get(route('photos.index', ['dated' => 'with']))
            ->assertOk()
            ->assertSee($dated->name)
            ->assertDontSee($undated->name);

        $this->get(route('photos.index', ['dated' => 'without']))
            ->assertOk()
            ->assertSee($undated->name)
            ->assertDontSee($dated->name);
    }
}

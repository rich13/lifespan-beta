<?php

namespace Tests\Unit\Services;

use App\Models\Span;
use App\Services\NearMissSpanMatcher;
use Tests\TestCase;

class NearMissSpanMatcherTest extends TestCase
{
    private NearMissSpanMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new NearMissSpanMatcher();
    }

    public function test_an_apostrophe_difference_is_a_near_miss(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $school = $this->organisation("Alleyn's Apostrophe Xk7", $viewer);

        $matches = $this->matcher->find('Alleyns Apostrophe Xk7', 'organisation', $viewer);

        $this->assertCount(1, $matches);
        $this->assertSame($school->id, $matches[0]['id']);
        $this->assertSame("Alleyn's Apostrophe Xk7", $matches[0]['name']);
    }

    public function test_a_one_letter_typo_is_a_near_miss(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $school = $this->organisation('Southampton Typo Xk7', $viewer);

        $matches = $this->matcher->find('Southampten Typo Xk7', 'organisation', $viewer);

        $this->assertSame($school->id, $matches[0]['id'] ?? null);
    }

    public function test_an_exact_name_is_left_for_the_existing_matcher(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $this->organisation('Exact School Near Xk7', $viewer);

        $this->assertSame([], $this->matcher->find('Exact School Near Xk7', 'organisation', $viewer));
    }

    public function test_a_different_school_name_is_not_suggested(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $this->organisation("Alleyn's Different Xk7", $viewer);

        $this->assertSame([], $this->matcher->find('Dulwich Different Xk7', 'organisation', $viewer));
    }

    public function test_a_near_miss_of_another_type_is_ignored(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        Span::factory()->create([
            'name' => "Alleyn's Placeonly Xk7",
            'type_id' => 'place',
            'owner_id' => $viewer->id,
            'updater_id' => $viewer->id,
            'access_level' => 'public',
        ]);

        $this->assertSame([], $this->matcher->find('Alleyns Placeonly Xk7', 'organisation', $viewer));
    }

    private function organisation(string $name, $owner): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'organisation',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
        ]);
    }
}

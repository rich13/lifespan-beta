<?php

namespace Tests\Unit\Services;

use App\Models\Span;
use App\Services\ConnectableSpanMatcher;
use Tests\TestCase;

class ConnectableSpanMatcherTest extends TestCase
{
    private ConnectableSpanMatcher $matcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->matcher = new ConnectableSpanMatcher();
    }

    public function test_a_longer_place_name_matches_the_shorter_place_we_already_have(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $owner = $this->createUserWithoutPersonalSpan();
        $place = $this->place('Harbourtown Xk7', $owner, 'public');
        $this->place('Harbourtown Xk7, Ontario', $owner, 'public');
        $this->place('Harbourtown Borough Xk7', $owner, 'public');
        $this->place('England Xk7', $owner, 'public');
        $this->place('Harbourtown Xk7, England', $owner, 'private');

        $match = $this->matcher->find('Harbourtown Xk7, England', 'place', $viewer);

        $this->assertNotNull($match);
        $this->assertSame($place->id, $match->id);
    }

    public function test_an_exact_place_name_is_used_when_we_already_have_it(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $exact = $this->place('Millford Xk7, England', $viewer, 'public');
        $this->place('Millford Xk7', $viewer, 'public');

        $match = $this->matcher->find('Millford Xk7, England', 'place', $viewer);

        $this->assertSame($exact->id, $match?->id);
    }

    public function test_a_bare_name_is_not_guessed_when_several_qualified_places_exist(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $this->place('Riverton Xk7, England', $viewer, 'public');
        $this->place('Riverton Xk7, Ontario', $viewer, 'public');

        $this->assertNull($this->matcher->find('Riverton Xk7', 'place', $viewer));
    }

    public function test_a_place_name_does_not_match_a_span_of_another_type(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        Span::factory()->create([
            'name' => 'Persononly Xk7',
            'type_id' => 'person',
            'owner_id' => $viewer->id,
            'updater_id' => $viewer->id,
            'access_level' => 'public',
        ]);

        $this->assertNull($this->matcher->find('Persononly Xk7, England', 'place', $viewer));
    }

    public function test_a_parenthetical_place_name_matches_the_place_without_the_qualifier(): void
    {
        $viewer = $this->createUserWithoutPersonalSpan();
        $place = $this->place('Seaport Xk7', $viewer, 'public');

        $match = $this->matcher->find('Seaport Xk7 (France)', 'place', $viewer);

        $this->assertSame($place->id, $match?->id);
    }

    private function place(string $name, $owner, string $access): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => $access,
        ]);
    }
}

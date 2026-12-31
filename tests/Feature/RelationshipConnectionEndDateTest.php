<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\ConfigurableStoryGeneratorService;
use App\Services\RelationshipConnectionEndDateService;
use Tests\TestCase;

class RelationshipConnectionEndDateTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
    }

    public function test_relationship_ends_when_one_partner_dies_and_keeps_its_start_date(): void
    {
        [$person, $partner, $connectionSpan] = $this->createOpenRelationship(1945);

        $partner->update([
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(1945, $connectionSpan->start_year);
        $this->assertSame(1993, $connectionSpan->end_year);
        $this->assertSame(5, $connectionSpan->end_month);
        $this->assertSame(19, $connectionSpan->end_day);
        $this->assertSame($person->id, $person->fresh()->id);
    }

    public function test_relationship_uses_the_earlier_death_when_both_partners_are_dead(): void
    {
        [$survivor, $partner, $connectionSpan] = $this->createOpenRelationship(1945);

        $partner->update([
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        $connectionSpan->refresh();
        $this->assertSame(1993, $connectionSpan->end_year);

        $survivor->update([
            'end_year' => 2014,
            'end_month' => 7,
            'end_day' => 15,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(1993, $connectionSpan->end_year);
        $this->assertSame(5, $connectionSpan->end_month);
        $this->assertSame(19, $connectionSpan->end_day);
    }

    public function test_earlier_recorded_relationship_end_is_kept(): void
    {
        [, $partner, $connectionSpan] = $this->createOpenRelationship(1945, 1980);

        $partner->update([
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(1980, $connectionSpan->end_year);
        $this->assertNull($connectionSpan->end_month);
        $this->assertNull($connectionSpan->end_day);
    }

    public function test_creating_a_relationship_after_a_death_sets_the_end_date(): void
    {
        $person = $this->createPerson('Living Partner', 1920);
        $partner = $this->createPerson('Deceased Partner', 1919, [
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        $connectionSpan = Span::create([
            'name' => 'Relationship after death',
            'type_id' => 'connection',
            'start_year' => 1945,
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
        ]);

        Connection::create([
            'parent_id' => $person->id,
            'child_id' => $partner->id,
            'type_id' => 'relationship',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(1945, $connectionSpan->start_year);
        $this->assertSame(1993, $connectionSpan->end_year);
        $this->assertSame(5, $connectionSpan->end_month);
        $this->assertSame(19, $connectionSpan->end_day);
    }

    public function test_sync_command_backfills_open_relationships_after_a_death(): void
    {
        [, $partner, $connectionSpan] = $this->createOpenRelationship(1945);

        $partner->update([
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        // Simulate historical rows that stayed open after a death.
        $connectionSpan->refresh();
        $connectionSpan->end_year = null;
        $connectionSpan->end_month = null;
        $connectionSpan->end_day = null;
        $connectionSpan->end_precision = null;
        $connectionSpan->save();

        $connectionSpan->refresh();
        $this->assertNull($connectionSpan->end_year);

        $this->artisan('sync:relationship-connection-end-dates')
            ->assertSuccessful();

        $connectionSpan->refresh();

        $this->assertSame(1945, $connectionSpan->start_year);
        $this->assertSame(1993, $connectionSpan->end_year);
        $this->assertSame(5, $connectionSpan->end_month);
        $this->assertSame(19, $connectionSpan->end_day);
    }

    public function test_deceased_person_story_uses_past_relationship_wording_after_the_end_date_is_set(): void
    {
        [$person, $partner] = $this->createOpenRelationship(1945);

        $person->update([
            'end_year' => 2014,
            'end_month' => 7,
            'end_day' => 15,
            'metadata' => ['gender' => 'female'],
        ]);
        $partner->update([
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        $story = (new ConfigurableStoryGeneratorService())->generateStory($person->fresh());
        $storyText = implode(' ', $story['paragraphs'] ?? []);

        $this->assertStringContainsString('She had a relationship with', $storyText);
        $this->assertStringContainsString('Joseph Example', $storyText);
        $this->assertStringNotContainsString('had had a relationship', $storyText);
        $this->assertStringNotContainsString('current relationship', $storyText);
    }

    public function test_dry_run_does_not_change_relationship_dates(): void
    {
        [, $partner, $connectionSpan] = $this->createOpenRelationship(1945);

        $partner->update([
            'end_year' => 1993,
            'end_month' => 5,
            'end_day' => 19,
        ]);

        $connectionSpan->refresh();
        $connectionSpan->end_year = null;
        $connectionSpan->end_month = null;
        $connectionSpan->end_day = null;
        $connectionSpan->end_precision = null;
        $connectionSpan->save();
        $connectionSpan->refresh();
        $this->assertNull($connectionSpan->end_year);

        $result = app(RelationshipConnectionEndDateService::class)->syncAll(true);

        $connectionSpan->refresh();

        $this->assertNotEmpty($result['issues']);
        $this->assertSame(0, $result['updated']);
        $this->assertNull($connectionSpan->end_year);
    }

    /**
     * @return array{0: Span, 1: Span, 2: Span}
     */
    private function createOpenRelationship(int $startYear, ?int $endYear = null): array
    {
        $person = $this->createPerson('Peggy Example', 1920);
        $partner = $this->createPerson('Joseph Example', 1919);

        $connectionSpan = Span::create([
            'name' => 'Peggy and Joseph relationship',
            'type_id' => 'connection',
            'start_year' => $startYear,
            'end_year' => $endYear,
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
        ]);

        Connection::create([
            'parent_id' => $person->id,
            'child_id' => $partner->id,
            'type_id' => 'relationship',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return [$person, $partner, $connectionSpan];
    }

    private function createPerson(string $name, int $startYear, array $extra = []): Span
    {
        return Span::create(array_merge([
            'name' => $name,
            'type_id' => 'person',
            'start_year' => $startYear,
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ], $extra));
    }
}

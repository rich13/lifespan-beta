<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\ConfigurableStoryGeneratorService;
use App\Services\CreatedConnectionDateService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CreatedConnectionDateTest extends TestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['is_admin' => true]);
    }

    public function test_created_connection_with_only_a_start_date_is_closed_on_the_same_date(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(2002, $connectionSpan->start_year);
        $this->assertSame(2002, $connectionSpan->end_year);
        $this->assertNull($connectionSpan->end_month);
        $this->assertNull($connectionSpan->end_day);
    }

    public function test_created_connection_keeps_a_period_when_start_and_end_differ(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 1987,
            'start_month' => 9,
            'end_year' => 1991,
            'end_month' => 4,
            'end_day' => 25,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(1987, $connectionSpan->start_year);
        $this->assertSame(9, $connectionSpan->start_month);
        $this->assertSame(1991, $connectionSpan->end_year);
        $this->assertSame(4, $connectionSpan->end_month);
        $this->assertSame(25, $connectionSpan->end_day);
    }

    public function test_undated_created_connection_stays_undated(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection();

        $connectionSpan->refresh();

        $this->assertNull($connectionSpan->start_year);
        $this->assertNull($connectionSpan->end_year);
    }

    public function test_clearing_the_end_date_of_a_created_connection_closes_it_again(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
            'start_month' => 6,
            'start_day' => 12,
        ]);

        $connectionSpan->refresh();
        $connectionSpan->end_year = null;
        $connectionSpan->end_month = null;
        $connectionSpan->end_day = null;
        $connectionSpan->save();
        $connectionSpan->refresh();

        $this->assertSame(2002, $connectionSpan->end_year);
        $this->assertSame(6, $connectionSpan->end_month);
        $this->assertSame(12, $connectionSpan->end_day);
    }

    public function test_other_connection_types_may_stay_open_ended(): void
    {
        $person = $this->createSpan('Test Person', 'person', 1950);
        $place = $this->createSpan('Test Place', 'place', 1800);
        $connectionSpan = Span::create([
            'name' => 'Test Person lived in Test Place',
            'type_id' => 'connection',
            'start_year' => 1990,
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
        ]);

        Connection::create([
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'type_id' => 'residence',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $connectionSpan->refresh();

        $this->assertSame(1990, $connectionSpan->start_year);
        $this->assertNull($connectionSpan->end_year);
    }

    public function test_created_work_dates_are_left_alone(): void
    {
        $work = $this->createSpan('The Life of Mammals', 'thing', 2002);
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
        ], $work);

        $work->refresh();
        $connectionSpan->refresh();

        $this->assertSame(2002, $work->start_year);
        $this->assertNull($work->end_year);
        $this->assertSame(2002, $connectionSpan->end_year);
    }

    public function test_command_closes_legacy_open_ended_created_connections(): void
    {
        [$connection, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
        ]);

        $this->reopenConnectionSpan($connectionSpan);

        $this->artisan('sync:created-connection-end-dates', ['--dry-run' => true])
            ->expectsOutputToContain('DRY RUN MODE')
            ->assertSuccessful();

        $connectionSpan->refresh();
        $this->assertNull($connectionSpan->end_year);

        $this->artisan('sync:created-connection-end-dates')
            ->expectsOutputToContain('Updated 1 created connections.')
            ->assertSuccessful();

        $connectionSpan->refresh();
        $this->assertSame(2002, $connectionSpan->end_year);
        $this->assertSame($connection->id, $connection->fresh()->id);
    }

    public function test_command_leaves_duration_created_connections_alone(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 1852,
            'end_year' => 1853,
        ]);

        $this->artisan('sync:created-connection-end-dates')
            ->expectsOutputToContain('All dated created connections already have an end date.')
            ->assertSuccessful();

        $connectionSpan->refresh();
        $this->assertSame(1852, $connectionSpan->start_year);
        $this->assertSame(1853, $connectionSpan->end_year);
    }

    public function test_closed_created_connection_page_shows_a_single_date(): void
    {
        [$connection, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
        ]);

        $connection->load(['subject', 'object', 'type', 'connectionSpan']);
        $url = route('spans.connection.by-id', [
            'subject' => $connection->subject,
            'predicate' => str_replace(' ', '-', $connection->type->forward_predicate),
            'object' => $connection->object,
            'shortId' => $connectionSpan->fresh()->short_id,
        ]);

        $response = $this->actingAs($this->user)->get($url);

        $response->assertOk();
        $response->assertSee('2002');
        $response->assertDontSee('2002 – now');
        $response->assertDontSee('to 2002');
    }

    public function test_closed_created_connection_story_uses_in_for_a_year_only_date(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
        ]);

        $storyText = $this->plainStoryText($connectionSpan->fresh());

        $this->assertStringContainsString('created Example Work in 2002', $storyText);
        $this->assertStringNotContainsString('on 2002', $storyText);
        $this->assertStringNotContainsString('since', $storyText);
        $this->assertStringNotContainsString('until', $storyText);
    }

    public function test_closed_created_connection_story_uses_in_for_a_month_and_year_date(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
            'start_month' => 3,
        ]);

        $storyText = $this->plainStoryText($connectionSpan->fresh());

        $this->assertStringContainsString('created Example Work in March 2002', $storyText);
        $this->assertStringNotContainsString('on March 2002', $storyText);
    }

    public function test_closed_created_connection_story_uses_on_for_a_full_date(): void
    {
        [, , $connectionSpan] = $this->createCreatedConnection([
            'start_year' => 2002,
            'start_month' => 3,
            'start_day' => 8,
        ]);

        $storyText = $this->plainStoryText($connectionSpan->fresh());

        $this->assertStringContainsString('created Example Work on March 8, 2002', $storyText);
        $this->assertStringNotContainsString('in March 8, 2002', $storyText);
    }

    public function test_service_does_not_close_a_created_connection_that_already_has_an_end_date(): void
    {
        [$connection] = $this->createCreatedConnection([
            'start_year' => 1852,
            'end_year' => 1853,
        ]);

        $closed = app(CreatedConnectionDateService::class)->closeConnectionIfNeeded($connection->fresh());

        $this->assertFalse($closed);
        $this->assertSame(1853, $connection->fresh()->connectionSpan->end_year);
    }

    /**
     * @param  array<string, int>  $connectionDates
     * @return array{0: Connection, 1: Span, 2: Span}
     */
    private function createCreatedConnection(array $connectionDates = [], ?Span $work = null): array
    {
        $person = $this->createSpan('David Example', 'person', 1926);
        $work ??= $this->createSpan('Example Work', 'thing', $connectionDates['start_year'] ?? 2002);

        $connectionSpan = Span::create(array_merge([
            'name' => $person->name.' created '.$work->name,
            'type_id' => 'connection',
            'state' => isset($connectionDates['start_year']) ? 'draft' : 'placeholder',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
        ], $connectionDates));

        $connection = Connection::create([
            'parent_id' => $person->id,
            'child_id' => $work->id,
            'type_id' => 'created',
            'connection_span_id' => $connectionSpan->id,
        ]);

        return [$connection, $work, $connectionSpan];
    }

    private function createSpan(string $name, string $type, ?int $startYear): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => $type,
            'start_year' => $startYear,
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
        ]);
    }

    private function plainStoryText(Span $connectionSpan): string
    {
        $story = (new ConfigurableStoryGeneratorService())->generateStory($connectionSpan);

        return trim(html_entity_decode(strip_tags(implode(' ', $story['paragraphs'] ?? []))));
    }

    private function reopenConnectionSpan(Span $connectionSpan): void
    {
        DB::table('spans')->where('id', $connectionSpan->id)->update([
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $connectionSpan->refresh();
    }
}

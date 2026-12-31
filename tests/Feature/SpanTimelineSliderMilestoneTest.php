<?php

namespace Tests\Feature;

use App\Models\Span;
use Tests\TestCase;

class SpanTimelineSliderMilestoneTest extends TestCase
{
    public function test_same_day_event_page_shows_one_named_slider_marker(): void
    {
        $event = Span::factory()->create([
            'type_id' => 'event',
            'access_level' => 'public',
            'name' => 'Live Aid',
            'start_year' => 1985,
            'start_month' => 7,
            'start_day' => 13,
            'end_year' => 1985,
            'end_month' => 7,
            'end_day' => 13,
        ]);

        $milestones = $this->sliderMilestonesFromSpanPage($event);

        $this->assertCount(1, $milestones);
        $this->assertSame('subject_event', $milestones[0]['id']);
        $this->assertSame('Live Aid', $milestones[0]['captionAbsolute']);
        $this->assertSame('Live Aid', $milestones[0]['captionRelative']);
        $this->assertSame('Live Aid happened on 13 Jul 1985', $milestones[0]['hint']);
        $this->assertSame(
            ['subject_event'],
            array_column($milestones, 'id')
        );
    }

    public function test_person_page_keeps_born_and_died_slider_markers(): void
    {
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Nick Drake',
            'start_year' => 1948,
            'start_month' => 6,
            'start_day' => 19,
            'end_year' => 1974,
            'end_month' => 11,
            'end_day' => 25,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $milestones = $this->sliderMilestonesFromSpanPage($person);
        $ids = array_column($milestones, 'id');

        $this->assertContains('subject_birth', $ids);
        $this->assertContains('subject_death', $ids);
        $this->assertNotContains('subject_event', $ids);

        $birth = $this->milestoneById($milestones, 'subject_birth');
        $death = $this->milestoneById($milestones, 'subject_death');

        $this->assertSame('Born', $birth['captionAbsolute']);
        $this->assertSame('Died', $death['captionAbsolute']);
    }

    public function test_multi_day_event_page_keeps_separate_start_and_end_markers(): void
    {
        $event = Span::factory()->create([
            'type_id' => 'event',
            'access_level' => 'public',
            'name' => 'World War 2',
            'start_year' => 1939,
            'start_month' => 9,
            'start_day' => 1,
            'end_year' => 1945,
            'end_month' => 9,
            'end_day' => 2,
        ]);

        $ids = array_column($this->sliderMilestonesFromSpanPage($event), 'id');

        $this->assertContains('subject_birth', $ids);
        $this->assertContains('subject_death', $ids);
        $this->assertNotContains('subject_event', $ids);
    }

    public function test_journey_page_uses_started_and_ended_slider_markers(): void
    {
        $journey = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Apollo 11',
            'start_year' => 1969,
            'start_month' => 7,
            'start_day' => 16,
            'end_year' => 1969,
            'end_month' => 7,
            'end_day' => 24,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);

        $milestones = $this->sliderMilestonesFromSpanPage($journey);
        $ids = array_column($milestones, 'id');

        $this->assertContains('subject_birth', $ids);
        $this->assertContains('subject_death', $ids);
        $this->assertNotContains('subject_event', $ids);
        $this->assertNotContains('subject_journey', $ids);

        $start = $this->milestoneById($milestones, 'subject_birth');
        $end = $this->milestoneById($milestones, 'subject_death');

        $this->assertSame('Started', $start['captionAbsolute']);
        $this->assertSame('Ended', $end['captionAbsolute']);
        $this->assertSame('Apollo 11 started on 16 Jul 1969', $start['hint']);
        $this->assertSame('Apollo 11 ended on 24 Jul 1969', $end['hint']);
    }

    public function test_same_day_journey_page_shows_one_named_slider_marker(): void
    {
        $journey = Span::factory()->create([
            'type_id' => 'journey',
            'access_level' => 'public',
            'name' => 'Day trip',
            'start_year' => 1969,
            'start_month' => 7,
            'start_day' => 20,
            'end_year' => 1969,
            'end_month' => 7,
            'end_day' => 20,
            'metadata' => ['subtype' => 'spaceflight'],
        ]);

        $milestones = $this->sliderMilestonesFromSpanPage($journey);

        $this->assertCount(1, $milestones);
        $this->assertSame('subject_journey', $milestones[0]['id']);
        $this->assertSame('Day trip', $milestones[0]['captionAbsolute']);
        $this->assertSame('Day trip started on 20 Jul 1969', $milestones[0]['hint']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sliderMilestonesFromSpanPage(Span $span): array
    {
        $response = $this->get(route('spans.show', $span));
        $response->assertOk();

        $this->assertTrue(
            (bool) preg_match('/var sliderMilestones = (\[.*?\]);/s', $response->getContent(), $matches),
            'The span page should embed slider milestones for the timeline.'
        );

        $milestones = json_decode($matches[1], true);
        $this->assertIsArray($milestones);

        return $milestones;
    }

    /**
     * @param  list<array<string, mixed>>  $milestones
     * @return array<string, mixed>
     */
    private function milestoneById(array $milestones, string $id): array
    {
        foreach ($milestones as $milestone) {
            if (($milestone['id'] ?? null) === $id) {
                return $milestone;
            }
        }

        $this->fail('Missing slider milestone '.$id);
    }
}

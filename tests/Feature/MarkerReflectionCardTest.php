<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class MarkerReflectionCardTest extends TestCase
{
    public function test_person_page_keeps_the_hypothetical_age_sentence_after_death(): void
    {
        $user = User::factory()->create();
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

        $response = $this->actingAs($user)->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('id="marker-reflection-'.$person->id.'"', false);
        $response->assertSee('They would have been {age} old.', false);
        $response->assertSee("say('subject_would_have_been'", false);
        $response->assertDontSee('would have existed', false);
    }

    public function test_note_page_omits_the_hypothetical_existence_sentence_after_it_ended(): void
    {
        $user = User::factory()->create();
        $note = Span::factory()->create([
            'type_id' => 'note',
            'access_level' => 'public',
            'name' => 'A short tweet',
            'start_year' => 2009,
            'start_month' => 10,
            'start_day' => 28,
            'end_year' => 2009,
            'end_month' => 10,
            'end_day' => 28,
        ]);

        $response = $this->actingAs($user)->get(route('spans.show', $note));

        $response->assertOk();
        $response->assertSee('id="marker-reflection-'.$note->id.'"', false);
        $response->assertSee('This is {gap} after {subject} {ended}.', false);
        $response->assertSee('This is {gap} after {subject}.', false);
        $response->assertSee("say('subject_after_same_day'", false);
        $response->assertSee('if (!creatureSubject()) {', false);
        $response->assertDontSee('would have existed', false);
        $response->assertDontSee('subject_would_have_existed', false);
    }

    public function test_multi_day_span_keeps_the_ended_wording_after_it_finished(): void
    {
        $user = User::factory()->create();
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

        $response = $this->actingAs($user)->get(route('spans.show', $event));

        $response->assertOk();
        $response->assertSee('id="marker-reflection-'.$event->id.'"', false);
        $response->assertSee('This is {gap} after {subject} {ended}.', false);
        $response->assertSee("say('subject_after_end'", false);
    }

    public function test_span_page_includes_absolute_and_relative_reflection_sentences(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'type_id' => 'person',
            'access_level' => 'public',
            'name' => 'Thom Yorke',
            'start_year' => 1968,
            'start_month' => 10,
            'start_day' => 7,
        ]);

        $response = $this->actingAs($user)->get(route('spans.show', $person));

        $response->assertOk();
        $response->assertSee('id="marker-reflection-'.$person->id.'"', false);
        $response->assertSee('This is when {subject} {age}.', false);
        $response->assertSee('When {subject} {age}, {life}. That was {date}.', false);
        $response->assertSee('At {years} old, {creator} created {works}. That was {date}.', false);
        $response->assertSee('On {date}, {creator} created {works}.', false);
        $response->assertSee('sentencesForMode(detail.mode)', false);
        $response->assertSee('relativeCreatedWorkStatements(detail.milestone, detail.value)', false);
        $response->assertSee("detail.mode === 'relative' ? relativeStatements(detail.value) : absoluteStatements(detail.value)", false);
    }
}

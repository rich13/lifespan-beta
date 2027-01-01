<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\EchoService;
use Tests\TestCase;

class EchoQuestionAnswerTest extends TestCase
{
    public function test_explore_page_lists_questions_only_on_the_questions_card(): void
    {
        $user = User::factory()->create();
        $you = $user->personalSpan;
        $you->update(['name' => 'Lonely']);

        foreach (['Tom', 'Jane', 'John', 'Kermit'] as $name) {
            $this->undatedChild($user, $you, $name);
        }

        $response = $this->actingAs($user)->get(route('echoes.listen', ['listen' => 'family']));

        $response->assertOk();
        $response->assertDontSee('Hear more');
        $response->assertSee('data-echo-questions-slot', false);

        $questionsResponse = $this->actingAs($user)->get(route('echoes.questions'));
        $questionsResponse->assertOk();
        $questionsResponse->assertSee('id="span-echo-questions-card"', false);
        $questionsResponse->assertSee('When was Tom born?');
        $questionsResponse->assertSee('When was Jane born?');
        $questionsResponse->assertSee('When was John born?');
        $questionsResponse->assertSee('When was Kermit born?');
        $questionsResponse->assertSee('echo-question-answer', false);
        $questionsResponse->assertSee('echo-question-mini-card', false);
        $questionsResponse->assertSee('echo-question-skip', false);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $this->assertGreaterThan(3, $questions->count());
        $this->assertLessThanOrEqual(EchoService::QUESTION_LIMIT + EchoService::PLACE_QUESTION_LIMIT, $questions->count());
        $questionsResponse->assertSee('span-link--prompt', false);
    }

    public function test_span_page_shows_the_questions_card(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $child = $this->undatedChild($user, $you, 'Tom');

        $response = $this->followingRedirects()
            ->actingAs($user)
            ->get(route('spans.show', $you));

        $response->assertOk();
        $response->assertDontSee('Hear more');
        $response->assertSee('id="span-echo-questions-card-'.$you->id.'"', false);
        $response->assertSee('echo-question-mini-card', false);
        $response->assertSee('echo-question-skip', false);
        $response->assertSee('echo-questions-reset', false);
        $response->assertSee('span-link--prompt', false);
        $response->assertSee('When was Tom born?');
        $response->assertSee('data-save-url="'.url('/api/spans/'.$child->id.'/start-date').'"', false);
    }

    public function test_questions_include_missing_echo_start_dates_and_skip_deaths(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);

        $undatedJob = Span::create([
            'name' => 'The Record Shop',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        $jobConnection = Span::create([
            'name' => 'You worked at The Record Shop',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'employment',
            'parent_id' => $you->id,
            'child_id' => $undatedJob->id,
            'connection_span_id' => $jobConnection->id,
        ]);

        $book = Span::create([
            'name' => 'The Quiet Book',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'book'],
        ]);
        $created = Span::create([
            'name' => 'You created The Quiet Book',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $you->id,
            'child_id' => $book->id,
            'connection_span_id' => $created->id,
        ]);

        $lateRelative = $this->person($user, 'Pat', 1950);
        $lateRelative->update(['end_year' => null]);
        $you->addParent($lateRelative);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $wording = $questions->pluck('question');

        $this->assertTrue($wording->contains('When did you start at The Record Shop?'));
        $this->assertTrue($wording->contains('When did The Quiet Book come out?'));
        $this->assertFalse($wording->contains(fn (string $question) => str_contains(strtolower($question), 'die')));
        $this->assertSame($jobConnection->id, $questions->firstWhere('question', 'When did you start at The Record Shop?')['span']->id);
        $this->assertSame($book->id, $questions->firstWhere('question', 'When did The Quiet Book come out?')['span']->id);
        $this->assertTrue($questions->every(fn (array $question) => $question['edge'] === 'start'));
        $this->assertTrue($questions->firstWhere('question', 'When did you start at The Record Shop?')['can_answer']);
    }

    public function test_standing_person_birth_question_is_ranked_first(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $person = Span::create([
            'name' => 'Jane Thing',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        $this->undatedChild($user, $person, 'Kermit');

        $questions = app(EchoService::class)->spanQuestions($user, $person->fresh());

        $this->assertSame('When was Jane Thing born?', $questions->first()['question']);
        $this->assertSame($person->id, $questions->first()['span']->id);
    }

    public function test_another_persons_page_hides_the_viewers_own_questions(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $this->undatedChild($user, $you, 'Tom');
        $this->education($user, $you, 'Alleyn\'s', 2000, null, null);

        $person = Span::create([
            'name' => 'Jane Thing',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        $book = Span::create([
            'name' => 'Galapagos',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'book'],
        ]);
        $created = Span::create([
            'name' => 'Jane Thing created Galapagos',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'created',
            'parent_id' => $person->id,
            'child_id' => $book->id,
            'connection_span_id' => $created->id,
        ]);

        $onJane = app(EchoService::class)->spanQuestions($user, $person->fresh());
        $wording = $onJane->pluck('question');

        $this->assertTrue($wording->contains('When was Jane Thing born?'));
        $this->assertTrue($wording->contains('When did Galapagos come out?'));
        $this->assertFalse($wording->contains('When was Tom born?'));
        $this->assertFalse($wording->contains(fn (string $question) => str_contains($question, 'Where were you living')));
        $this->assertFalse($wording->contains(fn (string $question) => str_contains($question, 'Alleyn')));

        $onYou = app(EchoService::class)->spanQuestions($user, $you->fresh());
        $this->assertTrue($onYou->contains(fn (array $question) => $question['question'] === 'When was Tom born?'));
        $this->assertTrue($onYou->contains(fn (array $question) => str_contains($question['question'], 'Alleyn')));

        $page = $this->actingAs($user)->get(route('spans.show', $person));
        $page->assertOk();
        $page->assertSee('When was Jane Thing born?');
        $page->assertSee('When did Galapagos come out?');
        $page->assertDontSee('When was Tom born?');
        $page->assertDontSee('Where were you living');
    }

    public function test_answering_a_birth_question_stores_the_date_on_the_person(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $child = $this->undatedChild($user, $you, 'Tom');

        $this->actingAs($user)
            ->putJson('/api/spans/'.$child->id.'/start-date', [
                'start_year' => 2005,
                'start_month' => 8,
                'start_day' => 20,
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $child->refresh();
        $this->assertSame(2005, $child->start_year);
        $this->assertSame(8, $child->start_month);
        $this->assertSame(20, $child->start_day);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $this->assertFalse($questions->contains(fn (array $question) => $question['span']->id === $child->id));
    }

    public function test_answering_a_connection_question_stores_the_date_on_the_connection_span(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $place = Span::create([
            'name' => 'Bristol',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $connectionSpan = Span::create([
            'name' => 'You lived in Bristol',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'residence',
            'parent_id' => $you->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $this->actingAs($user)
            ->putJson('/api/spans/'.$connectionSpan->id.'/start-date', [
                'start_year' => 2001,
            ])
            ->assertOk();

        $connectionSpan->refresh();
        $place->refresh();
        $this->assertSame(2001, $connectionSpan->start_year);
        $this->assertNull($connectionSpan->start_month);
        $this->assertNull($place->start_year);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $this->assertTrue($questions->contains(
            fn (array $question) => $question['question'] === 'When in 2001 did you move to Bristol?'
                && $question['span']->id === $connectionSpan->id
        ));
    }

    public function test_year_only_dates_prompt_for_a_month_after_missing_years(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $missing = $this->undatedChild($user, $you, 'Tom');
        $yearOnly = Span::create([
            'name' => 'Gonzo',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 2010,
            'state' => 'draft',
        ]);
        $connectionSpan = Span::create([
            'name' => 'You - Gonzo Family Connection',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 2010,
            'state' => 'draft',
        ]);
        Connection::create([
            'type_id' => 'family',
            'parent_id' => $you->id,
            'child_id' => $yearOnly->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $wording = $questions->pluck('question');

        $this->assertTrue($wording->contains('When was Tom born?'));
        $this->assertTrue($wording->contains('When in 2010 was Gonzo born?'));
        $this->assertTrue(
            $wording->search('When was Tom born?') < $wording->search('When in 2010 was Gonzo born?')
        );
        $this->assertSame($missing->id, $questions->firstWhere('question', 'When was Tom born?')['span']->id);
        $this->assertTrue($questions->firstWhere('question', 'When in 2010 was Gonzo born?')['can_answer']);
    }

    public function test_a_year_only_date_can_be_sharpened_with_a_month(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $child = Span::create([
            'name' => 'Gonzo',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 2010,
            'state' => 'draft',
        ]);

        $this->actingAs($user)
            ->putJson('/api/spans/'.$child->id.'/start-date', [
                'start_year' => 2010,
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->putJson('/api/spans/'.$child->id.'/start-date', [
                'start_year' => 2011,
                'start_month' => 4,
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->putJson('/api/spans/'.$child->id.'/start-date', [
                'start_year' => 2010,
                'start_month' => 4,
                'start_day' => 12,
            ])
            ->assertOk();

        $child->refresh();
        $this->assertSame(2010, $child->start_year);
        $this->assertSame(4, $child->start_month);
        $this->assertSame(12, $child->start_day);
    }

    public function test_a_month_known_birth_can_be_sharpened_with_a_day(): void
    {
        $user = User::factory()->create();
        $you = Span::create([
            'name' => 'You',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'start_year' => 1980,
            'start_month' => 5,
            'is_personal_span' => true,
        ]);
        $this->attachPersonalSpan($user, $you);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $this->assertTrue($questions->contains(fn (array $question) => $question['question'] === 'What day in May 1980 were you born?'));

        $this->actingAs($user)
            ->putJson('/api/spans/'.$you->id.'/start-date', [
                'start_year' => 1980,
                'start_month' => 5,
                'start_day' => 4,
            ])
            ->assertOk();

        $you->refresh();
        $this->assertSame(4, $you->start_day);
    }

    public function test_where_were_you_living_is_asked_when_an_echo_lands_without_a_residence(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005);
        $maya->addParent($you);
        $this->education($user, $you, 'Alleyn\'s', 2001, 9, 12);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $place = $questions->first(fn (array $question) => ($question['kind'] ?? '') === 'place');

        $this->assertNotNull($place);
        $this->assertStringContainsString('Where were you living', $place['question']);
        $this->assertTrue($place['can_answer']);

        $this->actingAs($user)
            ->postJson('/api/echo-questions/residence', [
                'place_name' => 'Leeds',
                'window_from' => $place['window_from'],
                'window_to' => $place['window_to'],
                'via' => $place['via'],
            ])
            ->assertOk()
            ->assertJson(['success' => true]);

        $stay = Connection::query()
            ->where('parent_id', $you->id)
            ->where('type_id', 'residence')
            ->with(['child', 'connectionSpan'])
            ->first();

        $this->assertNotNull($stay);
        $this->assertSame('Leeds', $stay->child->name);

        $followUp = app(EchoService::class)->questions($user, $you->fresh());
        $this->assertTrue($followUp->contains(fn (array $question) => str_contains($question['question'], 'When did you move there?')));
    }

    public function test_where_were_you_living_is_not_asked_when_a_stay_already_covers_that_date(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005);
        $maya->addParent($you);
        $this->education($user, $you, 'Alleyn\'s', 2000, 9, 12);
        $this->residence($user, $you, 'London', 1990, 2010);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $echolocation = app(\App\Services\EcholocationService::class);

        $this->assertFalse($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && str_contains($question['question'], '2000')
        ));
        $this->assertTrue($echolocation->residenceKnownForWindow(
            $you->fresh(),
            \Carbon\Carbon::parse('2000-09-12'),
            \Carbon\Carbon::parse('2000-09-12')
        ));
        $this->assertTrue($echolocation->residenceKnownForWindow(
            $you->fresh(),
            \Carbon\Carbon::parse('2000-01-01'),
            \Carbon\Carbon::parse('2000-12-31')
        ));
        $this->assertTrue($echolocation->residenceKnownForWindow(
            $you->fresh(),
            \Carbon\Carbon::parse('1998-02-13'),
            \Carbon\Carbon::parse('2000-02-12')
        ));
    }

    public function test_where_were_you_living_in_a_year_is_not_asked_when_a_stay_covers_that_year(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005);
        $maya->addParent($you);
        $this->education($user, $you, 'Alleyn\'s', 2000, null, null);
        $this->residence($user, $you, 'London', 1990, 2010);

        $questions = app(EchoService::class)->questions($user, $you->fresh());

        $this->assertFalse($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && str_contains($question['question'], '2000')
        ));
    }

    public function test_where_were_you_living_is_not_asked_when_consecutive_stays_cover_the_year(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005);
        $maya->addParent($you);
        $this->education($user, $you, 'Alleyn\'s', 2000, null, null);
        $this->residence($user, $you, 'London', 2000, 2000, 1, 6);
        $this->residence($user, $you, 'Manchester', 2000, 2000, 7, 12);

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $echolocation = app(\App\Services\EcholocationService::class);

        $this->assertTrue($echolocation->residenceKnownForWindow(
            $you->fresh(),
            \Carbon\Carbon::parse('2000-01-01'),
            \Carbon\Carbon::parse('2000-12-31')
        ));
        $this->assertFalse($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && str_contains($question['question'], '2000')
        ));
    }

    public function test_where_were_you_living_is_still_asked_when_stays_leave_a_gap(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005);
        $maya->addParent($you);
        $this->education($user, $you, 'Alleyn\'s', 2000, null, null);
        $this->residence($user, $you, 'London', 2000, 2000, 1, 5);
        $this->residence($user, $you, 'Manchester', 2000, 2000, 7, 12);

        $questions = app(EchoService::class)->questions($user, $you->fresh());

        $this->assertFalse(app(\App\Services\EcholocationService::class)->residenceKnownForWindow(
            $you->fresh(),
            \Carbon\Carbon::parse('2000-01-01'),
            \Carbon\Carbon::parse('2000-12-31')
        ));
        $this->assertTrue($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && $question['question'] === 'Where were you living in June 2000?'
        ));
        $this->assertFalse($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && str_contains($question['question'], '2000')
                && $question['question'] !== 'Where were you living in June 2000?'
        ));
    }

    public function test_place_question_asks_only_about_the_uncovered_gap(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $maya = $this->person($user, 'Maya', 2005);
        $maya->addParent($you);
        $this->education($user, $you, 'Alleyn\'s', 2000, null, null);
        $this->residence($user, $you, 'London', 1999, 2000, 1, 7);
        $this->residence($user, $you, 'Manchester', 2000, 2001, 9, 12);

        $questions = app(EchoService::class)->questions($user, $you->fresh());

        $this->assertTrue($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && $question['question'] === 'Where were you living in August 2000?'
        ));
        $this->assertFalse($questions->contains(
            fn (array $question) => ($question['kind'] ?? '') === 'place'
                && str_contains($question['question'], '1999')
        ));
    }

    public function test_stay_questions_are_hidden_when_a_dated_stay_already_covers_the_known_day(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $this->residence($user, $you, 'Melville Terrace', 1996, 1997);
        $this->unfinishedEcholocationStay($user, $you, 'Edinburgh', '1997-05-21');

        $questions = app(EchoService::class)->questions($user, $you->fresh());
        $wording = $questions->pluck('question');

        $this->assertFalse($wording->contains(fn (string $question) => str_contains($question, 'When did you move there?')));
        $this->assertFalse($wording->contains(fn (string $question) => str_contains($question, 'When did you leave?')));
        $this->assertFalse($wording->contains('When did you move to Edinburgh?'));
        $this->assertTrue(app(\App\Services\EcholocationService::class)->stayQuestions($user, $you->fresh())->isNotEmpty());
    }

    public function test_year_only_answers_are_accepted_and_invalid_dates_are_rejected(): void
    {
        $user = User::factory()->create();
        $you = $this->person($user, 'You', 1980);
        $this->attachPersonalSpan($user, $you);
        $child = $this->undatedChild($user, $you, 'Tom');

        $this->actingAs($user)
            ->putJson('/api/spans/'.$child->id.'/start-date', [
                'start_year' => 2005,
                'start_month' => 2,
                'start_day' => 31,
            ])
            ->assertStatus(422);

        $this->actingAs($user)
            ->putJson('/api/spans/'.$child->id.'/start-date', [
                'start_year' => 2005,
                'start_day' => 20,
            ])
            ->assertStatus(422);

        $child->refresh();
        $this->assertNull($child->start_year);
    }

    public function test_viewer_who_cannot_update_the_span_cannot_save_an_answer(): void
    {
        $owner = User::factory()->create();
        $person = Span::create([
            'name' => 'Jane Thing',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);

        $viewer = User::factory()->create();
        $you = $this->person($viewer, 'Viewer', 1980);
        $this->attachPersonalSpan($viewer, $you);

        $questions = app(EchoService::class)->spanQuestions($viewer, $person->fresh());
        $birth = $questions->firstWhere('question', 'When was Jane Thing born?');
        $this->assertNotNull($birth);
        $this->assertFalse($birth['can_answer']);

        $page = $this->followingRedirects()
            ->actingAs($viewer)
            ->get(route('spans.show', $person));
        $page->assertOk();
        $page->assertSee('When was Jane Thing born?');
        $page->assertSee('echo-question-answer', false);
        $page->assertSee('data-can-answer="0"', false);
        $page->assertSee('id="echoQuestionModal"', false);
        $page->assertDontSee('data-save-url="'.url('/api/spans/'.$person->id.'/start-date').'"', false);

        $this->actingAs($viewer)
            ->putJson('/api/spans/'.$person->id.'/start-date', [
                'start_year' => 1999,
            ])
            ->assertForbidden();

        $person->refresh();
        $this->assertNull($person->start_year);
    }

    public function test_questions_hide_private_people_the_viewer_cannot_see(): void
    {
        $owner = User::factory()->create();
        $band = Span::create([
            'name' => 'The Peggy Vestas',
            'type_id' => 'band',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'start_year' => 1998,
            'start_month' => 1,
            'start_day' => 1,
        ]);
        $privateMember = Span::create([
            'name' => 'Stuart Blackman',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'private',
            'start_year' => 1968,
            'start_month' => 6,
            'start_day' => 1,
        ]);
        $publicMember = Span::create([
            'name' => 'Public Member',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'start_year' => 1970,
            'start_month' => 1,
            'start_day' => 1,
        ]);
        $this->membership($owner, $privateMember, $band, 1998);
        $this->membership($owner, $publicMember, $band, 1998);

        $viewer = User::factory()->create();
        $you = $this->person($viewer, 'Viewer', 1980);
        $this->attachPersonalSpan($viewer, $you);

        $questions = app(EchoService::class)->spanQuestions($viewer, $band->fresh());
        $wording = $questions->pluck('question');

        $this->assertFalse($wording->contains(fn (string $question) => str_contains($question, 'Stuart Blackman')));
        $this->assertTrue($wording->contains('When in 1998 did Public Member join The Peggy Vestas?'));
        $this->assertFalse($questions->firstWhere('question', 'When in 1998 did Public Member join The Peggy Vestas?')['can_answer']);

        $page = $this->followingRedirects()
            ->actingAs($viewer)
            ->get(route('spans.show', $band));
        $page->assertOk();
        $page->assertDontSee('Stuart Blackman');
        $page->assertSee('When in 1998 did Public Member join The Peggy Vestas?');
        $page->assertSee('data-can-answer="0"', false);
    }

    public function test_owner_and_admin_can_answer_questions_about_private_members(): void
    {
        $owner = User::factory()->create();
        $you = $this->person($owner, 'Owner', 1980);
        $this->attachPersonalSpan($owner, $you);
        $band = Span::create([
            'name' => 'The Peggy Vestas',
            'type_id' => 'band',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'start_year' => 1998,
            'start_month' => 1,
            'start_day' => 1,
        ]);
        $privateMember = Span::create([
            'name' => 'Stuart Blackman',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'private',
            'start_year' => 1968,
            'start_month' => 6,
            'start_day' => 1,
        ]);
        $membership = $this->membership($owner, $privateMember, $band, 1998);

        $ownerQuestions = app(EchoService::class)->spanQuestions($owner, $band->fresh());
        $ownerQuestion = $ownerQuestions->firstWhere('question', 'When in 1998 did Stuart Blackman join The Peggy Vestas?');
        $this->assertNotNull($ownerQuestion);
        $this->assertTrue($ownerQuestion['can_answer']);

        $admin = User::factory()->admin()->create();
        $adminYou = $this->person($admin, 'Admin', 1975);
        $this->attachPersonalSpan($admin, $adminYou);

        $adminQuestions = app(EchoService::class)->spanQuestions($admin, $band->fresh());
        $adminQuestion = $adminQuestions->firstWhere('question', 'When in 1998 did Stuart Blackman join The Peggy Vestas?');
        $this->assertNotNull($adminQuestion);
        $this->assertTrue($adminQuestion['can_answer']);

        $this->actingAs($admin)
            ->putJson('/api/spans/'.$membership->id.'/start-date', [
                'start_year' => 1998,
                'start_month' => 4,
            ])
            ->assertOk();

        $membership->refresh();
        $this->assertSame(1998, $membership->start_year);
        $this->assertSame(4, $membership->start_month);
    }

    public function test_guest_cannot_save_an_answer(): void
    {
        $owner = User::factory()->create();
        $person = Span::create([
            'name' => 'Jane Thing',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);

        $this->putJson('/api/spans/'.$person->id.'/start-date', [
            'start_year' => 1999,
        ])->assertUnauthorized();
    }

    private function undatedChild(User $user, Span $parent, string $name): Span
    {
        $child = Span::create([
            'name' => $name,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        $connectionSpan = Span::create([
            'name' => $parent->name.' - '.$name.' Family Connection',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        Connection::create([
            'type_id' => 'family',
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $child->fresh();
    }

    private function person(User $user, string $name, int $year): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => 1,
            'start_day' => 1,
        ])->fresh();
    }

    private function unfinishedEcholocationStay(User $user, Span $person, string $placeName, string $knownDay): void
    {
        $place = Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' lived in '.$placeName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'state' => 'placeholder',
            'metadata' => [
                'echolocation' => [
                    'there' => [[
                        'from' => $knownDay,
                        'to' => $knownDay,
                        'via' => 'known-day',
                    ]],
                    'not_there' => [],
                    'start' => null,
                    'end' => null,
                    'always' => false,
                    'still' => false,
                    'start_left' => true,
                    'end_left' => true,
                ],
            ],
        ]);
        Connection::create([
            'type_id' => 'residence',
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function residence(
        User $user,
        Span $person,
        string $placeName,
        int $startYear,
        ?int $endYear = null,
        ?int $startMonth = null,
        ?int $endMonth = null
    ): void {
        $place = Span::create([
            'name' => $placeName,
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' lived in '.$placeName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $startYear,
            'start_month' => $startMonth,
            'end_year' => $endYear,
            'end_month' => $endMonth,
        ]);
        Connection::create([
            'type_id' => 'residence',
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function membership(User $user, Span $person, Span $band, int $year): Span
    {
        $connectionSpan = Span::create([
            'name' => $person->name.' member of '.$band->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'state' => 'draft',
        ]);
        Connection::create([
            'type_id' => 'membership',
            'parent_id' => $person->id,
            'child_id' => $band->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        return $connectionSpan->fresh();
    }

    private function education(User $user, Span $person, string $schoolName, int $year, ?int $month, ?int $day): void
    {
        $school = Span::create([
            'name' => $schoolName,
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
        ]);
        $connectionSpan = Span::create([
            'name' => $person->name.' studied at '.$schoolName,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => $year,
            'start_month' => $month,
            'start_day' => $day,
        ]);
        Connection::create([
            'type_id' => 'education',
            'parent_id' => $person->id,
            'child_id' => $school->id,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function attachPersonalSpan(User $user, Span $span): void
    {
        $span->update([
            'is_personal_span' => true,
            'owner_id' => $user->id,
            'access_level' => 'private',
        ]);
        $user->personal_span_id = $span->id;
        $user->save();
        $user->unsetRelation('personalSpan');
    }
}

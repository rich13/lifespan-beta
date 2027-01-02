<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Moment;
use App\Models\Span;
use App\Models\User;
use App\Support\MomentSentence;
use Illuminate\Support\Str;
use Tests\TestCase;

class MomentSentenceTest extends TestCase
{
    public function test_participation_sentence_uses_the_event_name_and_exact_day(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => 'Neil Armstrong',
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $mission = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'journey',
            'name' => 'Apollo 11',
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $moment = Moment::query()->create([
            'fingerprint' => sha1((string) Str::uuid()),
            'subject_id' => $person->id,
            'relation' => 'participation',
            'edge' => 'start',
            'event_span_id' => $mission->id,
            'phrase_span_id' => $mission->id,
            'd_min' => '1969-07-16',
            'd_max' => '1969-07-16',
            'is_public' => true,
            'is_first' => false,
        ]);
        $moment->load(['subject', 'eventSpan', 'phraseSpan']);

        $this->assertSame(
            'Neil Armstrong took part in Apollo 11 on 16 July 1969',
            MomentSentence::sentence($moment)
        );
    }

    public function test_birth_sentence_uses_the_person_name_and_date(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'type_id' => 'person',
            'name' => 'Carla Juri',
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $moment = Moment::query()->create([
            'fingerprint' => sha1((string) Str::uuid()),
            'subject_id' => $person->id,
            'relation' => 'birth',
            'edge' => 'start',
            'event_span_id' => $person->id,
            'other_span_id' => $person->id,
            'phrase_span_id' => $person->id,
            'd_min' => '1985-01-02',
            'd_max' => '1985-01-02',
            'is_public' => true,
            'is_first' => true,
        ]);
        $moment->load(['subject', 'eventSpan', 'phraseSpan']);

        $this->assertSame(
            'Carla Juri was born on 2 January 1985',
            MomentSentence::sentence($moment)
        );
    }
}

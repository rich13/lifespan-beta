<?php

namespace Tests\Unit;

use Tests\TestCase;

class ReflectionSentencesTest extends TestCase
{
    public function test_catalogue_has_absolute_and_relative_sentence_sets(): void
    {
        $sentences = config('reflection_sentences');

        $this->assertIsArray($sentences['absolute'] ?? null);
        $this->assertIsArray($sentences['relative'] ?? null);
        $this->assertSame('At this date', $sentences['absolute']['title_at_this_date']);
        $this->assertSame('At this age', $sentences['relative']['title_at_this_date']);
        $this->assertSame('On {date}, {creator} created {works}.', $sentences['absolute']['created_on']);
        $this->assertSame('At {years} old, {creator} created {works}. That was {date}.', $sentences['relative']['created_at_age']);
        $this->assertSame('When {subject} {age}, {life}. That was {date}.', $sentences['relative']['subject_life_when_past']);
        $this->assertArrayNotHasKey('created_on', $sentences['relative']);
        $this->assertArrayNotHasKey('created_at_age', $sentences['absolute']);
    }
}

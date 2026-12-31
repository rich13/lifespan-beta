<?php

namespace Tests\Unit\Services\Ai;

use App\Services\Ai\SchemaGuidedImproveBrief;
use Tests\TestCase;

class SchemaGuidedImproveBriefTest extends TestCase
{
    public function test_person_brief_uses_live_fields_and_connection_direction(): void
    {
        $brief = (new SchemaGuidedImproveBrief())->systemPrompt('person');

        $this->assertStringContainsString('LIVE SCHEMA', $brief);
        $this->assertStringContainsString('metadata.subtype', $brief);
        $this->assertStringContainsString('public_figure', $brief);
        $this->assertStringContainsString('connections.residence', $brief);
        $this->assertStringContainsString('lived in', $brief);
        $this->assertStringContainsString('connections.children', $brief);
        $this->assertStringContainsString('at_organisation', $brief);
        $this->assertStringContainsString('Incoming groups are as important as outgoing groups.', $brief);
        $this->assertStringContainsString('Do not leave a documented relationship only in the description.', $brief);
        $this->assertStringContainsString('connections.features_incoming', $brief);
        $this->assertStringContainsString('Acting in, presenting, or appearing in a film, series, episode, play, or similar work is features, not created.', $brief);
        $this->assertStringNotContainsString('Accuracy matters more than completeness.', $brief);
        $this->assertStringNotContainsString('connections.residence_incoming', $brief);
    }

    public function test_animal_brief_includes_has_pet_as_incoming_and_skips_residence(): void
    {
        $brief = (new SchemaGuidedImproveBrief())->systemPrompt('animal');

        $this->assertStringContainsString('metadata.subtype', $brief);
        $this->assertStringContainsString('dog', $brief);
        $this->assertStringContainsString('cat', $brief);
        $this->assertStringContainsString('connections.has_pet_incoming', $brief);
        $this->assertStringContainsString('has pet', $brief);
        $this->assertStringNotContainsString('connections.residence', $brief);
    }

    public function test_connection_spans_and_unknown_types_are_excluded(): void
    {
        $this->assertTrue(SchemaGuidedImproveBrief::supports('person'));
        $this->assertTrue(SchemaGuidedImproveBrief::supports('animal'));
        $this->assertTrue(SchemaGuidedImproveBrief::supports('set'));
        $this->assertTrue(SchemaGuidedImproveBrief::supports('project'));
        $this->assertTrue(SchemaGuidedImproveBrief::supports('journey'));
        $this->assertFalse(SchemaGuidedImproveBrief::supports('connection'));
        $this->assertFalse(SchemaGuidedImproveBrief::supports('not_a_span_type'));
    }
}

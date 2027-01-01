<?php

namespace Tests\Unit\Services;

use App\Models\Span;
use App\Models\User;
use App\Services\ResearchNotesTemplateService;
use Tests\TestCase;

class ResearchNotesTemplateServiceTest extends TestCase
{
    public function test_private_individual_gets_a_fill_in_template(): void
    {
        $span = $this->privateIndividual([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);
        $template = app(ResearchNotesTemplateService::class)->templateFor($span);

        $this->assertNotNull($template);
        $this->assertStringContainsString('I was born on 13 February 1976 in [birth place].', $template);
        $this->assertStringNotContainsString('[birth date]', $template);
        $this->assertStringContainsString('I studied at [primary school name] from age 5 to 11.', $template);
        $this->assertStringContainsString('<!-- dates can be YYYY or MM/YYYY or DD/MM/YYYY -->', $template);
    }

    public function test_public_figure_does_not_get_a_notes_template(): void
    {
        $user = User::factory()->create();
        $span = Span::factory()->create([
            'name' => 'Ada Lovelace',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $this->assertNull(app(ResearchNotesTemplateService::class)->templateFor($span));
    }

    public function test_unfilled_template_lines_are_removed(): void
    {
        $span = $this->privateIndividual([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);
        $service = app(ResearchNotesTemplateService::class);
        $notes = str_replace('13 February 1976', '[birth date]', (string) $service->templateFor($span));

        $this->assertSame('', $service->filledNotes($notes, $span));
        $this->assertFalse($service->hasFilledNotes($notes, $span));
    }

    public function test_prefilled_birth_date_is_kept_when_birth_place_is_still_blank(): void
    {
        $span = $this->privateIndividual([
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
        ]);
        $service = app(ResearchNotesTemplateService::class);
        $filled = $service->filledNotes($service->templateFor($span), $span);

        $this->assertSame('I was born on 13 February 1976.', $filled);
        $this->assertTrue($service->hasFilledNotes($service->templateFor($span), $span));
    }

    public function test_filled_template_sentences_are_kept_and_placeholders_are_dropped(): void
    {
        $span = $this->privateIndividual();
        $service = app(ResearchNotesTemplateService::class);
        $notes = implode("\n", [
            'I was born on 13 February 1976 in [birth place].',
            'I was born on 13 February 1976 in Lambeth.',
            'My mother is [mother\'s name] and my father is [father\'s name].',
            '',
            'I studied at Alleyn\'s from age 11 to 18.',
            '<!-- dates can be YYYY or MM/YYYY or DD/MM/YYYY -->',
            '',
            'My friends include:',
            '- Ben Martynoga, who I met in 1994',
            '- [other friend\'s name], who I met in [start date]',
            '',
            'I also lived in Cape Town for a year.',
        ]);

        $filled = $service->filledNotes($notes, $span);

        $this->assertStringContainsString('I was born on 13 February 1976.', $filled);
        $this->assertStringContainsString('I was born on 13 February 1976 in Lambeth.', $filled);
        $this->assertStringNotContainsString('[birth place]', $filled);
        $this->assertStringNotContainsString('[mother\'s name]', $filled);
        $this->assertStringContainsString('I studied at Alleyn\'s from age 11 to 18.', $filled);
        $this->assertStringNotContainsString('<!-- dates can be YYYY', $filled);
        $this->assertStringContainsString('My friends include:', $filled);
        $this->assertStringContainsString('- Ben Martynoga, who I met in 1994', $filled);
        $this->assertStringNotContainsString('[other friend\'s name]', $filled);
        $this->assertStringContainsString('I also lived in Cape Town for a year.', $filled);
    }

    private function privateIndividual(array $overrides = []): Span
    {
        $user = User::factory()->create();

        return Span::factory()->create(array_merge([
            'name' => 'Robert Holden',
            'type_id' => 'person',
            'access_level' => 'private',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'private_individual'],
        ], $overrides));
    }
}

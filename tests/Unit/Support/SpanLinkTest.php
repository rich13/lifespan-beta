<?php

declare(strict_types=1);

namespace Tests\Unit\Support;

use App\Models\Span;
use App\Support\SpanLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SpanLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_placeholder_links_use_the_placeholder_class(): void
    {
        $span = Span::factory()->create([
            'name' => 'Placeholder School',
            'type_id' => 'organisation',
            'access_level' => 'public',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'state' => 'placeholder',
        ]);
        $span->refresh();

        $this->assertSame('span-link--placeholder', SpanLink::stateClass($span));
        $this->assertSame('span-link span-link--placeholder', SpanLink::classes($span));
        $this->assertStringContainsString('span-link--placeholder', SpanLink::html($span));
    }

    public function test_complete_and_draft_links_share_the_complete_class_for_now(): void
    {
        $complete = Span::factory()->create([
            'name' => 'Complete School',
            'type_id' => 'organisation',
            'access_level' => 'public',
            'state' => 'complete',
        ]);
        $draft = Span::factory()->create([
            'name' => 'Draft School',
            'type_id' => 'organisation',
            'access_level' => 'public',
            'state' => 'draft',
        ]);

        $this->assertSame('span-link--complete', SpanLink::stateClass($complete));
        $this->assertSame('span-link--draft', SpanLink::stateClass($draft));
        $this->assertStringContainsString('span-link--complete', SpanLink::html($complete));
        $this->assertStringContainsString('span-link--draft', SpanLink::html($draft));
    }

    public function test_colour_classes_are_stripped_from_extra_classes(): void
    {
        $span = Span::factory()->create([
            'name' => 'Linked Person',
            'type_id' => 'person',
            'access_level' => 'public',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'state' => 'placeholder',
        ]);
        $span->refresh();

        $this->assertSame(
            'span-link span-link--placeholder text-decoration-none fw-semibold',
            SpanLink::classes($span, 'text-placeholder text-muted text-decoration-none fw-semibold')
        );
    }

    public function test_array_payloads_use_the_href_target_state(): void
    {
        $this->assertSame(
            'span-link span-link--placeholder',
            SpanLink::classes(['state' => 'placeholder'])
        );
        $this->assertSame(
            'span-link span-link--complete',
            SpanLink::classes(['name' => 'No state'])
        );
    }

    public function test_prompt_links_use_the_prompt_class(): void
    {
        $this->assertSame('span-link span-link--prompt echo-question-answer', SpanLink::promptClasses('echo-question-answer text-success'));
    }
}

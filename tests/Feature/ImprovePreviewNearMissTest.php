<?php

namespace Tests\Feature;

use App\Models\Span;
use Tests\TestCase;

class ImprovePreviewNearMissTest extends TestCase
{
    public function test_preview_asks_about_a_near_miss_school_name(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $person = Span::factory()->create([
            'name' => 'Near Miss Pupil Xk7',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'start_year' => 1976,
        ]);
        $school = Span::factory()->create([
            'name' => "Alleyn's Preview Xk7",
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        $yaml = <<<'YAML'
name: 'Near Miss Pupil Xk7'
type: person
start: '1976'
connections:
  education:
    - name: 'Alleyns Preview Xk7'
      type: organisation
      start: '1987'
      end: '1994'
YAML;

        $response = $this->actingAs($user)->postJson(route('spans.improve.preview', $person), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $created = collect($response->json('span_effects.created'))->firstWhere('name', 'Alleyns Preview Xk7');
        $this->assertNotNull($created);
        $this->assertSame('create', $created['action']);
        $this->assertSame($school->id, $created['near_misses'][0]['id'] ?? null);
        $this->assertSame("Alleyn's Preview Xk7", $created['near_misses'][0]['name'] ?? null);
        $this->assertNull(
            collect($response->json('span_effects.updated'))->firstWhere('id', $school->id)
        );
    }

    public function test_accepting_a_near_miss_links_the_existing_school(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $person = Span::factory()->create([
            'name' => 'Near Miss Linker Xk7',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'start_year' => 1976,
        ]);
        $school = Span::factory()->create([
            'name' => "Alleyn's Linker Xk7",
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);

        $yaml = <<<'YAML'
name: 'Near Miss Linker Xk7'
type: person
start: '1976'
connections:
  education:
    - name: 'Alleyns Linker Xk7'
      type: organisation
      start: '1987'
      end: '1994'
YAML;

        $response = $this->actingAs($user)->postJson(route('spans.improve.preview', $person), [
            'ai_yaml' => $yaml,
            'near_miss_acceptances' => [
                [
                    'name' => 'Alleyns Linker Xk7',
                    'type' => 'organisation',
                    'span_id' => $school->id,
                ],
            ],
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $linked = collect($response->json('span_effects.updated'))->firstWhere('id', $school->id);
        $this->assertNotNull($linked);
        $this->assertSame('link', $linked['action']);
        $this->assertSame("Alleyn's Linker Xk7", $linked['name']);
        $this->assertNull(
            collect($response->json('span_effects.created'))->firstWhere('name', 'Alleyns Linker Xk7')
        );
        $this->assertStringContainsString("Alleyn's Linker Xk7", (string) $response->json('yaml'));
    }

    public function test_preview_does_not_create_a_near_miss_span(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $person = Span::factory()->create([
            'name' => 'Near Miss Unsaved Xk7',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'private',
            'start_year' => 1976,
        ]);
        Span::factory()->create([
            'name' => "Alleyn's Unsaved Xk7",
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
        ]);
        $before = Span::count();

        $yaml = <<<'YAML'
name: 'Near Miss Unsaved Xk7'
type: person
start: '1976'
connections:
  education:
    - name: 'Alleyns Unsaved Xk7'
      type: organisation
      start: '1987'
YAML;

        $this->actingAs($user)->postJson(route('spans.improve.preview', $person), [
            'ai_yaml' => $yaml,
        ])->assertOk();

        $this->assertSame($before, Span::count());
        $this->assertNull(Span::where('name', 'Alleyns Unsaved Xk7')->first());
    }
}

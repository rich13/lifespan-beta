<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use App\Services\Ai\SchemaGuidedImproveBrief;
use App\Services\Import\Connections\ConnectionImporter;
use App\Services\YamlSpanService;
use Tests\TestCase;

class ProjectSpanTypeTest extends TestCase
{
    public function test_project_type_and_run_by_exist_after_migration(): void
    {
        $project = SpanType::query()->where('type_id', 'project')->first();
        $this->assertNotNull($project);
        $this->assertSame('Project', $project->name);
        $this->assertSame('An organised effort towards a stated goal', $project->description);
        $this->assertContains('programme', $project->getSubtypeOptions());
        $this->assertArrayHasKey('goal', $project->getMetadataSchema());
        $this->assertArrayHasKey('outcome', $project->getMetadataSchema());

        $runBy = ConnectionType::query()->where('type', 'run_by')->first();
        $this->assertNotNull($runBy);
        $this->assertSame(['project'], $runBy->getAllowedSubjectTypes());
        $this->assertEqualsCanonicalizing(['organisation', 'person'], $runBy->getAllowedObjectTypes());

        $features = ConnectionType::query()->where('type', 'features')->first();
        $this->assertNotNull($features);
        $this->assertContains('project', $features->getAllowedObjectTypes());
    }

    public function test_a_project_can_be_run_by_an_organisation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $apollo = Span::factory()->create([
            'name' => 'Apollo',
            'type_id' => 'project',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1961,
            'end_year' => 1972,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'programme', 'goal' => 'Land a man on the Moon', 'outcome' => 'completed'],
        ]);
        $nasa = Span::factory()->create([
            'name' => 'NASA',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1958,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'agency'],
        ]);

        $importer = new ConnectionImporter($user);
        $importer->createConnection($apollo, $nasa, 'run_by');

        $this->assertSame(1, Connection::where('type_id', 'run_by')->where('parent_id', $apollo->id)->where('child_id', $nasa->id)->count());
    }

    public function test_run_by_rejects_a_person_as_the_project(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $person = Span::factory()->create([
            'name' => 'A Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'private_individual'],
        ]);
        $nasa = Span::factory()->create([
            'name' => 'NASA',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'agency'],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        (new ConnectionImporter($user))->createConnection($person, $nasa, 'run_by');
    }

    public function test_schema_guided_brief_includes_project_fields_and_run_by(): void
    {
        $this->assertTrue(SchemaGuidedImproveBrief::supports('project'));

        $brief = (new SchemaGuidedImproveBrief())->systemPrompt('project');

        $this->assertStringContainsString('LIVE SCHEMA', $brief);
        $this->assertStringContainsString('metadata.subtype', $brief);
        $this->assertStringContainsString('programme', $brief);
        $this->assertStringContainsString('metadata.goal', $brief);
        $this->assertStringContainsString('metadata.outcome', $brief);
        $this->assertStringContainsString('connections.run_by', $brief);
        $this->assertStringContainsString('was run by', $brief);
        $this->assertStringContainsString('organisation', $brief);
    }

    public function test_improve_page_opens_schema_guided_for_a_project(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'name' => 'Apollo',
            'type_id' => 'project',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $this->get(route('spans.improve', $span))
            ->assertStatus(200)
            ->assertSee('Schema-guided trial', false)
            ->assertSee(route('ai-yaml-generator.improve-schema'), false)
            ->assertDontSee('>Classic<', false);
    }

    public function test_yaml_import_keeps_run_by_from_the_project(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $apollo = Span::factory()->create([
            'name' => 'Apollo',
            'type_id' => 'project',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1961,
            'access_level' => 'public',
            'state' => 'draft',
            'metadata' => ['subtype' => 'programme'],
        ]);
        Span::factory()->create([
            'name' => 'NASA',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1958,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'agency'],
        ]);

        $yaml = <<<'YAML'
name: Apollo
type: project
state: draft
start: '1961'
metadata:
  subtype: programme
  goal: Land a man on the Moon
connections:
  run_by:
    - name: NASA
      type: organisation
      start: '1961'
YAML;

        $yamlService = app(YamlSpanService::class);
        $parsed = $yamlService->yamlToSpanData($yaml, $apollo->slug, $apollo);
        $this->assertTrue($parsed['success'] ?? false, json_encode($parsed['errors'] ?? $parsed));
        $yamlService->applyYamlToSpan($apollo, $parsed['data']);

        $nasa = Span::query()->where('name', 'NASA')->where('type_id', 'organisation')->first();
        $this->assertNotNull($nasa);
        $this->assertSame(1, Connection::where('type_id', 'run_by')->where('parent_id', $apollo->id)->where('child_id', $nasa->id)->count());
        $this->assertSame('programme', $apollo->fresh()->metadata['subtype'] ?? null);
        $this->assertSame('Land a man on the Moon', $apollo->fresh()->metadata['goal'] ?? null);
    }
}

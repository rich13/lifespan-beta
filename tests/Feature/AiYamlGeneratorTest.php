<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;
use App\Services\AiYamlCreatorService;

class AiYamlGeneratorTest extends TestCase
{

    public function test_get_placeholder_spans_returns_only_person_spans()
    {
        // Create an admin user
        $admin = User::factory()->create(['is_admin' => true]);
        
        // Create some placeholder person spans
        $personSpan1 = Span::create([
            'name' => 'John Doe',
            'type_id' => 'person',
            'state' => 'placeholder',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
        ]);
        
        $personSpan2 = Span::create([
            'name' => 'Jane Smith',
            'type_id' => 'person',
            'state' => 'placeholder',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
        ]);
        
        // Create other types of placeholder spans (should be excluded)
        $organisationSpan = Span::create([
            'name' => 'Test Company',
            'type_id' => 'organisation',
            'state' => 'placeholder',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
        ]);
        
        $connectionSpan = Span::create([
            'name' => 'Connection Span',
            'type_id' => 'connection',
            'state' => 'placeholder',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
        ]);
        
        $setSpan = Span::create([
            'name' => 'Test Set',
            'type_id' => 'set',
            'state' => 'placeholder',
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
        ]);
        
        // Create a complete person span (should be excluded)
        $completeSpan = Span::create([
            'name' => 'Complete Person',
            'type_id' => 'person',
            'state' => 'complete',
            'start_year' => 1990,
            'start_month' => 1,
            'start_day' => 1,
            'owner_id' => $admin->id,
            'updater_id' => $admin->id,
        ]);

        // Act as the admin user
        $this->actingAs($admin);

        // Make the request
        $response = $this->getJson('/admin/ai-yaml-generator/placeholders');

        // Assert response
        $response->assertStatus(200)
            ->assertJson([
                'success' => true
            ]);

        $data = $response->json();
        $placeholders = $data['placeholders'];

        // Should return at least 2 placeholder person spans (may be more from other tests)
        $this->assertGreaterThanOrEqual(2, count($placeholders));
        
        // Should include only the person spans
        $spanNames = collect($placeholders)->pluck('name')->toArray();
        $this->assertContains('John Doe', $spanNames);
        $this->assertContains('Jane Smith', $spanNames);
        
        // Should NOT include other types or complete spans
        $this->assertNotContains('Test Company', $spanNames);
        $this->assertNotContains('Connection Span', $spanNames);
        $this->assertNotContains('Test Set', $spanNames);
        $this->assertNotContains('Complete Person', $spanNames);
    }

    public function test_get_placeholder_spans_requires_admin_access()
    {
        // Create a non-admin user
        $user = User::factory()->create(['is_admin' => false]);
        
        // Act as the user
        $this->actingAs($user);

        // Make the request
        $response = $this->getJson('/admin/ai-yaml-generator/placeholders');

        // Should be forbidden
        $response->assertStatus(403);
    }

    public function test_get_placeholder_spans_returns_empty_array_when_no_placeholders()
    {
        // Create an admin user
        $admin = User::factory()->create(['is_admin' => true]);
        
        // Act as the admin user
        $this->actingAs($admin);

        // Make the request
        $response = $this->getJson('/admin/ai-yaml-generator/placeholders');

        // Assert response
        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'placeholders' => []
            ]);
    }

    public function test_improve_span_with_ai()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Create an existing span
        $existingSpan = Span::factory()->create([
            'name' => 'Jonny Greenwood',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'state' => 'placeholder',
            'description' => 'Radiohead guitarist',
            'metadata' => ['subtype' => 'public_figure'],
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null
        ]);

        // Mock the AI service to return improved YAML
        $improvedYaml = <<<'YAML'
name: 'Jonny Greenwood'
type: person
start: '1971-10-05'
description: 'English musician and composer, best known as the lead guitarist and keyboardist of Radiohead'
metadata:
  subtype: public_figure
  occupation: 'Musician, Composer'
sources:
  - 'https://en.wikipedia.org/wiki/Jonny_Greenwood'
connections:
  membership:
    - name: 'Radiohead'
      type: 'band'
      start: '1985'
      metadata:
        role: 'Lead Guitarist'
        instrument: 'Guitar, Keyboard'
  residence:
    - name: 'Oxford'
      type: 'place'
      start: '1971'
      end: '1991'
YAML;

        // Make the improve request
        $response = $this->postJson("/spans/{$existingSpan->id}/improve", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Span improved successfully with AI data.'
            ]);

        // Verify the span was updated
        $existingSpan->refresh();
        $this->assertEquals('Jonny Greenwood', $existingSpan->name);
        $this->assertEquals(1971, $existingSpan->start_year);
        $this->assertEquals(10, $existingSpan->start_month);
        $this->assertEquals(5, $existingSpan->start_day);
        $this->assertEquals('complete', $existingSpan->state);
        $this->assertEquals('English musician and composer, best known as the lead guitarist and keyboardist of Radiohead', $existingSpan->description);
        $this->assertEquals('public_figure', $existingSpan->metadata['subtype']);
        $this->assertEquals('Musician, Composer', $existingSpan->metadata['occupation']);
        $this->assertContains('https://en.wikipedia.org/wiki/Jonny_Greenwood', $existingSpan->sources);

        // Verify connections were created
        $this->assertDatabaseHas('connections', [
            'parent_id' => $existingSpan->id,
            'type_id' => 'membership'
        ]);

        $this->assertDatabaseHas('connections', [
            'parent_id' => $existingSpan->id,
            'type_id' => 'residence'
        ]);
    }

    public function test_preview_span_improvement()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Create an existing span
        $existingSpan = Span::factory()->create([
            'name' => 'Jonny Greenwood',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'state' => 'placeholder',
            'description' => 'Radiohead guitarist',
            'metadata' => ['subtype' => 'public_figure'],
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null
        ]);

        // Improved YAML data
        $improvedYaml = <<<'YAML'
name: 'Jonny Greenwood'
type: person
start: '1971-10-05'
description: 'English musician and composer, best known as the lead guitarist and keyboardist of Radiohead'
metadata:
  subtype: public_figure
  occupation: 'Musician, Composer'
sources:
  - 'https://en.wikipedia.org/wiki/Jonny_Greenwood'
connections:
  membership:
    - name: 'Radiohead'
      type: 'band'
      start: '1985'
      metadata:
        role: 'Lead Guitarist'
        instrument: 'Guitar, Keyboard'
  residence:
    - name: 'Oxford'
      type: 'place'
      start: '1971'
      end: '1991'
YAML;

        // Make the preview request
        $response = $this->postJson("/spans/{$existingSpan->id}/improve/preview", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Preview generated successfully'
            ])
            ->assertJsonStructure([
                'success',
                'impacts',
                'diff',
                'span_effects' => [
                    'updated',
                    'created',
                ],
                'current_data',
                'merged_data',
                'message'
            ]);

        // Verify the preview data structure
        $data = $response->json();
        
        // Check that impacts are present
        $this->assertIsArray($data['impacts']);
        $this->assertNotEmpty($data['impacts']);
        
        // Check that diff is present and has the expected structure
        $this->assertIsArray($data['diff']);
        $this->assertArrayHasKey('basic_fields', $data['diff']);
        $this->assertArrayHasKey('metadata', $data['diff']);
        $this->assertArrayHasKey('sources', $data['diff']);
        $this->assertArrayHasKey('connections', $data['diff']);

        // Subject should be in updated
        $this->assertNotEmpty($data['span_effects']['updated']);
        $this->assertSame($existingSpan->id, $data['span_effects']['updated'][0]['id']);
        $this->assertSame('update', $data['span_effects']['updated'][0]['action']);

        $allEffectNames = collect($data['span_effects']['updated'])
            ->merge($data['span_effects']['created'])
            ->pluck('name')
            ->all();
        $this->assertContains('Radiohead', $allEffectNames);
        $this->assertContains('Oxford', $allEffectNames);

        // Targets that do not already exist should be listed as created
        $existingTargetNames = Span::query()
            ->whereIn('name', ['Radiohead', 'Oxford'])
            ->viewableBy($user)
            ->pluck('name')
            ->all();
        $createdNames = collect($data['span_effects']['created'])->pluck('name')->all();
        foreach (['Radiohead', 'Oxford'] as $targetName) {
            if (in_array($targetName, $existingTargetNames, true)) {
                $this->assertNotContains($targetName, $createdNames);
            } else {
                $this->assertContains($targetName, $createdNames);
            }
        }
        
        // Check that basic fields diff shows the description change
        $descriptionChanges = array_filter($data['diff']['basic_fields'], function($field) {
            return $field['field'] === 'description';
        });
        $this->assertNotEmpty($descriptionChanges);
        
        // Check that the span wasn't actually modified
        $existingSpan->refresh();
        $this->assertEquals('Radiohead guitarist', $existingSpan->description);
        $this->assertNull($existingSpan->start_year);

        $subjectChanges = $data['span_effects']['updated'][0]['changes'] ?? [];
        $this->assertNotEmpty($subjectChanges);
        $joinedChanges = implode("\n", $subjectChanges);
        $this->assertStringNotContainsString('metadata fields will be updated', $joinedChanges);
        $this->assertStringNotContainsString('connections will be added', $joinedChanges);
        $this->assertTrue(
            collect($subjectChanges)->contains(fn ($change) => str_contains($change, 'Description:')),
            'Expected a specific description change listing, got: ' . $joinedChanges
        );

        $connectionEffectChanges = collect($data['span_effects']['updated'])
            ->merge($data['span_effects']['created'])
            ->filter(fn ($item) => ($item['role'] ?? null) === 'connection_target')
            ->flatMap(fn ($item) => $item['changes'] ?? [])
            ->values()
            ->all();
        $joinedConnectionChanges = implode("\n", $connectionEffectChanges);
        $this->assertTrue(
            collect($connectionEffectChanges)->contains(fn ($change) => str_contains($change, 'Start:')),
            'Expected connection start dates in span effects, got: ' . $joinedConnectionChanges
        );
        $this->assertStringContainsString('Start: 1985', $joinedConnectionChanges);
        $this->assertStringContainsString('Start: 1971', $joinedConnectionChanges);
        $this->assertStringContainsString('End: 1991', $joinedConnectionChanges);
    }

    public function test_preview_span_improvement_links_existing_spans()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $existingSpan = Span::factory()->create([
            'name' => 'Thom Yorke Preview',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'description' => 'Musician',
        ]);

        $band = Span::factory()->create([
            'name' => 'Unique Band For Preview Link',
            'type_id' => 'band',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $improvedYaml = <<<'YAML'
name: 'Thom Yorke Preview'
type: person
start: '1968-10-07'
description: 'English musician'
connections:
  membership:
    - name: 'Unique Band For Preview Link'
      type: 'band'
      start: '1985'
  residence:
    - name: 'Unique Place For Preview Create'
      type: 'place'
      start: '1971'
YAML;

        $response = $this->postJson("/spans/{$existingSpan->id}/improve/preview", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200);
        $data = $response->json();

        $updatedIds = collect($data['span_effects']['updated'])->pluck('id')->all();
        $this->assertContains($existingSpan->id, $updatedIds);
        $this->assertContains($band->id, $updatedIds);

        $createdNames = collect($data['span_effects']['created'])->pluck('name')->all();
        $this->assertContains('Unique Place For Preview Create', $createdNames);
        $this->assertNotContains('Unique Band For Preview Link', $createdNames);

        $bandEffect = collect($data['span_effects']['updated'])
            ->firstWhere('id', $band->id);
        $this->assertNotNull($bandEffect);
        $bandChanges = implode("\n", $bandEffect['changes'] ?? []);
        $this->assertStringContainsString('Will be linked via membership', $bandChanges);
        $this->assertStringContainsString('Start: 1985', $bandChanges);

        $this->assertSame('connection', $bandEffect['card']['kind'] ?? null);
        $this->assertSame('link', $bandEffect['card']['action'] ?? null);
        $this->assertSame('membership', $bandEffect['card']['predicate']['type_id'] ?? null);
        $this->assertNotEmpty($bandEffect['card']['predicate']['label'] ?? null);
        $this->assertSame(1985, (int) ($bandEffect['card']['start']['link'] ?? 0));
        $this->assertSame('Unique Band For Preview Link', $bandEffect['card']['object']['name'] ?? null);

        $placeEffect = collect($data['span_effects']['created'])
            ->firstWhere('name', 'Unique Place For Preview Create');
        $this->assertNotNull($placeEffect);
        $placeChanges = implode("\n", $placeEffect['changes'] ?? []);
        $this->assertStringContainsString('Will be created and linked via residence', $placeChanges);
        $this->assertStringContainsString('Start: 1971', $placeChanges);
        $this->assertSame('connection', $placeEffect['card']['kind'] ?? null);
        $this->assertSame('create', $placeEffect['card']['action'] ?? null);
        $this->assertTrue(($placeEffect['card']['has_dates'] ?? false));
        $this->assertSame('1971', (string) ($placeEffect['card']['start']['link'] ?? ''));
    }

    public function test_preview_reports_when_connection_has_no_dates()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $existingSpan = Span::factory()->create([
            'name' => 'No Dates Preview Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'description' => 'Musician',
        ]);

        $improvedYaml = <<<'YAML'
name: 'No Dates Preview Person'
type: person
start: '1968'
description: 'English musician'
connections:
  membership:
    - name: 'Band Without Dates'
      type: 'band'
YAML;

        $response = $this->postJson("/spans/{$existingSpan->id}/improve/preview", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200);
        $data = $response->json();

        $bandEffect = collect($data['span_effects']['created'])
            ->firstWhere('name', 'Band Without Dates');
        $this->assertNotNull($bandEffect);
        $changes = implode("\n", $bandEffect['changes'] ?? []);
        $this->assertStringContainsString('No dates found for this connection', $changes);
        $this->assertFalse($bandEffect['card']['has_dates'] ?? true);
        $this->assertContains(
            'No dates found for this connection',
            $bandEffect['card']['notes'] ?? []
        );
    }

    public function test_preview_keeps_a_proposed_start_date_when_sources_are_objects(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $existingSpan = Span::factory()->create([
            'name' => 'National Aeronautics and Space Administration',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'sources' => ['https://en.wikipedia.org/wiki/NASA'],
        ]);

        $improvedYaml = <<<'YAML'
name: National Aeronautics and Space Administration
type: organisation
state: placeholder
start: '1958-10-01'
metadata:
  subtype: agency
connections:
  located:
    - name: "Washington, D.C."
      type: place
sources:
  - url: 'https://en.wikipedia.org/wiki/NASA'
    type: web
    title: Wikipedia
  - url: 'https://www.nasa.gov/'
    type: web
    title: Official website
YAML;

        $response = $this->postJson("/spans/{$existingSpan->id}/improve/preview", [
            'ai_yaml' => $improvedYaml,
        ]);

        $response->assertOk();
        $data = $response->json();

        $startYear = collect($data['diff']['basic_fields'] ?? [])->firstWhere('field', 'start_year');
        $this->assertNotNull($startYear);
        $this->assertSame(1958, $startYear['new']);

        $subject = $data['span_effects']['updated'][0];
        $this->assertSame('1958-10-01', $subject['card']['start']['link'] ?? null);
        $this->assertNull($subject['card']['end']);

        $place = collect($data['span_effects']['created'])->firstWhere('name', 'Washington, D.C.');
        $this->assertNotNull($place);
        $this->assertContains('No dates found for this connection', $place['card']['notes'] ?? []);
    }

    public function test_preview_does_not_report_unchanged_slug_and_dates_as_new()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $existingSpan = Span::factory()->create([
            'name' => 'Alec Guinness Preview',
            'slug' => 'alec-guinness-preview',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'description' => 'Actor',
            'metadata' => ['subtype' => 'public_figure'],
            'start_year' => 1914,
            'start_month' => 4,
            'start_day' => 2,
            'end_year' => 2000,
            'end_month' => 8,
            'end_day' => 5,
        ]);

        $improvedYaml = <<<'YAML'
name: 'Alec Guinness Preview'
type: person
slug: alec-guinness-preview
start: '1914-04-02'
end: '2000-08-05'
description: 'English actor'
metadata:
  subtype: public_figure
YAML;

        $response = $this->postJson("/spans/{$existingSpan->id}/improve/preview", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200);
        $data = $response->json();

        $basicFields = collect($data['diff']['basic_fields'] ?? []);
        foreach (['slug', 'start_year', 'start_month', 'start_day', 'end_year', 'end_month', 'end_day'] as $field) {
            $change = $basicFields->firstWhere('field', $field);
            $this->assertNull(
                $change,
                "Expected unchanged {$field} not to appear in diff, got: " . json_encode($change)
            );
        }

        $subjectChanges = $data['span_effects']['updated'][0]['changes'] ?? [];
        foreach ($subjectChanges as $change) {
            $this->assertStringNotContainsString('Slug will be set', $change);
            $this->assertStringNotContainsString('Start year will be set', $change);
            $this->assertStringNotContainsString('End year will be set', $change);
        }
    }

    public function test_preview_accepts_discrete_date_fields_from_ai_yaml()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $existingSpan = Span::factory()->create([
            'name' => 'Discrete Dates Preview',
            'slug' => 'discrete-dates-preview',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'description' => 'Actor',
            'metadata' => ['subtype' => 'public_figure'],
            'start_year' => 1914,
            'start_month' => 4,
            'start_day' => 2,
            'end_year' => 2000,
            'end_month' => 8,
            'end_day' => 5,
        ]);

        // AI sometimes returns database-style date parts instead of YAML start/end
        $improvedYaml = <<<'YAML'
name: 'Discrete Dates Preview'
type: person
slug: discrete-dates-preview
start_year: 1914
start_month: 4
start_day: 2
end_year: 2000
end_month: 8
end_day: 5
description: 'English actor'
metadata:
  subtype: public_figure
YAML;

        $response = $this->postJson("/spans/{$existingSpan->id}/improve/preview", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);
    }

    /**
     * Test organisation YAML generation endpoint
     */
    public function test_generate_organisation_yaml_endpoint()
    {
        // Mock Log facade to prevent error logs from appearing in test output
        Log::shouldReceive('error')->withAnyArgs()->andReturnNull();
        Log::shouldReceive('info')->withAnyArgs()->andReturnNull();

        // Create an admin user
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);

        $response = $this->postJson('/admin/ai-yaml-generator/generate-organisation', [
            'name' => 'Apple Inc.',
            'disambiguation' => 'the tech company founded by Steve Jobs'
        ]);

        // In test environment without Anthropic API key, expect error
        $response->assertStatus(500);
        $response->assertJson([
            'success' => false,
            'error' => 'Failed to generate YAML: Anthropic API key not configured'
        ]);
    }

    /**
     * Test organisation YAML improvement endpoint
     */
    public function test_improve_organisation_yaml_endpoint()
    {
        // Mock Log facade to prevent error logs from appearing in test output
        Log::shouldReceive('error')->withAnyArgs()->andReturnNull();
        Log::shouldReceive('info')->withAnyArgs()->andReturnNull();

        // Create an admin user
        $admin = User::factory()->create(['is_admin' => true]);
        $this->actingAs($admin);

        $existingYaml = "name: 'Apple Inc.'\ntype: organisation\nstate: placeholder\nstart: '1976'\nend: null\nmetadata:\n  subtype: corporation\n  industry: Technology\n  size: large\naccess_level: public";

        $response = $this->postJson('/admin/ai-yaml-generator/improve-organisation', [
            'name' => 'Apple Inc.',
            'existing_yaml' => $existingYaml,
            'disambiguation' => 'the tech company founded by Steve Jobs'
        ]);

        // In test environment without Anthropic API key, expect error
        $response->assertStatus(500);
        $response->assertJson([
            'success' => false,
            'error' => 'Failed to improve YAML: Anthropic API key not configured'
        ]);
    }

    /**
     * Test improving an organisation span with AI through the span improvement endpoint
     */
    public function test_improve_organisation_span_with_ai()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        // Create an existing organisation span
        $existingSpan = Span::factory()->create([
            'name' => 'Apple Inc.',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'state' => 'placeholder',
            'description' => 'Technology company',
            'metadata' => ['subtype' => 'corporation'],
            'start_year' => 1976,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null
        ]);

        // Mock the AI service to return improved YAML
        $improvedYaml = <<<'YAML'
name: 'Apple Inc.'
type: organisation
start: '1976-04-01'
end: null
description: 'American multinational technology company that specializes in consumer electronics, computer software, and online services'
metadata:
  subtype: corporation
  industry: 'Technology'
  size: large
sources:
  - 'https://en.wikipedia.org/wiki/Apple_Inc.'
access_level: public
connections:
  located:
    - name: 'Cupertino, California'
      type: place
      start: '1976-04-01'
      end: null
      metadata: {}
YAML;

        // Make the improve request
        $response = $this->postJson("/spans/{$existingSpan->id}/improve", [
            'ai_yaml' => $improvedYaml
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'message' => 'Span improved successfully with AI data.'
            ]);

        // Verify the span was updated
        $existingSpan->refresh();
        $this->assertEquals('Apple Inc.', $existingSpan->name);
        $this->assertEquals(1976, $existingSpan->start_year);
        $this->assertEquals(4, $existingSpan->start_month);
        $this->assertEquals(1, $existingSpan->start_day);
        // Spans with dates are now auto-upgraded from placeholder to draft, not complete
        $this->assertEquals('draft', $existingSpan->state);
        $this->assertEquals('American multinational technology company that specializes in consumer electronics, computer software, and online services', $existingSpan->description);
        $this->assertEquals('corporation', $existingSpan->metadata['subtype']);
        $this->assertEquals('Technology', $existingSpan->metadata['industry']);
        $this->assertEquals('large', $existingSpan->metadata['size']);
        $this->assertContains('https://en.wikipedia.org/wiki/Apple_Inc.', $existingSpan->sources);

        // Verify connections were created
        $this->assertDatabaseHas('connections', [
            'parent_id' => $existingSpan->id,
            'type_id' => 'located'
        ]);
    }

    public function test_event_participation_is_previewed_and_imported_with_the_person_as_subject(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = uniqid('Rev', false);
        $eventName = "Peasants' Revolt {$token}";
        $personName = "Jack Straw {$token}";
        $placeName = "England {$token}";

        $event = Span::factory()->create([
            'name' => $eventName,
            'type_id' => 'event',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'historical'],
        ]);

        $yaml = <<<YAML
name: "{$eventName}"
type: event
start: '1381-05-30'
end: '1381-11'
description: 'Major uprising across England'
metadata:
  subtype: historical
connections:
  participation:
    - name: '{$personName}'
      type: person
      start: '1381'
      end: '1381'
  located:
    - name: '{$placeName}'
      type: place
      start: '1381'
YAML;

        $preview = $this->postJson("/spans/{$event->id}/improve/preview", [
            'ai_yaml' => $yaml,
        ]);

        $preview->assertStatus(200);
        $data = $preview->json();
        $jack = collect($data['span_effects']['updated'] ?? [])
            ->merge($data['span_effects']['created'] ?? [])
            ->firstWhere('name', $personName);

        $this->assertNotNull($jack);
        $this->assertSame($personName, $jack['card']['subject']['name'] ?? null);
        $this->assertSame('person', $jack['card']['subject']['type'] ?? null);
        $this->assertSame('participated in', $jack['card']['predicate']['label'] ?? null);
        $this->assertSame('participation', $jack['card']['predicate']['type_id'] ?? null);
        $this->assertSame($eventName, $jack['card']['object']['name'] ?? null);
        $this->assertSame($event->id, $jack['card']['object']['id'] ?? null);

        $apply = $this->postJson("/spans/{$event->id}/improve", [
            'ai_yaml' => $yaml,
        ]);
        $apply->assertStatus(200)->assertJson(['success' => true]);

        $jackSpan = Span::where('name', $personName)->where('type_id', 'person')->first();
        $england = Span::where('name', $placeName)->where('type_id', 'place')->first();
        $this->assertNotNull($jackSpan);
        $this->assertNotNull($england);

        $this->assertDatabaseHas('connections', [
            'parent_id' => $jackSpan->id,
            'child_id' => $event->id,
            'type_id' => 'participation',
        ]);
        $this->assertDatabaseMissing('connections', [
            'parent_id' => $event->id,
            'child_id' => $jackSpan->id,
            'type_id' => 'participation',
        ]);
        $this->assertDatabaseHas('connections', [
            'parent_id' => $event->id,
            'child_id' => $england->id,
            'type_id' => 'located',
        ]);
    }

    public function test_person_participation_keeps_the_person_as_subject(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = uniqid('Straw', false);
        $personName = "Jack Straw {$token}";
        $eventName = "Peasants' Revolt {$token}";

        $person = Span::factory()->create([
            'name' => $personName,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $yaml = <<<YAML
name: '{$personName}'
type: person
start: '1381'
metadata:
  subtype: public_figure
connections:
  participation:
    - name: "{$eventName}"
      type: event
      start: '1381'
      end: '1381'
YAML;

        $response = $this->postJson("/spans/{$person->id}/improve", [
            'ai_yaml' => $yaml,
        ]);
        $response->assertStatus(200)->assertJson(['success' => true]);

        $event = Span::where('name', $eventName)->where('type_id', 'event')->first();
        $this->assertNotNull($event);
        $this->assertDatabaseHas('connections', [
            'parent_id' => $person->id,
            'child_id' => $event->id,
            'type_id' => 'participation',
        ]);
    }

    public function test_person_acting_credit_is_imported_as_features_incoming(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = uniqid('Act', false);
        $personName = "David Gyasi {$token}";
        $filmName = "Interstellar {$token}";

        $person = Span::factory()->create([
            'name' => $personName,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $yaml = <<<YAML
name: '{$personName}'
type: person
state: placeholder
start: '1980'
metadata:
  subtype: public_figure
connections:
  features_incoming:
    - name: '{$filmName}'
      type: thing
      metadata:
        subtype: film
        role: Actor
YAML;

        $preview = $this->postJson("/spans/{$person->id}/improve/preview", [
            'ai_yaml' => $yaml,
        ]);
        $preview->assertStatus(200);
        $filmEffect = collect($preview->json('span_effects.created') ?? [])
            ->firstWhere('name', $filmName);
        $this->assertNotNull($filmEffect);
        $this->assertSame($filmName, $filmEffect['card']['subject']['name'] ?? null);
        $this->assertSame('features', $filmEffect['card']['predicate']['label'] ?? null);
        $this->assertSame($personName, $filmEffect['card']['object']['name'] ?? null);

        $apply = $this->postJson("/spans/{$person->id}/improve", [
            'ai_yaml' => $yaml,
        ]);
        $apply->assertStatus(200)->assertJson(['success' => true]);

        $film = Span::where('name', $filmName)->where('type_id', 'thing')->first();
        $this->assertNotNull($film);
        $this->assertDatabaseHas('connections', [
            'parent_id' => $film->id,
            'child_id' => $person->id,
            'type_id' => 'features',
        ]);
        $this->assertDatabaseMissing('connections', [
            'parent_id' => $person->id,
            'child_id' => $film->id,
            'type_id' => 'created',
        ]);
    }

    public function test_missing_featured_thing_id_can_be_created_from_features_incoming(): void
    {
        $user = User::factory()->create();
        $person = Span::factory()->create([
            'name' => 'Featured Actor '.uniqid(),
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'public_figure'],
        ]);

        $missingId = (string) \Illuminate\Support\Str::uuid();
        $impacts = app(\App\Services\YamlSpanService::class)->analyzeChangeImpacts([
            'name' => $person->name,
            'type' => 'person',
            'connections' => [
                'features_incoming' => [
                    [
                        'id' => $missingId,
                        'name' => 'Unreleased Film',
                        'type' => 'thing',
                    ],
                ],
            ],
        ], $person);

        $messages = collect($impacts)->pluck('message')->implode("\n");
        $this->assertStringContainsString("Will create new thing span 'Unreleased Film'", $messages);
        $this->assertStringNotContainsString('not found in database', $messages);
    }

    public function test_thing_creator_is_imported_as_the_subject_of_created(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = uniqid('Kub', false);
        $filmName = "Dr Strangelove {$token}";
        $personName = "Stanley Kubrick {$token}";

        $film = Span::factory()->create([
            'name' => $filmName,
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'film', 'creator' => $personName],
        ]);

        $yaml = <<<YAML
name: '{$filmName}'
type: thing
start: '1964'
metadata:
  subtype: film
  creator: '{$personName}'
connections:
  created:
    - name: '{$personName}'
      type: person
      start: '1963'
      end: '1964'
YAML;

        $preview = $this->postJson("/spans/{$film->id}/improve/preview", [
            'ai_yaml' => $yaml,
        ]);
        $preview->assertStatus(200);
        $kubrick = collect($preview->json('span_effects.created') ?? [])
            ->firstWhere('name', $personName);
        $this->assertNotNull($kubrick);
        $this->assertSame($personName, $kubrick['card']['subject']['name'] ?? null);
        $this->assertSame('created', $kubrick['card']['predicate']['label'] ?? null);
        $this->assertSame($filmName, $kubrick['card']['object']['name'] ?? null);

        $apply = $this->postJson("/spans/{$film->id}/improve", [
            'ai_yaml' => $yaml,
        ]);
        $apply->assertStatus(200)->assertJson(['success' => true]);

        $person = Span::where('name', $personName)->where('type_id', 'person')->first();
        $this->assertNotNull($person);
        $this->assertDatabaseHas('connections', [
            'parent_id' => $person->id,
            'child_id' => $film->id,
            'type_id' => 'created',
        ]);
    }

    public function test_reimport_corrects_a_reversed_participation_connection(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $token = uniqid('Fix', false);
        $eventName = "Peasants' Revolt {$token}";
        $personName = "Jack Straw {$token}";

        $event = Span::factory()->create([
            'name' => $eventName,
            'type_id' => 'event',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'metadata' => ['subtype' => 'historical'],
        ]);
        $person = Span::factory()->create([
            'name' => $personName,
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);
        $connectionSpan = Span::factory()->create([
            'name' => "{$eventName} participated in {$personName}",
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);
        $connection = Connection::create([
            'parent_id' => $event->id,
            'child_id' => $person->id,
            'type_id' => 'participation',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $yaml = <<<YAML
name: "{$eventName}"
type: event
start: '1381'
metadata:
  subtype: historical
connections:
  participation:
    - name: '{$personName}'
      type: person
      start: '1381'
      end: '1381'
YAML;

        $response = $this->postJson("/spans/{$event->id}/improve", [
            'ai_yaml' => $yaml,
        ]);
        $response->assertStatus(200)->assertJson(['success' => true]);

        $connection->refresh();
        $connectionSpan->refresh();
        $this->assertSame($person->id, $connection->parent_id);
        $this->assertSame($event->id, $connection->child_id);
        $this->assertSame("{$personName} participated in {$eventName}", $connectionSpan->name);
        $this->assertSame(1, Connection::query()
            ->where('type_id', 'participation')
            ->where('parent_id', $person->id)
            ->where('child_id', $event->id)
            ->count());
        $this->assertSame(0, Connection::query()
            ->where('type_id', 'participation')
            ->where('parent_id', $event->id)
            ->where('child_id', $person->id)
            ->count());
    }

    /**
     * Test that the supportsAiImprovement method correctly identifies supported span types
     */
    public function test_supports_ai_improvement_method()
    {
        // Test supported span types
        $this->assertTrue(AiYamlCreatorService::supportsAiImprovement('person'));
        $this->assertTrue(AiYamlCreatorService::supportsAiImprovement('organisation'));
        $this->assertTrue(AiYamlCreatorService::supportsAiImprovement('place'));
        $this->assertTrue(AiYamlCreatorService::supportsAiImprovement('event'));
        $this->assertTrue(AiYamlCreatorService::supportsAiImprovement('thing'));
        $this->assertTrue(AiYamlCreatorService::supportsAiImprovement('band'));

        // Test unsupported span types
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('connection'));
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('set'));
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('role'));
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('phase'));
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('invalid_type'));
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('journey'));
        $this->assertFalse(AiYamlCreatorService::supportsAiImprovement('project'));
        $this->assertTrue(AiYamlCreatorService::supportsRelationshipResearch('journey'));
        $this->assertTrue(AiYamlCreatorService::supportsRelationshipResearch('project'));
        $this->assertFalse(AiYamlCreatorService::supportsRelationshipResearch('set'));
    }

    public function test_generate_allows_relationship_research_for_journey_and_keeps_classic_on_the_original_types(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('ai-yaml-generator.generate'), [
            'name' => 'Apollo 11',
            'span_type' => 'journey',
            'approach' => 'classic',
        ])->assertStatus(422)
            ->assertJsonPath('error', 'Classic research is not available for this span type.');

        $this->actingAs($user)->postJson(route('ai-yaml-generator.generate'), [
            'name' => 'A Set',
            'span_type' => 'set',
            'approach' => 'relationships',
        ])->assertStatus(422)
            ->assertJsonPath('error', 'Relationship research is not available for this span type.');
    }

    public function test_improve_page_is_available_for_supported_span_types()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'name' => 'Improve Page Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $response = $this->get(route('spans.improve', $span));

        $response->assertStatus(200)
            ->assertSee('Improve ' . $span->name, false)
            ->assertSee('Working out which ' . $span->name . ' this is', false)
            ->assertSee('Disambiguation hint', false)
            ->assertSee('Relationships: the live relationships are sent', false)
            ->assertSee('Research approach', false)
            ->assertSee('>Classic<', false)
            ->assertSee(route('spans.improve.apply', $span), false)
            ->assertSee('data-ai-improve-url="' . route('ai-yaml-generator.improve-relationships') . '"', false)
            ->assertSee('data-identify-url="' . route('ai-yaml-generator.identify') . '"', false)
            ->assertSee('data-wikipedia-url="' . route('wikipedia.search') . '"', false)
            ->assertSee('id="improve-span-context"', false)
            ->assertDontSee(route('ai-yaml-generator.improve-schema'), false)
            ->assertDontSee('Other ways to improve', false)
            ->assertDontSee('Prefer to edit by hand', false);

        $this->get(route('spans.improve', ['span' => $span, 'approach' => 'classic']))
            ->assertStatus(200)
            ->assertSee('Classic prompts', false)
            ->assertSee('data-ai-improve-url="' . route('ai-yaml-generator.improve') . '"', false);
    }

    public function test_schema_guided_improve_page_is_available_beside_the_classic_prompts(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'name' => 'Schema Guided Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $this->get(route('spans.improve', ['span' => $span, 'approach' => 'schema']))
            ->assertStatus(200)
            ->assertSee('Schema-guided trial', false)
            ->assertSee('data-ai-improve-url="' . route('ai-yaml-generator.improve-schema') . '"', false);
    }

    public function test_schema_guided_improve_page_opens_span_types_the_classic_prompts_skip(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'name' => 'Schema Guided Set',
            'type_id' => 'set',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $this->get(route('spans.improve', $span))
            ->assertStatus(200)
            ->assertSee('Schema-guided', false)
            ->assertSee(route('ai-yaml-generator.improve-schema'), false)
            ->assertDontSee('>Classic<', false);

        $this->get(route('spans.improve', ['span' => $span, 'approach' => 'schema']))
            ->assertStatus(200)
            ->assertSee('Schema-guided', false)
            ->assertSee(route('ai-yaml-generator.improve-schema'), false)
            ->assertDontSee('>Classic<', false);

        $this->get(route('spans.improve', ['span' => $span, 'approach' => 'classic']))
            ->assertStatus(404);
    }

    public function test_improve_page_returns_not_found_for_unsupported_span_types()
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'name' => 'Unsupported Set',
            'type_id' => 'set',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $this->get(route('spans.improve', $span))
            ->assertStatus(200)
            ->assertSee(route('ai-yaml-generator.improve-schema'), false);

        $this->get(route('spans.improve', ['span' => $span, 'approach' => 'classic']))
            ->assertStatus(404);
    }

    public function test_improve_page_requires_update_authorisation()
    {
        $owner = User::factory()->create();
        $otherUser = User::factory()->create();

        $span = Span::factory()->create([
            'name' => 'Owned Person',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'placeholder',
            'access_level' => 'private',
        ]);

        $this->actingAs($otherUser);

        $this->get(route('spans.improve', $span))->assertStatus(403);
    }

    public function test_improve_page_includes_the_existing_subtype_description_and_sources(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'name' => 'Parkinson Context Xk7',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'description' => 'A British television talk show.',
            'metadata' => ['subtype' => 'series'],
            'sources' => ['https://en.wikipedia.org/wiki/Parkinson_(TV_series)'],
        ]);

        $this->get(route('spans.improve', $span))
            ->assertOk()
            ->assertSee('Subtype', false)
            ->assertSee('series', false)
            ->assertSee('A British television talk show.', false)
            ->assertSee('Parkinson_(TV_series)', false);
    }

    public function test_identify_for_improve_receives_the_existing_span_context(): void
    {
        $user = User::factory()->create();

        $mock = \Mockery::mock(AiYamlCreatorService::class);
        $mock->shouldReceive('identifySpan')
            ->once()
            ->with('Parkinson', null, [
                'span_type' => 'thing',
                'subtype' => 'series',
                'description' => 'A British television talk show.',
                'sources' => ['https://en.wikipedia.org/wiki/Parkinson_(TV_series)'],
            ])
            ->andReturn([
                'success' => true,
                'suggestion' => [
                    'name' => 'Parkinson',
                    'type' => 'thing',
                    'summary' => 'The television series',
                    'disambiguation' => 'Parkinson TV series',
                ],
                'alternatives' => [],
            ]);
        $this->app->instance(AiYamlCreatorService::class, $mock);

        $this->actingAs($user)->postJson(route('ai-yaml-generator.identify'), [
            'query' => 'Parkinson',
            'span_type' => 'thing',
            'subtype' => 'series',
            'description' => 'A British television talk show.',
            'sources' => ['https://en.wikipedia.org/wiki/Parkinson_(TV_series)'],
        ])
            ->assertOk()
            ->assertJsonPath('suggestion.type', 'thing')
            ->assertJsonPath('suggestion.name', 'Parkinson');
    }

    public function test_preview_orients_band_members_with_the_person_as_subject(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $band = Span::factory()->create([
            'name' => 'Harbour Band Member Direction',
            'type_id' => 'band',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $improvedYaml = <<<'YAML'
name: 'Harbour Band Member Direction'
type: band
start: '1971'
connections:
  membership:
    - name: 'Harbour Band Person'
      type: person
      start: '1971'
YAML;

        $response = $this->postJson("/spans/{$band->id}/improve/preview", [
            'ai_yaml' => $improvedYaml,
        ]);

        $response->assertStatus(200);
        $member = collect($response->json('span_effects.created'))
            ->firstWhere('name', 'Harbour Band Person');
        $this->assertNotNull($member);
        $this->assertSame('Harbour Band Person', $member['card']['subject']['name'] ?? null);
        $this->assertSame('person', $member['card']['subject']['type'] ?? null);
        $this->assertSame('Harbour Band Member Direction', $member['card']['object']['name'] ?? null);
        $this->assertSame('band', $member['card']['object']['type'] ?? null);
        $this->assertSame('was member of', $member['card']['predicate']['label'] ?? null);
    }

    public function test_preview_orients_members_when_a_person_record_is_corrected_to_a_band(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $band = Span::factory()->create([
            'name' => 'Misfiled Band Member Direction',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
        ]);

        $improvedYaml = <<<'YAML'
name: 'Misfiled Band Member Direction'
type: band
start: '1971'
connections:
  membership:
    - name: 'Misfiled Band Person'
      type: person
      start: '1971'
YAML;

        $response = $this->postJson("/spans/{$band->id}/improve/preview", [
            'ai_yaml' => $improvedYaml,
        ]);

        $response->assertStatus(200);
        $subject = collect($response->json('span_effects.updated'))->firstWhere('role', 'subject');
        $this->assertSame('band', $subject['card']['span']['type'] ?? null);
        $member = collect($response->json('span_effects.created'))
            ->firstWhere('name', 'Misfiled Band Person');
        $this->assertNotNull($member);
        $this->assertSame('Misfiled Band Person', $member['card']['subject']['name'] ?? null);
        $this->assertSame('person', $member['card']['subject']['type'] ?? null);
        $this->assertSame('Misfiled Band Member Direction', $member['card']['object']['name'] ?? null);
        $this->assertSame('band', $member['card']['object']['type'] ?? null);
        $this->assertSame('was member of', $member['card']['predicate']['label'] ?? null);
    }

    public function test_applying_a_band_correction_stores_the_person_as_the_member(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $band = Span::factory()->create([
            'name' => 'Applied Band Member Direction',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);

        $improvedYaml = <<<'YAML'
name: 'Applied Band Member Direction'
type: band
start: '1971'
connections:
  membership:
    - name: 'Applied Band Person'
      type: person
      start: '1971'
YAML;

        $response = $this->postJson("/spans/{$band->id}/improve", [
            'ai_yaml' => $improvedYaml,
        ]);

        $response->assertStatus(200);

        $band->refresh();
        $this->assertSame('band', $band->type_id);

        $member = Span::where('name', 'Applied Band Person')->where('type_id', 'person')->first();
        $this->assertNotNull($member);

        $this->assertDatabaseHas('connections', [
            'parent_id' => $member->id,
            'child_id' => $band->id,
            'type_id' => 'membership',
        ]);
        $this->assertDatabaseMissing('connections', [
            'parent_id' => $band->id,
            'child_id' => $member->id,
            'type_id' => 'membership',
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Jobs\ImportMusicBrainzJob;
use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\AiYamlCreatorService;
use App\Services\MusicBrainzImportService;
use App\Services\YamlSpanService;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

class CreateSpanPageTest extends TestCase
{
    public function test_guest_cannot_preview_or_identify_a_new_span(): void
    {
        $this->post(route('spans.create.preview'), [
            'ai_yaml' => "name: Guest\ntype: person\n",
        ])->assertRedirect(route('login'));

        $this->post(route('ai-yaml-generator.identify'), [
            'query' => 'Ada Lovelace',
        ])->assertRedirect(route('login'));

        $this->post(route('spans.create.existing'), [
            'candidates' => [
                ['name' => 'Ada Lovelace', 'type' => 'person'],
            ],
        ])->assertRedirect(route('login'));
    }

    public function test_preview_describes_new_spans_without_saving_them(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $before = Span::count();

        $yaml = <<<'YAML'
name: 'Preview Only Person Xk7'
type: person
start: '1815'
state: placeholder
connections:
  residence:
    - name: 'Preview Only Place Xk7'
      type: place
      start: '1815'
YAML;

        $response = $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('existing_span', null);

        $created = collect($response->json('span_effects.created'))->pluck('name')->all();
        $this->assertContains('Preview Only Person Xk7', $created);
        $this->assertContains('Preview Only Place Xk7', $created);
        $this->assertSame($before, Span::count());
        $this->assertDatabaseMissing('spans', ['name' => 'Preview Only Person Xk7']);
        $this->assertDatabaseMissing('spans', ['name' => 'Preview Only Place Xk7']);
    }

    public function test_preview_treats_children_as_family_connections(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $yaml = <<<'YAML'
name: 'Preview Family Person Xk7'
type: person
state: placeholder
connections:
  children:
    - name: 'Preview Family Child Xk7'
      type: person
      start: '1992'
  parents:
    - name: 'Preview Family Parent Xk7'
      type: person
YAML;

        $response = $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $created = collect($response->json('span_effects.created'));
        $child = $created->firstWhere('name', 'Preview Family Child Xk7');
        $parent = $created->firstWhere('name', 'Preview Family Parent Xk7');

        $this->assertNotNull($child);
        $this->assertSame('family', $child['connection_type']);
        $this->assertSame('family', $child['card']['predicate']['type_id']);
        $this->assertSame('is family of', $child['card']['predicate']['label']);
        $this->assertSame('Preview Family Person Xk7', $child['card']['subject']['name']);
        $this->assertSame('Preview Family Child Xk7', $child['card']['object']['name']);
        $this->assertStringContainsString('linked via family', implode(' ', $child['changes']));

        $this->assertNotNull($parent);
        $this->assertSame('family', $parent['card']['predicate']['type_id']);
        $this->assertSame('Preview Family Parent Xk7', $parent['card']['subject']['name']);
        $this->assertSame('Preview Family Person Xk7', $parent['card']['object']['name']);
    }

    public function test_creating_reports_each_preview_item_as_it_is_saved(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $this->ensureSystemUser();

        $yaml = <<<'YAML'
name: 'Progress Person Xk7'
type: person
state: placeholder
start: '1900'
connections:
  children:
    - name: 'Progress Child Xk7'
      type: person
      start: '1920'
YAML;

        $preview = $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $yaml,
        ]);
        $preview->assertOk();

        $keys = collect($preview->json('span_effects.created'))
            ->map(fn (array $item) => app(YamlSpanService::class)->creationProgressKey(
                (string) $item['role'],
                (string) $item['name'],
                (string) $item['type'],
                $item['connection_type'] ?? null
            ))
            ->all();

        $response = $this->actingAs($user)->post(route('spans.store'), [
            'name' => 'Progress Person Xk7',
            'type_id' => 'person',
            'state' => 'placeholder',
            'ai_yaml' => $yaml,
            'stream' => 1,
        ]);

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter()
            ->values();

        $this->assertSame('start', $events->first()['event'] ?? null);
        $this->assertSame('complete', $events->last()['event'] ?? null);
        $this->assertSame($keys, $events->where('event', 'item')->pluck('key')->all());
        $this->assertTrue($events->where('event', 'item')->every(fn (array $event) => $event['status'] === 'done'));
        $this->assertNotNull(Span::where('name', 'Progress Person Xk7')->where('type_id', 'person')->first());
        $this->assertNotNull(Span::where('name', 'Progress Child Xk7')->where('type_id', 'person')->first());
    }

    public function test_preview_links_a_residence_to_an_existing_place_with_a_shorter_name(): void
    {
        $owner = $this->createUserWithoutPersonalSpan();
        $viewer = $this->createUserWithoutPersonalSpan();
        $london = Span::factory()->create([
            'name' => 'Previewharbour Xk7',
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
        ]);
        Span::factory()->create([
            'name' => 'Previewharbour Xk7, Ontario',
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
        ]);
        Span::factory()->create([
            'name' => 'Previewharbour Borough Xk7',
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
        ]);
        $before = Span::count();

        $yaml = <<<'YAML'
name: 'Residence Preview Person Xk7'
type: person
state: placeholder
start: '1954'
connections:
  residence:
    - name: 'Previewharbour Xk7, England'
      type: place
      start: '1980'
YAML;

        $response = $this->actingAs($viewer)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $created = collect($response->json('span_effects.created'))->pluck('name');
        $linked = collect($response->json('span_effects.updated'))->firstWhere('name', 'Previewharbour Xk7');

        $this->assertNotContains('Previewharbour Xk7, England', $created->all());
        $this->assertNotContains('Previewharbour Xk7', $created->all());
        $this->assertNotNull($linked);
        $this->assertSame($london->id, $linked['id']);
        $this->assertSame('link', $linked['action']);
        $this->assertSame('place', $linked['type']);
        $this->assertSame('residence', $linked['connection_type']);
        $this->assertSame('Previewharbour Xk7', $linked['card']['object']['name']);
        $this->assertStringContainsString(
            'Using the existing span Previewharbour Xk7 instead of creating Previewharbour Xk7, England.',
            implode(' ', $linked['changes'])
        );
        $this->assertSame($before, Span::count());
    }

    public function test_creating_reuses_an_existing_place_instead_of_making_another(): void
    {
        $owner = $this->createUserWithoutPersonalSpan();
        $viewer = $this->createUserWithoutPersonalSpan();
        $this->ensureSystemUser();
        $london = Span::factory()->create([
            'name' => 'Saveharbour Xk7',
            'type_id' => 'place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
        ]);

        $yaml = <<<'YAML'
name: 'Residence Save Person Xk7'
type: person
state: placeholder
start: '1954'
connections:
  residence:
    - name: 'Saveharbour Xk7, England'
      type: place
      start: '1980'
YAML;

        $response = $this->actingAs($viewer)->post(route('spans.store'), [
            'name' => 'Residence Save Person Xk7',
            'type_id' => 'person',
            'state' => 'placeholder',
            'ai_yaml' => $yaml,
            'stream' => 1,
        ]);

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter()
            ->values();

        $this->assertSame('complete', $events->last()['event'] ?? null);
        $this->assertNull(Span::where('name', 'Saveharbour Xk7, England')->where('type_id', 'place')->first());

        $person = Span::where('name', 'Residence Save Person Xk7')->where('type_id', 'person')->first();
        $this->assertNotNull($person);
        $this->assertTrue(Connection::where('type_id', 'residence')->where(function ($query) use ($person, $london) {
            $query->where(function ($pair) use ($person, $london) {
                $pair->where('parent_id', $person->id)->where('child_id', $london->id);
            })->orWhere(function ($pair) use ($person, $london) {
                $pair->where('parent_id', $london->id)->where('child_id', $person->id);
            });
        })->exists());

        $linkedKey = app(YamlSpanService::class)->creationProgressKey(
            'connection_target',
            'Saveharbour Xk7',
            'place',
            'residence'
        );
        $this->assertTrue($events->where('event', 'item')->contains(
            fn (array $event) => $event['key'] === $linkedKey && $event['status'] === 'done'
        ));
    }

    public function test_preview_accepts_a_journey_that_is_part_of_a_project(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $before = Span::count();

        $yaml = <<<'YAML'
name: 'Preview Journey Xk7'
type: journey
start: '1969'
state: placeholder
metadata:
  subtype: spaceflight
connections:
  part_of:
    - name: 'Preview Project Xk7'
      type: project
  travel:
    - name: 'Preview Place Xk7'
      type: place
    - name: 'Preview Moon Xk7'
      type: place
      metadata:
        subtype: celestial_body
YAML;

        $response = $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('parsed.type', 'journey');

        $created = collect($response->json('span_effects.created'))->pluck('name')->all();
        $this->assertContains('Preview Journey Xk7', $created);
        $this->assertContains('Preview Project Xk7', $created);
        $this->assertContains('Preview Place Xk7', $created);
        $this->assertContains('Preview Moon Xk7', $created);
        $this->assertSame($before, Span::count());
    }

    public function test_identify_returns_the_model_suggestion_without_saving(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $before = Span::count();

        $mock = \Mockery::mock(AiYamlCreatorService::class);
        $mock->shouldReceive('identifySpan')
            ->once()
            ->with('Ada', 'mathematician', null)
            ->andReturn([
                'success' => true,
                'suggestion' => [
                    'name' => 'Ada Lovelace',
                    'type' => 'person',
                    'summary' => 'English mathematician',
                    'disambiguation' => 'the mathematician',
                ],
                'alternatives' => [],
            ]);
        $this->app->instance(AiYamlCreatorService::class, $mock);

        $response = $this->actingAs($user)->postJson(route('ai-yaml-generator.identify'), [
            'query' => 'Ada',
            'hint' => 'mathematician',
        ]);

        $response->assertOk()
            ->assertJsonPath('suggestion.name', 'Ada Lovelace')
            ->assertJsonPath('suggestion.type', 'person');

        $this->assertSame($before, Span::count());
    }

    public function test_existing_lookup_marks_spans_we_already_have(): void
    {
        $owner = $this->createUserWithoutPersonalSpan();
        $viewer = $this->createUserWithoutPersonalSpan();
        $owned = Span::factory()->create([
            'name' => 'Lookup Lovelace Xk7',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'access_level' => 'public',
            'state' => 'complete',
            'start_year' => 1815,
        ]);
        Span::factory()->create([
            'name' => 'Shared Place Xk7',
            'type_id' => 'place',
            'owner_id' => $viewer->id,
            'updater_id' => $viewer->id,
            'access_level' => 'private',
            'state' => 'placeholder',
        ]);
        $before = Span::count();

        $response = $this->actingAs($owner)->postJson(route('spans.create.existing'), [
            'candidates' => [
                ['name' => 'lookup lovelace xk7', 'type' => 'person'],
                ['name' => 'Shared Place Xk7', 'type' => 'place'],
                ['name' => 'Not A Real Span Xk7', 'type' => 'person'],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('matches.0.exists', true)
            ->assertJsonPath('matches.0.span.id', $owned->id)
            ->assertJsonPath('matches.1.exists', false)
            ->assertJsonPath('matches.2.exists', false);

        $this->assertStringContainsString('/improve', (string) $response->json('matches.0.span.improve_url'));
        $this->assertSame($before, Span::count());

        $asViewer = $this->actingAs($viewer)->postJson(route('spans.create.existing'), [
            'candidates' => [
                ['name' => 'Lookup Lovelace Xk7'],
            ],
        ]);

        $asViewer->assertOk()
            ->assertJsonPath('matches.0.exists', true)
            ->assertJsonPath('matches.0.span.improve_url', null)
            ->assertJsonPath('matches.0.span.url', route('spans.show', $owned));
    }

    public function test_preview_imports_a_discography_only_when_research_shows_a_musician(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $author = <<<'YAML'
name: 'John Wyndham'
type: person
state: placeholder
start: '1903'
metadata:
  subtype: public_figure
  occupation: 'Novelist, writer'
YAML;

        $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $author,
        ])->assertOk()->assertJsonPath('import_discography', false);

        $musician = <<<'YAML'
name: 'Kae Tempest'
type: person
state: placeholder
start: '1985'
metadata:
  subtype: public_figure
  occupation: 'Poet, musician'
YAML;

        $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $musician,
        ])->assertOk()->assertJsonPath('import_discography', true);

        $band = <<<'YAML'
name: 'Example Band Xk7'
type: band
state: placeholder
start: '1990'
YAML;

        $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $band,
        ])->assertOk()->assertJsonPath('import_discography', true);
    }

    public function test_preview_omits_musical_works_and_keeps_a_book_subtype(): void
    {
        $user = $this->createUserWithoutPersonalSpan();

        $yaml = <<<'YAML'
name: 'Works Preview Person Xk7'
type: person
state: placeholder
start: '1985'
connections:
  created:
    - name: 'Let Them Eat Chaos Xk7'
      type: thing
      subtype: album
      start: '2016'
    - name: 'Brand New Ancients Xk7'
      type: thing
      subtype: book
      start: '2013'
YAML;

        $response = $this->actingAs($user)->postJson(route('spans.create.preview'), [
            'ai_yaml' => $yaml,
        ]);

        $response->assertOk()->assertJsonPath('success', true);
        $parsed = app(YamlSpanService::class)->yamlToSpanDataForPreview($yaml);
        $this->assertTrue($parsed['success']);
        $this->assertSame('book', $parsed['data']['connections']['created'][0]['metadata']['subtype'] ?? null);
        $this->assertArrayNotHasKey('subtype', $parsed['data']['connections']['created'][0]);
        $created = collect($response->json('span_effects.created'));
        $this->assertNull($created->firstWhere('name', 'Let Them Eat Chaos Xk7'));
        $book = $created->firstWhere('name', 'Brand New Ancients Xk7');
        $this->assertNotNull($book);
        $this->assertSame('thing', $book['type']);
    }

    public function test_creation_looks_up_a_musician_on_musicbrainz_without_saving(): void
    {
        $user = $this->createUserWithoutPersonalSpan();
        $before = Span::count();
        $mock = \Mockery::mock(MusicBrainzImportService::class);
        $mock->shouldReceive('resolveArtistMatch')->once()->andReturn([
            'status' => 'matched',
            'artist' => [
                'id' => '11111111-1111-4111-8111-111111111111',
                'name' => 'Kae Tempest',
            ],
            'reason' => 'unambiguous',
        ]);
        $this->app->instance(MusicBrainzImportService::class, $mock);

        $response = $this->actingAs($user)->postJson(route('spans.create.musicbrainz'), [
            'name' => 'Kae Tempest',
            'type' => 'person',
        ]);

        $response->assertOk()
            ->assertJsonPath('matched', true)
            ->assertJsonPath('artist.id', '11111111-1111-4111-8111-111111111111')
            ->assertJsonPath('artist.name', 'Kae Tempest');
        $this->assertSame($before, Span::count());
    }

    public function test_creating_a_matched_musician_queues_the_musicbrainz_import(): void
    {
        Bus::fake();
        $user = $this->createUserWithoutPersonalSpan();
        $this->ensureSystemUser();

        $yaml = <<<'YAML'
name: 'Musicbrainz Create Person Xk7'
type: person
state: placeholder
start: '1985'
YAML;

        $response = $this->actingAs($user)->post(route('spans.store'), [
            'name' => 'Musicbrainz Create Person Xk7',
            'type_id' => 'person',
            'state' => 'placeholder',
            'ai_yaml' => $yaml,
            'musicbrainz_id' => '11111111-1111-4111-8111-111111111111',
            'stream' => 1,
        ]);

        $events = collect(preg_split('/\n/', trim($response->streamedContent())))
            ->filter()
            ->map(fn (string $line) => json_decode($line, true))
            ->filter();

        $this->assertSame('complete', $events->last()['event'] ?? null);
        $span = Span::where('name', 'Musicbrainz Create Person Xk7')->where('type_id', 'person')->first();
        $this->assertNotNull($span);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $span->fresh()->metadata['musicbrainz']['id'] ?? null);
        Bus::assertDispatched(ImportMusicBrainzJob::class);
    }

    /**
     * The class shares one database, so later tests must reuse the system user.
     */
    private function ensureSystemUser(): void
    {
        if (User::where('email', 'system@lifespan.app')->exists()) {
            return;
        }

        User::factory()->create(['email' => 'system@lifespan.app']);
    }
}

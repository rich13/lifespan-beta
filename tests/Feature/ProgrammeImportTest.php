<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProgrammeImportTest extends TestCase
{
    protected bool $requiresPerTestIsolation = true;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create(['is_admin' => true]);
        Cache::flush();
    }

    public function test_admin_can_open_the_programme_importer(): void
    {
        $this->actingAs($this->adminUser)
            ->get('/admin/import/programme')
            ->assertOk()
            ->assertSee('Programme Importer')
            ->assertSee('TVmaze');
    }

    public function test_non_admin_cannot_open_the_programme_importer(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)
            ->get('/admin/import/programme')
            ->assertForbidden();
    }

    public function test_search_returns_tvmaze_shows_and_local_matches(): void
    {
        $this->fakeTvmaze();

        $local = Span::factory()->create([
            'type_id' => 'thing',
            'name' => 'Parkinson',
            'owner_id' => $this->adminUser->id,
            'updater_id' => $this->adminUser->id,
            'access_level' => 'public',
            'start_year' => 1971,
            'metadata' => ['subtype' => 'series'],
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson(route('admin.import.programme.search'), [
                'query' => 'Parkinson',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('shows.0.source_id', '65975')
            ->assertJsonPath('shows.0.name', 'Parkinson')
            ->assertJsonPath('shows.0.local_matches.0.id', $local->id);
    }

    public function test_preview_lists_episodes_for_a_chosen_show(): void
    {
        $this->fakeTvmaze();

        $response = $this->actingAs($this->adminUser)
            ->postJson(route('admin.import.programme.preview'), [
                'source_id' => '65975',
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('preview.episode_count', 2)
            ->assertJsonPath('preview.episodes.0.name', 'Tom Hanks')
            ->assertJsonPath('preview.episodes.0.airdate', '2002-09-21')
            ->assertJsonPath('preview.episodes.0.already_imported', false);
    }

    public function test_import_selected_episode_attaches_to_an_existing_series(): void
    {
        $this->fakeTvmaze();

        $series = Span::factory()->create([
            'type_id' => 'thing',
            'name' => 'Parkinson',
            'owner_id' => $this->adminUser->id,
            'updater_id' => $this->adminUser->id,
            'access_level' => 'public',
            'start_year' => 1971,
            'end_year' => 2007,
            'metadata' => ['subtype' => 'series'],
        ]);

        $response = $this->actingAs($this->adminUser)
            ->postJson(route('admin.import.programme.import'), [
                'source_id' => '65975',
                'episode_ids' => ['2454272'],
                'parent_span_id' => $series->id,
            ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('result.created', 1)
            ->assertJsonPath('result.parent.id', $series->id);

        $episode = Span::query()
            ->where('type_id', 'thing')
            ->whereRaw("metadata->>'external_id' = ?", ['2454272'])
            ->first();

        $this->assertNotNull($episode);
        $this->assertSame('episode', $episode->metadata['subtype']);
        $this->assertSame(2002, $episode->start_year);
        $this->assertSame(9, $episode->start_month);
        $this->assertSame(21, $episode->start_day);
        $this->assertSame('Parkinson: Tom Hanks (21 September 2002)', $episode->name);

        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $series->id)
                ->where('child_id', $episode->id)
                ->where('type_id', 'contains')
                ->exists()
        );

        $this->get(route('spans.show', $series))
            ->assertOk()
            ->assertSee('data-programme-episodes-card', false)
            ->assertSee('Parkinson: Tom Hanks (21 September 2002)');
    }

    public function test_import_all_creates_a_programme_when_none_exists(): void
    {
        $this->fakeTvmaze();

        $response = $this->actingAs($this->adminUser)
            ->postJson(route('admin.import.programme.import'), [
                'source_id' => '65975',
                'import_all' => true,
                'parent_subtype' => 'programme',
            ]);

        $response->assertOk()
            ->assertJsonPath('result.created', 2);

        $programme = Span::query()
            ->where('type_id', 'thing')
            ->where('name', 'Parkinson')
            ->whereRaw("metadata->>'subtype' = ?", ['programme'])
            ->first();

        $this->assertNotNull($programme);
        $this->assertSame('65975', $programme->metadata['tvmaze_id']);
        $this->assertSame(2, Connection::query()->where('parent_id', $programme->id)->where('type_id', 'contains')->count());
    }

    public function test_reimport_skips_an_episode_that_already_exists(): void
    {
        $this->fakeTvmaze();

        $this->actingAs($this->adminUser)
            ->postJson(route('admin.import.programme.import'), [
                'source_id' => '65975',
                'episode_ids' => ['2454272'],
                'parent_subtype' => 'programme',
            ])
            ->assertOk()
            ->assertJsonPath('result.created', 1);

        $this->actingAs($this->adminUser)
            ->postJson(route('admin.import.programme.import'), [
                'source_id' => '65975',
                'episode_ids' => ['2454272'],
            ])
            ->assertOk()
            ->assertJsonPath('result.created', 0)
            ->assertJsonPath('result.skipped', 1);

        $this->assertSame(
            1,
            Span::query()->whereRaw("metadata->>'external_id' = ?", ['2454272'])->count()
        );
    }

    private function fakeTvmaze(): void
    {
        Http::fake([
            'https://api.tvmaze.com/search/shows*' => Http::response([
                [
                    'score' => 0.9,
                    'show' => [
                        'id' => 65975,
                        'name' => 'Parkinson',
                        'type' => 'Talk Show',
                        'premiered' => '1998-01-09',
                        'ended' => '2004-05-08',
                        'url' => 'https://www.tvmaze.com/shows/65975/parkinson',
                        'network' => [
                            'name' => 'BBC One',
                            'country' => ['name' => 'United Kingdom'],
                        ],
                    ],
                ],
            ], 200),
            'https://api.tvmaze.com/shows/65975/episodes*' => Http::response([
                [
                    'id' => 2454272,
                    'name' => 'Tom Hanks',
                    'season' => 8,
                    'number' => 1,
                    'airdate' => '2002-09-21',
                    'url' => 'https://www.tvmaze.com/episodes/2454272/parkinson-8x01-tom-hanks',
                ],
                [
                    'id' => 2454273,
                    'name' => 'Michael Palin, Norah Jones, Kate Adie, Ricky Gervais',
                    'season' => 8,
                    'number' => 2,
                    'airdate' => '2002-09-28',
                    'url' => 'https://www.tvmaze.com/episodes/2454273/parkinson-8x02',
                ],
            ], 200),
            'https://api.tvmaze.com/shows/65975' => Http::response([
                'id' => 65975,
                'name' => 'Parkinson',
                'type' => 'Talk Show',
                'premiered' => '1998-01-09',
                'ended' => '2004-05-08',
                'url' => 'https://www.tvmaze.com/shows/65975/parkinson',
                'summary' => '<p>The 1998 BBC run.</p>',
                'network' => [
                    'name' => 'BBC One',
                    'country' => ['name' => 'United Kingdom'],
                ],
            ], 200),
        ]);
    }
}

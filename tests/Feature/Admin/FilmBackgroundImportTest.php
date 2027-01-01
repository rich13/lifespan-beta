<?php

namespace Tests\Feature\Admin;

use App\Jobs\ImportFilmJob;
use App\Models\ConnectionType;
use App\Models\ImportProgress;
use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class FilmBackgroundImportTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);

        SpanType::firstOrCreate(['type_id' => 'thing'], ['name' => 'Thing', 'description' => 'A thing']);
        SpanType::firstOrCreate(['type_id' => 'person'], ['name' => 'Person', 'description' => 'A person']);
        SpanType::firstOrCreate(['type_id' => 'connection'], ['name' => 'Connection', 'description' => 'A connection']);

        ConnectionType::firstOrCreate(['type' => 'created'], [
            'forward_predicate' => 'created',
            'forward_description' => 'Created',
            'inverse_predicate' => 'was created by',
            'inverse_description' => 'Was created by',
            'constraint_type' => 'single',
        ]);

        ConnectionType::firstOrCreate(['type' => 'features'], [
            'forward_predicate' => 'features',
            'forward_description' => 'Features',
            'inverse_predicate' => 'is featured in',
            'inverse_description' => 'Is featured in',
            'constraint_type' => 'single',
        ]);
    }

    public function test_admin_can_open_the_film_import_page(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.import.film.index'))
            ->assertOk()
            ->assertSee('Import selected')
            ->assertSee('Background imports')
            ->assertSee('id="importSelectedFilmsButton"', false);
    }

    public function test_background_import_queues_a_job_for_each_selected_film(): void
    {
        Queue::fake();

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.film.import-background'), [
                'film_ids' => ['Q12345', 'Q12346'],
                'titles' => [
                    'Q12345' => 'Test Film 1',
                    'Q12346' => 'Test Film 2',
                ],
            ])
            ->assertOk()
            ->assertJson([
                'success' => true,
            ])
            ->assertJsonPath('queued', ['Q12345', 'Q12346']);

        Queue::assertPushed(ImportFilmJob::class, 2);
        Queue::assertPushed(ImportFilmJob::class, function (ImportFilmJob $job) {
            return $job->uniqueId() === 'Q12345';
        });
        Queue::assertPushed(ImportFilmJob::class, function (ImportFilmJob $job) {
            return $job->uniqueId() === 'Q12346';
        });

        $this->assertSame('running', ImportProgress::forFilm((string) $this->admin->id, 'Q12345')?->status);
        $this->assertSame('queued', ImportProgress::forFilm((string) $this->admin->id, 'Q12345')?->metadata['phase'] ?? null);
        $this->assertSame('running', ImportProgress::forFilm((string) $this->admin->id, 'Q12346')?->status);
    }

    public function test_background_import_does_not_queue_a_film_that_is_already_running(): void
    {
        Queue::fake();

        ImportProgress::create([
            'import_type' => ImportFilmJob::IMPORT_TYPE,
            'plaque_type' => 'Q12345',
            'user_id' => $this->admin->id,
            'status' => 'running',
            'total_items' => 1,
            'metadata' => [
                'film_id' => 'Q12345',
                'phase' => 'importing',
            ],
        ]);

        $this->actingAs($this->admin)
            ->postJson(route('admin.import.film.import-background'), [
                'film_id' => 'Q12345',
                'title' => 'Test Film',
            ])
            ->assertOk()
            ->assertJsonPath('queued', [])
            ->assertJsonPath('already_running', ['Q12345']);

        Queue::assertNothingPushed();
    }

    public function test_status_endpoint_returns_queued_film_imports(): void
    {
        ImportProgress::create([
            'import_type' => ImportFilmJob::IMPORT_TYPE,
            'plaque_type' => 'Q12345',
            'user_id' => $this->admin->id,
            'status' => 'running',
            'total_items' => 1,
            'metadata' => [
                'film_id' => 'Q12345',
                'title' => 'Test Film',
                'phase' => 'queued',
            ],
        ]);

        $this->actingAs($this->admin)
            ->getJson(route('admin.import.film.status'))
            ->assertOk()
            ->assertJsonPath('is_importing', true)
            ->assertJsonPath('imports.0.film_id', 'Q12345')
            ->assertJsonPath('imports.0.title', 'Test Film')
            ->assertJsonPath('imports.0.phase', 'queued');
    }

    public function test_queued_job_imports_the_film_and_people(): void
    {
        $this->fakeWikidata();

        $job = new ImportFilmJob((string) $this->admin->id, 'Q12345', 'Test Film');
        $job->handle(app(\App\Services\FilmImportService::class));

        $film = Span::where('type_id', 'thing')
            ->whereJsonContains('metadata->wikidata_id', 'Q12345')
            ->first();

        $this->assertNotNull($film);
        $this->assertSame('Test Film', $film->name);
        $this->assertSame('completed', ImportProgress::forFilm((string) $this->admin->id, 'Q12345')?->status);
        $this->assertTrue(
            Span::where('type_id', 'person')->whereJsonContains('metadata->wikidata_id', 'Q67890')->exists()
        );
        $this->assertTrue(
            Span::where('type_id', 'person')->whereJsonContains('metadata->wikidata_id', 'Q11111')->exists()
        );
    }

    public function test_non_admin_cannot_queue_a_film_import(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $this->actingAs($user)
            ->postJson(route('admin.import.film.import-background'), [
                'film_id' => 'Q12345',
            ])
            ->assertForbidden();
    }

    private function fakeWikidata(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'en.wikipedia.org')) {
                return Http::response([
                    'query' => [
                        'pages' => [
                            [
                                'extract' => 'Test Film is a test film description.',
                            ],
                        ],
                    ],
                ], 200);
            }

            $ids = $request['ids'] ?? $request->data()['ids'] ?? null;
            if (is_array($ids)) {
                $ids = $ids[0] ?? null;
            }

            return match ($ids) {
                'Q12345' => Http::response($this->filmEntityResponse(), 200),
                'Q67890' => Http::response($this->directorEntityResponse(), 200),
                'Q11111' => Http::response($this->actorEntityResponse(), 200),
                default => Http::response(['entities' => []], 200),
            };
        });
    }

    private function filmEntityResponse(): array
    {
        return [
            'entities' => [
                'Q12345' => [
                    'id' => 'Q12345',
                    'labels' => ['en' => ['value' => 'Test Film']],
                    'descriptions' => ['en' => ['value' => 'A test film']],
                    'claims' => [
                        'P31' => [
                            [
                                'mainsnak' => [
                                    'datavalue' => [
                                        'value' => ['id' => 'Q11424'],
                                    ],
                                ],
                            ],
                        ],
                        'P577' => [
                            [
                                'mainsnak' => [
                                    'datavalue' => [
                                        'value' => [
                                            'time' => '+2020-01-15T00:00:00Z',
                                            'precision' => 11,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'P57' => [
                            [
                                'mainsnak' => [
                                    'datavalue' => [
                                        'value' => ['id' => 'Q67890'],
                                    ],
                                ],
                            ],
                        ],
                        'P161' => [
                            [
                                'mainsnak' => [
                                    'datavalue' => [
                                        'value' => ['id' => 'Q11111'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'sitelinks' => [
                        'enwiki' => [
                            'site' => 'enwiki',
                            'title' => 'Test Film',
                            'url' => 'https://en.wikipedia.org/wiki/Test_Film',
                        ],
                    ],
                ],
            ],
        ];
    }

    private function directorEntityResponse(): array
    {
        return [
            'entities' => [
                'Q67890' => [
                    'id' => 'Q67890',
                    'labels' => ['en' => ['value' => 'Test Director']],
                    'descriptions' => ['en' => ['value' => 'A test director']],
                    'claims' => [
                        'P569' => [
                            [
                                'mainsnak' => [
                                    'datavalue' => [
                                        'value' => [
                                            'time' => '+1980-05-10T00:00:00Z',
                                            'precision' => 11,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function actorEntityResponse(): array
    {
        return [
            'entities' => [
                'Q11111' => [
                    'id' => 'Q11111',
                    'labels' => ['en' => ['value' => 'Test Actor']],
                    'descriptions' => ['en' => ['value' => 'A test actor']],
                    'claims' => [
                        'P569' => [
                            [
                                'mainsnak' => [
                                    'datavalue' => [
                                        'value' => [
                                            'time' => '+1990-03-20T00:00:00Z',
                                            'precision' => 11,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}

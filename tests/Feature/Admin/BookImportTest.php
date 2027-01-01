<?php

namespace Tests\Feature\Admin;

use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BookImportTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
        SpanType::firstOrCreate(['type_id' => 'thing'], ['name' => 'Thing', 'description' => 'A thing']);
        Cache::flush();
    }

    public function test_sidebar_books_expose_cleaned_search_terms(): void
    {
        $this->book('1984', 'book-1984', [
            'subtype' => 'book',
            'original_title' => '1984 by George Orwell',
        ]);
        $this->book('A Tale of Two Cities', 'tale-of-two-cities', [
            'subtype' => 'book',
            'wikidata_id' => 'Q308918',
            'original_title' => 'A Tale of Two Cities by Charles Dickens',
        ]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.import.book.index'));

        $response->assertOk();
        $response->assertSee('data-search-title="1984"', false);
        $response->assertSee('data-search-author="George Orwell"', false);
        $response->assertSee('data-book-id="Q308918"', false);
        $response->assertSee('No Wikidata ID - will search by title');
    }

    public function test_title_search_returns_a_clear_match_when_author_narrows_to_one_book(): void
    {
        Http::fake(function ($request) {
            $url = $request->url();

            if (str_contains($url, 'wbsearchentities')) {
                return Http::response([
                    'search' => [
                        ['id' => 'Q208460', 'label' => 'Nineteen Eighty-Four', 'description' => '1949 dystopian novel by George Orwell'],
                        ['id' => 'Q243723', 'label' => '1984', 'description' => '1984 studio album'],
                    ],
                ], 200);
            }

            if (str_contains($url, 'wbgetentities')) {
                $id = $request['ids'] ?? '';

                return Http::response([
                    'entities' => [
                        $id => $this->wikidataBookEntity($id, $id === 'Q208460' ? 'Nineteen Eighty-Four' : '1984'),
                    ],
                ], 200);
            }

            return Http::response(['error' => 'unexpected '.$url], 500);
        });

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.import.book.search'), [
                'query' => '1984',
                'author' => 'George Orwell',
            ]);

        $response->assertOk();
        $response->assertJson([
            'success' => true,
            'clear_match' => 'Q208460',
        ]);
        $this->assertCount(1, $response->json('books'));
        $this->assertSame('Q208460', $response->json('books.0.entity_id'));
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function book(string $name, string $slug, array $metadata): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'slug' => $slug,
            'owner_id' => $this->admin->id,
            'updater_id' => $this->admin->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => $metadata,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function wikidataBookEntity(string $id, string $label): array
    {
        return [
            'id' => $id,
            'labels' => [
                'en' => ['language' => 'en', 'value' => $label],
            ],
            'claims' => [
                'P31' => [
                    [
                        'mainsnak' => [
                            'datavalue' => [
                                'value' => ['id' => 'Q7725634'],
                            ],
                        ],
                    ],
                ],
                'P50' => [
                    [
                        'mainsnak' => [
                            'datavalue' => [
                                'value' => ['id' => 'Q3335'],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}

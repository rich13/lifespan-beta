<?php

namespace Tests\Unit\Support;

use App\Models\Span;
use App\Support\BookImportLookup;
use Tests\TestCase;

class BookImportLookupTest extends TestCase
{
    private BookImportLookup $lookup;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookup = new BookImportLookup();
    }

    public function test_it_reads_title_and_author_from_original_title(): void
    {
        $book = new Span([
            'name' => '1984',
            'metadata' => [
                'subtype' => 'book',
                'original_title' => '1984 by George Orwell',
            ],
        ]);

        $this->assertSame([
            'title' => '1984',
            'author' => 'George Orwell',
        ], $this->lookup->searchTerms($book));
    }

    public function test_it_splits_an_en_dash_author_suffix(): void
    {
        $book = new Span([
            'name' => 'Remembrance of things Past – Marcel Proust',
            'metadata' => [
                'subtype' => 'book',
                'original_title' => 'Remembrance of things Past – Marcel Proust',
            ],
        ]);

        $this->assertSame([
            'title' => 'Remembrance of things Past',
            'author' => 'Marcel Proust',
        ], $this->lookup->searchTerms($book));
    }

    public function test_it_keeps_an_en_dash_subtitle(): void
    {
        $book = new Span([
            'name' => 'Auntie Mame – An Irreverent Escapade',
            'metadata' => [
                'subtype' => 'book',
                'original_title' => 'Auntie Mame – An Irreverent Escapade',
            ],
        ]);

        $this->assertSame([
            'title' => 'Auntie Mame – An Irreverent Escapade',
            'author' => null,
        ], $this->lookup->searchTerms($book));
    }

    public function test_it_filters_search_results_by_author_and_picks_a_clear_match(): void
    {
        $books = [
            [
                'id' => 'Q1',
                'entity_id' => 'Q1',
                'title' => 'To Kill a Mockingbird',
                'description' => 'novel by Harper Lee',
            ],
            [
                'id' => 'Q2',
                'entity_id' => 'Q2',
                'title' => 'To Kill a Mockingbird',
                'description' => 'Broadway adaptation based on the original novel by Harper Lee',
            ],
        ];

        $filtered = $this->lookup->filterByAuthor($books, 'Harper Lee');
        $this->assertCount(2, $filtered);
        $this->assertNull($this->lookup->clearMatchId($filtered));

        $novelOnly = $this->lookup->filterByAuthor([
            $books[0],
            [
                'id' => 'Q3',
                'entity_id' => 'Q3',
                'title' => 'To Kill a Mockingbird',
                'description' => '1962 film by Robert Mulligan',
            ],
        ], 'Harper Lee');

        $this->assertCount(1, $novelOnly);
        $this->assertSame('Q1', $this->lookup->clearMatchId($novelOnly));
    }
}

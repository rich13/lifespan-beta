<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Span;
use App\Services\DesertIslandDiscsImportService;

/**
 * Builds Wikidata search terms for the book import sidebar, and picks a
 * single clear match when a title search can be narrowed by author.
 */
final class BookImportLookup
{
    public function __construct(
        private readonly DesertIslandDiscsImportService $desertIslandDiscsImportService = new DesertIslandDiscsImportService(),
    ) {
    }

    /**
     * @return array{title: string, author: ?string}
     */
    public function searchTerms(Span $book): array
    {
        $source = trim((string) (($book->metadata['original_title'] ?? null) ?: $book->name));
        if ($source === '') {
            $source = trim((string) $book->name);
        }

        $parsed = $this->desertIslandDiscsImportService->parseBookTitleAndAuthor($source);
        $title = trim((string) ($parsed['title'] ?? ''));
        $author = $this->nullableTrim($parsed['author'] ?? null);

        if ($author === null) {
            $dashParsed = $this->parseAuthorAfterDash($title !== '' ? $title : $source);
            if ($dashParsed !== null) {
                $title = $dashParsed['title'];
                $author = $dashParsed['author'];
            }
        }

        if ($title === '') {
            $title = trim((string) $book->name);
        }

        return [
            'title' => $title,
            'author' => $author,
        ];
    }

    /**
     * Prefer author matches when that leaves at least one book.
     *
     * @param  list<array<string, mixed>>  $books
     * @return list<array<string, mixed>>
     */
    public function filterByAuthor(array $books, ?string $author): array
    {
        $author = $this->nullableTrim($author);
        if ($author === null || $books === []) {
            return $books;
        }

        $matched = array_values(array_filter(
            $books,
            fn (array $book): bool => $this->bookMatchesAuthor($book, $author)
        ));

        return $matched !== [] ? $matched : $books;
    }

    /**
     * @param  list<array<string, mixed>>  $books
     */
    public function clearMatchId(array $books): ?string
    {
        if (count($books) !== 1) {
            return null;
        }

        $book = $books[0];
        $entityId = $book['entity_id'] ?? $book['id'] ?? null;

        return is_string($entityId) && $entityId !== '' ? $entityId : null;
    }

    /**
     * @return array{title: string, author: string}|null
     */
    private function parseAuthorAfterDash(string $value): ?array
    {
        if (! preg_match('/^(.*?)\s+[–—]\s+(.+)$/u', $value, $matches)) {
            return null;
        }

        $title = trim($matches[1]);
        $author = trim($matches[2]);

        if ($title === '' || ! $this->looksLikeAuthor($author)) {
            return null;
        }

        return [
            'title' => $title,
            'author' => $author,
        ];
    }

    private function looksLikeAuthor(string $value): bool
    {
        if (preg_match('/^(a|an|the)\s+/i', $value)) {
            return false;
        }

        $words = preg_split('/\s+/', $value) ?: [];

        return $words !== [] && count($words) <= 6;
    }

    /**
     * @param  array<string, mixed>  $book
     */
    private function bookMatchesAuthor(array $book, string $author): bool
    {
        $haystack = $this->normalise(($book['title'] ?? '').' '.($book['description'] ?? ''));
        $needle = $this->normalise($author);

        return $needle !== '' && str_contains($haystack, $needle);
    }

    private function normalise(string $value): string
    {
        $value = mb_strtolower($value);
        $value = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $value) ?? $value;
        $value = preg_replace('/\s+/', ' ', $value) ?? $value;

        return trim($value);
    }

    private function nullableTrim(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }
}

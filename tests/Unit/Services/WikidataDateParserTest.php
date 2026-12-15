<?php

namespace Tests\Unit\Services;

use App\Services\WikidataBookService;
use App\Services\WikidataFilmService;
use App\Services\WikimediaService;
use Tests\TestCase;

class WikidataDateParserTest extends TestCase
{
    public function test_year_precision_drops_the_placeholder_january_first(): void
    {
        $parsed = (new WikimediaService())->parseWikidataDate([
            'time' => '+1879-01-01T00:00:00Z',
            'precision' => 9,
        ]);

        $this->assertSame(1879, $parsed['year']);
        $this->assertNull($parsed['month']);
        $this->assertNull($parsed['day']);
        $this->assertSame('year', $parsed['precision']);
    }

    public function test_month_precision_keeps_the_month_only(): void
    {
        $parsed = (new WikimediaService())->parseWikidataDate([
            'time' => '+1879-03-01T00:00:00Z',
            'precision' => 10,
        ]);

        $this->assertSame(1879, $parsed['year']);
        $this->assertSame(3, $parsed['month']);
        $this->assertNull($parsed['day']);
        $this->assertSame('month', $parsed['precision']);
    }

    public function test_day_precision_keeps_the_full_date(): void
    {
        $parsed = (new WikimediaService())->parseWikidataDate([
            'time' => '+1879-03-14T00:00:00Z',
            'precision' => 11,
        ]);

        $this->assertSame(1879, $parsed['year']);
        $this->assertSame(3, $parsed['month']);
        $this->assertSame(14, $parsed['day']);
        $this->assertSame('day', $parsed['precision']);
    }

    public function test_film_and_book_parsers_use_the_same_precision_rules(): void
    {
        $yearOnly = [
            'time' => '+1972-01-01T00:00:00Z',
            'precision' => 9,
        ];

        $film = $this->parseWith(new WikidataFilmService(), $yearOnly);
        $book = $this->parseWith(new WikidataBookService(), $yearOnly);

        $this->assertSame(['year' => 1972, 'month' => null, 'day' => null], $film);
        $this->assertSame($film, $book);
    }

    /**
     * @param  array{time: string, precision: int}  $dateValue
     * @return array{year: int, month: int|null, day: int|null}
     */
    private function parseWith(object $service, array $dateValue): array
    {
        $method = new \ReflectionMethod($service, 'parseWikidataDate');
        $method->setAccessible(true);

        return $method->invoke($service, $dateValue);
    }
}

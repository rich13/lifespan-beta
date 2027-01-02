<?php

namespace Tests\Unit\Services;

use App\Services\WikimediaCommonsApiService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class WikimediaCommonsApiServiceSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    /**
     * @param  array<int, array<string, mixed>>  $pages
     * @return array<string, mixed>
     */
    private function commonsSearchResponse(array $pages, int $totalHits): array
    {
        $keyedPages = [];
        foreach ($pages as $page) {
            $keyedPages[(string) $page['pageid']] = $page;
        }

        return [
            'query' => [
                'searchinfo' => ['totalhits' => $totalHits],
                'pages' => $keyedPages,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function commonsImagePage(int $pageId, string $title, int $index, string $thumbUrl, ?string $takenDate = null): array
    {
        $page = [
            'pageid' => $pageId,
            'title' => $title,
            'index' => $index,
            'imageinfo' => [
                [
                    'thumburl' => $thumbUrl,
                    'url' => 'https://upload.wikimedia.org/wikipedia/commons/example.jpg',
                    'mime' => 'image/jpeg',
                    'timestamp' => '2026-05-05T21:41:02Z',
                ],
            ],
        ];

        if ($takenDate !== null) {
            $page['imageinfo'][0]['extmetadata'] = [
                'DateTimeOriginal' => ['value' => $takenDate],
            ];
            $page['revisions'] = [
                ['*' => "|Date={$takenDate}\n"],
            ];
        }

        return $page;
    }

    public function test_a_successful_search_returns_thumbnails_and_is_cached(): void
    {
        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::response(
                $this->commonsSearchResponse([
                    $this->commonsImagePage(
                        100114271,
                        'File:Donald Trump Jr. crop.jpg',
                        2,
                        'https://thumb.wikimedia.org/donald-trump-jr-crop.jpg'
                    ),
                    $this->commonsImagePage(
                        91693632,
                        'File:Donald Trump, Jr. crop.jpg',
                        1,
                        'https://thumb.wikimedia.org/donald-trump-jr.jpg'
                    ),
                ], 2),
                200
            ),
        ]);

        $service = app(WikimediaCommonsApiService::class);

        $first = $service->searchImages('Donald Trump Jr.', 1, 48);
        $second = $service->searchImages('Donald Trump Jr.', 1, 48);

        $this->assertSame(2, $first['meta']['total']);
        $this->assertSame('File:Donald Trump, Jr. crop.jpg', $first['data'][0]['title']);
        $this->assertSame('https://thumb.wikimedia.org/donald-trump-jr.jpg', $first['data'][0]['thumbnail_url']);
        $this->assertSame('File:Donald Trump Jr. crop.jpg', $first['data'][1]['title']);
        $this->assertSame($first, $second);
        Http::assertSentCount(2);
        Http::assertSent(function ($request) {
            return ($request['generator'] ?? null) === 'search'
                && (int) ($request['gsrlimit'] ?? 0) === 48
                && (int) ($request['gsroffset'] ?? -1) === 0;
        });
        $this->assertTrue(Cache::has('wikimedia_search_v5_Donald Trump Jr._0_48'));
    }

    public function test_a_genuine_empty_search_is_cached(): void
    {
        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::response(
                $this->commonsSearchResponse([], 0),
                200
            ),
        ]);

        $service = app(WikimediaCommonsApiService::class);

        $first = $service->searchImages('no such commons file xyz', 1, 48);
        $second = $service->searchImages('no such commons file xyz', 1, 48);

        $this->assertSame([], $first['data']);
        $this->assertSame(0, $first['meta']['total']);
        $this->assertSame($first, $second);
        Http::assertSentCount(1);
    }

    public function test_a_too_busy_error_is_not_treated_as_an_empty_search_or_cached(): void
    {
        $tooBusy = [
            'error' => [
                'code' => 'cirrussearch-too-busy-error',
                'info' => 'Search is currently too busy. Please try again later.',
            ],
        ];

        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::sequence()
                ->push($tooBusy, 200)
                ->push($tooBusy, 200)
                ->push($tooBusy, 200)
                ->push(
                    $this->commonsSearchResponse([
                        $this->commonsImagePage(
                            100114271,
                            'File:Donald Trump Jr. crop.jpg',
                            1,
                            'https://thumb.wikimedia.org/donald-trump-jr-crop.jpg'
                        ),
                    ], 1),
                    200
                )
                ->push(
                    $this->commonsSearchResponse([
                        $this->commonsImagePage(
                            100114271,
                            'File:Donald Trump Jr. crop.jpg',
                            1,
                            'https://thumb.wikimedia.org/donald-trump-jr-crop.jpg'
                        ),
                    ], 1),
                    200
                ),
        ]);

        $service = app(WikimediaCommonsApiService::class);

        try {
            $service->searchImages('Donald Trump Jr.', 1, 48);
            $this->fail('Expected the too-busy Commons error to fail the search.');
        } catch (RuntimeException $e) {
            $this->assertSame('Search is currently too busy. Please try again later.', $e->getMessage());
        }

        $this->assertFalse(Cache::has('wikimedia_search_v5_Donald Trump Jr._0_48'));

        $retry = $service->searchImages('Donald Trump Jr.', 1, 48);

        $this->assertSame(1, $retry['meta']['total']);
        $this->assertSame('File:Donald Trump Jr. crop.jpg', $retry['data'][0]['title']);
        $this->assertSame('https://thumb.wikimedia.org/donald-trump-jr-crop.jpg', $retry['data'][0]['thumbnail_url']);
        Http::assertSentCount(5);
    }

    public function test_an_http_failure_is_not_cached(): void
    {
        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::sequence()
                ->push('unavailable', 503)
                ->push(
                    $this->commonsSearchResponse([
                        $this->commonsImagePage(
                            1,
                            'File:Example.jpg',
                            1,
                            'https://thumb.wikimedia.org/example.jpg'
                        ),
                    ], 1),
                    200
                )
                ->push(
                    $this->commonsSearchResponse([
                        $this->commonsImagePage(
                            1,
                            'File:Example.jpg',
                            1,
                            'https://thumb.wikimedia.org/example.jpg'
                        ),
                    ], 1),
                    200
                ),
        ]);

        $service = app(WikimediaCommonsApiService::class);

        try {
            $service->searchImages('Example', 1, 48);
            $this->fail('Expected the HTTP failure to fail the search.');
        } catch (RuntimeException $e) {
            $this->assertSame('Wikimedia Commons search failed with HTTP 503', $e->getMessage());
        }

        $this->assertFalse(Cache::has('wikimedia_search_v5_Example_0_48'));

        $retry = $service->searchImages('Example', 1, 48);

        $this->assertSame('File:Example.jpg', $retry['data'][0]['title']);
        Http::assertSentCount(3);
    }

    public function test_non_image_files_are_omitted_from_search_results(): void
    {
        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::response(
                $this->commonsSearchResponse([
                    $this->commonsImagePage(
                        1,
                        'File:Example.jpg',
                        1,
                        'https://thumb.wikimedia.org/example.jpg'
                    ),
                    [
                        'pageid' => 2,
                        'title' => 'File:Notes.pdf',
                        'index' => 2,
                        'imageinfo' => [
                            [
                                'thumburl' => 'https://thumb.wikimedia.org/notes.pdf.jpg',
                                'url' => 'https://upload.wikimedia.org/wikipedia/commons/notes.pdf',
                                'mime' => 'application/pdf',
                                'timestamp' => '2026-01-01T00:00:00Z',
                            ],
                        ],
                    ],
                ], 2),
                200
            ),
        ]);

        $results = app(WikimediaCommonsApiService::class)->searchImages('Example', 1, 48);

        $this->assertCount(1, $results['data']);
        $this->assertSame('File:Example.jpg', $results['data'][0]['title']);
    }

    public function test_dated_images_are_prioritised_and_labelled(): void
    {
        Http::fake([
            'https://commons.wikimedia.org/w/api.php*' => Http::response(
                $this->commonsSearchResponse([
                    $this->commonsImagePage(
                        1,
                        'File:Undated portrait.jpg',
                        1,
                        'https://thumb.wikimedia.org/undated.jpg'
                    ),
                    $this->commonsImagePage(
                        2,
                        'File:Dated portrait.jpg',
                        2,
                        'https://thumb.wikimedia.org/dated.jpg',
                        '2019-07-24'
                    ),
                    $this->commonsImagePage(
                        3,
                        'File:Later dated portrait.jpg',
                        3,
                        'https://thumb.wikimedia.org/later.jpg',
                        '2020-09-22'
                    ),
                ], 3),
                200
            ),
        ]);

        $results = app(WikimediaCommonsApiService::class)->searchImages('Example', 1, 48);

        $this->assertSame('File:Dated portrait.jpg', $results['data'][0]['title']);
        $this->assertSame('24 July 2019', $results['data'][0]['date_label']);
        $this->assertSame('File:Later dated portrait.jpg', $results['data'][1]['title']);
        $this->assertSame('22 September 2020', $results['data'][1]['date_label']);
        $this->assertSame('File:Undated portrait.jpg', $results['data'][2]['title']);
        $this->assertNull($results['data'][2]['date_label']);
    }

    public function test_each_results_page_is_fetched_with_one_search_request(): void
    {
        $firstPage = [];
        for ($i = 1; $i <= 48; $i++) {
            $firstPage[] = $this->commonsImagePage(
                $i,
                'File:Example '.$i.'.jpg',
                $i,
                'https://thumb.wikimedia.org/example-'.$i.'.jpg',
                '2019-07-24'
            );
        }

        $secondPage = [];
        for ($i = 49; $i <= 51; $i++) {
            $secondPage[] = $this->commonsImagePage(
                $i,
                'File:Example '.$i.'.jpg',
                $i - 48,
                'https://thumb.wikimedia.org/example-'.$i.'.jpg',
                '2019-07-24'
            );
        }

        Http::fake(function ($request) use ($firstPage, $secondPage) {
            $offset = (int) ($request['gsroffset'] ?? 0);

            return Http::response(
                $this->commonsSearchResponse($offset === 0 ? $firstPage : $secondPage, 51),
                200
            );
        });

        $service = app(WikimediaCommonsApiService::class);
        $first = $service->searchImages('Example', 1, 48);
        $cachedFirst = $service->searchImages('Example', 1, 48);
        $second = $service->searchImages('Example', 2, 48);

        $this->assertCount(48, $first['data']);
        $this->assertSame('File:Example 1.jpg', $first['data'][0]['title']);
        $this->assertSame($first, $cachedFirst);
        $this->assertCount(3, $second['data']);
        $this->assertSame('File:Example 49.jpg', $second['data'][0]['title']);
        Http::assertSentCount(2);
        Http::assertSent(function ($request) {
            return ($request['generator'] ?? null) === 'search'
                && (int) ($request['gsroffset'] ?? -1) === 48
                && (int) ($request['gsrlimit'] ?? 0) === 48;
        });
        $this->assertTrue(Cache::has('wikimedia_search_v5_Example_0_48'));
        $this->assertTrue(Cache::has('wikimedia_search_v5_Example_48_48'));
    }
}

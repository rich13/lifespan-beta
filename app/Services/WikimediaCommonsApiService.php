<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;

class WikimediaCommonsApiService
{
    protected string $baseUrl = 'https://commons.wikimedia.org/w/api.php';
    protected array $headers;
    protected int $searchChunkSize = 48;
    protected int $searchWindowPages = 4;

    public function __construct(
        protected WikimediaPhotoDateParser $photoDateParser
    ) {
        $this->headers = [
            'Accept' => 'application/json',
            'User-Agent' => config('app.user_agent')
        ];
    }

    /**
     * Search for images in Wikimedia Commons
     */
    public function searchImages(string $query, int $page = 1, int $perPage = 48): array
    {
        $perPage = max($perPage, 1);
        $page = max($page, 1);
        $windowSize = $perPage * $this->searchWindowPages;
        $windowOffset = intdiv(($page - 1) * $perPage, $windowSize) * $windowSize;

        // v4 stores taken dates and a reordered relevance window.
        $cacheKey = "wikimedia_search_v4_{$query}_{$windowOffset}_{$windowSize}";

        $window = Cache::remember($cacheKey, 3600, function () use ($query, $windowOffset, $windowSize) {
            return $this->fetchPrioritisedSearchWindow($query, $windowOffset, $windowSize);
        });

        $indexInWindow = (($page - 1) * $perPage) - $windowOffset;
        $totalHits = (int) ($window['meta']['total'] ?? 0);

        return [
            'data' => array_slice($window['data'] ?? [], $indexInWindow, $perPage),
            'meta' => [
                'total' => $totalHits,
                'current_page' => $page,
                'per_page' => $perPage,
                'last_page' => (int) ceil($totalHits / $perPage),
            ],
        ];
    }

    /**
     * Fetch a relevance window, resolve taken dates, and put dated images first.
     *
     * @return array{data: list<array<string, mixed>>, meta: array{total: int}}
     */
    protected function fetchPrioritisedSearchWindow(string $query, int $windowOffset, int $windowSize): array
    {
        $results = [];
        $totalHits = 0;
        $fetched = 0;

        while ($fetched < $windowSize) {
            $limit = min($this->searchChunkSize, $windowSize - $fetched);
            $chunk = $this->fetchSearchChunk($query, $windowOffset + $fetched, $limit);
            $totalHits = $chunk['total'];
            $results = array_merge($results, $chunk['data']);
            $fetched += $limit;

            if ($chunk['received'] < $limit) {
                break;
            }
        }

        return [
            'data' => $this->prioritiseDatedResults($this->attachMissingTakenDates($results)),
            'meta' => [
                'total' => $totalHits,
            ],
        ];
    }

    /**
     * @return array{data: list<array<string, mixed>>, total: int, received: int}
     */
    protected function fetchSearchChunk(string $query, int $offset, int $limit): array
    {
        $attempt = 0;
        $data = null;

        while ($attempt < 3) {
            $attempt++;

            try {
                $response = $this->commonsGet([
                    'action' => 'query',
                    'generator' => 'search',
                    'gsrsearch' => $query,
                    'gsrnamespace' => 6, // File namespace
                    'gsroffset' => $offset,
                    'gsrlimit' => $limit,
                    'gsrinfo' => 'totalhits',
                    'prop' => 'imageinfo',
                    'iiprop' => 'url|mime|size|timestamp|extmetadata',
                    'iiextmetadatafilter' => 'DateTimeOriginal|DateTime',
                    'iiurlwidth' => 320,
                    'format' => 'json'
                ]);
            } catch (\Exception $e) {
                Log::error('Wikimedia Commons API search exception', [
                    'query' => $query,
                    'error' => $e->getMessage()
                ]);

                throw new \RuntimeException('Wikimedia Commons search failed: '.$e->getMessage(), 0, $e);
            }

            if (! $response->successful()) {
                Log::error('Wikimedia Commons API search failed', [
                    'query' => $query,
                    'status' => $response->status(),
                    'response' => $response->body()
                ]);

                throw new \RuntimeException('Wikimedia Commons search failed with HTTP '.$response->status());
            }

            $data = $response->json();
            $tooBusy = is_array($data) && (($data['error']['code'] ?? '') === 'cirrussearch-too-busy-error');

            if ($tooBusy && $attempt < 3) {
                if (! app()->runningUnitTests()) {
                    usleep(500000);
                }
                continue;
            }

            break;
        }

        // Commons often returns API errors, including "search too busy", with HTTP 200.
        if (! is_array($data) || isset($data['error']) || ! isset($data['query']) || ! is_array($data['query'])) {
            $message = is_array($data)
                ? (string) ($data['error']['info'] ?? $data['error']['code'] ?? 'Wikimedia Commons search returned an invalid response')
                : 'Wikimedia Commons search returned an invalid response';

            Log::error('Wikimedia Commons API search returned an error payload', [
                'query' => $query,
                'error' => $message,
                'response' => is_array($data) ? json_encode($data) : null
            ]);

            throw new \RuntimeException($message);
        }

        $pages = $data['query']['pages'] ?? [];
        if (! is_array($pages)) {
            $pages = [];
        }

        uasort($pages, function ($left, $right) {
            return ((int) ($left['index'] ?? 0)) <=> ((int) ($right['index'] ?? 0));
        });

        $results = [];
        foreach ($pages as $pageData) {
            $mapped = $this->mapSearchPage($pageData);
            if ($mapped !== null) {
                $results[] = $mapped;
            }
        }

        return [
            'data' => $results,
            'total' => (int) ($data['query']['searchinfo']['totalhits'] ?? 0),
            'received' => count($pages),
        ];
    }

    /**
     * @param  array<string, mixed>  $pageData
     * @return array<string, mixed>|null
     */
    protected function mapSearchPage(array $pageData): ?array
    {
        $imageInfo = $pageData['imageinfo'][0] ?? null;
        if (! is_array($imageInfo)) {
            return null;
        }

        $mime = (string) ($imageInfo['mime'] ?? '');
        if ($mime !== '' && ! str_starts_with($mime, 'image/')) {
            return null;
        }

        $thumbnailUrl = $imageInfo['thumburl'] ?? $imageInfo['url'] ?? null;
        if (! is_string($thumbnailUrl) || $thumbnailUrl === '') {
            return null;
        }

        return array_merge([
            'id' => $pageData['pageid'],
            'title' => $pageData['title'] ?? '',
            'thumbnail_url' => $thumbnailUrl,
            'mime' => $mime,
            'timestamp' => $imageInfo['timestamp'] ?? ($pageData['timestamp'] ?? null),
        ], $this->takenDateFromPage($pageData));
    }

    /**
     * Commons search stays thumbnail-sized. Taken dates come from a file lookup
     * when the search payload did not already include them.
     *
     * @param  list<array<string, mixed>>  $results
     * @return list<array<string, mixed>>
     */
    protected function attachMissingTakenDates(array $results): array
    {
        $missingIds = [];
        foreach ($results as $result) {
            if (empty($result['date_year']) && ! empty($result['id'])) {
                $missingIds[] = (string) $result['id'];
            }
        }

        if ($missingIds === []) {
            return $results;
        }

        $datesById = [];
        foreach (array_chunk($missingIds, 20) as $chunk) {
            $response = $this->commonsGet([
                'action' => 'query',
                'pageids' => implode('|', $chunk),
                'prop' => 'imageinfo|revisions|categories',
                'iiprop' => 'timestamp|extmetadata',
                'iiextmetadatafilter' => 'DateTimeOriginal|DateTime',
                'rvprop' => 'content',
                'cllimit' => 50,
                'format' => 'json',
            ]);

            if (! $response->successful()) {
                throw new \RuntimeException('Wikimedia Commons date lookup failed with HTTP '.$response->status());
            }

            $data = $response->json();
            if (! is_array($data) || isset($data['error'])) {
                $message = is_array($data)
                    ? (string) ($data['error']['info'] ?? $data['error']['code'] ?? 'Wikimedia Commons date lookup returned an invalid response')
                    : 'Wikimedia Commons date lookup returned an invalid response';

                throw new \RuntimeException($message);
            }

            foreach ($data['query']['pages'] ?? [] as $page) {
                if (! is_array($page) || empty($page['pageid'])) {
                    continue;
                }

                $datesById[(string) $page['pageid']] = $this->takenDateFromPage($page);
            }
        }

        foreach ($results as $index => $result) {
            $dates = $datesById[(string) ($result['id'] ?? '')] ?? null;
            if (! is_array($dates) || empty($dates['date_year'])) {
                continue;
            }

            $results[$index] = array_merge($result, $dates);
        }

        return $results;
    }

    /**
     * @param  array<string, mixed>  $pageData
     * @return array{date_year: int|null, date_month: int|null, date_day: int|null, date_label: string|null}
     */
    protected function takenDateFromPage(array $pageData): array
    {
        $imageInfo = $pageData['imageinfo'][0] ?? [];
        if (! is_array($imageInfo)) {
            $imageInfo = [];
        }

        $content = (string) (
            $pageData['revisions'][0]['slots']['main']['*']
            ?? $pageData['revisions'][0]['*']
            ?? ''
        );
        $metadata = $this->extractMetadata($content);
        $extDate = $imageInfo['extmetadata']['DateTimeOriginal']['value'] ?? '';
        if (($metadata['date'] ?? '') === '' && is_string($extDate) && $extDate !== '') {
            $metadata['date'] = trim(strip_tags($extDate));
        }

        $categories = $metadata['categories'] ?? [];
        foreach ($pageData['categories'] ?? [] as $category) {
            $title = is_array($category) ? (string) ($category['title'] ?? '') : (string) $category;
            $title = preg_replace('/^Category:/', '', $title) ?? $title;
            if ($title !== '') {
                $categories[] = $title;
            }
        }

        $parsed = $this->photoDateParser->resolveFromSources([
            'date' => (string) ($metadata['date'] ?? ''),
            'title' => (string) ($pageData['title'] ?? ''),
            'description' => (string) ($metadata['description'] ?? ''),
            'uploaded_at' => (string) ($imageInfo['timestamp'] ?? ($pageData['timestamp'] ?? '')),
            'categories' => array_values(array_unique($categories)),
            'taken_on' => (string) ($metadata['taken_on'] ?? ''),
        ]);

        return [
            'date_year' => $parsed['year'],
            'date_month' => $parsed['month'],
            'date_day' => $parsed['day'],
            'date_label' => $this->formatTakenDateLabel($parsed),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $results
     * @return list<array<string, mixed>>
     */
    protected function prioritiseDatedResults(array $results): array
    {
        $dated = [];
        $undated = [];

        foreach ($results as $result) {
            if (! empty($result['date_year'])) {
                $dated[] = $result;
            } else {
                $undated[] = $result;
            }
        }

        return array_merge($dated, $undated);
    }

    /**
     * @param  array{year: int|null, month: int|null, day: int|null}  $parsed
     */
    protected function formatTakenDateLabel(array $parsed): ?string
    {
        if (empty($parsed['year'])) {
            return null;
        }

        if (! empty($parsed['month']) && ! empty($parsed['day'])) {
            return \Carbon\Carbon::createFromDate($parsed['year'], $parsed['month'], $parsed['day'])->format('j F Y');
        }

        if (! empty($parsed['month'])) {
            return \Carbon\Carbon::createFromDate($parsed['year'], $parsed['month'], 1)->format('F Y');
        }

        return (string) $parsed['year'];
    }

    /**
     * Get detailed information about a specific image
     */
    public function getImage(string $imageId): ?array
    {
        $cacheKey = "wikimedia_image_{$imageId}";

        return Cache::remember($cacheKey, 86400, function () use ($imageId) {
            return $this->fetchImage(['pageids' => $imageId], $imageId);
        });
    }

    /**
     * Look up a Commons file from an upload.wikimedia.org or thumb URL.
     */
    public function getImageByUploadUrl(string $url): ?array
    {
        $title = $this->fileTitleFromUploadUrl($url);
        if ($title === null) {
            return null;
        }

        $cacheKey = 'wikimedia_upload_'.md5($title);
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $image = $this->fetchImage(['titles' => $title], $title);
        if (is_array($image)) {
            Cache::put($cacheKey, $image, 86400);
        }

        return $image;
    }

    /**
     * Commons file title for a Wikimedia upload URL, or null when it is not a Commons file.
     */
    public function fileTitleFromUploadUrl(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if (! in_array($host, ['upload.wikimedia.org', 'thumb.wikimedia.org'], true)) {
            return null;
        }

        $path = (string) ($parts['path'] ?? '');
        if (! preg_match('#/wikipedia/commons/(.+)$#', $path, $matches)) {
            return null;
        }

        $segments = explode('/', $matches[1]);
        if (($segments[0] ?? '') === 'thumb') {
            if (count($segments) < 3) {
                return null;
            }
            $filename = $segments[count($segments) - 2];
        } else {
            $filename = (string) end($segments);
        }

        $filename = rawurldecode($filename);
        if ($filename === '' || ! str_contains($filename, '.')) {
            return null;
        }

        return 'File:'.$filename;
    }

    /**
     * @param  array<string, string>  $query
     */
    protected function fetchImage(array $query, string $logId): ?array
    {
        try {
            Log::info('Wikimedia Commons API: Fetching image data', ['image_id' => $logId]);

            $response = $this->commonsGet(array_merge([
                'action' => 'query',
                'prop' => 'imageinfo|extracts',
                'iiprop' => 'url|size|mime|timestamp|user|comment|extmetadata',
                'format' => 'json',
            ], $query));

            Log::info('Wikimedia Commons API: Image info response', [
                'image_id' => $logId,
                'status' => $response->status(),
                'successful' => $response->successful(),
            ]);

            if (! $response->successful()) {
                Log::error('Wikimedia Commons API image fetch failed', [
                    'image_id' => $logId,
                    'status' => $response->status(),
                    'response' => $response->body(),
                ]);

                return null;
            }

            $data = $response->json();
            $pages = $data['query']['pages'] ?? [];
            Log::info('Wikimedia Commons API: Parsed response', [
                'image_id' => $logId,
                'has_query' => isset($data['query']),
                'has_pages' => isset($data['query']['pages']),
                'page_keys' => array_keys($pages),
            ]);

            $page = isset($query['pageids'])
                ? ($pages[$query['pageids']] ?? null)
                : ($pages ? reset($pages) : null);

            if (! is_array($page) || isset($page['missing']) || (int) ($page['pageid'] ?? -1) < 0) {
                Log::warning('Wikimedia Commons API: Page not found', ['image_id' => $logId]);

                return null;
            }

            $imageId = (string) $page['pageid'];

            $contentResponse = $this->commonsGet([
                'action' => 'query',
                'pageids' => $imageId,
                'prop' => 'revisions',
                'rvprop' => 'content',
                'format' => 'json',
            ]);

            Log::info('Wikimedia Commons API: Content response', [
                'image_id' => $imageId,
                'status' => $contentResponse->status(),
                'successful' => $contentResponse->successful(),
            ]);

            $contentData = $contentResponse->json();
            $contentPage = $contentData['query']['pages'][$imageId] ?? null;
            $content = $contentPage['revisions'][0]['*'] ?? '';

            $metadata = $this->extractMetadata($content);
            $imageInfo = $page['imageinfo'][0] ?? null;

            if (! $imageInfo) {
                Log::warning('Wikimedia Commons API: No image info found', ['image_id' => $imageId]);

                return null;
            }

            $extDate = $imageInfo['extmetadata']['DateTimeOriginal']['value'] ?? '';
            if (($metadata['date'] ?? '') === '' && is_string($extDate) && $extDate !== '') {
                $metadata['date'] = trim(strip_tags($extDate));
            }

            Log::info('Wikimedia Commons API: Extracted metadata', [
                'image_id' => $imageId,
                'metadata' => $metadata,
                'content_length' => strlen($content),
                'content_preview' => substr($content, 0, 500),
            ]);

            $result = [
                'id' => $imageId,
                'title' => $page['title'],
                'url' => $imageInfo['url'],
                'description_url' => $imageInfo['descriptionurl'],
                'width' => $imageInfo['width'],
                'height' => $imageInfo['height'],
                'size' => $imageInfo['size'],
                'mime' => $imageInfo['mime'],
                'timestamp' => $imageInfo['timestamp'],
                'uploader' => $imageInfo['user'],
                'comment' => $imageInfo['comment'],
                'metadata' => $metadata,
            ];

            Log::info('Wikimedia Commons API: Successfully processed image', [
                'image_id' => $imageId,
                'title' => $result['title'],
                'url' => $result['url'],
            ]);

            return $result;
        } catch (\Exception $e) {
            Log::error('Wikimedia Commons API image fetch exception', [
                'image_id' => $logId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return null;
        }
    }

    /**
     * Extract metadata from Wikimedia Commons page content
     */
    protected function extractMetadata(string $content): array
    {
        $metadata = [
            'description' => '',
            'source' => '',
            'date' => '',
            'taken_on' => '',
            'author' => '',
            'permission' => '',
            'license' => '',
            'license_url' => '',
            'requires_attribution' => false,
            'categories' => []
        ];

        // Extract description - multiple patterns
        if (preg_match('/Description\s*=\s*(.+?)(?:\n|$)/', $content, $matches)) {
            $metadata['description'] = trim($matches[1]);
        } elseif (preg_match('/\|description\s*=\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $metadata['description'] = trim($matches[1]);
        }

        // Extract source - multiple patterns
        if (preg_match('/Source\s*=\s*(.+?)(?:\n|$)/', $content, $matches)) {
            $metadata['source'] = trim($matches[1]);
        } elseif (preg_match('/\|source\s*=\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $metadata['source'] = trim($matches[1]);
        }

        // Extract date - multiple patterns
        if (preg_match('/Date\s*=\s*(.+?)(?:\n|$)/', $content, $matches)) {
            $metadata['date'] = trim($matches[1]);
        } elseif (preg_match('/\|date\s*=\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $metadata['date'] = trim($matches[1]);
        }

        if (preg_match('/\{\{\s*(?:Taken[\s_]*on|According[\s_]*to[\s_]*Exif[\s_]*data)\s*\|([^}|]+)/i', $content, $matches)) {
            $metadata['taken_on'] = trim($matches[1]);
        }

        // Extract author - multiple patterns
        if (preg_match('/Author\s*=\s*(.+?)(?:\n|$)/', $content, $matches)) {
            $metadata['author'] = trim($matches[1]);
        } elseif (preg_match('/\|author\s*=\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $metadata['author'] = trim($matches[1]);
        } elseif (preg_match('/\|artist\s*=\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $metadata['author'] = trim($matches[1]);
        } elseif (preg_match('/\|photographer\s*=\s*(.+?)(?:\n|$)/i', $content, $matches)) {
            $metadata['author'] = trim($matches[1]);
        }

        // Extract permission
        if (preg_match('/Permission\s*=\s*(.+?)(?:\n|$)/', $content, $matches)) {
            $metadata['permission'] = trim($matches[1]);
        }

        // Extract license - comprehensive patterns
        $licensePatterns = [
            // Creative Commons licenses
            '/\{\{(cc-by[^}]*)\}\}/i',
            '/\{\{(cc-by-sa[^}]*)\}\}/i',
            '/\{\{(cc-by-nd[^}]*)\}\}/i',
            '/\{\{(cc-by-nc[^}]*)\}\}/i',
            '/\{\{(cc-by-nc-sa[^}]*)\}\}/i',
            '/\{\{(cc-by-nc-nd[^}]*)\}\}/i',
            '/\{\{(cc-zero[^}]*)\}\}/i',
            // Public domain
            '/\{\{(public-domain[^}]*)\}\}/i',
            '/\{\{(pd-[^}]*)\}\}/i',
            // Fair use
            '/\{\{(fairuse[^}]*)\}\}/i',
            // Other common licenses
            '/\{\{(gfdl[^}]*)\}\}/i',
            '/\{\{(mit[^}]*)\}\}/i',
            '/\{\{(apache[^}]*)\}\}/i',
            // License parameter in templates
            '/\|license\s*=\s*(.+?)(?:\n|$)/i',
            '/\|permission\s*=\s*(.+?)(?:\n|$)/i'
        ];

        foreach ($licensePatterns as $pattern) {
            if (preg_match($pattern, $content, $matches)) {
                $license = trim($matches[1]);
                // Clean up license text to make it more readable
                $license = $this->cleanLicenseText($license);
                $metadata['license'] = $license;
                
                // Get license URL and attribution requirements
                $licenseInfo = $this->getLicenseInfo($license);
                $metadata['license_url'] = $licenseInfo['url'];
                $metadata['requires_attribution'] = $licenseInfo['requires_attribution'];
                break;
            }
        }

        // Extract categories
        if (preg_match_all('/\[\[Category:(.+?)\]\]/', $content, $matches)) {
            $metadata['categories'] = $matches[1];
        }

        return $metadata;
    }

    /**
     * Clean up license text to make it more readable
     */
    protected function cleanLicenseText(string $license): string
    {
        // Remove template braces
        $license = preg_replace('/^\{\{|\}\}$/', '', $license);
        
        // Replace common license abbreviations with full names
        $licenseMap = [
            'cc-by' => 'Creative Commons Attribution',
            'cc-by-sa' => 'Creative Commons Attribution-ShareAlike',
            'cc-by-nd' => 'Creative Commons Attribution-NoDerivs',
            'cc-by-nc' => 'Creative Commons Attribution-NonCommercial',
            'cc-by-nc-sa' => 'Creative Commons Attribution-NonCommercial-ShareAlike',
            'cc-by-nc-nd' => 'Creative Commons Attribution-NonCommercial-NoDerivs',
            'cc-zero' => 'Creative Commons Zero (Public Domain)',
            'public-domain' => 'Public Domain',
            'pd-' => 'Public Domain',
            'fairuse' => 'Fair Use',
            'gfdl' => 'GNU Free Documentation License',
            'mit' => 'MIT License',
            'apache' => 'Apache License'
        ];

        foreach ($licenseMap as $abbreviation => $fullName) {
            if (stripos($license, $abbreviation) !== false) {
                $license = str_ireplace($abbreviation, $fullName, $license);
            }
        }

        // Clean up any remaining template parameters
        $license = preg_replace('/\|[^|}]+/', '', $license);
        $license = preg_replace('/\s+/', ' ', $license);
        
        return trim($license);
    }

    /**
     * Get license URL and attribution requirements
     */
    protected function getLicenseInfo(string $license): array
    {
        $license = strtolower($license);
        
        $licenseMap = [
            'creative commons attribution' => [
                'url' => 'https://creativecommons.org/licenses/by/4.0/',
                'requires_attribution' => true
            ],
            'creative commons attribution-sharealike' => [
                'url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
                'requires_attribution' => true
            ],
            'creative commons attribution-noderivs' => [
                'url' => 'https://creativecommons.org/licenses/by-nd/4.0/',
                'requires_attribution' => true
            ],
            'creative commons attribution-noncommercial' => [
                'url' => 'https://creativecommons.org/licenses/by-nc/4.0/',
                'requires_attribution' => true
            ],
            'creative commons attribution-noncommercial-sharealike' => [
                'url' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/',
                'requires_attribution' => true
            ],
            'creative commons attribution-noncommercial-noderivs' => [
                'url' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/',
                'requires_attribution' => true
            ],
            'creative commons zero' => [
                'url' => 'https://creativecommons.org/publicdomain/zero/1.0/',
                'requires_attribution' => false
            ],
            'public domain' => [
                'url' => 'https://creativecommons.org/publicdomain/mark/1.0/',
                'requires_attribution' => false
            ],
            'fair use' => [
                'url' => 'https://en.wikipedia.org/wiki/Fair_use',
                'requires_attribution' => true
            ],
            'gnu free documentation license' => [
                'url' => 'https://www.gnu.org/licenses/fdl.html',
                'requires_attribution' => true
            ],
            'mit license' => [
                'url' => 'https://opensource.org/licenses/MIT',
                'requires_attribution' => true
            ],
            'apache license' => [
                'url' => 'https://www.apache.org/licenses/LICENSE-2.0',
                'requires_attribution' => true
            ]
        ];

        // Try to match the license
        foreach ($licenseMap as $pattern => $info) {
            if (strpos($license, $pattern) !== false) {
                return $info;
            }
        }

        // Default for unknown licenses
        return [
            'url' => '',
            'requires_attribution' => true // Assume attribution is required for unknown licenses
        ];
    }

    /**
     * Docker networks here are IPv4-only, while Wikimedia DNS often returns IPv6 first.
     *
     * @param  array<string, mixed>  $query
     */
    protected function commonsGet(array $query): Response
    {
        $attempt = 0;
        $lastException = null;

        while ($attempt < 3) {
            $attempt++;

            try {
                return $this->commonsHttp()->get($this->baseUrl, $query);
            } catch (ConnectionException $e) {
                $lastException = $e;
                Log::warning('Wikimedia Commons API connection failed', [
                    'attempt' => $attempt,
                    'error' => $e->getMessage(),
                ]);

                if ($attempt < 3 && ! app()->runningUnitTests()) {
                    usleep(400000);
                }
            }
        }

        throw $lastException ?? new ConnectionException('Wikimedia Commons connection failed');
    }

    protected function commonsHttp(): PendingRequest
    {
        $request = Http::withHeaders($this->headers);

        if ($this->prefersIpv4()) {
            $request = $request->withOptions([
                'curl' => [
                    \CURLOPT_IPRESOLVE => \CURL_IPRESOLVE_V4,
                ],
            ]);
        }

        return $request;
    }

    protected function prefersIpv4(): bool
    {
        return file_exists('/.dockerenv') || getenv('DOCKER_CONTAINER') === 'true';
    }

    /**
     * Search for images by year (useful for finding images from specific time periods)
     */
    public function searchImagesByYear(string $query, int $year, int $page = 1, int $perPage = 20): array
    {
        $searchQuery = "{$query} {$year}";
        return $this->searchImages($searchQuery, $page, $perPage);
    }

    /**
     * Search for images in a specific category
     */
    public function searchImagesInCategory(string $category, int $page = 1, int $perPage = 20): array
    {
        $searchQuery = "category:{$category}";
        return $this->searchImages($searchQuery, $page, $perPage);
    }

    /**
     * Get image URLs in different sizes
     */
    public function getImageUrls(string $imageId): array
    {
        $image = $this->getImage($imageId);
        
        if (!$image) {
            return [];
        }

        $originalUrl = $image['url'];
        
        // Wikimedia Commons doesn't provide different sizes via API,
        // but we can construct thumbnail URLs
        $filename = basename($originalUrl);
        $path = dirname($originalUrl);
        
        return [
            'original' => $originalUrl,
            'large' => $originalUrl, // Same as original for Wikimedia
            'medium' => $originalUrl, // Same as original for Wikimedia
            'thumbnail' => $originalUrl // Same as original for Wikimedia
        ];
    }

    /**
     * Clear the API cache
     */
    public function clearCache(): void
    {
        Cache::flush();
    }
}

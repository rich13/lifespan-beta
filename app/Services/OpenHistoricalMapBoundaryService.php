<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class OpenHistoricalMapBoundaryService
{
    private const ENDPOINT = 'https://overpass-api.openhistoricalmap.org/api/interpreter';

    /**
     * Dated administrative boundaries whose name matches this place.
     * An OpenHistoricalMap end date is the day the outline ceases, so it is
     * returned unchanged for the caller to treat as exclusive.
     *
     * @return array{boundaries: array<int, array<string, mixed>>, skipped: int}
     */
    public function findForPlace(string $name, ?string $canonicalName = null): array
    {
        $names = array_values(array_unique(array_filter([$name, $canonicalName])));
        if ($names === []) {
            return ['boundaries' => [], 'skipped' => 0];
        }

        $clauses = [];
        foreach ($names as $searchName) {
            $quoted = $this->quote($searchName);
            $clauses[] = 'relation["name"='.$quoted.']["boundary"="administrative"];';
            $clauses[] = 'relation["name:en"='.$quoted.']["boundary"="administrative"];';
        }

        $query = "[out:json][timeout:25];\n(\n".implode("\n", $clauses)."\n);\nout tags;";
        $elements = $this->interpret($query, 30);

        $boundaries = [];
        $skipped = 0;
        foreach ($elements as $element) {
            if (($element['type'] ?? '') !== 'relation' || empty($element['id'])) {
                continue;
            }

            $tags = $element['tags'] ?? [];
            $start = $tags['start_date'] ?? null;
            $end = $tags['end_date'] ?? null;
            if (!$this->isFullDate($start) || ($end !== null && !$this->isFullDate($end))) {
                $skipped++;
                continue;
            }

            $boundaries[(int) $element['id']] = [
                'relation_id' => (int) $element['id'],
                'name' => $tags['name'] ?? $name,
                'start_date' => $start,
                'end_date' => $end,
                'admin_level' => isset($tags['admin_level']) && is_numeric($tags['admin_level'])
                    ? (int) $tags['admin_level']
                    : null,
            ];
        }

        $boundaries = array_values($boundaries);
        usort($boundaries, fn ($a, $b) => strcmp($a['start_date'], $b['start_date']));

        return ['boundaries' => $boundaries, 'skipped' => $skipped];
    }

    /**
     * Closed GeoJSON geometry for one relation. Ways that share endpoints are
     * joined into rings. Returns null when the ways do not close.
     */
    public function fetchGeometry(int $relationId): ?array
    {
        $query = sprintf("[out:json][timeout:60];\nrelation(%d);\nout geom;", $relationId);
        $elements = $this->interpret($query, 70);
        $element = $elements[0] ?? null;
        if (!$element) {
            return null;
        }

        return $this->assembleGeometry($element);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function interpret(string $query, int $timeout): array
    {
        try {
            $response = Http::timeout($timeout)
                ->withHeaders(['User-Agent' => config('app.user_agent')])
                ->withBody($query, 'text/plain')
                ->post(self::ENDPOINT);
        } catch (\Throwable $e) {
            Log::warning('OpenHistoricalMap request failed', ['error' => $e->getMessage()]);
            throw new RuntimeException('OpenHistoricalMap could not be reached.');
        }

        if (!$response->successful() || !is_array($response->json('elements'))) {
            Log::warning('OpenHistoricalMap request failed', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);
            throw new RuntimeException('OpenHistoricalMap could not be searched.');
        }

        return $response->json('elements');
    }

    private function isFullDate(?string $value): bool
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1;
    }

    private function quote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    private function assembleGeometry(array $element): ?array
    {
        $outers = $this->closedRings($element, 'outer');
        if ($outers === null || $outers === []) {
            return null;
        }

        $inners = $this->closedRings($element, 'inner') ?? [];
        if ($inners !== [] && count($outers) !== 1) {
            return null;
        }

        if (count($outers) === 1) {
            return [
                'type' => 'Polygon',
                'coordinates' => array_merge([$outers[0]], $inners),
            ];
        }

        return [
            'type' => 'MultiPolygon',
            'coordinates' => array_map(fn (array $ring) => [$ring], $outers),
        ];
    }

    /**
     * @return array<int, array<int, array{0: float, 1: float}>>|null
     */
    private function closedRings(array $element, string $role): ?array
    {
        $ways = [];
        foreach ($element['members'] ?? [] as $member) {
            if (($member['role'] ?? '') !== $role) {
                continue;
            }
            $line = [];
            foreach ($member['geometry'] ?? [] as $point) {
                if (!isset($point['lon'], $point['lat'])) {
                    continue;
                }
                $line[] = [(float) $point['lon'], (float) $point['lat']];
            }
            if (count($line) >= 2) {
                $ways[] = $line;
            }
        }

        if ($role === 'inner' && $ways === []) {
            return [];
        }

        $rings = [];
        while ($ways !== []) {
            $ring = array_shift($ways);
            $guard = 0;
            while (!$this->samePoint($ring[0], $ring[array_key_last($ring)]) && $guard < 1000) {
                $guard++;
                $extended = false;
                foreach ($ways as $index => $way) {
                    $joined = $this->joinWay($ring, $way);
                    if ($joined === null) {
                        continue;
                    }
                    $ring = $joined;
                    unset($ways[$index]);
                    $ways = array_values($ways);
                    $extended = true;
                    break;
                }
                if (!$extended) {
                    break;
                }
            }

            if (!$this->samePoint($ring[0], $ring[array_key_last($ring)]) || count($ring) < 4) {
                return null;
            }
            $rings[] = $ring;
        }

        return $rings;
    }

    /**
     * @param  array<int, array{0: float, 1: float}>  $ring
     * @param  array<int, array{0: float, 1: float}>  $way
     * @return array<int, array{0: float, 1: float}>|null
     */
    private function joinWay(array $ring, array $way): ?array
    {
        $start = $ring[0];
        $end = $ring[array_key_last($ring)];
        $wayEnd = $way[array_key_last($way)];

        if ($this->samePoint($way[0], $end)) {
            return array_merge($ring, array_slice($way, 1));
        }
        if ($this->samePoint($wayEnd, $end)) {
            return array_merge($ring, array_slice(array_reverse($way), 1));
        }
        if ($this->samePoint($wayEnd, $start)) {
            return array_merge(array_slice($way, 0, -1), $ring);
        }
        if ($this->samePoint($way[0], $start)) {
            return array_merge(array_slice(array_reverse($way), 0, -1), $ring);
        }

        return null;
    }

    private function samePoint(array $a, array $b): bool
    {
        return abs($a[0] - $b[0]) < 1e-7 && abs($a[1] - $b[1]) < 1e-7;
    }
}

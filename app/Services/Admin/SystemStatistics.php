<?php

namespace App\Services\Admin;

use App\Models\ConnectionType;
use App\Models\SpanType;
use App\Support\SpanTypeColours;
use Illuminate\Support\Facades\DB;

/**
 * Aggregate figures for the admin statistics page.
 *
 * Content spans are every span except type "connection". Those spans record
 * the relationship itself, so mixing them in would hide the things people manage.
 */
class SystemStatistics
{
    /**
     * @return array<string, mixed>
     */
    public function gather(): array
    {
        $spanTypes = SpanType::query()->orderBy('name')->get()->keyBy('type_id');
        $connectionTypes = ConnectionType::query()->orderBy('forward_predicate')->get();

        $degreeByType = $this->degreeByType();
        $overall = $this->overallDegree();
        $datesByType = $this->datesByType();
        $statesByType = $this->statesByType();
        $accessRows = $this->accessLevels();

        $typeIds = $spanTypes->keys()
            ->merge(array_keys($degreeByType))
            ->merge(array_keys($datesByType))
            ->merge(array_keys($statesByType))
            ->unique()
            ->reject(fn ($typeId) => $typeId === 'connection')
            ->values();

        $types = [];
        foreach ($typeIds as $index => $typeId) {
            $degree = $degreeByType[$typeId] ?? [
                'spans' => 0,
                'connection_ends' => 0,
                'orphans' => 0,
                'average_degree' => 0,
                'median_degree' => 0,
            ];
            $dates = $datesByType[$typeId] ?? [
                'missing_start' => 0,
                'open_ended' => 0,
                'bounded' => 0,
            ];
            $states = $statesByType[$typeId] ?? [];
            $spans = (int) $degree['spans'];
            if ($spans === 0) {
                $spans = array_sum($states);
            }
            $placeholders = (int) ($states['placeholder'] ?? 0);

            $spanType = $spanTypes->get($typeId);
            $types[] = [
                'id' => $typeId,
                'name' => $spanType->name ?? $typeId,
                'defined' => $spanType !== null,
                'colour' => SpanTypeColours::forType($typeId, $index),
                'spans' => $spans,
                'placeholders' => $placeholders,
                'placeholder_percent' => $spans > 0 ? (int) round(($placeholders / $spans) * 100) : 0,
                'orphans' => (int) $degree['orphans'],
                'average_connections' => round((float) $degree['average_degree'], 2),
                'median_connections' => round((float) $degree['median_degree'], 2),
                'missing_start' => (int) $dates['missing_start'],
                'open_ended' => (int) $dates['open_ended'],
                'bounded' => (int) $dates['bounded'],
                'states' => $states,
            ];
        }

        usort($types, function (array $a, array $b) {
            return [$b['spans'], $a['name']] <=> [$a['spans'], $b['name']];
        });

        $connectionSpanStates = $statesByType['connection'] ?? [];
        $connectionSpanCount = array_sum($connectionSpanStates);
        $connectionCounts = $this->connectionCounts();
        $connectionsTotal = array_sum($connectionCounts);

        $stateOrder = $this->stateOrder($statesByType);
        $withSpans = array_values(array_filter($types, fn (array $type) => $type['spans'] > 0));

        $emptySpanTypes = [];
        foreach ($spanTypes as $spanType) {
            $count = $spanType->type_id === 'connection'
                ? $connectionSpanCount
                : (int) (collect($types)->firstWhere('id', $spanType->type_id)['spans'] ?? 0);
            if ($count === 0) {
                $emptySpanTypes[] = [
                    'id' => $spanType->type_id,
                    'name' => $spanType->name,
                ];
            }
        }

        $unusedConnectionTypes = [];
        $connectionChart = [];
        foreach ($connectionTypes as $connectionType) {
            $count = (int) ($connectionCounts[$connectionType->type] ?? 0);
            $row = [
                'id' => $connectionType->type,
                'predicate' => $connectionType->forward_predicate,
                'count' => $count,
            ];
            if ($count === 0) {
                $unusedConnectionTypes[] = $row;
            } else {
                $connectionChart[] = $row;
            }
        }
        usort($connectionChart, fn (array $a, array $b) => $b['count'] <=> $a['count']);

        $placeholderLeaders = array_values(array_filter(
            $types,
            fn (array $type) => $type['spans'] >= 5 && $type['placeholders'] > 0
        ));
        usort($placeholderLeaders, fn (array $a, array $b) => $b['placeholder_percent'] <=> $a['placeholder_percent']);
        $placeholderLeaders = array_slice($placeholderLeaders, 0, 8);

        $recent = $this->recentActivity();
        $users = (int) DB::table('users')->count();
        $placesNeedingGeocoding = $this->placesNeedingGeocoding();
        $placeSpans = (int) (collect($types)->firstWhere('id', 'place')['spans'] ?? 0);

        return [
            'generated_at' => now()->toIso8601String(),
            'summary' => [
                'content_spans' => (int) $overall['spans'],
                'connection_spans' => (int) $connectionSpanCount,
                'connections' => (int) $connectionsTotal,
                'users' => $users,
                'span_types' => $spanTypes->count(),
                'connection_types' => $connectionTypes->count(),
                'average_connections' => round((float) $overall['average_degree'], 2),
                'median_connections' => round((float) $overall['median_degree'], 2),
                'orphan_spans' => (int) $overall['orphans'],
                'placeholder_spans' => array_sum(array_column($types, 'placeholders')),
                'places_needing_geocoding' => $placesNeedingGeocoding,
                'place_spans' => $placeSpans,
                'unused_connection_types' => count($unusedConnectionTypes),
                'empty_span_types' => count($emptySpanTypes),
                'spans_created_last_30_days' => $recent['spans'],
                'connections_created_last_30_days' => $recent['connections'],
            ],
            'types' => $types,
            'attention' => [
                'unused_connection_types' => $unusedConnectionTypes,
                'empty_span_types' => $emptySpanTypes,
                'placeholder_leaders' => $placeholderLeaders,
                'top_owners' => $this->topOwners(),
            ],
            'charts' => [
                'spans_by_type' => $this->series($withSpans, 'spans'),
                'states_by_type' => $this->stateSeries($withSpans, $stateOrder),
                'access' => $this->accessSeries($accessRows),
                'connection_states' => $this->labelledCounts($connectionSpanStates, $stateOrder),
                'connections_by_type' => [
                    'labels' => array_column($connectionChart, 'predicate'),
                    'values' => array_column($connectionChart, 'count'),
                ],
                'average_by_type' => $this->averageSeries($withSpans),
                'orphans_by_type' => $this->orphanSeries($types),
                'dates_by_type' => $this->dateSeries($withSpans),
                'degree_buckets' => $this->degreeBuckets(),
                'created' => $this->createdByMonth(),
                'subtypes' => $this->subtypes($spanTypes),
            ],
        ];
    }

    /**
     * @return array<string, array{spans: int, connection_ends: int, orphans: int, average_degree: float, median_degree: float}>
     */
    private function degreeByType(): array
    {
        $rows = DB::select($this->withContentDegree(<<<'SQL'
            SELECT type_id,
                   COUNT(*)::int AS spans,
                   COALESCE(SUM(degree), 0)::int AS connection_ends,
                   COUNT(*) FILTER (WHERE degree = 0)::int AS orphans,
                   COALESCE(AVG(degree), 0) AS average_degree,
                   COALESCE(PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY degree), 0) AS median_degree
            FROM content
            GROUP BY type_id
        SQL));

        $byType = [];
        foreach ($rows as $row) {
            $byType[$row->type_id] = [
                'spans' => (int) $row->spans,
                'connection_ends' => (int) $row->connection_ends,
                'orphans' => (int) $row->orphans,
                'average_degree' => (float) $row->average_degree,
                'median_degree' => (float) $row->median_degree,
            ];
        }

        return $byType;
    }

    /**
     * @return array{spans: int, connection_ends: int, orphans: int, average_degree: float, median_degree: float}
     */
    private function overallDegree(): array
    {
        $row = DB::selectOne($this->withContentDegree(<<<'SQL'
            SELECT COUNT(*)::int AS spans,
                   COALESCE(SUM(degree), 0)::int AS connection_ends,
                   COUNT(*) FILTER (WHERE degree = 0)::int AS orphans,
                   COALESCE(AVG(degree), 0) AS average_degree,
                   COALESCE(PERCENTILE_CONT(0.5) WITHIN GROUP (ORDER BY degree), 0) AS median_degree
            FROM content
        SQL));

        return [
            'spans' => (int) ($row->spans ?? 0),
            'connection_ends' => (int) ($row->connection_ends ?? 0),
            'orphans' => (int) ($row->orphans ?? 0),
            'average_degree' => (float) ($row->average_degree ?? 0),
            'median_degree' => (float) ($row->median_degree ?? 0),
        ];
    }

    /**
     * @return array{labels: list<string>, values: list<int>}
     */
    private function degreeBuckets(): array
    {
        $rows = DB::select($this->withContentDegree(<<<'SQL'
            SELECT CASE
                       WHEN degree = 0 THEN '0'
                       WHEN degree = 1 THEN '1'
                       WHEN degree <= 5 THEN '2–5'
                       WHEN degree <= 20 THEN '6–20'
                       ELSE '21+'
                   END AS bucket,
                   COUNT(*)::int AS spans
            FROM content
            GROUP BY 1
        SQL));

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->bucket] = (int) $row->spans;
        }

        $order = ['0', '1', '2–5', '6–20', '21+'];
        $labels = [];
        $values = [];
        foreach ($order as $bucket) {
            $labels[] = $bucket;
            $values[] = $counts[$bucket] ?? 0;
        }

        return [
            'labels' => $labels,
            'values' => $values,
        ];
    }

    private function withContentDegree(string $body): string
    {
        return <<<SQL
            WITH endpoint AS (
                SELECT parent_id AS span_id FROM connections
                UNION ALL
                SELECT child_id AS span_id FROM connections
            ),
            degree AS (
                SELECT span_id, COUNT(*)::int AS degree
                FROM endpoint
                GROUP BY span_id
            ),
            content AS (
                SELECT s.id, s.type_id, COALESCE(d.degree, 0)::int AS degree
                FROM spans s
                LEFT JOIN degree d ON d.span_id = s.id
                WHERE s.type_id <> 'connection'
            )
            {$body}
        SQL;
    }

    /**
     * @return array<string, array<string, int>>
     */
    private function statesByType(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT type_id, COALESCE(state, 'unknown') AS state, COUNT(*)::int AS count
            FROM spans
            GROUP BY type_id, state
        SQL);

        $byType = [];
        foreach ($rows as $row) {
            $byType[$row->type_id][$row->state] = (int) $row->count;
        }

        return $byType;
    }

    /**
     * @param  array<string, array<string, int>>  $statesByType
     * @return list<string>
     */
    private function stateOrder(array $statesByType): array
    {
        $preferred = ['placeholder', 'draft', 'complete', 'published'];
        $present = [];
        foreach ($statesByType as $states) {
            foreach (array_keys($states) as $state) {
                $present[$state] = true;
            }
        }

        $ordered = [];
        foreach ($preferred as $state) {
            if (isset($present[$state])) {
                $ordered[] = $state;
                unset($present[$state]);
            }
        }
        $rest = array_keys($present);
        sort($rest);

        return array_merge($ordered, $rest);
    }

    /**
     * @return array<string, array{missing_start: int, open_ended: int, bounded: int}>
     */
    private function datesByType(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT type_id,
                   COUNT(*) FILTER (WHERE start_year IS NULL)::int AS missing_start,
                   COUNT(*) FILTER (WHERE start_year IS NOT NULL AND end_year IS NULL)::int AS open_ended,
                   COUNT(*) FILTER (WHERE start_year IS NOT NULL AND end_year IS NOT NULL)::int AS bounded
            FROM spans
            WHERE type_id <> 'connection'
            GROUP BY type_id
        SQL);

        $byType = [];
        foreach ($rows as $row) {
            $byType[$row->type_id] = [
                'missing_start' => (int) $row->missing_start,
                'open_ended' => (int) $row->open_ended,
                'bounded' => (int) $row->bounded,
            ];
        }

        return $byType;
    }

    /**
     * @return array<string, int>
     */
    private function accessLevels(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT COALESCE(access_level, 'unknown') AS access_level, COUNT(*)::int AS count
            FROM spans
            WHERE type_id <> 'connection'
            GROUP BY 1
        SQL);

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->access_level] = (int) $row->count;
        }

        return $counts;
    }

    /**
     * @return array<string, int>
     */
    private function connectionCounts(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT type_id, COUNT(*)::int AS count
            FROM connections
            GROUP BY type_id
        SQL);

        $counts = [];
        foreach ($rows as $row) {
            $counts[$row->type_id] = (int) $row->count;
        }

        return $counts;
    }

    /**
     * @return array{spans: int, connections: int}
     */
    private function recentActivity(): array
    {
        $since = now()->subDays(30);
        $spans = DB::selectOne(
            "SELECT COUNT(*)::int AS count FROM spans WHERE type_id <> 'connection' AND created_at >= ?",
            [$since]
        );
        $connections = DB::selectOne(
            'SELECT COUNT(*)::int AS count FROM connections WHERE created_at >= ?',
            [$since]
        );

        return [
            'spans' => (int) ($spans->count ?? 0),
            'connections' => (int) ($connections->count ?? 0),
        ];
    }

    private function placesNeedingGeocoding(): int
    {
        $row = DB::selectOne(<<<'SQL'
            SELECT COUNT(*)::int AS count
            FROM spans
            WHERE type_id = 'place'
              AND (
                  metadata->>'coordinates' IS NULL
                  OR metadata->>'osm_data' IS NULL
              )
        SQL);

        return (int) ($row->count ?? 0);
    }

    /**
     * @return list<array{name: string, email: string, spans: int}>
     */
    private function topOwners(): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT u.email,
                   COALESCE(ps.name, u.email) AS name,
                   COUNT(*)::int AS spans
            FROM spans s
            INNER JOIN users u ON u.id = s.owner_id
            LEFT JOIN spans ps ON ps.id = u.personal_span_id
            WHERE s.type_id <> 'connection'
            GROUP BY u.id, u.email, ps.name
            ORDER BY spans DESC, name ASC
            LIMIT 8
        SQL);

        return array_map(fn ($row) => [
            'name' => $row->name,
            'email' => $row->email,
            'spans' => (int) $row->spans,
        ], $rows);
    }

    /**
     * @return array{labels: list<string>, spans: list<int>, connections: list<int>}
     */
    private function createdByMonth(): array
    {
        $start = now()->startOfMonth()->subMonths(17);
        $spanRows = DB::select(
            "SELECT to_char(date_trunc('month', created_at), 'YYYY-MM') AS month, COUNT(*)::int AS count
             FROM spans
             WHERE type_id <> 'connection' AND created_at >= ?
             GROUP BY 1",
            [$start]
        );
        $connectionRows = DB::select(
            "SELECT to_char(date_trunc('month', created_at), 'YYYY-MM') AS month, COUNT(*)::int AS count
             FROM connections
             WHERE created_at >= ?
             GROUP BY 1",
            [$start]
        );

        $spans = [];
        foreach ($spanRows as $row) {
            $spans[$row->month] = (int) $row->count;
        }
        $connections = [];
        foreach ($connectionRows as $row) {
            $connections[$row->month] = (int) $row->count;
        }

        $labels = [];
        $spanValues = [];
        $connectionValues = [];
        for ($i = 0; $i < 18; $i++) {
            $month = $start->copy()->addMonths($i);
            $key = $month->format('Y-m');
            $labels[] = $month->format('M Y');
            $spanValues[] = $spans[$key] ?? 0;
            $connectionValues[] = $connections[$key] ?? 0;
        }

        return [
            'labels' => $labels,
            'spans' => $spanValues,
            'connections' => $connectionValues,
        ];
    }

    /**
     * @param  \Illuminate\Support\Collection<string, \App\Models\SpanType>  $spanTypes
     * @return list<array{name: string, labels: list<string>, values: list<int>, colours: list<string>}>
     */
    private function subtypes($spanTypes): array
    {
        $rows = DB::select(<<<'SQL'
            SELECT type_id,
                   COALESCE(NULLIF(metadata->>'subtype', ''), '(none)') AS subtype,
                   COUNT(*)::int AS count
            FROM spans
            WHERE type_id <> 'connection'
              AND metadata IS NOT NULL
            GROUP BY type_id, subtype
            ORDER BY type_id, count DESC
        SQL);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row->type_id][] = [
                'subtype' => $row->subtype,
                'count' => (int) $row->count,
            ];
        }

        $charts = [];
        foreach ($grouped as $typeId => $subtypeRows) {
            $meaningful = array_values(array_filter(
                $subtypeRows,
                fn (array $row) => $row['subtype'] !== '(none)'
            ));
            if ($meaningful === []) {
                continue;
            }

            usort($subtypeRows, fn (array $a, array $b) => $b['count'] <=> $a['count']);
            $top = array_slice($subtypeRows, 0, 12);
            $rest = array_slice($subtypeRows, 12);
            $labels = array_map(fn (array $row) => $this->subtypeLabel($row['subtype']), $top);
            $values = array_map(fn (array $row) => $row['count'], $top);
            if ($rest !== []) {
                $labels[] = 'Other';
                $values[] = array_sum(array_column($rest, 'count'));
            }

            $spanType = $spanTypes->get($typeId);
            $charts[] = [
                'name' => $spanType->name ?? $typeId,
                'labels' => $labels,
                'values' => $values,
                'colours' => array_map(
                    fn (int $index) => SpanTypeColours::forType($typeId.'-subtype', $index),
                    array_keys($labels)
                ),
            ];
        }

        usort($charts, fn (array $a, array $b) => array_sum($b['values']) <=> array_sum($a['values']));

        return $charts;
    }

    private function subtypeLabel(string $subtype): string
    {
        if ($subtype === '(none)') {
            return 'No subtype';
        }

        return ucfirst(str_replace('_', ' ', $subtype));
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @return array{labels: list<string>, values: list<int>, colours: list<string>}
     */
    private function series(array $types, string $field): array
    {
        return [
            'labels' => array_column($types, 'name'),
            'values' => array_map(fn (array $type) => $type[$field], $types),
            'colours' => array_column($types, 'colour'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @param  list<string>  $stateOrder
     * @return array{labels: list<string>, states: list<string>, series: array<string, list<int>>}
     */
    private function stateSeries(array $types, array $stateOrder): array
    {
        $series = [];
        foreach ($stateOrder as $state) {
            $series[$state] = array_map(
                fn (array $type) => (int) ($type['states'][$state] ?? 0),
                $types
            );
        }

        return [
            'labels' => array_column($types, 'name'),
            'states' => $stateOrder,
            'series' => $series,
        ];
    }

    /**
     * @param  array<string, int>  $accessRows
     * @return array{labels: list<string>, values: list<int>, colours: list<string>}
     */
    private function accessSeries(array $accessRows): array
    {
        $order = ['public', 'shared', 'private'];
        $colours = [
            'public' => '#059669',
            'shared' => '#d97706',
            'private' => '#64748b',
            'unknown' => '#94a3b8',
        ];
        $labels = [];
        $values = [];
        $swatches = [];
        $used = [];
        foreach ($order as $level) {
            if (! isset($accessRows[$level])) {
                continue;
            }
            $labels[] = ucfirst($level);
            $values[] = $accessRows[$level];
            $swatches[] = $colours[$level];
            $used[$level] = true;
        }
        foreach ($accessRows as $level => $count) {
            if (isset($used[$level])) {
                continue;
            }
            $labels[] = ucfirst((string) $level);
            $values[] = $count;
            $swatches[] = $colours[$level] ?? '#94a3b8';
        }

        return [
            'labels' => $labels,
            'values' => $values,
            'colours' => $swatches,
        ];
    }

    /**
     * @param  array<string, int>  $counts
     * @param  list<string>  $stateOrder
     * @return array{labels: list<string>, values: list<int>, colours: list<string>}
     */
    private function labelledCounts(array $counts, array $stateOrder): array
    {
        $colours = [
            'placeholder' => '#94a3b8',
            'draft' => '#d97706',
            'complete' => '#059669',
            'published' => '#2563eb',
        ];
        $labels = [];
        $values = [];
        $swatches = [];
        foreach ($stateOrder as $state) {
            if (! isset($counts[$state])) {
                continue;
            }
            $labels[] = ucfirst($state);
            $values[] = $counts[$state];
            $swatches[] = $colours[$state] ?? '#64748b';
        }

        return [
            'labels' => $labels,
            'values' => $values,
            'colours' => $swatches,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @return array{labels: list<string>, values: list<float>, spans: list<int>}
     */
    private function averageSeries(array $types): array
    {
        $rows = $types;
        usort($rows, fn (array $a, array $b) => $b['average_connections'] <=> $a['average_connections']);

        return [
            'labels' => array_column($rows, 'name'),
            'values' => array_map(fn (array $type) => $type['average_connections'], $rows),
            'spans' => array_map(fn (array $type) => $type['spans'], $rows),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @return array{labels: list<string>, values: list<int>}
     */
    private function orphanSeries(array $types): array
    {
        $rows = array_values(array_filter($types, fn (array $type) => $type['orphans'] > 0));
        usort($rows, fn (array $a, array $b) => $b['orphans'] <=> $a['orphans']);

        return [
            'labels' => array_column($rows, 'name'),
            'values' => array_map(fn (array $type) => $type['orphans'], $rows),
            'colours' => array_column($rows, 'colour'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $types
     * @return array{labels: list<string>, missing_start: list<int>, open_ended: list<int>, bounded: list<int>}
     */
    private function dateSeries(array $types): array
    {
        return [
            'labels' => array_column($types, 'name'),
            'missing_start' => array_map(fn (array $type) => $type['missing_start'], $types),
            'open_ended' => array_map(fn (array $type) => $type['open_ended'], $types),
            'bounded' => array_map(fn (array $type) => $type['bounded'], $types),
        ];
    }
}

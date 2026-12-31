<?php

namespace App\Services\Admin;

use App\Models\ConnectionType;
use App\Models\SpanType;
use App\Support\SpanTypeColours;
use Illuminate\Support\Facades\DB;

/**
 * The live ontology: every span type, and every connection type that may link them.
 */
class OntologyGraph
{
    /**
     * @return array{
     *     summary: array{span_types: int, connection_types: int, relationships: int, unused_relationships: int, unexpected_relationships: int},
     *     nodes: list<array{id: string, name: string, description: ?string, count: int, defined: bool, colour: string}>,
     *     edges: list<array<string, mixed>>,
     *     groups: list<array<string, mixed>>
     * }
     */
    public function build(): array
    {
        $spanTypes = SpanType::query()->orderBy('name')->get();
        $knownIds = $spanTypes->pluck('type_id')->all();
        $counts = DB::table('spans')
            ->select('type_id', DB::raw('COUNT(*)::int AS count'))
            ->groupBy('type_id')
            ->pluck('count', 'type_id');

        $usageRows = DB::select(<<<'SQL'
            SELECT c.type_id AS connection_type,
                   parent.type_id AS source,
                   child.type_id AS target,
                   COUNT(*)::int AS usage
            FROM connections c
            INNER JOIN spans parent ON parent.id = c.parent_id
            INNER JOIN spans child ON child.id = c.child_id
            GROUP BY c.type_id, parent.type_id, child.type_id
        SQL);

        $usage = [];
        $usageByType = [];
        foreach ($usageRows as $row) {
            $key = $row->connection_type.'|'.$row->source.'|'.$row->target;
            $usage[$key] = (int) $row->usage;
            $usageByType[$row->connection_type] = ($usageByType[$row->connection_type] ?? 0) + (int) $row->usage;
        }

        $nodes = [];
        foreach ($spanTypes as $spanType) {
            $nodes[$spanType->type_id] = [
                'id' => $spanType->type_id,
                'name' => $spanType->name,
                'description' => $spanType->description,
                'count' => (int) ($counts[$spanType->type_id] ?? 0),
                'defined' => true,
            ];
        }

        $edges = [];
        $seen = [];
        $connectionTypes = ConnectionType::query()->orderBy('forward_predicate')->get();

        foreach ($connectionTypes as $connectionType) {
            $parents = $this->expand($connectionType->getAllowedSubjectTypes(), $knownIds);
            $children = $this->expand($connectionType->getAllowedObjectTypes(), $knownIds);

            foreach ($parents as $parent) {
                $childrenForParent = $connectionType->objectTypesForSubject($parent);
                foreach ($childrenForParent as $child) {
                    $this->ensureNode($nodes, $parent, $counts);
                    $this->ensureNode($nodes, $child, $counts);
                    $key = $connectionType->type.'|'.$parent.'|'.$child;
                    $seen[$key] = true;
                    $edges[] = $this->edge(
                        $connectionType,
                        $parent,
                        $child,
                        $usage[$key] ?? 0,
                        false
                    );
                }
            }
        }

        foreach ($usageRows as $row) {
            $key = $row->connection_type.'|'.$row->source.'|'.$row->target;
            if (isset($seen[$key])) {
                continue;
            }

            $connectionType = $connectionTypes->firstWhere('type', $row->connection_type);
            $this->ensureNode($nodes, $row->source, $counts);
            $this->ensureNode($nodes, $row->target, $counts);
            $edges[] = [
                'source' => $row->source,
                'target' => $row->target,
                'connection_type' => $row->connection_type,
                'predicate' => $connectionType->forward_predicate ?? $row->connection_type,
                'inverse_predicate' => $connectionType->inverse_predicate ?? '',
                'constraint' => $connectionType->constraint_type ?? null,
                'usage' => (int) $row->usage,
                'unexpected' => true,
            ];
        }

        $nodeList = array_values($nodes);
        usort($nodeList, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));
        foreach ($nodeList as $index => &$node) {
            $node['colour'] = SpanTypeColours::forType($node['id'], $index);
        }
        unset($node);

        $names = [];
        foreach ($nodeList as $node) {
            $names[$node['id']] = $node['name'];
        }

        foreach ($edges as &$edge) {
            $edge['source_name'] = $names[$edge['source']] ?? $edge['source'];
            $edge['target_name'] = $names[$edge['target']] ?? $edge['target'];
        }
        unset($edge);

        usort($edges, function (array $a, array $b) {
            return [$a['predicate'], $a['source_name'], $a['target_name']]
                <=> [$b['predicate'], $b['source_name'], $b['target_name']];
        });

        $groups = [];
        foreach ($connectionTypes as $connectionType) {
            $groupEdges = array_values(array_filter(
                $edges,
                fn (array $edge) => $edge['connection_type'] === $connectionType->type
            ));
            $groups[] = [
                'type' => $connectionType->type,
                'predicate' => $connectionType->forward_predicate,
                'inverse_predicate' => $connectionType->inverse_predicate,
                'constraint' => $connectionType->constraint_type,
                'usage' => (int) ($usageByType[$connectionType->type] ?? 0),
                'edges' => $groupEdges,
            ];
        }

        $knownConnectionTypes = $connectionTypes->pluck('type')->all();
        $orphanedEdges = array_values(array_filter(
            $edges,
            fn (array $edge) => ! in_array($edge['connection_type'], $knownConnectionTypes, true)
        ));
        $orphanedByType = [];
        foreach ($orphanedEdges as $edge) {
            $orphanedByType[$edge['connection_type']][] = $edge;
        }
        foreach ($orphanedByType as $type => $groupEdges) {
            $groups[] = [
                'type' => $type,
                'predicate' => $groupEdges[0]['predicate'] ?? $type,
                'inverse_predicate' => $groupEdges[0]['inverse_predicate'] ?? '',
                'constraint' => $groupEdges[0]['constraint'] ?? null,
                'usage' => (int) ($usageByType[$type] ?? 0),
                'edges' => $groupEdges,
            ];
        }

        $unused = 0;
        $unexpected = 0;
        foreach ($edges as $edge) {
            if (! empty($edge['unexpected'])) {
                $unexpected++;
                continue;
            }
            if ((int) $edge['usage'] === 0) {
                $unused++;
            }
        }

        return [
            'summary' => [
                'span_types' => count($nodeList),
                'connection_types' => $connectionTypes->count(),
                'relationships' => count($edges),
                'unused_relationships' => $unused,
                'unexpected_relationships' => $unexpected,
            ],
            'nodes' => $nodeList,
            'edges' => $edges,
            'groups' => $groups,
        ];
    }

    /**
     * @param  list<string>  $typeIds
     * @param  list<string>  $knownIds
     * @return list<string>
     */
    private function expand(array $typeIds, array $knownIds): array
    {
        $expanded = [];
        foreach ($typeIds as $typeId) {
            if ($typeId === '*') {
                foreach ($knownIds as $knownId) {
                    $expanded[$knownId] = $knownId;
                }
                continue;
            }
            $expanded[$typeId] = $typeId;
        }

        return array_values($expanded);
    }

    /**
     * @param  array<string, array<string, mixed>>  $nodes
     * @param  \Illuminate\Support\Collection<string, mixed>|array<string, mixed>  $counts
     */
    private function ensureNode(array &$nodes, string $typeId, $counts): void
    {
        if (isset($nodes[$typeId])) {
            return;
        }

        $nodes[$typeId] = [
            'id' => $typeId,
            'name' => $typeId,
            'description' => 'Referenced by a connection type, but not defined as a span type.',
            'count' => (int) ($counts[$typeId] ?? 0),
            'defined' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function edge(ConnectionType $connectionType, string $parent, string $child, int $usage, bool $unexpected): array
    {
        return [
            'source' => $parent,
            'target' => $child,
            'connection_type' => $connectionType->type,
            'predicate' => $connectionType->forward_predicate,
            'inverse_predicate' => $connectionType->inverse_predicate,
            'constraint' => $connectionType->constraint_type,
            'usage' => $usage,
            'unexpected' => $unexpected,
        ];
    }
}

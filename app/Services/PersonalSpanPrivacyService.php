<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use App\Support\SpanShowLookups;
use App\Support\StoredImageUrl;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PersonalSpanPrivacyService
{
    /**
     * Build the privacy dashboard for a user's personal span and its connections.
     *
     * @return array{
     *     personalSpan: ?Span,
     *     personal: ?array,
     *     groups: Collection,
     *     connections: array<int, array>,
     *     groupedConnections: array<string, array<int, array>>,
     *     spanTypes: array<int, array{id: string, name: string, count: int}>,
     *     spanSubtypes: array<int, array{id: string, span_type: string, name: string, count: int}>,
     *     connectionTypes: array<int, array{id: string, name: string, count: int}>,
     *     defaultSpanType: ?string,
     *     defaultSpanSubtype: ?string,
     *     defaultConnectionType: ?string,
     *     connectionCount: int,
     *     guestVisibleCount: int,
     *     overview: ?array
     * }
     */
    public function dashboardFor(User $user): array
    {
        $groups = $user->groups()->orderBy('name')->get();
        $personalSpan = $user->personalSpan;

        if (!$personalSpan) {
            return [
                'personalSpan' => null,
                'personal' => null,
                'groups' => $groups,
                'connections' => [],
                'groupedConnections' => [],
                'spanTypes' => [],
                'spanSubtypes' => [],
                'connectionTypes' => [],
                'defaultSpanType' => null,
                'defaultSpanSubtype' => null,
                'defaultConnectionType' => null,
                'connectionCount' => 0,
                'guestVisibleCount' => 0,
                'overview' => null,
            ];
        }

        $personalSpan->load('spanPermissions.group');
        $groupIds = $groups->pluck('id')->all();
        $groupNamesById = $groups->pluck('name', 'id')->all();
        $personal = $this->spanSummary($personalSpan, $user, $groupIds, $groupNamesById);

        $connections = $this->withSubjectObjectThumbnails(
            $this->connectionRows($personalSpan, $user, $groupIds, $groupNamesById, $personal)
        );
        $grouped = [];
        foreach ($connections as $row) {
            $grouped[$row['predicate']][] = $row;
        }
        ksort($grouped, SORT_NATURAL | SORT_FLAG_CASE);

        $spanTypes = $this->spanTypeFilters($connections);
        $spanSubtypes = $this->spanSubtypeFilters($connections);
        $defaultSpanType = $this->defaultSpanType($spanTypes);
        $defaultSpanSubtype = $this->defaultSpanSubtype($spanSubtypes, $defaultSpanType);

        return [
            'personalSpan' => $personalSpan,
            'personal' => $personal,
            'groups' => $groups,
            'connections' => $connections,
            'groupedConnections' => $grouped,
            'spanTypes' => $spanTypes,
            'spanSubtypes' => $spanSubtypes,
            'connectionTypes' => $this->connectionTypeFilters($connections),
            'defaultSpanType' => $defaultSpanType,
            'defaultSpanSubtype' => $defaultSpanSubtype,
            'defaultConnectionType' => $this->defaultConnectionType($connections, $defaultSpanType, $defaultSpanSubtype),
            'connectionCount' => count($connections),
            'guestVisibleCount' => collect($connections)->where('audiences.guest', true)->count(),
            'overview' => $this->overview($personal, $connections, $spanTypes),
        ];
    }

    /**
     * JSON-safe dashboard state for refreshing the privacy page in place.
     *
     * @return array{
     *     personal: ?array,
     *     connections: array<int, array>,
     *     overview_html: string
     * }
     */
    public function dashboardStateFor(User $user): array
    {
        $dashboard = $this->dashboardFor($user);

        return [
            'personal' => $dashboard['personal'],
            'connections' => $dashboard['connections'],
            'overview_html' => $dashboard['overview']
                ? view('components.settings.privacy-overview', ['overview' => $dashboard['overview']])->render()
                : '',
        ];
    }

    /**
     * Count connections by who can really see them: everyone, some groups or people, or only the user.
     *
     * @param  array<string, mixed>  $personal
     * @param  array<int, array<string, mixed>>  $connections
     * @param  array<int, array{id: string, name: string, count: int}>  $spanTypes
     * @return array<string, mixed>
     */
    private function overview(array $personal, array $connections, array $spanTypes): array
    {
        $empty = ['public' => 0, 'shared' => 0, 'private' => 0];
        $totals = $empty;
        $types = [];
        foreach ($spanTypes as $spanType) {
            $types[$spanType['id']] = [
                'id' => $spanType['id'],
                'name' => $spanType['name'],
                'total' => $spanType['count'],
                'counts' => $empty,
            ];
        }

        $sharedWith = [];
        $publicIfPersonalWere = 0;
        foreach ($connections as $row) {
            $access = $row['reach']['access'];
            $totals[$access]++;
            if (isset($types[$row['other']['type_id']])) {
                $types[$row['other']['type_id']]['counts'][$access]++;
            }
            foreach ($row['reach']['shared_with'] as $audience) {
                $sharedWith[$audience['key']] ??= $audience + ['count' => 0];
                $sharedWith[$audience['key']]['count']++;
            }
            if (($row['connection_span']['visible']['guest'] ?? false) && $row['other']['visible']['guest']) {
                $publicIfPersonalWere++;
            }
        }

        usort($sharedWith, fn (array $left, array $right) => [$right['count'], $left['name']] <=> [$left['count'], $right['name']]);

        return [
            'total' => count($connections),
            'totals' => $totals,
            'types' => array_values($types),
            'shared_with' => $sharedWith,
            'personal_limit' => $personal['visible']['guest'] || $connections === [] ? null : [
                'access' => $personal['access_level'] === 'private' ? 'private' : 'shared',
                'group_names' => $personal['group_names'] === [] ? null : $this->joinNames($personal['group_names']),
                'public_if_changed' => $publicIfPersonalWere,
            ],
        ];
    }

    /**
     * Add who can see each connection, looking at every group and person with access,
     * not only the groups this user belongs to. Follows Span::hasPermission for viewing,
     * so a connection needs all three of its spans to be visible. Admins are left out.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, Connection>  $connectionsById
     * @return array<int, array<string, mixed>>
     */
    private function withReach(array $rows, array $connectionsById, User $user): array
    {
        $grants = [];
        $groupNames = [];
        $userIds = [];
        foreach ($connectionsById as $connection) {
            foreach ([$connection->parent, $connection->child, $connection->connectionSpan] as $span) {
                if (!$span || isset($grants[$span->id])) {
                    continue;
                }
                $viewGrants = $span->isShared()
                    ? $span->spanPermissions->whereIn('permission_type', ['view', 'edit'])
                    : collect();
                $grants[$span->id] = [
                    'public' => $span->isPublic(),
                    'owner' => $span->owner_id,
                    'groups' => $viewGrants->whereNotNull('group_id')->pluck('group_id')->unique()->values()->all(),
                    'users' => $viewGrants->whereNotNull('user_id')->pluck('user_id')->unique()->values()->all(),
                ];
                $groupNames += $viewGrants->whereNotNull('group')->pluck('group.name', 'group_id')->all();
                $userIds = array_merge($userIds, $grants[$span->id]['users'], [$span->owner_id]);
            }
        }

        $groupsByUser = [];
        foreach (DB::table('group_user')->whereIn('group_id', array_keys($groupNames))->get(['group_id', 'user_id']) as $membership) {
            $groupsByUser[$membership->user_id][] = $membership->group_id;
            $userIds[] = $membership->user_id;
        }
        $userIds = array_values(array_diff(array_unique(array_filter($userIds)), [$user->id]));

        $peopleById = [];
        foreach ($rows as &$row) {
            $connection = $connectionsById[$row['id']];
            if ($row['audiences']['guest'] || !$connection->connectionSpan) {
                $row['reach'] = ['access' => $row['audiences']['guest'] ? 'public' : 'private', 'shared_with' => []];

                continue;
            }

            $limits = array_values(array_filter(
                [$grants[$connection->parent_id], $grants[$connection->child_id], $grants[$connection->connection_span_id]],
                fn (array $grant) => !$grant['public']
            ));

            $visibleGroupIds = array_values(array_intersect(...array_column($limits, 'groups'), ...[array_keys($groupNames)]));
            $sharedWith = [];
            foreach ($visibleGroupIds as $groupId) {
                $sharedWith[] = ['key' => 'group:'.$groupId, 'kind' => 'group', 'name' => $groupNames[$groupId]];
            }

            foreach ($userIds as $userId) {
                $memberOf = $groupsByUser[$userId] ?? [];
                if (array_intersect($memberOf, $visibleGroupIds) !== []) {
                    continue;
                }
                foreach ($limits as $grant) {
                    if ($grant['owner'] !== $userId
                        && !in_array($userId, $grant['users'], true)
                        && array_intersect($memberOf, $grant['groups']) === []) {
                        continue 2;
                    }
                }
                $peopleById[$userId] ??= User::find($userId)?->name ?? 'Unknown User';
                $sharedWith[] = ['key' => 'user:'.$userId, 'kind' => 'person', 'name' => $peopleById[$userId]];
            }

            $row['reach'] = ['access' => $sharedWith === [] ? 'private' : 'shared', 'shared_with' => $sharedWith];
        }
        unset($row);

        return $rows;
    }

    public function userCanChangeAccess(User $user, Span $span): bool
    {
        return $span->isEditableBy($user) || $span->owner_id === $user->id;
    }

    /**
     * @param  array<int, string>  $groupIds
     * @param  array<string, string>  $groupNamesById
     * @return array<string, mixed>
     */
    private function spanSummary(Span $span, User $user, array $groupIds, array $groupNamesById): array
    {
        $permissionGroupIds = $span->spanPermissions
            ->whereNotNull('group_id')
            ->whereIn('permission_type', ['view', 'edit'])
            ->pluck('group_id')
            ->unique()
            ->values()
            ->all();

        $groupNames = $span->spanPermissions
            ->whereNotNull('group_id')
            ->pluck('group.name')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $groupVisibility = [];
        foreach ($groupIds as $groupId) {
            $groupVisibility[$groupId] = $this->visibleToGroup($span, $groupId, $permissionGroupIds);
        }

        $accessLevel = $span->isPublic() ? 'public' : ($span->isShared() ? 'shared' : 'private');

        return [
            'id' => $span->id,
            'name' => $span->name,
            'type_id' => $span->type_id,
            'subtype' => $span->type_id === 'connection' ? null : $span->subtype,
            'access_level' => $span->access_level ?: 'private',
            'url' => route('spans.show', $span->slug ?: $span->id),
            'access_url' => route('settings.privacy.access.update', $span->id),
            'groups_url' => route('settings.privacy.groups', $span->id),
            'can_edit' => $this->userCanChangeAccess($user, $span),
            'group_ids' => $permissionGroupIds,
            'group_names' => $groupNames,
            'visible' => [
                'you' => true,
                'guest' => $span->isPublic(),
                'groups' => $groupVisibility,
            ],
            'visibility_reasons' => $this->visibilityReasons(
                $accessLevel,
                $groupNames,
                $permissionGroupIds,
                $groupIds,
                $groupNamesById
            ),
        ];
    }

    /**
     * @param  array<int, string>  $permissionGroupIds
     */
    private function visibleToGroup(Span $span, string $groupId, array $permissionGroupIds): bool
    {
        if ($span->isPublic()) {
            return true;
        }

        return $span->isShared() && in_array($groupId, $permissionGroupIds, true);
    }

    /**
     * @param  array<int, string>  $groupIds
     * @param  array<string, string>  $groupNamesById
     * @param  array<string, mixed>  $personal
     * @return array<int, array<string, mixed>>
     */
    private function connectionRows(Span $personalSpan, User $user, array $groupIds, array $groupNamesById, array $personal): array
    {
        $asSubject = $personalSpan->connectionsAsSubject()
            ->with(['parent.spanPermissions.group', 'child.spanPermissions.group', 'type', 'connectionSpan.spanPermissions.group'])
            ->get();
        $asObject = $personalSpan->connectionsAsObject()
            ->with(['parent.spanPermissions.group', 'child.spanPermissions.group', 'type', 'connectionSpan.spanPermissions.group'])
            ->get();

        $rows = [];

        foreach ($asSubject as $connection) {
            $row = $this->connectionRow($connection, $personalSpan, $connection->child, true, $user, $groupIds, $groupNamesById, $personal);
            if ($row) {
                $rows[] = $row;
            }
        }

        foreach ($asObject as $connection) {
            $row = $this->connectionRow($connection, $personalSpan, $connection->parent, false, $user, $groupIds, $groupNamesById, $personal);
            if ($row) {
                $rows[] = $row;
            }
        }

        usort($rows, function (array $left, array $right) {
            $predicate = strcasecmp($left['predicate'], $right['predicate']);
            if ($predicate !== 0) {
                return $predicate;
            }

            return strcasecmp($left['object']['name'], $right['object']['name']);
        });

        return $this->withReach($rows, $asSubject->concat($asObject)->keyBy('id')->all(), $user);
    }

    /**
     * @param  array<int, string>  $groupIds
     * @param  array<string, string>  $groupNamesById
     * @param  array<string, mixed>  $personal
     * @return array<string, mixed>|null
     */
    private function connectionRow(
        Connection $connection,
        Span $personalSpan,
        ?Span $other,
        bool $isForward,
        User $user,
        array $groupIds,
        array $groupNamesById,
        array $personal
    ): ?array {
        if (!$other || !$connection->parent || !$connection->child) {
            return null;
        }

        $forwardPredicate = $connection->type?->forward_predicate ?: 'connected to';
        $inversePredicate = $connection->type?->inverse_predicate ?: $forwardPredicate;
        $predicate = $isForward ? $forwardPredicate : $inversePredicate;

        $storedSubject = $this->spanSummary($connection->parent, $user, $groupIds, $groupNamesById);
        $storedObject = $this->spanSummary($connection->child, $user, $groupIds, $groupNamesById);
        $subjectSummary = $isForward ? $storedSubject : $storedObject;
        $objectSummary = $isForward ? $storedObject : $storedSubject;
        $otherSummary = $isForward ? $storedObject : $storedSubject;
        $connectionSummary = $connection->connectionSpan
            ? $this->spanSummary($connection->connectionSpan, $user, $groupIds, $groupNamesById)
            : null;

        $audiences = [
            'you' => true,
            'guest' => $this->tripleVisible($personal['visible']['guest'], $connectionSummary, $otherSummary, 'guest'),
            'groups' => [],
        ];
        $labels = [
            'you' => 'Visible',
            'guest' => $this->audienceLabel($personal, $connectionSummary, $otherSummary, 'guest'),
            'groups' => [],
        ];

        foreach ($groupIds as $groupId) {
            $audiences['groups'][$groupId] = $this->tripleVisible(
                $personal['visible']['groups'][$groupId] ?? false,
                $connectionSummary,
                $otherSummary,
                'group',
                $groupId
            );
            $labels['groups'][$groupId] = $this->audienceLabel(
                $personal,
                $connectionSummary,
                $otherSummary,
                'group',
                $groupId
            );
        }

        $search = strtolower(trim(
            $subjectSummary['name'].' '.$predicate.' '.$objectSummary['name'].' '.($connection->connectionSpan?->name ?? '')
        ));

        return [
            'id' => $connection->id,
            'predicate' => $predicate,
            'forward_predicate' => $forwardPredicate,
            'connection_type' => $connection->type_id,
            'subject' => $subjectSummary,
            'object' => $objectSummary,
            'other' => $otherSummary,
            'connection_span' => $connectionSummary,
            'missing_connection_reasons' => $connectionSummary ? null : $this->missingConnectionReasons($groupIds, $groupNamesById),
            'audiences' => $audiences,
            'labels' => $labels,
            'search' => $search,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $connections
     * @return array<int, array<string, mixed>>
     */
    private function withSubjectObjectThumbnails(array $connections): array
    {
        $spanIds = [];
        foreach ($connections as $row) {
            $spanIds[] = $row['subject']['id'] ?? null;
            $spanIds[] = $row['object']['id'] ?? null;
        }

        $urls = $this->thumbnailUrlsForSpanIds($spanIds);

        foreach ($connections as &$row) {
            $row['subject']['thumbnail_url'] = $urls[$row['subject']['id']] ?? null;
            $row['object']['thumbnail_url'] = $urls[$row['object']['id']] ?? null;
        }
        unset($row);

        return $connections;
    }

    /**
     * @param  array<int, string|null>  $spanIds
     * @return array<string, string>
     */
    private function thumbnailUrlsForSpanIds(array $spanIds): array
    {
        $spanIds = array_values(array_filter(array_unique($spanIds)));
        if ($spanIds === []) {
            return [];
        }

        $urls = [];
        $needFeatured = [];

        foreach (Span::whereIn('id', $spanIds)->get() as $span) {
            $ownUrl = StoredImageUrl::forSpan($span, 'thumbnail');
            if ($ownUrl) {
                $urls[$span->id] = $ownUrl;
            } else {
                $needFeatured[] = $span->id;
            }
        }

        foreach (SpanShowLookups::firstFeaturedPhotoUrlBySpanId($needFeatured) as $spanId => $url) {
            $urls[$spanId] = $url;
        }

        return $urls;
    }

    /**
     * @param  array<int, array<string, mixed>>  $connections
     * @return array<int, array{id: string, name: string, count: int}>
     */
    private function spanTypeFilters(array $connections): array
    {
        $counts = [];
        foreach ($connections as $row) {
            $typeId = $row['other']['type_id'] ?? null;
            if (!$typeId) {
                continue;
            }
            $counts[$typeId] = ($counts[$typeId] ?? 0) + 1;
        }

        $names = SpanType::whereIn('type_id', array_keys($counts))->pluck('name', 'type_id');

        $filters = [];
        foreach ($counts as $typeId => $count) {
            $filters[] = [
                'id' => $typeId,
                'name' => $names[$typeId] ?? ucfirst($typeId),
                'count' => $count,
            ];
        }

        usort($filters, fn (array $left, array $right) => strcasecmp($left['name'], $right['name']));

        return $filters;
    }

    /**
     * @param  array<int, array{id: string, name: string, count: int}>  $spanTypes
     */
    private function defaultSpanType(array $spanTypes): ?string
    {
        foreach ($spanTypes as $spanType) {
            if ($spanType['id'] === 'person') {
                return 'person';
            }
        }

        return $spanTypes[0]['id'] ?? null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $connections
     * @return array<int, array{id: string, span_type: string, name: string, count: int}>
     */
    private function spanSubtypeFilters(array $connections): array
    {
        $counts = [];
        $namedByType = [];

        foreach ($connections as $row) {
            $typeId = $row['other']['type_id'] ?? null;
            if (!$typeId) {
                continue;
            }

            $subtype = $this->subtypeKey($row['other']['subtype'] ?? null);
            $key = $typeId.'|'.$subtype;
            $counts[$key] = ($counts[$key] ?? 0) + 1;
            if ($subtype !== 'no_subtype') {
                $namedByType[$typeId] = true;
            }
        }

        $filters = [];
        foreach ($counts as $key => $count) {
            [$typeId, $subtype] = explode('|', $key, 2);
            if (empty($namedByType[$typeId])) {
                continue;
            }

            $filters[] = [
                'id' => $subtype,
                'span_type' => $typeId,
                'name' => $this->subtypeLabel($subtype),
                'count' => $count,
            ];
        }

        usort($filters, function (array $left, array $right) {
            $type = strcasecmp($left['span_type'], $right['span_type']);
            if ($type !== 0) {
                return $type;
            }
            if ($left['id'] === 'no_subtype') {
                return 1;
            }
            if ($right['id'] === 'no_subtype') {
                return -1;
            }

            return strcasecmp($left['name'], $right['name']);
        });

        return $filters;
    }

    /**
     * @param  array<int, array{id: string, span_type: string, name: string, count: int}>  $spanSubtypes
     */
    private function defaultSpanSubtype(array $spanSubtypes, ?string $defaultSpanType): ?string
    {
        foreach ($spanSubtypes as $spanSubtype) {
            if (($spanSubtype['span_type'] ?? null) === $defaultSpanType) {
                return $spanSubtype['id'];
            }
        }

        return null;
    }

    private function subtypeKey(mixed $subtype): string
    {
        $subtype = is_string($subtype) ? trim($subtype) : '';

        return $subtype === '' ? 'no_subtype' : $subtype;
    }

    private function subtypeLabel(string $subtype): string
    {
        return match ($subtype) {
            'no_subtype' => 'No subtype',
            'desertislanddiscs' => 'Desert Island Discs',
            'public_figure' => 'Public figure',
            'private_individual' => 'Private individual',
            default => ucfirst(str_replace('_', ' ', $subtype)),
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $connections
     */
    private function defaultConnectionType(array $connections, ?string $defaultSpanType, ?string $defaultSpanSubtype): ?string
    {
        $relevant = array_values(array_filter(
            $connections,
            function (array $row) use ($defaultSpanType, $defaultSpanSubtype) {
                if ($defaultSpanType && ($row['other']['type_id'] ?? null) !== $defaultSpanType) {
                    return false;
                }
                if ($defaultSpanSubtype && $this->subtypeKey($row['other']['subtype'] ?? null) !== $defaultSpanSubtype) {
                    return false;
                }

                return true;
            }
        ));
        $filters = $this->connectionTypeFilters($relevant);

        return $filters[0]['id'] ?? null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $connections
     * @return array<int, array{id: string, name: string, count: int}>
     */
    private function connectionTypeFilters(array $connections): array
    {
        $filters = [];
        foreach ($connections as $row) {
            $typeId = $row['connection_type'] ?? null;
            if (!$typeId) {
                continue;
            }
            if (!isset($filters[$typeId])) {
                $filters[$typeId] = [
                    'id' => $typeId,
                    'name' => ucfirst($row['predicate']),
                    'forward_predicate' => $row['forward_predicate'] ?? $row['predicate'],
                    'predicates' => [],
                    'count' => 0,
                ];
            }
            $filters[$typeId]['predicates'][$row['predicate']] = true;
            $filters[$typeId]['count']++;
        }

        $filters = array_values(array_map(function (array $filter) {
            if (count($filter['predicates']) > 1) {
                $filter['name'] = ucfirst($filter['forward_predicate']);
            }
            unset($filter['predicates'], $filter['forward_predicate']);

            return $filter;
        }, $filters));
        usort($filters, fn (array $left, array $right) => strcasecmp($left['name'], $right['name']));

        return $filters;
    }

    /**
     * @param  array<string, mixed>|null  $connectionSummary
     * @param  array<string, mixed>  $otherSummary
     */
    private function tripleVisible(
        bool $personalVisible,
        ?array $connectionSummary,
        array $otherSummary,
        string $audience,
        ?string $groupId = null
    ): bool {
        if (!$personalVisible || !$connectionSummary) {
            return false;
        }

        $connectionVisible = $audience === 'guest'
            ? $connectionSummary['visible']['guest']
            : ($connectionSummary['visible']['groups'][$groupId] ?? false);
        $otherVisible = $audience === 'guest'
            ? $otherSummary['visible']['guest']
            : ($otherSummary['visible']['groups'][$groupId] ?? false);

        return $connectionVisible && $otherVisible;
    }

    /**
     * @param  array<string, mixed>  $personal
     * @param  array<string, mixed>|null  $connectionSummary
     * @param  array<string, mixed>  $otherSummary
     */
    private function audienceLabel(
        array $personal,
        ?array $connectionSummary,
        array $otherSummary,
        string $audience,
        ?string $groupId = null
    ): string {
        if ($audience === 'you') {
            return 'Visible';
        }

        $reasons = [];
        $personalVisible = $audience === 'guest'
            ? $personal['visible']['guest']
            : ($personal['visible']['groups'][$groupId] ?? false);
        if (!$personalVisible) {
            $reasons[] = 'your personal span is hidden';
        }

        if (!$connectionSummary) {
            $reasons[] = 'this connection has no span';
        } else {
            $connectionVisible = $audience === 'guest'
                ? $connectionSummary['visible']['guest']
                : ($connectionSummary['visible']['groups'][$groupId] ?? false);
            if (!$connectionVisible) {
                $reasons[] = 'this connection is hidden';
            }
        }

        $otherVisible = $audience === 'guest'
            ? $otherSummary['visible']['guest']
            : ($otherSummary['visible']['groups'][$groupId] ?? false);
        if (!$otherVisible) {
            $reasons[] = $otherSummary['name'].' is hidden';
        }

        if ($reasons === []) {
            return 'Visible';
        }

        return 'Hidden because '.$reasons[0];
    }

    /**
     * @param  array<int, string>  $grantedGroupNames
     * @param  array<int, string>  $permissionGroupIds
     * @param  array<int, string>  $groupIds
     * @param  array<string, string>  $groupNamesById
     * @return array{you: string, guest: string, groups: array<string, string>}
     */
    private function visibilityReasons(
        string $accessLevel,
        array $grantedGroupNames,
        array $permissionGroupIds,
        array $groupIds,
        array $groupNamesById
    ): array {
        $you = match ($accessLevel) {
            'public' => 'Visible to you. This span is public, so everyone can see it.',
            'shared' => $grantedGroupNames === []
                ? 'Visible to you. This span is shared, but no groups have been given access yet. You can see it because you are viewing as yourself.'
                : 'Visible to you. This span is shared with '.$this->joinNames($grantedGroupNames).'. You can see it because you are viewing as yourself.',
            default => 'Visible to you. This span is private, so only you can see it. You can see it because you are viewing as yourself.',
        };

        $guest = match ($accessLevel) {
            'public' => 'Visible to guests. This span is public, so guests can see it.',
            'shared' => 'Hidden from guests. This span is shared, and guests can only see public spans.',
            default => 'Hidden from guests. This span is private, so only you can see it.',
        };

        $groups = [];
        foreach ($groupIds as $groupId) {
            $groupName = $groupNamesById[$groupId] ?? 'This group';
            $hasGrant = in_array($groupId, $permissionGroupIds, true);

            if ($accessLevel === 'public') {
                $groups[$groupId] = 'Visible to '.$groupName.'. This span is public, so every group can see it.';
            } elseif ($accessLevel === 'shared' && $hasGrant) {
                $groups[$groupId] = 'Visible to '.$groupName.'. This span is shared, and that group has been given access.';
            } elseif ($accessLevel === 'shared') {
                $groups[$groupId] = 'Hidden from '.$groupName.'. This span is shared, but that group has not been given access.';
            } elseif ($hasGrant) {
                $groups[$groupId] = 'Hidden from '.$groupName.'. This span is private, so group access does not apply.';
            } else {
                $groups[$groupId] = 'Hidden from '.$groupName.'. This span is private, so groups cannot see it.';
            }
        }

        return [
            'you' => $you,
            'guest' => $guest,
            'groups' => $groups,
        ];
    }

    /**
     * @param  array<int, string>  $groupIds
     * @param  array<string, string>  $groupNamesById
     * @return array{you: string, guest: string, groups: array<string, string>}
     */
    private function missingConnectionReasons(array $groupIds, array $groupNamesById): array
    {
        $groups = [];
        foreach ($groupIds as $groupId) {
            $groupName = $groupNamesById[$groupId] ?? 'This group';
            $groups[$groupId] = 'Hidden from '.$groupName.'. This connection has no span, so there is nothing for that group to see.';
        }

        return [
            'you' => 'Visible to you. This connection has no span.',
            'guest' => 'Hidden from guests. This connection has no span, so there is nothing for them to see.',
            'groups' => $groups,
        ];
    }

    /**
     * @param  array<int, string>  $names
     */
    private function joinNames(array $names): string
    {
        $names = array_values($names);
        $count = count($names);

        if ($count === 1) {
            return $names[0];
        }

        if ($count === 2) {
            return $names[0].' and '.$names[1];
        }

        $last = array_pop($names);

        return implode(', ', $names).' and '.$last;
    }
}

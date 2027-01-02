<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * How near spans are to the signed-in user's personal span.
 *
 * 0 is the user, 1 is a direct connection, 2 is one further step away.
 * Id lists are bound as one Postgres array, because a well-connected user can
 * have more spans within two steps than a query has room for parameters.
 */
final class ViewerCloseness
{
    /**
     * @return array<string, int>
     */
    public static function ranks(?User $user): array
    {
        $personalId = self::personalSpanId($user);
        if ($personalId === null) {
            return [];
        }

        $ranks = [$personalId => 0];
        $frontier = [$personalId];

        for ($depth = 1; $depth <= 2; $depth++) {
            $connections = Connection::query()
                ->without('connectionSpan')
                ->where(function (Builder $match) use ($frontier) {
                    self::whereAnyId($match, 'parent_id', $frontier);
                    self::whereAnyId($match, 'child_id', $frontier, 'or');
                })
                ->get(['parent_id', 'child_id']);

            $next = [];
            foreach ($connections as $connection) {
                foreach ([$connection->parent_id, $connection->child_id] as $id) {
                    if (isset($ranks[$id])) {
                        continue;
                    }

                    $ranks[$id] = $depth;
                    $next[] = $id;
                }
            }

            $frontier = $next;
            if ($frontier === []) {
                break;
            }
        }

        return $ranks;
    }

    /**
     * @param  array<string, int>  $ranks
     */
    public static function orderBy(Builder $query, string $column, array $ranks): void
    {
        $groups = [];
        foreach ($ranks as $id => $rank) {
            $groups[$rank][] = $id;
        }

        if ($groups === []) {
            return;
        }

        $cases = [];
        $bindings = [];
        foreach ($groups as $rank => $ids) {
            $cases[] = 'WHEN '.$column.' = ANY(?::uuid[]) THEN '.(int) $rank;
            $bindings[] = self::uuidArray($ids);
        }

        $query->orderByRaw('CASE '.implode(' ', $cases).' ELSE 3 END', $bindings);
    }

    /**
     * Like whereIn for UUID columns, using a single parameter however long the list is.
     *
     * @param  array<int, string>  $ids
     */
    public static function whereAnyId(Builder $query, string $column, array $ids, string $boolean = 'and'): void
    {
        $query->whereRaw($column.' = ANY(?::uuid[])', [self::uuidArray($ids)], $boolean);
    }

    /**
     * @param  array<int, string>  $ids
     */
    private static function uuidArray(array $ids): string
    {
        return '{'.implode(',', $ids).'}';
    }

    private static function personalSpanId(?User $user): ?string
    {
        if (! $user) {
            return null;
        }

        if (is_string($user->personal_span_id) && $user->personal_span_id !== '') {
            return $user->personal_span_id;
        }

        $personalId = Span::query()
            ->where('owner_id', $user->id)
            ->where('is_personal_span', true)
            ->value('id');

        return is_string($personalId) ? $personalId : null;
    }
}

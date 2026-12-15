<?php

namespace App\Services\DataQuality;

use App\Models\Span;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class JanuaryFirstDateFixer
{
    /**
     * @return array{spans: int, start_dates: int, end_dates: int}
     */
    public function counts(): array
    {
        return [
            'spans' => $this->affectedQuery()->count(),
            'start_dates' => $this->sideQuery('start')->count(),
            'end_dates' => $this->sideQuery('end')->count(),
        ];
    }

    /**
     * @return Collection<int, Span>
     */
    public function sample(int $limit = 25): Collection
    {
        return $this->affectedQuery()
            ->orderBy('name')
            ->limit($limit)
            ->get([
                'id',
                'name',
                'type_id',
                'start_year',
                'start_month',
                'start_day',
                'end_year',
                'end_month',
                'end_day',
            ]);
    }

    /**
     * Clear 1 January placeholders back to year precision.
     *
     * @return array{start_dates: int, end_dates: int}
     */
    public function apply(?string $updaterId): array
    {
        $result = DB::transaction(function () use ($updaterId) {
            $now = now();
            $shared = [
                'updater_id' => $updaterId,
                'updated_at' => $now,
            ];

            $startDates = $this->sideQuery('start')->update(array_merge($shared, [
                'start_month' => null,
                'start_day' => null,
                'start_precision' => 'year',
            ]));

            $endDates = $this->sideQuery('end')->update(array_merge($shared, [
                'end_month' => null,
                'end_day' => null,
                'end_precision' => 'year',
            ]));

            return [
                'start_dates' => $startDates,
                'end_dates' => $endDates,
            ];
        });

        Log::info('Cleared 1 January placeholder dates', [
            'start_dates' => $result['start_dates'],
            'end_dates' => $result['end_dates'],
            'updater_id' => $updaterId,
        ]);

        return $result;
    }

    /**
     * @return Builder<Span>
     */
    private function affectedQuery(): Builder
    {
        return Span::query()->where(function (Builder $query) {
            $query->where(fn (Builder $start) => $this->constrainSide($start, 'start'))
                ->orWhere(fn (Builder $end) => $this->constrainSide($end, 'end'));
        });
    }

    /**
     * @return Builder<Span>
     */
    private function sideQuery(string $prefix): Builder
    {
        return $this->constrainSide(Span::query(), $prefix);
    }

    /**
     * @param  Builder<Span>  $query
     * @return Builder<Span>
     */
    private function constrainSide(Builder $query, string $prefix): Builder
    {
        return $query
            ->whereNotNull($prefix.'_year')
            ->where($prefix.'_month', 1)
            ->where($prefix.'_day', 1);
    }
}

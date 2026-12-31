<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Earliest and latest possible start and end days for each span.
 * Postgres fills these on every save, from year/month/day, treating 0 as unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->guardDateParts();

        if ($this->columnExists('spans', 'start_min')) {
            return;
        }

        DB::statement("
            ALTER TABLE spans
              ADD COLUMN start_min date GENERATED ALWAYS AS (
                CASE WHEN start_year BETWEEN 1 AND 9999 THEN
                  make_date(start_year::int, coalesce(nullif(start_month,0),1), 1)
                    + coalesce(nullif(start_day,0),1) - 1
                END
              ) STORED,
              ADD COLUMN start_max date GENERATED ALWAYS AS (
                CASE WHEN start_year BETWEEN 1 AND 9999 THEN CASE
                  WHEN nullif(start_month,0) IS NULL THEN make_date(start_year::int, 12, 31)
                  WHEN nullif(start_day,0) IS NULL
                    THEN (make_date(start_year::int, start_month, 1) + interval '1 month')::date - 1
                  ELSE make_date(start_year::int, start_month, 1) + start_day - 1
                END END
              ) STORED,
              ADD COLUMN end_min date GENERATED ALWAYS AS (
                CASE WHEN end_year IS NULL THEN 'infinity'::date
                     WHEN end_year BETWEEN 1 AND 9999 THEN
                  make_date(end_year::int, coalesce(nullif(end_month,0),1), 1)
                    + coalesce(nullif(end_day,0),1) - 1
                END
              ) STORED,
              ADD COLUMN end_max date GENERATED ALWAYS AS (
                CASE WHEN end_year IS NULL THEN 'infinity'::date
                     WHEN end_year BETWEEN 1 AND 9999 THEN CASE
                  WHEN nullif(end_month,0) IS NULL THEN make_date(end_year::int, 12, 31)
                  WHEN nullif(end_day,0) IS NULL
                    THEN (make_date(end_year::int, end_month, 1) + interval '1 month')::date - 1
                  ELSE make_date(end_year::int, end_month, 1) + end_day - 1
                END END
              ) STORED
        ");
    }

    public function down(): void
    {
        foreach (['start_min', 'start_max', 'end_min', 'end_max'] as $column) {
            if ($this->columnExists('spans', $column)) {
                DB::statement("ALTER TABLE spans DROP COLUMN {$column}");
            }
        }
    }

    private function guardDateParts(): void
    {
        $badMonths = DB::table('spans')
            ->where(function ($query) {
                $query->where(function ($start) {
                    $start->whereNotNull('start_month')
                        ->where('start_month', '!=', 0)
                        ->where(function ($range) {
                            $range->where('start_month', '<', 1)->orWhere('start_month', '>', 12);
                        });
                })->orWhere(function ($end) {
                    $end->whereNotNull('end_month')
                        ->where('end_month', '!=', 0)
                        ->where(function ($range) {
                            $range->where('end_month', '<', 1)->orWhere('end_month', '>', 12);
                        });
                });
            })
            ->count();

        if ($badMonths > 0) {
            throw new \RuntimeException("Cannot add date bounds: {$badMonths} spans have a month outside 0 to 12.");
        }

        $invalidDays = DB::selectOne("
            SELECT COUNT(*) AS n
            FROM spans
            WHERE (
                start_year BETWEEN 1 AND 9999
                AND start_month BETWEEN 1 AND 12
                AND start_day BETWEEN 1 AND 31
                AND start_day > EXTRACT(DAY FROM (make_date(start_year::int, start_month, 1) + interval '1 month - 1 day'))
            ) OR (
                end_year BETWEEN 1 AND 9999
                AND end_month BETWEEN 1 AND 12
                AND end_day BETWEEN 1 AND 31
                AND end_day > EXTRACT(DAY FROM (make_date(end_year::int, end_month, 1) + interval '1 month - 1 day'))
            )
        ");

        if ((int) $invalidDays->n > 0) {
            throw new \RuntimeException("Cannot add date bounds: {$invalidDays->n} spans have an impossible day for their month.");
        }
    }

    private function columnExists(string $table, string $column): bool
    {
        $result = DB::select(
            'SELECT 1 FROM information_schema.columns WHERE table_name = ? AND column_name = ?',
            [$table, $column]
        );

        return ! empty($result);
    }
};

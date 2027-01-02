<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    private const ALLOWED_STATES = ['placeholder', 'draft', 'complete'];

    /**
     * Map the legacy published state onto complete, then reject any other value.
     */
    public function up(): void
    {
        foreach (['spans', 'span_versions'] as $table) {
            $converted = DB::table($table)
                ->where('state', 'published')
                ->update(['state' => 'complete']);

            $invalid = DB::table($table)
                ->select('state', DB::raw('COUNT(*) as aggregate'))
                ->whereNotIn('state', self::ALLOWED_STATES)
                ->groupBy('state')
                ->get();

            if ($invalid->isNotEmpty()) {
                $details = $invalid
                    ->map(fn ($row) => $row->state.' ('.$row->aggregate.')')
                    ->implode(', ');

                throw new RuntimeException(
                    "Cannot constrain {$table}.state: unexpected values remain: {$details}"
                );
            }

            Log::info('Converted legacy published span states to complete', [
                'table' => $table,
                'converted' => $converted,
            ]);
        }

        DB::statement("
            ALTER TABLE spans
            ADD CONSTRAINT spans_state_check
            CHECK (state IN ('placeholder', 'draft', 'complete'))
        ");

        DB::statement("
            ALTER TABLE span_versions
            ADD CONSTRAINT span_versions_state_check
            CHECK (state IN ('placeholder', 'draft', 'complete'))
        ");
    }

    /**
     * Drop the constraints. Original published values are not restored.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE spans DROP CONSTRAINT IF EXISTS spans_state_check');
        DB::statement('ALTER TABLE span_versions DROP CONSTRAINT IF EXISTS span_versions_state_check');
    }
};

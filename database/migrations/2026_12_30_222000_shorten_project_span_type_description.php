<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('span_types')
            ->where('type_id', 'project')
            ->update([
                'description' => 'An organised effort towards a stated goal',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('span_types')
            ->where('type_id', 'project')
            ->update([
                'description' => 'An organised effort towards a stated goal, with a start and an end that is expected even if it has not happened yet. Ongoing activity with no goal that could be met or abandoned is an organisation, not a project.',
                'updated_at' => now(),
            ]);
    }
};

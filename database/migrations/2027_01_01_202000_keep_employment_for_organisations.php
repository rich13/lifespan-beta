<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $row = DB::table('connection_types')->where('type', 'employment')->first();
        if (! $row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['child'] = array_values(array_filter(
            $allowed['child'] ?? ['organisation'],
            fn ($child) => $child !== 'band'
        ));
        if (! in_array('organisation', $allowed['child'], true)) {
            $allowed['child'][] = 'organisation';
        }

        DB::table('connection_types')->where('type', 'employment')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $row = DB::table('connection_types')->where('type', 'employment')->first();
        if (! $row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $children = $allowed['child'] ?? ['organisation'];
        if (! in_array('band', $children, true)) {
            $children[] = 'band';
        }
        $allowed['child'] = array_values($children);

        DB::table('connection_types')->where('type', 'employment')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

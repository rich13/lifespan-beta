<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A line can be drawn without becoming a place. The geometry span holds
     * the GeoJSON, and only an infrastructure thing may own that connection.
     */
    public function up(): void
    {
        $row = DB::table('connection_types')->where('type', 'has_geometry')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $parents = $allowed['parent'] ?? [];
        if (!in_array('thing', $parents, true)) {
            $parents[] = 'thing';
        }
        $allowed['parent'] = array_values($parents);
        $allowed['child'] = $allowed['child'] ?? ['geometry'];
        $allowed['parent_subtypes'] = array_merge($allowed['parent_subtypes'] ?? [], [
            'thing' => ['infrastructure'],
        ]);

        DB::table('connection_types')->where('type', 'has_geometry')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        $row = DB::table('connection_types')->where('type', 'has_geometry')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent'] = array_values(array_filter(
            $allowed['parent'] ?? [],
            fn ($type) => $type !== 'thing'
        ));
        unset($allowed['parent_subtypes']['thing']);
        if (($allowed['parent_subtypes'] ?? []) === []) {
            unset($allowed['parent_subtypes']);
        }

        DB::table('connection_types')->where('type', 'has_geometry')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

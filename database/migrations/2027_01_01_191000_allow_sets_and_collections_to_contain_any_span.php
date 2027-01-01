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
        $row = DB::table('connection_types')->where('type', 'contains')->first();
        if (! $row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent'] = ['thing', 'place', 'set', 'collection'];
        $allowed['child'] = ['thing', 'place'];
        $allowed['unrestricted_child_parents'] = ['set', 'collection'];
        $allowed['pairs'] = [
            ['parent' => 'thing', 'child' => 'thing'],
            ['parent' => 'place', 'child' => 'place'],
        ];

        DB::table('connection_types')->where('type', 'contains')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $row = DB::table('connection_types')->where('type', 'contains')->first();
        if (! $row) {
            return;
        }

        DB::table('connection_types')->where('type', 'contains')->update([
            'allowed_span_types' => json_encode([
                'parent' => ['thing'],
                'child' => ['thing'],
            ]),
            'updated_at' => now(),
        ]);
    }
};

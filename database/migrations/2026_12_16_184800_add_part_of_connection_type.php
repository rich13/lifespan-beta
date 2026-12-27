<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The part is stored as the subject (parent) and the whole as the object (child),
     * so the stored sentence is "{part} was part of {whole}". Connection cards always
     * read the forward predicate in that order. The inverse, "included", is used when
     * a page speaks from the whole organisation's point of view.
     */
    public function up(): void
    {
        if (DB::table('connection_types')->where('type', 'part_of')->exists()) {
            return;
        }

        DB::table('connection_types')->insert([
            'type' => 'part_of',
            'forward_predicate' => 'was part of',
            'forward_description' => 'Was part of',
            'inverse_predicate' => 'included',
            'inverse_description' => 'Included',
            'constraint_type' => 'non_overlapping',
            'allowed_span_types' => json_encode([
                'parent' => ['organisation'],
                'child' => ['organisation'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('connection_types')
            ->where('type', 'part_of')
            ->delete();
    }
};

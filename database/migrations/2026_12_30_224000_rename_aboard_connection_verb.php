<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A journey uses a vehicle. It is not a passenger aboard one.
     */
    public function up(): void
    {
        DB::table('connection_types')
            ->where('type', 'aboard')
            ->update([
                'forward_predicate' => 'used',
                'forward_description' => 'Used',
                'inverse_predicate' => 'was used by',
                'inverse_description' => 'Was used by',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('connection_types')
            ->where('type', 'aboard')
            ->update([
                'forward_predicate' => 'was aboard',
                'forward_description' => 'Was aboard',
                'inverse_predicate' => 'carried',
                'inverse_description' => 'Carried',
                'updated_at' => now(),
            ]);
    }
};

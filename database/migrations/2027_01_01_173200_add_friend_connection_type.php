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
        if (! DB::table('connection_types')->where('type', 'friend')->exists()) {
            DB::table('connection_types')->insert([
                'type' => 'friend',
                'forward_predicate' => 'is friend of',
                'forward_description' => 'The subject is a friend of the object',
                'inverse_predicate' => 'is friend of',
                'inverse_description' => 'The object is a friend of the subject',
                'constraint_type' => 'single',
                'allowed_span_types' => json_encode([
                    'parent' => ['person'],
                    'child' => ['person'],
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $currentMetadata = DB::table('span_types')
            ->where('type_id', 'connection')
            ->value('metadata');

        $metadata = json_decode($currentMetadata, true) ?: [];

        if (isset($metadata['schema']['connection_type']['options'])) {
            $options = $metadata['schema']['connection_type']['options'];
            if (! in_array('friend', $options, true)) {
                $options[] = 'friend';
                sort($options);
                $metadata['schema']['connection_type']['options'] = $options;

                DB::table('span_types')
                    ->where('type_id', 'connection')
                    ->update([
                        'metadata' => json_encode($metadata),
                        'updated_at' => now(),
                    ]);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('connections')->where('type_id', 'friend')->exists()) {
            return;
        }

        DB::table('connection_types')
            ->where('type', 'friend')
            ->delete();
    }
};

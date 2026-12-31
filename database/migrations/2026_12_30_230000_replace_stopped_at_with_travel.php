<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A journey travels to a place. The separate stopped_at connection is unused.
     */
    public function up(): void
    {
        $this->allowJourneysToTravel();
        $this->deleteStoppedAt();
    }

    public function down(): void
    {
        $this->restoreStoppedAt();
        $this->restoreTravelParents();
    }

    private function allowJourneysToTravel(): void
    {
        $row = DB::table('connection_types')->where('type', 'travel')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $parents = $allowed['parent'] ?? [];
        if (!in_array('journey', $parents, true)) {
            $parents[] = 'journey';
        }
        $allowed['parent'] = array_values($parents);
        if (!isset($allowed['child']) || $allowed['child'] === []) {
            $allowed['child'] = ['place'];
        }

        DB::table('connection_types')->where('type', 'travel')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function restoreTravelParents(): void
    {
        $row = DB::table('connection_types')->where('type', 'travel')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent'] = array_values(array_filter(
            $allowed['parent'] ?? [],
            fn ($type) => $type !== 'journey'
        ));

        DB::table('connection_types')->where('type', 'travel')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function deleteStoppedAt(): void
    {
        $connections = DB::table('connections')->where('type_id', 'stopped_at')->get();
        foreach ($connections as $connection) {
            if (!empty($connection->connection_span_id)) {
                DB::table('spans')->where('id', $connection->connection_span_id)->delete();
            }
        }
        DB::table('connections')->where('type_id', 'stopped_at')->delete();
        DB::table('connection_types')->where('type', 'stopped_at')->delete();
    }

    private function restoreStoppedAt(): void
    {
        if (DB::table('connection_types')->where('type', 'stopped_at')->exists()) {
            return;
        }

        DB::table('connection_types')->insert([
            'type' => 'stopped_at',
            'forward_predicate' => 'stopped at',
            'forward_description' => 'Stopped at',
            'inverse_predicate' => 'stop of',
            'inverse_description' => 'Stop of',
            'constraint_type' => 'non_overlapping',
            'allowed_span_types' => json_encode([
                'parent' => ['journey'],
                'child' => ['place'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};

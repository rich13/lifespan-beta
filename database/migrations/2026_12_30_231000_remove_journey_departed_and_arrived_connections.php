<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A journey's route is a sequence of travel connections.
     */
    public function up(): void
    {
        $this->deleteConnectionType('departed_from');
        $this->deleteConnectionType('arrived_at');
    }

    public function down(): void
    {
        $this->restoreConnectionType(
            'departed_from',
            'departed from',
            'Departed from',
            'departure point of',
            'Departure point of'
        );
        $this->restoreConnectionType(
            'arrived_at',
            'arrived at',
            'Arrived at',
            'arrival point of',
            'Arrival point of'
        );
    }

    private function deleteConnectionType(string $type): void
    {
        $connections = DB::table('connections')->where('type_id', $type)->get();
        foreach ($connections as $connection) {
            if (!empty($connection->connection_span_id)) {
                DB::table('spans')->where('id', $connection->connection_span_id)->delete();
            }
        }

        DB::table('connections')->where('type_id', $type)->delete();
        DB::table('connection_types')->where('type', $type)->delete();
    }

    private function restoreConnectionType(
        string $type,
        string $forwardPredicate,
        string $forwardDescription,
        string $inversePredicate,
        string $inverseDescription
    ): void {
        if (DB::table('connection_types')->where('type', $type)->exists()) {
            return;
        }

        DB::table('connection_types')->insert([
            'type' => $type,
            'forward_predicate' => $forwardPredicate,
            'forward_description' => $forwardDescription,
            'inverse_predicate' => $inversePredicate,
            'inverse_description' => $inverseDescription,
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

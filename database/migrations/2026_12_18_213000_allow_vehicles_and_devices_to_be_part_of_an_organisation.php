<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A ship, aircraft, telescope, or similar piece of plant can belong to
     * the organisation that operates it. Creative works stay excluded.
     */
    public function up(): void
    {
        $this->setThingSubtypes(['infrastructure', 'vehicle', 'device']);
    }

    public function down(): void
    {
        $this->setThingSubtypes(['infrastructure']);
    }

    /**
     * @param list<string> $subtypes
     */
    private function setThingSubtypes(array $subtypes): void
    {
        $row = DB::table('connection_types')->where('type', 'part_of')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent_subtypes'] = array_merge($allowed['parent_subtypes'] ?? [], [
            'thing' => $subtypes,
        ]);

        DB::table('connection_types')->where('type', 'part_of')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

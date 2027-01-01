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
        $this->addBandAsChild('employment');
        $this->addBandAsChild('at_organisation');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->removeBandAsChild('employment');
        $this->removeBandAsChild('at_organisation');
    }

    private function addBandAsChild(string $type): void
    {
        $row = DB::table('connection_types')->where('type', $type)->first();
        if (! $row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $children = $allowed['child'] ?? [];
        if (! in_array('band', $children, true)) {
            $children[] = 'band';
        }
        $allowed['child'] = array_values($children);

        DB::table('connection_types')->where('type', $type)->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function removeBandAsChild(string $type): void
    {
        $row = DB::table('connection_types')->where('type', $type)->first();
        if (! $row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['child'] = array_values(array_filter(
            $allowed['child'] ?? [],
            fn ($child) => $child !== 'band'
        ));

        DB::table('connection_types')->where('type', $type)->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

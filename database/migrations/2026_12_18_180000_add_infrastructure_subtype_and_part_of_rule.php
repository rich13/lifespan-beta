<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * An infrastructure thing, such as a railway line, can be part of an
     * organisation. Other thing subtypes stay unable to use that connection.
     */
    public function up(): void
    {
        $this->addInfrastructureSubtype();
        $this->allowInfrastructureToBePartOfAnOrganisation();
        Cache::forget('span_type_thing_subtype_options');
    }

    public function down(): void
    {
        $this->removeInfrastructureSubtype();

        $row = DB::table('connection_types')->where('type', 'part_of')->first();
        if ($row) {
            $allowed = json_decode($row->allowed_span_types, true) ?? [];
            $allowed['parent'] = ['organisation'];
            $allowed['child'] = ['organisation'];
            unset($allowed['parent_subtypes'], $allowed['child_subtypes']);

            DB::table('connection_types')->where('type', 'part_of')->update([
                'allowed_span_types' => json_encode($allowed),
                'updated_at' => now(),
            ]);
        }

        Cache::forget('span_type_thing_subtype_options');
    }

    private function addInfrastructureSubtype(): void
    {
        $thingType = DB::table('span_types')->where('type_id', 'thing')->first();
        if (!$thingType) {
            return;
        }

        $metadata = json_decode($thingType->metadata, true) ?? [];
        $options = $metadata['schema']['subtype']['options'] ?? [];
        if (!in_array('infrastructure', $options, true)) {
            $options[] = 'infrastructure';
            $metadata['schema']['subtype']['options'] = $options;
            DB::table('span_types')->where('type_id', 'thing')->update([
                'metadata' => json_encode($metadata),
                'updated_at' => now(),
            ]);
        }
    }

    private function removeInfrastructureSubtype(): void
    {
        $thingType = DB::table('span_types')->where('type_id', 'thing')->first();
        if (!$thingType) {
            return;
        }

        $metadata = json_decode($thingType->metadata, true) ?? [];
        $options = $metadata['schema']['subtype']['options'] ?? [];
        $metadata['schema']['subtype']['options'] = array_values(array_filter(
            $options,
            fn ($option) => $option !== 'infrastructure'
        ));
        DB::table('span_types')->where('type_id', 'thing')->update([
            'metadata' => json_encode($metadata),
            'updated_at' => now(),
        ]);
    }

    private function allowInfrastructureToBePartOfAnOrganisation(): void
    {
        $row = DB::table('connection_types')->where('type', 'part_of')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $parents = $allowed['parent'] ?? [];
        if (!in_array('thing', $parents, true)) {
            $parents[] = 'thing';
        }
        $allowed['parent'] = array_values($parents);
        $allowed['child'] = $allowed['child'] ?? ['organisation'];
        $allowed['parent_subtypes'] = array_merge($allowed['parent_subtypes'] ?? [], [
            'thing' => ['infrastructure'],
        ]);

        DB::table('connection_types')->where('type', 'part_of')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

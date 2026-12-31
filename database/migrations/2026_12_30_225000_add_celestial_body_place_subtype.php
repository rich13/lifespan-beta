<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A celestial body sits above country in the place hierarchy.
     * The Moon is a place with this subtype.
     */
    public function up(): void
    {
        $this->writeSubtypeOptions(
            [
                'celestial_body',
                'country',
                'state_region',
                'county_province',
                'city_district',
                'suburb_area',
                'neighbourhood',
                'sub_neighbourhood',
                'building_property',
            ],
            'Kind of place. celestial_body is above country; the rest follow OSM admin levels.'
        );
    }

    public function down(): void
    {
        $this->writeSubtypeOptions(
            [
                'country',
                'state_region',
                'county_province',
                'city_district',
                'suburb_area',
                'neighbourhood',
                'sub_neighbourhood',
                'building_property',
            ],
            'OSM admin level type of place'
        );
    }

    /**
     * @param  list<string>  $options
     */
    private function writeSubtypeOptions(array $options, string $help): void
    {
        $row = DB::table('span_types')->where('type_id', 'place')->first();
        if (!$row) {
            return;
        }

        $metadata = json_decode($row->metadata ?? '{}', true);
        if (!is_array($metadata)) {
            $metadata = [];
        }

        $metadata['schema']['subtype']['options'] = $options;
        $metadata['schema']['subtype']['help'] = $help;
        $metadata['schema']['subtype']['type'] = $metadata['schema']['subtype']['type'] ?? 'select';
        $metadata['schema']['subtype']['label'] = $metadata['schema']['subtype']['label'] ?? 'Place Type';
        $metadata['schema']['subtype']['required'] = $metadata['schema']['subtype']['required'] ?? true;
        $metadata['schema']['subtype']['component'] = $metadata['schema']['subtype']['component'] ?? 'select';

        DB::table('span_types')
            ->where('type_id', 'place')
            ->update([
                'metadata' => json_encode($metadata),
                'updated_at' => now(),
            ]);
    }
};

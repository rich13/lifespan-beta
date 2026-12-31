<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A project is an organised effort towards a stated goal, expected to end.
     * Apollo is a project with subtype programme, run by NASA.
     */
    public function up(): void
    {
        $this->insertProjectSpanType();
        $this->insertRunByConnectionType();
        $this->allowPhotosToFeatureProjects();
    }

    public function down(): void
    {
        $this->stopPhotosFeaturingProjects();

        DB::table('connection_types')->where('type', 'run_by')->delete();
        DB::table('spans')->where('type_id', 'project')->delete();
        DB::table('span_types')->where('type_id', 'project')->delete();
    }

    private function insertProjectSpanType(): void
    {
        if (DB::table('span_types')->where('type_id', 'project')->exists()) {
            return;
        }

        DB::table('span_types')->insert([
            'type_id' => 'project',
            'name' => 'Project',
            'description' => 'An organised effort towards a stated goal',
            'metadata' => json_encode([
                'schema' => [
                    'subtype' => [
                        'help' => 'Use programme when the project is made up of sub-projects or a series of journeys or events. A plain project is valid with no subtype.',
                        'type' => 'select',
                        'label' => 'Project Type',
                        'options' => ['programme'],
                        'required' => false,
                        'component' => 'select',
                    ],
                    'goal' => [
                        'help' => 'The stated goal, in one line.',
                        'type' => 'text',
                        'label' => 'Goal',
                        'required' => false,
                        'component' => 'text-input',
                    ],
                    'outcome' => [
                        'help' => 'Required once the project has an end date. Planned covers a project that can be referred to before it starts.',
                        'type' => 'select',
                        'label' => 'Outcome',
                        'options' => ['planned', 'ongoing', 'completed', 'abandoned', 'cancelled', 'superseded'],
                        'required' => false,
                        'component' => 'select',
                    ],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertRunByConnectionType(): void
    {
        if (DB::table('connection_types')->where('type', 'run_by')->exists()) {
            return;
        }

        DB::table('connection_types')->insert([
            'type' => 'run_by',
            'forward_predicate' => 'was run by',
            'forward_description' => 'Was run by',
            'inverse_predicate' => 'ran',
            'inverse_description' => 'Ran',
            'constraint_type' => 'non_overlapping',
            'allowed_span_types' => json_encode([
                'parent' => ['project'],
                'child' => ['organisation', 'person'],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function allowPhotosToFeatureProjects(): void
    {
        $row = DB::table('connection_types')->where('type', 'features')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $children = $allowed['child'] ?? [];
        if (!in_array('project', $children, true)) {
            $children[] = 'project';
        }
        $allowed['child'] = array_values($children);

        DB::table('connection_types')->where('type', 'features')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function stopPhotosFeaturingProjects(): void
    {
        $row = DB::table('connection_types')->where('type', 'features')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['child'] = array_values(array_filter(
            $allowed['child'] ?? [],
            fn ($type) => $type !== 'project'
        ));

        DB::table('connection_types')->where('type', 'features')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A journey is movement through a sequence of places over a bounded period.
     * Apollo 11 is a journey with subtype spaceflight, part of the Apollo programme.
     */
    public function up(): void
    {
        $this->insertJourneySpanType();
        $this->insertJourneyConnectionTypes();
        $this->allowParticipationInJourneys();
        $this->allowPartOfForProjectsAndJourneys();
        $this->allowPhotosToFeatureJourneys();
        $this->allowJourneysToTravel();
    }

    public function down(): void
    {
        $this->stopPhotosFeaturingJourneys();
        $this->restorePartOf();
        $this->restoreParticipation();
        $this->restoreTravelParents();

        DB::table('connection_types')->whereIn('type', [
            'aboard',
        ])->delete();
        DB::table('spans')->where('type_id', 'journey')->delete();
        DB::table('span_types')->where('type_id', 'journey')->delete();
    }

    private function insertJourneySpanType(): void
    {
        if (DB::table('span_types')->where('type_id', 'journey')->exists()) {
            return;
        }

        DB::table('span_types')->insert([
            'type_id' => 'journey',
            'name' => 'Journey',
            'description' => 'Movement through a sequence of places over a bounded period',
            'metadata' => json_encode([
                'schema' => [
                    'subtype' => [
                        'help' => 'The dominant mode of travel. Split a journey into legs if the difference matters.',
                        'type' => 'select',
                        'label' => 'Mode',
                        'options' => ['voyage', 'overland', 'flight', 'spaceflight'],
                        'required' => false,
                        'component' => 'select',
                    ],
                    'outcome' => [
                        'help' => 'How the journey ended, when that is known.',
                        'type' => 'select',
                        'label' => 'Outcome',
                        'options' => ['completed', 'aborted', 'lost'],
                        'required' => false,
                        'component' => 'select',
                    ],
                ],
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function insertJourneyConnectionTypes(): void
    {
        $types = [
            [
                'type' => 'aboard',
                'forward_predicate' => 'used',
                'forward_description' => 'Used',
                'inverse_predicate' => 'was used by',
                'inverse_description' => 'Was used by',
                'constraint_type' => 'non_overlapping',
                'allowed_span_types' => [
                    'parent' => ['journey'],
                    'child' => ['thing'],
                    'child_subtypes' => [
                        'thing' => ['vehicle'],
                    ],
                ],
            ],
        ];

        foreach ($types as $type) {
            if (DB::table('connection_types')->where('type', $type['type'])->exists()) {
                continue;
            }

            DB::table('connection_types')->insert([
                'type' => $type['type'],
                'forward_predicate' => $type['forward_predicate'],
                'forward_description' => $type['forward_description'],
                'inverse_predicate' => $type['inverse_predicate'],
                'inverse_description' => $type['inverse_description'],
                'constraint_type' => $type['constraint_type'],
                'allowed_span_types' => json_encode($type['allowed_span_types']),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function allowParticipationInJourneys(): void
    {
        $row = DB::table('connection_types')->where('type', 'participation')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $children = $allowed['child'] ?? [];
        if (!in_array('journey', $children, true)) {
            $children[] = 'journey';
        }
        $allowed['child'] = array_values($children);

        DB::table('connection_types')->where('type', 'participation')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function restoreParticipation(): void
    {
        $row = DB::table('connection_types')->where('type', 'participation')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['child'] = array_values(array_filter(
            $allowed['child'] ?? [],
            fn ($type) => $type !== 'journey'
        ));

        DB::table('connection_types')->where('type', 'participation')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function allowPartOfForProjectsAndJourneys(): void
    {
        $row = DB::table('connection_types')->where('type', 'part_of')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent'] = ['organisation', 'thing', 'project', 'journey', 'event'];
        $allowed['child'] = ['organisation', 'project', 'journey'];
        $allowed['pairs'] = [
            ['parent' => 'organisation', 'child' => 'organisation'],
            ['parent' => 'thing', 'child' => 'organisation'],
            ['parent' => 'project', 'child' => 'project'],
            ['parent' => 'project', 'child' => 'journey'],
            ['parent' => 'journey', 'child' => 'project'],
            ['parent' => 'journey', 'child' => 'journey'],
            ['parent' => 'event', 'child' => 'project'],
            ['parent' => 'event', 'child' => 'journey'],
        ];

        DB::table('connection_types')->where('type', 'part_of')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function restorePartOf(): void
    {
        $row = DB::table('connection_types')->where('type', 'part_of')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent'] = ['organisation', 'thing'];
        $allowed['child'] = ['organisation'];
        unset($allowed['pairs']);

        DB::table('connection_types')->where('type', 'part_of')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function allowPhotosToFeatureJourneys(): void
    {
        $this->setJourneyAsFeaturesObject(true);
    }

    private function stopPhotosFeaturingJourneys(): void
    {
        $this->setJourneyAsFeaturesObject(false);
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

    private function setJourneyAsFeaturesObject(bool $allow): void
    {
        $row = DB::table('connection_types')->where('type', 'features')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $children = $allowed['child'] ?? [];
        if ($allow && !in_array('journey', $children, true)) {
            $children[] = 'journey';
        }
        if (!$allow) {
            $children = array_values(array_filter($children, fn ($type) => $type !== 'journey'));
        }
        $allowed['child'] = array_values($children);

        DB::table('connection_types')->where('type', 'features')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

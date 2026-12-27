<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A story is a timeless public span, the same shape as a collection.
     * It features other spans: the story is the subject, and only a story
     * may feature every span type. A thing (a photo, film, or plaque) keeps
     * the existing object list.
     */
    public function up(): void
    {
        if (!DB::table('span_types')->where('type_id', 'story')->exists()) {
            DB::table('span_types')->insert([
                'type_id' => 'story',
                'name' => 'Story',
                'description' => 'A public story that features other spans',
                'metadata' => json_encode([
                    'timeless' => true,
                    'schema' => [
                        'name' => [
                            'type' => 'text',
                            'required' => true,
                            'label' => 'Story Name',
                        ],
                        'description' => [
                            'type' => 'text',
                            'required' => false,
                            'label' => 'Description',
                        ],
                    ],
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->allowStoriesToFeatureAnySpan();
    }

    public function down(): void
    {
        $this->restoreFeaturesObjectList();

        DB::table('spans')->where('type_id', 'story')->delete();
        DB::table('span_types')->where('type_id', 'story')->delete();
    }

    private function allowStoriesToFeatureAnySpan(): void
    {
        $row = DB::table('connection_types')->where('type', 'features')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $parents = $allowed['parent'] ?? [];
        if (!in_array('story', $parents, true)) {
            $parents[] = 'story';
        }
        $allowed['parent'] = array_values($parents);

        $open = $allowed['unrestricted_child_parents'] ?? [];
        if (!in_array('story', $open, true)) {
            $open[] = 'story';
        }
        $allowed['unrestricted_child_parents'] = array_values($open);

        DB::table('connection_types')->where('type', 'features')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    private function restoreFeaturesObjectList(): void
    {
        $row = DB::table('connection_types')->where('type', 'features')->first();
        if (!$row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $allowed['parent'] = array_values(array_filter(
            $allowed['parent'] ?? [],
            fn ($type) => $type !== 'story'
        ));
        $open = array_values(array_filter(
            $allowed['unrestricted_child_parents'] ?? [],
            fn ($type) => $type !== 'story'
        ));
        if ($open === []) {
            unset($allowed['unrestricted_child_parents']);
        } else {
            $allowed['unrestricted_child_parents'] = $open;
        }

        DB::table('connection_types')->where('type', 'features')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }
};

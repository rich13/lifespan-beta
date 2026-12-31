<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A photo features the collection it covers: the photo is the subject
     * and the collection is the object. Collections cannot be the subject.
     */
    public function up(): void
    {
        $this->setCollectionAsFeaturesObject(true);
        $this->orientCollectionFeatureConnections();
    }

    public function down(): void
    {
        $this->setCollectionAsFeaturesObject(false);
    }

    private function setCollectionAsFeaturesObject(bool $allow): void
    {
        $row = DB::table('connection_types')->where('type', 'features')->first();
        if (! $row) {
            return;
        }

        $allowed = json_decode($row->allowed_span_types, true) ?? [];
        $children = $allowed['child'] ?? [];

        if ($allow && ! in_array('collection', $children, true)) {
            $children[] = 'collection';
        }

        if (! $allow) {
            $children = array_values(array_filter(
                $children,
                fn ($type) => $type !== 'collection'
            ));
        }

        $allowed['child'] = array_values($children);

        DB::table('connection_types')->where('type', 'features')->update([
            'allowed_span_types' => json_encode($allowed),
            'updated_at' => now(),
        ]);
    }

    /**
     * Swap any features row stored as collection features photo.
     */
    private function orientCollectionFeatureConnections(): void
    {
        $connections = DB::table('connections')
            ->join('spans as parents', 'parents.id', '=', 'connections.parent_id')
            ->join('spans as children', 'children.id', '=', 'connections.child_id')
            ->where('connections.type_id', 'features')
            ->where('parents.type_id', 'collection')
            ->whereIn('children.type_id', ['thing', 'story'])
            ->select([
                'connections.id',
                'connections.parent_id',
                'connections.child_id',
                'connections.connection_span_id',
                'parents.name as parent_name',
                'children.name as child_name',
            ])
            ->get();

        foreach ($connections as $connection) {
            $alreadyCorrect = DB::table('connections')
                ->where('type_id', 'features')
                ->where('parent_id', $connection->child_id)
                ->where('child_id', $connection->parent_id)
                ->where('id', '!=', $connection->id)
                ->exists();

            if ($alreadyCorrect) {
                continue;
            }

            DB::table('connections')->where('id', $connection->id)->update([
                'parent_id' => $connection->child_id,
                'child_id' => $connection->parent_id,
                'updated_at' => now(),
            ]);

            if ($connection->connection_span_id) {
                DB::table('spans')->where('id', $connection->connection_span_id)->update([
                    'name' => $connection->child_name.' features '.$connection->parent_name,
                    'updated_at' => now(),
                ]);
            }
        }
    }
};

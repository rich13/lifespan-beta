<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class SetContainsConnectionTest extends TestCase
{
    public function test_a_set_can_contain_a_band_and_the_band_can_still_be_updated(): void
    {
        $user = User::factory()->create();
        $set = Span::create([
            'name' => 'Starred',
            'type_id' => 'set',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'access_level' => 'private',
        ]);
        $band = Span::create([
            'name' => 'The Magnetic Fields',
            'type_id' => 'band',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'start_year' => 1989,
            'access_level' => 'private',
        ]);
        $album = Span::create([
            'name' => '69 Love Songs',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'access_level' => 'public',
            'metadata' => ['subtype' => 'album'],
        ]);

        $contains = ConnectionType::find('contains');
        $this->assertNotNull($contains);
        $this->assertTrue($contains->allowsConnection($set, $band));
        $this->assertFalse($contains->allowsConnection($album, $band));
        $this->assertContains('set', $contains->unrestrictedChildParentTypes());

        $connectionSpan = Span::create([
            'name' => 'Starred contains The Magnetic Fields',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'access_level' => 'private',
            'metadata' => ['timeless' => true],
        ]);
        Connection::create([
            'parent_id' => $set->id,
            'child_id' => $band->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $band->update([
            'metadata' => [
                'wikidata_id' => 'Q746013',
            ],
        ]);

        $this->assertSame('Q746013', $band->fresh()->metadata['wikidata_id']);
    }
}

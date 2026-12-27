<?php

namespace Tests\Unit;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ViewerCacheTest extends TestCase
{
    public function test_clearing_a_connection_cache_does_not_sweep_integer_user_ids(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $parent = Span::factory()->create([
            'type_id' => 'organisation',
            'name' => 'Transport for London',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
        ]);
        $child = Span::factory()->create([
            'type_id' => 'place',
            'name' => 'London',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
        ]);
        $connection = Connection::factory()->create([
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => 'located',
        ]);

        $forgotten = [];
        Cache::shouldReceive('forget')
            ->andReturnUsing(function (string $key) use (&$forgotten) {
                $forgotten[] = $key;

                return true;
            })
            ->atLeast()->once();

        $connection->clearTimelineCaches();
        $connection->clearSetCaches();

        $integerSweeps = array_values(array_filter(
            $forgotten,
            fn (string $key) => (bool) preg_match('/_[1-9]\d{0,3}$/', $key)
        ));

        $this->assertSame([], $integerSweeps);
        $this->assertContains("timeline_{$parent->id}_guest", $forgotten);
        $this->assertContains("timeline_{$parent->id}_{$user->id}", $forgotten);
        $this->assertContains("connections_all_v8_{$child->id}_{$user->id}", $forgotten);
        $this->assertLessThan(500, count($forgotten));
    }
}

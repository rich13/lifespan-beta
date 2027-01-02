<?php

namespace Tests\Feature;

use App\Models\Span;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SpanStateConstraintTest extends TestCase
{
    public function test_spans_reject_states_outside_placeholder_draft_and_complete(): void
    {
        $user = User::factory()->create();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('spans_state_check');

        Span::create([
            'name' => 'Invalid State Span',
            'type_id' => 'person',
            'start_year' => 1980,
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'published',
        ]);
    }

    public function test_span_versions_reject_states_outside_placeholder_draft_and_complete(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $span = Span::factory()->create([
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'start_year' => 1980,
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('span_versions_state_check');

        DB::table('span_versions')
            ->where('span_id', $span->id)
            ->update(['state' => 'published']);
    }

    public function test_allowed_span_states_can_be_saved(): void
    {
        $user = User::factory()->create();

        foreach (['placeholder', 'draft', 'complete'] as $state) {
            $span = Span::create([
                'name' => 'Allowed '.$state,
                'type_id' => 'person',
                'start_year' => $state === 'placeholder' ? null : 1980,
                'owner_id' => $user->id,
                'updater_id' => $user->id,
                'state' => $state,
            ]);

            $this->assertSame($state, $span->fresh()->state);
        }
    }
}

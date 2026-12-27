<?php

namespace Tests\Feature\Admin;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use App\Services\Admin\OntologyGraph;
use App\Services\Admin\SystemStatistics;
use Tests\TestCase;

class AdminInfoTest extends TestCase
{
    private User $admin;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->member = User::factory()->create(['is_admin' => false]);
    }

    public function test_info_pages_require_an_admin(): void
    {
        $this->actingAs($this->member)
            ->get(route('admin.info.statistics'))
            ->assertForbidden();

        $this->actingAs($this->member)
            ->get(route('admin.info.ontology'))
            ->assertForbidden();
    }

    public function test_info_index_opens_statistics(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.info.index'))
            ->assertRedirect(route('admin.info.statistics'));
    }

    public function test_statistics_page_lists_live_span_figures(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.info.statistics'))
            ->assertOk()
            ->assertSee('Average connections', false)
            ->assertSee('Spans by type', false)
            ->assertSee('Person', false)
            ->assertSee('id="admin-info-chart-spans"', false);
    }

    public function test_adding_a_residence_increases_the_connection_count(): void
    {
        $owner = $this->admin;
        $person = Span::factory()->create([
            'type_id' => 'person',
            'name' => 'Info Stats Person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
        ]);
        $place = Span::factory()->create([
            'type_id' => 'place',
            'name' => 'Info Stats Place',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'metadata' => [],
        ]);
        $connectionSpan = Span::factory()->create([
            'type_id' => 'connection',
            'name' => 'Info Stats Residence',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
        ]);

        $statistics = app(SystemStatistics::class);
        $before = $statistics->gather();

        Connection::factory()->create([
            'type_id' => 'residence',
            'parent_id' => $person->id,
            'child_id' => $place->id,
            'connection_span_id' => $connectionSpan->id,
        ]);

        $after = $statistics->gather();

        $this->assertSame($before['summary']['connections'] + 1, $after['summary']['connections']);
        $this->assertSame($this->livedInCount($before) + 1, $this->livedInCount($after));
        $this->assertGreaterThanOrEqual(1, $after['summary']['places_needing_geocoding']);
        $this->assertSame(['0', '1', '2–5', '6–20', '21+'], $after['charts']['degree_buckets']['labels']);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function livedInCount(array $report): int
    {
        $labels = $report['charts']['connections_by_type']['labels'];
        $index = array_search('lived in', $labels, true);
        if ($index === false) {
            return 0;
        }

        return (int) $report['charts']['connections_by_type']['values'][$index];
    }

    public function test_ontology_page_draws_the_live_residence_relationship(): void
    {
        $graph = app(OntologyGraph::class)->build();
        $residence = collect($graph['edges'])->first(function (array $edge) {
            return $edge['connection_type'] === 'residence'
                && $edge['source'] === 'person'
                && $edge['target'] === 'place';
        });

        $this->assertNotNull($residence);
        $this->assertSame('lived in', $residence['predicate']);
        $this->assertSame('was home to', $residence['inverse_predicate']);

        $this->actingAs($this->admin)
            ->get(route('admin.info.ontology'))
            ->assertOk()
            ->assertSee('lived in', false)
            ->assertSee('was home to', false)
            ->assertSee('id="admin-info-diagram"', false)
            ->assertSee('data-node-id="person"', false)
            ->assertSee('data-connection-type="residence"', false);
    }

    public function test_admin_dashboard_links_to_the_info_section(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('data-group="info"', false)
            ->assertSee(route('admin.info.statistics'), false)
            ->assertSee(route('admin.info.ontology'), false);
    }
}

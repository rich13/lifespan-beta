<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use App\Services\Ai\SchemaGuidedImproveBrief;
use App\Services\Import\Connections\ConnectionImporter;
use App\Services\MicroStoryService;
use App\Services\YamlSpanService;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PartOfConnectionTest extends TestCase
{
    protected bool $requiresPerTestIsolation = true;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        $this->actingAs($this->user);
    }

    public function test_london_underground_can_belong_to_two_parents_in_turn(): void
    {
        $underground = $this->organisation('London Underground Limited', 1985);
        $regional = $this->organisation('London Regional Transport', 1984);
        $transport = $this->organisation('Transport for London', 2000);

        $this->partOf($underground, $regional, 1985, 2003, 7, 15);
        $this->partOf($underground, $transport, 2003, null, 7, 15);

        $this->assertSame(2, Connection::where('type_id', 'part_of')->where('parent_id', $underground->id)->count());

        $regionalConnection = $this->connectionBetween($underground, $regional);
        $transportConnection = $this->connectionBetween($underground, $transport);

        $this->assertSame('London Underground Limited was part of London Regional Transport', $regionalConnection->connectionSpan->name);
        $this->assertSame('London Underground Limited was part of Transport for London', $transportConnection->connectionSpan->name);
        $this->assertSame(2003, $regionalConnection->connectionSpan->end_year);
        $this->assertSame(7, $regionalConnection->connectionSpan->end_month);
        $this->assertSame(15, $regionalConnection->connectionSpan->end_day);
        $this->assertNull($transportConnection->connectionSpan->end_year);

        $stories = app(MicroStoryService::class);
        $fromThePart = strip_tags($stories->generateConnectionStory($transportConnection, $underground->id));
        $fromTheWhole = strip_tags($stories->generateConnectionStory($transportConnection, $transport->id));

        $this->assertStringContainsString('were part of', $fromThePart);
        $this->assertStringContainsString('Transport for London', $fromThePart);
        $this->assertStringContainsString('included', $fromTheWhole);
        $this->assertStringContainsString('London Underground Limited', $fromTheWhole);

        $this->get(route('spans.show', $underground))
            ->assertOk()
            ->assertSee('was part of')
            ->assertSee('London Regional Transport')
            ->assertSee('Transport for London');

        $this->get(route('spans.show', $transport))
            ->assertOk()
            ->assertSee('London Underground Limited')
            ->assertSee('was part of');

        $datedPage = $this->get(route('spans.at-date', ['span' => $underground, 'date' => '1990-01-01']));
        $datedPage->assertOk()
            ->assertSee('was part of')
            ->assertSee('London Regional Transport');
        $this->assertStringContainsString(
            'London Regional Transport',
            $this->connectionsAtDateHtml($datedPage->getContent())
        );
        $this->assertStringNotContainsString(
            'Transport for London',
            $this->connectionsAtDateHtml($datedPage->getContent())
        );

        $this->get(route('spans.at-date', ['span' => $transport, 'date' => '2010-01-01']))
            ->assertOk()
            ->assertSee('included')
            ->assertSee('London Underground Limited');
    }

    public function test_an_organisation_can_have_two_parents_at_once_and_rejoin_one_later(): void
    {
        $underground = $this->organisation('London Underground Limited', 1985);
        $regional = $this->organisation('London Regional Transport', 1984);
        $transport = $this->organisation('Transport for London', 2000);

        $this->partOf($underground, $regional, 1985, 1995);
        $this->partOf($underground, $transport, 1990, 2000);

        $this->assertSame(2, Connection::where('parent_id', $underground->id)->where('type_id', 'part_of')->count());

        $this->partOf($underground, $regional, 2005, 2010);

        $this->assertSame(2, Connection::where('parent_id', $underground->id)->where('child_id', $regional->id)->where('type_id', 'part_of')->count());
    }

    public function test_the_same_parent_cannot_overlap(): void
    {
        $underground = $this->organisation('London Underground Limited', 1985);
        $regional = $this->organisation('London Regional Transport', 1984);

        $this->partOf($underground, $regional, 1985, 2003, 7, 15);

        $response = $this->postJson('/api/connections/create', [
            'type' => 'part_of',
            'parent_id' => $underground->id,
            'child_id' => $regional->id,
            'direction' => 'forward',
            'state' => 'complete',
            'connection_year' => 2000,
            'connection_month' => 1,
            'connection_day' => 1,
            'connection_end_year' => 2010,
            'connection_end_month' => 1,
            'connection_end_day' => 1,
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Connection dates overlap with an existing connection');
        $this->assertSame(1, Connection::where('parent_id', $underground->id)->where('child_id', $regional->id)->count());
    }

    public function test_part_of_rejects_anything_other_than_an_organisation(): void
    {
        $person = Span::create([
            'name' => 'A Person',
            'type_id' => 'person',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => 1950,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'private_individual'],
        ]);
        $transport = $this->organisation('Transport for London', 2000);

        $response = $this->postJson('/api/connections/create', [
            'type' => 'part_of',
            'parent_id' => $person->id,
            'child_id' => $transport->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ]);

        $response->assertStatus(422);
        $this->assertSame(0, Connection::where('type_id', 'part_of')->count());

        $importer = new ConnectionImporter($this->user);
        $this->expectException(\InvalidArgumentException::class);
        $importer->createConnection($person, $transport, 'part_of');
    }

    public function test_yaml_import_and_export_keep_the_direction(): void
    {
        $underground = $this->organisation('London Underground Limited', 1985);
        $this->organisation('London Regional Transport', 1984);
        $transport = $this->organisation('Transport for London', 2000);

        $yaml = app(YamlSpanService::class);
        $yaml->updateConnections($underground, [
            'part_of' => [
                [
                    'name' => 'London Regional Transport',
                    'type' => 'organisation',
                    'start' => '1985',
                    'end' => '2003-07-15',
                ],
                [
                    'name' => 'Transport for London',
                    'type' => 'organisation',
                    'start' => '2003-07-15',
                ],
            ],
        ]);

        $exportedFromThePart = $yaml->spanToYaml($underground->fresh());
        $exportedFromTheWhole = $yaml->spanToYaml($transport->fresh());

        $this->assertStringContainsString('part_of:', $exportedFromThePart);
        $this->assertStringContainsString('London Regional Transport', $exportedFromThePart);
        $this->assertStringContainsString('Transport for London', $exportedFromThePart);
        $this->assertStringNotContainsString('part_of_incoming:', $exportedFromThePart);

        $this->assertStringContainsString('part_of_incoming:', $exportedFromTheWhole);
        $this->assertStringContainsString('London Underground Limited', $exportedFromTheWhole);
        $this->assertStringNotContainsString("\n  part_of:", $exportedFromTheWhole);

        $stored = Connection::where('type_id', 'part_of')->where('child_id', $transport->id)->first();
        $this->assertNotNull($stored);
        $this->assertSame($underground->id, $stored->parent_id);
        $this->assertSame(2003, $stored->connectionSpan->start_year);
        $this->assertSame(7, $stored->connectionSpan->start_month);
        $this->assertSame(15, $stored->connectionSpan->start_day);

        $division = $this->organisation('London Underground Engineering', 2010);
        $yaml->updateConnections($transport, [
            'part_of_incoming' => [
                [
                    'name' => 'London Underground Engineering',
                    'type' => 'organisation',
                    'start' => '2010',
                ],
            ],
        ]);

        $fromTheWhole = Connection::where('type_id', 'part_of')
            ->where('parent_id', $division->id)
            ->where('child_id', $transport->id)
            ->first();
        $this->assertNotNull($fromTheWhole);
        $this->assertSame('London Underground Engineering was part of Transport for London', $fromTheWhole->connectionSpan->name);
    }

    public function test_yaml_can_record_a_rejoin_and_drops_an_overlap(): void
    {
        $underground = $this->organisation('London Underground Limited', 1985);
        $regional = $this->organisation('London Regional Transport', 1984);
        $yaml = app(YamlSpanService::class);

        $yaml->updateConnections($underground, [
            'part_of' => [
                [
                    'name' => 'London Regional Transport',
                    'type' => 'organisation',
                    'start' => '1985',
                    'end' => '1990',
                ],
                [
                    'name' => 'London Regional Transport',
                    'type' => 'organisation',
                    'start' => '2000',
                    'end' => '2005',
                ],
            ],
        ]);

        $this->assertSame(2, $this->connectionsBetween($underground, $regional));

        $yaml->updateConnections($underground, [
            'part_of' => [
                [
                    'name' => 'London Regional Transport',
                    'type' => 'organisation',
                    'start' => '2003',
                    'end' => '2008',
                ],
            ],
        ]);

        $this->assertSame(2, $this->connectionsBetween($underground, $regional));
    }

    public function test_the_type_is_offered_for_organisations_and_described_to_the_editor(): void
    {
        $type = ConnectionType::where('type', 'part_of')->first();
        $this->assertNotNull($type);
        $this->assertSame('was part of', $type->forward_predicate);
        $this->assertSame('included', $type->inverse_predicate);
        $this->assertSame('non_overlapping', $type->constraint_type);
        $this->assertSame(['organisation', 'thing', 'project', 'journey', 'event'], $type->getAllowedSubjectTypes());
        $this->assertSame(['organisation', 'project', 'journey'], $type->getAllowedObjectTypes());
        $this->assertSame(['infrastructure', 'vehicle', 'device'], $type->allowedSubtypes('thing', 'parent'));

        $forward = $this->getJson('/api/connection-types?span_type=organisation&mode=forward')->assertOk()->json();
        $reverse = $this->getJson('/api/connection-types?span_type=organisation&mode=reverse')->assertOk()->json();
        $people = $this->getJson('/api/connection-types?span_type=person&mode=forward')->assertOk()->json();

        $this->assertTrue(collect($forward)->contains(fn ($row) => $row['type'] === 'part_of' && $row['forward_predicate'] === 'was part of'));
        $this->assertTrue(collect($reverse)->contains(fn ($row) => $row['type'] === 'part_of' && $row['inverse_predicate'] === 'included'));
        $this->assertFalse(collect($people)->contains(fn ($row) => $row['type'] === 'part_of'));

        $brief = (new SchemaGuidedImproveBrief())->systemPrompt('organisation');
        $this->assertStringContainsString('connections.part_of:', $brief);
        $this->assertStringContainsString('was part of', $brief);
        $this->assertStringContainsString('connections.part_of_incoming:', $brief);
        $this->assertStringContainsString('included', $brief);
        $this->assertStringContainsString('A thing must have subtype infrastructure, vehicle, device.', $brief);

        $thingBrief = (new SchemaGuidedImproveBrief())->systemPrompt('thing');
        $this->assertStringContainsString('connections.part_of:', $thingBrief);
        $this->assertStringContainsString('This span must have subtype infrastructure, vehicle, device.', $thingBrief);
        $this->assertStringContainsString('connections.has_geometry:', $thingBrief);
        $this->assertStringContainsString('Do not invent coordinates.', $thingBrief);
    }

    public function test_an_infrastructure_thing_can_be_part_of_an_organisation(): void
    {
        $line = $this->thing('Victoria line', 'infrastructure');
        $underground = $this->organisation('London Underground', 1863);

        $this->partOf($line, $underground, 1968, null, 9, 1);

        $connection = $this->connectionBetween($line, $underground);
        $this->assertSame('Victoria line was part of London Underground', $connection->connectionSpan->name);

        $offered = $this->getJson('/api/connection-types?span_type=thing&subtype=infrastructure&mode=forward')->assertOk()->json();
        $this->assertTrue(collect($offered)->contains(fn ($row) => $row['type'] === 'part_of'));
        $this->assertTrue(collect($offered)->contains(fn ($row) => $row['type'] === 'has_geometry'));

        $albumTypes = $this->getJson('/api/connection-types?span_type=thing&subtype=album&mode=forward')->assertOk()->json();
        $this->assertFalse(collect($albumTypes)->contains(fn ($row) => $row['type'] === 'part_of'));
        $this->assertFalse(collect($albumTypes)->contains(fn ($row) => $row['type'] === 'has_geometry'));

        $unspecified = $this->getJson('/api/connection-types?span_type=thing&mode=forward')->assertOk()->json();
        $this->assertFalse(collect($unspecified)->contains(fn ($row) => $row['type'] === 'part_of'));
    }

    public function test_a_thing_that_is_not_infrastructure_cannot_be_part_of_an_organisation(): void
    {
        $album = $this->thing('Abbey Road', 'album');
        $label = $this->organisation('Apple Records', 1968);

        $response = $this->postJson('/api/connections/create', [
            'type' => 'part_of',
            'parent_id' => $album->id,
            'child_id' => $label->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ]);

        $response->assertStatus(422);
        $response->assertJsonPath('message', 'Abbey Road has subtype album, and a thing subject of part_of must have subtype infrastructure, vehicle, device.');
        $this->assertSame(0, Connection::where('type_id', 'part_of')->count());
    }

    public function test_a_vehicle_or_device_can_be_part_of_an_organisation(): void
    {
        $ship = $this->thing('HMS Endeavour', 'vehicle');
        $navy = $this->organisation('Royal Navy', 1660);
        $this->partOf($ship, $navy, 1768, 1778, 3);

        $connection = $this->connectionBetween($ship, $navy);
        $this->assertSame('HMS Endeavour was part of Royal Navy', $connection->connectionSpan->name);
        $this->assertSame(1768, $connection->connectionSpan->start_year);
        $this->assertSame(1778, $connection->connectionSpan->end_year);

        $telescope = $this->thing('Lovell Telescope', 'device');
        $university = $this->organisation('University of Manchester', 1824);
        $this->partOf($telescope, $university, 1957);

        $this->assertSame(
            'Lovell Telescope was part of University of Manchester',
            $this->connectionBetween($telescope, $university)->connectionSpan->name
        );

        $vehicles = $this->getJson('/api/connection-types?span_type=thing&subtype=vehicle&mode=forward')->assertOk()->json();
        $devices = $this->getJson('/api/connection-types?span_type=thing&subtype=device&mode=forward')->assertOk()->json();
        $this->assertTrue(collect($vehicles)->contains(fn ($row) => $row['type'] === 'part_of'));
        $this->assertTrue(collect($devices)->contains(fn ($row) => $row['type'] === 'part_of'));
    }

    public function test_yaml_imports_part_of_for_an_infrastructure_thing(): void
    {
        $line = $this->thing('Victoria line', 'infrastructure');
        $this->organisation('London Underground', 1863);

        app(YamlSpanService::class)->updateConnections($line, [
            'part_of' => [
                [
                    'name' => 'London Underground',
                    'type' => 'organisation',
                    'start' => '1968-09-01',
                ],
            ],
        ]);

        $stored = Connection::where('type_id', 'part_of')->where('parent_id', $line->id)->first();
        $this->assertNotNull($stored);
        $this->assertSame('London Underground', $stored->child->name);
        $this->assertSame(1968, $stored->connectionSpan->start_year);
        $this->assertSame(9, $stored->connectionSpan->start_month);
        $this->assertSame(1, $stored->connectionSpan->start_day);
    }

    public function test_yaml_effect_preview_orients_an_infrastructure_thing_as_the_part(): void
    {
        $underground = $this->organisation('London Underground', 1863);
        $service = app(YamlSpanService::class);

        $created = $service->summariseCreationEffects([
            'name' => 'Victoria line',
            'type' => 'thing',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'infrastructure'],
            'connections' => [
                'part_of' => [[
                    'name' => 'London Underground',
                    'type' => 'organisation',
                    'start' => '1968-09-01',
                ]],
            ],
        ]);

        $createdCard = collect(array_merge($created['created'], $created['updated']))
            ->firstWhere('role', 'connection_target')['card'];
        $this->assertSame('Victoria line', $createdCard['subject']['name']);
        $this->assertSame('London Underground', $createdCard['object']['name']);
        $this->assertSame('was part of', $createdCard['predicate']['label']);

        $this->thing('Victoria line', 'infrastructure');
        $updated = $service->summariseSpanEffects($underground, [
            'connections' => [
                'part_of' => [[
                    'name' => 'Victoria line',
                    'type' => 'thing',
                ]],
            ],
        ]);

        $updatedCard = collect($updated['updated'])->firstWhere('role', 'connection_target')['card'];
        $this->assertSame('Victoria line', $updatedCard['subject']['name']);
        $this->assertSame('London Underground', $updatedCard['object']['name']);
        $this->assertSame('was part of', $updatedCard['predicate']['label']);
    }

    public function test_the_subtype_cannot_change_while_a_part_of_connection_depends_on_it(): void
    {
        $line = $this->thing('Victoria line', 'infrastructure');
        $underground = $this->organisation('London Underground', 1863);
        $this->partOf($line, $underground, 1968);

        $line->metadata = ['subtype' => 'album'];

        try {
            $line->save();
            $this->fail('Expected ValidationException was not thrown');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('London Underground', $e->errors()['metadata.subtype'][0]);
        }

        $this->assertSame('infrastructure', $line->fresh()->subtype);
    }

    public function test_an_infrastructure_thing_can_have_line_geometry_and_another_thing_cannot(): void
    {
        $line = $this->thing('Victoria line', 'infrastructure');
        $album = $this->thing('Abbey Road', 'album');
        $geometry = Span::create([
            'name' => 'Victoria line route',
            'type_id' => 'geometry',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => [
                'subtype' => 'line',
                'timeless' => true,
                'geojson' => [
                    'type' => 'LineString',
                    'coordinates' => [[-0.14, 51.49], [-0.02, 51.58]],
                ],
            ],
        ]);

        $this->postJson('/api/connections/create', [
            'type' => 'has_geometry',
            'parent_id' => $line->id,
            'child_id' => $geometry->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ])->assertOk();

        $this->assertSame(1, Connection::where('type_id', 'has_geometry')->where('parent_id', $line->id)->count());

        $this->postJson('/api/connections/create', [
            'type' => 'has_geometry',
            'parent_id' => $album->id,
            'child_id' => $geometry->id,
            'direction' => 'forward',
            'state' => 'placeholder',
        ])->assertStatus(422);
    }

    public function test_the_database_rejects_an_overlapping_pair(): void
    {
        $underground = $this->organisation('London Underground Limited', 1985);
        $regional = $this->organisation('London Regional Transport', 1984);
        $first = $this->connectionSpan($underground, $regional, 1985, 2000);
        $second = $this->connectionSpan($underground, $regional, 1990, 2010);

        Connection::create([
            'parent_id' => $underground->id,
            'child_id' => $regional->id,
            'type_id' => 'part_of',
            'connection_span_id' => $first->id,
        ]);

        try {
            Connection::create([
                'parent_id' => $underground->id,
                'child_id' => $regional->id,
                'type_id' => 'part_of',
                'connection_span_id' => $second->id,
            ]);
            $this->fail('Expected QueryException was not thrown');
        } catch (QueryException $e) {
            $this->assertStringContainsString('Connection dates overlap with an existing connection', $e->getMessage());
        }
    }

    private function thing(string $name, string $subtype): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'thing',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => $subtype],
        ]);
    }

    private function organisation(string $name, int $startYear): Span
    {
        return Span::create([
            'name' => $name,
            'type_id' => 'organisation',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => $startYear,
            'access_level' => 'public',
            'state' => 'complete',
            'metadata' => ['subtype' => 'transport'],
        ]);
    }

    private function partOf(Span $part, Span $whole, int $startYear, ?int $endYear = null, ?int $startMonth = null, ?int $startDay = null): void
    {
        $payload = [
            'type' => 'part_of',
            'parent_id' => $part->id,
            'child_id' => $whole->id,
            'direction' => 'forward',
            'state' => 'complete',
            'connection_year' => $startYear,
        ];
        if ($startMonth) {
            $payload['connection_month'] = $startMonth;
        }
        if ($startDay) {
            $payload['connection_day'] = $startDay;
        }
        if ($endYear) {
            $payload['connection_end_year'] = $endYear;
            if ($startMonth) {
                $payload['connection_end_month'] = $startMonth;
            }
            if ($startDay) {
                $payload['connection_end_day'] = $startDay;
            }
        }

        $response = $this->postJson('/api/connections/create', $payload);
        $response->assertOk();
    }

    private function connectionsAtDateHtml(string $html): string
    {
        $start = strpos($html, 'data-connections-at-date-card');
        $end = strpos($html, 'data-nearby-moments-card');
        if ($start === false || $end === false || $end <= $start) {
            $this->fail('The dated span page did not render the connections card.');
        }

        return substr($html, $start, $end - $start);
    }

    private function connectionBetween(Span $part, Span $whole): Connection
    {
        return Connection::where('parent_id', $part->id)
            ->where('child_id', $whole->id)
            ->where('type_id', 'part_of')
            ->firstOrFail();
    }

    private function connectionsBetween(Span $part, Span $whole): int
    {
        return Connection::where('parent_id', $part->id)
            ->where('child_id', $whole->id)
            ->where('type_id', 'part_of')
            ->count();
    }

    private function connectionSpan(Span $part, Span $whole, int $startYear, int $endYear): Span
    {
        return Span::create([
            'name' => "{$part->name} was part of {$whole->name}",
            'type_id' => 'connection',
            'owner_id' => $this->user->id,
            'updater_id' => $this->user->id,
            'start_year' => $startYear,
            'end_year' => $endYear,
            'access_level' => 'public',
            'state' => 'complete',
        ]);
    }
};

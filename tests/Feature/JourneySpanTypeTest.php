<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\SpanType;
use App\Models\User;
use App\Services\Ai\SchemaGuidedImproveBrief;
use App\Services\Import\Connections\ConnectionImporter;
use Tests\TestCase;

class JourneySpanTypeTest extends TestCase
{
    public function test_journey_type_and_route_connections_exist_after_migration(): void
    {
        $journey = SpanType::query()->where('type_id', 'journey')->first();
        $this->assertNotNull($journey);
        $this->assertSame('Journey', $journey->name);
        $this->assertSame('Movement through a sequence of places over a bounded period', $journey->description);
        $this->assertEqualsCanonicalizing(
            ['voyage', 'overland', 'flight', 'spaceflight'],
            $journey->getSubtypeOptions()
        );
        $this->assertArrayHasKey('outcome', $journey->getMetadataSchema());

        $this->assertNull(ConnectionType::query()->where('type', 'departed_from')->first());
        $this->assertNull(ConnectionType::query()->where('type', 'arrived_at')->first());
        $this->assertNull(ConnectionType::query()->where('type', 'stopped_at')->first());

        $travel = ConnectionType::query()->where('type', 'travel')->first();
        $this->assertNotNull($travel);
        $this->assertContains('person', $travel->getAllowedSubjectTypes());
        $this->assertContains('journey', $travel->getAllowedSubjectTypes());
        $this->assertSame(['place'], $travel->getAllowedObjectTypes());

        $aboard = ConnectionType::query()->where('type', 'aboard')->first();
        $this->assertNotNull($aboard);
        $this->assertSame('used', $aboard->forward_predicate);
        $this->assertSame('was used by', $aboard->inverse_predicate);

        $participation = ConnectionType::query()->where('type', 'participation')->first();
        $this->assertContains('journey', $participation->getAllowedObjectTypes());

        $features = ConnectionType::query()->where('type', 'features')->first();
        $this->assertContains('journey', $features->getAllowedObjectTypes());
    }

    public function test_a_journey_can_be_part_of_a_project_and_not_of_an_organisation(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $flight = $this->journey($user, 'Apollo 11');
        $apollo = Span::factory()->create([
            'name' => 'Apollo',
            'type_id' => 'project',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'programme'],
        ]);
        $nasa = Span::factory()->create([
            'name' => 'NASA',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'agency'],
        ]);

        $importer = new ConnectionImporter($user);
        $importer->createConnection($flight, $apollo, 'part_of');
        $this->assertSame(1, Connection::where('type_id', 'part_of')->where('parent_id', $flight->id)->where('child_id', $apollo->id)->count());

        $this->expectException(\InvalidArgumentException::class);
        $importer->createConnection($flight, $nasa, 'part_of');
    }

    public function test_a_person_can_participate_in_a_journey_and_it_can_travel_to_a_place(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $flight = $this->journey($user, 'Apollo 11');
        $person = Span::factory()->create([
            'name' => 'Neil Armstrong',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'public_figure'],
        ]);
        $place = Span::factory()->create([
            'name' => 'Kennedy Space Center',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'building_property'],
        ]);
        $vehicle = Span::factory()->create([
            'name' => 'Columbia',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'vehicle'],
        ]);

        $importer = new ConnectionImporter($user);
        $moon = Span::factory()->create([
            'name' => 'Moon',
            'type_id' => 'place',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'celestial_body'],
        ]);

        $importer = new ConnectionImporter($user);
        $importer->createConnection($person, $flight, 'participation');
        $importer->createConnection($flight, $place, 'travel');
        $importer->createConnection($flight, $moon, 'travel');
        $importer->createConnection($person, $moon, 'travel');
        $importer->createConnection($flight, $vehicle, 'aboard');

        $this->assertSame(1, Connection::where('type_id', 'participation')->where('parent_id', $person->id)->where('child_id', $flight->id)->count());
        $this->assertSame(1, Connection::where('type_id', 'travel')->where('parent_id', $flight->id)->where('child_id', $place->id)->count());
        $this->assertSame(1, Connection::where('type_id', 'travel')->where('parent_id', $flight->id)->where('child_id', $moon->id)->count());
        $this->assertSame(1, Connection::where('type_id', 'travel')->where('parent_id', $person->id)->where('child_id', $moon->id)->count());
        $this->assertSame(1, Connection::where('type_id', 'aboard')->where('parent_id', $flight->id)->where('child_id', $vehicle->id)->count());
    }

    public function test_aboard_rejects_a_thing_that_is_not_a_vehicle(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $flight = $this->journey($user, 'Apollo 11');
        $book = Span::factory()->create([
            'name' => 'A Book',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'metadata' => ['subtype' => 'book'],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        (new ConnectionImporter($user))->createConnection($flight, $book, 'aboard');
    }

    public function test_schema_guided_brief_describes_the_route_and_the_programme(): void
    {
        $brief = (new SchemaGuidedImproveBrief())->systemPrompt('journey');

        $this->assertStringContainsString('metadata.subtype', $brief);
        $this->assertStringContainsString('spaceflight', $brief);
        $this->assertStringContainsString('connections.travel', $brief);
        $this->assertStringNotContainsString('connections.departed_from', $brief);
        $this->assertStringNotContainsString('connections.arrived_at', $brief);
        $this->assertStringNotContainsString('connections.stopped_at', $brief);
        $this->assertStringContainsString('connections.aboard', $brief);
        $this->assertStringContainsString('vehicle', $brief);
        $this->assertStringContainsString('connections.part_of', $brief);
        $this->assertStringContainsString('project', $brief);
        $this->assertStringContainsString('connections.participation_incoming', $brief);
        $this->assertStringContainsString('celestial_body', $brief);
        $this->assertStringContainsString('Incoming groups are as important as outgoing groups.', $brief);
        $this->assertStringNotContainsString('astronaut', $brief);
        $this->assertStringNotContainsString('The other span\'s type must be one of: organisation', $brief);

        $user = User::factory()->create();
        $this->actingAs($user);
        $this->get(route('spans.improve', $this->journey($user, 'Apollo 11')))
            ->assertStatus(200)
            ->assertSee('Schema-guided trial', false);
    }

    private function journey(User $user, string $name): Span
    {
        return Span::factory()->create([
            'name' => $name,
            'type_id' => 'journey',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'start_year' => 1969,
            'access_level' => 'public',
            'state' => 'placeholder',
            'metadata' => ['subtype' => 'spaceflight'],
        ]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\ConnectionType;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class BandEmploymentConnectionTest extends TestCase
{
    public function test_people_are_members_of_bands_rather_than_employed_by_them(): void
    {
        $user = User::factory()->create();
        $person = $this->person($user);
        $band = $this->band($user);
        $organisation = Span::create([
            'name' => 'Island Records',
            'type_id' => 'organisation',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'start_year' => 1959,
            'access_level' => 'public',
        ]);

        $employment = ConnectionType::find('employment');
        $membership = ConnectionType::find('membership');
        $this->assertNotNull($employment);
        $this->assertNotNull($membership);
        $this->assertFalse($employment->allowsConnection($person, $band));
        $this->assertTrue($employment->allowsConnection($person, $organisation));
        $this->assertTrue($membership->allowsConnection($person, $band));
        $this->assertNotContains('band', $employment->getAllowedObjectTypes());

        $this->expectException(\InvalidArgumentException::class);
        $this->connect($person, $band, 'employment', $user);
    }

    public function test_a_band_with_a_mistaken_employment_connection_can_still_be_updated(): void
    {
        $user = User::factory()->create();
        $person = $this->person($user);
        $band = $this->band($user);
        $this->insertUncheckedConnection($person, $band, 'employment', $user);

        $band->update([
            'metadata' => [
                'wikidata_id' => 'Q192668',
            ],
        ]);

        $this->assertSame('Q192668', $band->fresh()->metadata['wikidata_id']);
        $this->assertTrue(
            Connection::where('parent_id', $person->id)
                ->where('child_id', $band->id)
                ->where('type_id', 'employment')
                ->exists()
        );
    }

    public function test_a_band_member_can_still_be_updated(): void
    {
        $user = User::factory()->create();
        $person = $this->person($user);
        $band = $this->band($user);
        $this->connect($person, $band, 'membership', $user);

        $band->update([
            'metadata' => [
                'wikidata_id' => 'Q192668',
            ],
        ]);

        $this->assertSame('Q192668', $band->fresh()->metadata['wikidata_id']);
    }

    private function person(User $user): Span
    {
        return Span::create([
            'name' => 'Jarvis Cocker',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'start_year' => 1963,
            'access_level' => 'private',
            'metadata' => ['subtype' => 'public_figure'],
        ]);
    }

    private function band(User $user): Span
    {
        return Span::create([
            'name' => 'Pulp',
            'type_id' => 'band',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'complete',
            'start_year' => 1978,
            'access_level' => 'private',
        ]);
    }

    private function connect(Span $parent, Span $child, string $typeId, User $user): void
    {
        $connectionSpan = Span::create([
            'name' => $parent->name . ' ' . $typeId . ' ' . $child->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'access_level' => 'private',
        ]);

        Connection::create([
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $typeId,
            'connection_span_id' => $connectionSpan->id,
        ]);
    }

    private function insertUncheckedConnection(Span $parent, Span $child, string $typeId, User $user): void
    {
        $connectionSpan = Span::create([
            'name' => $parent->name . ' ' . $typeId . ' ' . $child->name,
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'state' => 'placeholder',
            'access_level' => 'private',
        ]);

        DB::table('connections')->insert([
            'id' => (string) Str::uuid(),
            'parent_id' => $parent->id,
            'child_id' => $child->id,
            'type_id' => $typeId,
            'connection_span_id' => $connectionSpan->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

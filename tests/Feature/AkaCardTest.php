<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class AkaCardTest extends TestCase
{
    public function test_band_lists_a_former_name_beside_its_own_name(): void
    {
        $owner = User::factory()->create();
        $band = Span::factory()->public()->create([
            'name' => 'Radiohead',
            'type_id' => 'band',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1985,
            'start_month' => null,
            'start_day' => null,
            'start_precision' => 'year',
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => null,
        ]);
        $this->connectName($band, 'On a Friday', 'former_name', 1985, 1991, $owner);

        $show = $this->get(route('spans.show', ['subject' => $band->slug]));
        $show->assertOk();
        $show->assertSee('data-aka-card', false);
        $show->assertSeeInOrder([
            'Also Known As',
            'Radiohead',
            'Current',
            '1985',
            'present',
            'On a Friday',
            'Former name',
            '1991',
        ]);
        $show->assertDontSee('Birth Name');

        $experimental = $this->get(route('spans.experimental.show', ['spanSlug' => $band->slug]));
        $experimental->assertOk();
        $experimental->assertSee('data-aka-card', false);
        $experimental->assertSee('data-card-id="aka"', false);
        $experimental->assertSeeInOrder([
            'On a Friday',
            'Former name',
        ]);
        $experimental->assertDontSee('Birth Name');
    }

    public function test_person_stored_name_stays_a_birth_name(): void
    {
        $owner = User::factory()->create();
        $person = Span::factory()->public()->create([
            'name' => 'Ada Lovelace',
            'type_id' => 'person',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => 1815,
            'start_month' => null,
            'start_day' => null,
            'start_precision' => 'year',
            'end_year' => 1852,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => 'year',
        ]);
        $this->connectName($person, 'Ada King', 'married_name', 1835, 1852, $owner);

        $response = $this->get(route('spans.show', ['subject' => $person->slug]));

        $response->assertOk();
        $response->assertSee('data-aka-card', false);
        $response->assertSeeInOrder([
            'Ada Lovelace',
            'Birth Name',
            '1815',
            '1835',
            'Ada King',
            'Married name',
        ]);
    }

    private function connectName(Span $span, string $name, string $subtype, int $startYear, int $endYear, User $owner): void
    {
        $nameSpan = Span::factory()->public()->create([
            'name' => $name,
            'type_id' => 'name',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'metadata' => ['subtype' => $subtype],
            'state' => 'placeholder',
            'start_year' => null,
            'start_month' => null,
            'start_day' => null,
            'end_year' => null,
            'end_month' => null,
            'end_day' => null,
        ]);
        $connectionSpan = Span::factory()->public()->create([
            'name' => $span->name.' has name '.$name,
            'type_id' => 'connection',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'start_year' => $startYear,
            'start_month' => null,
            'start_day' => null,
            'start_precision' => 'year',
            'end_year' => $endYear,
            'end_month' => null,
            'end_day' => null,
            'end_precision' => 'year',
        ]);

        Connection::factory()->create([
            'parent_id' => $span->id,
            'child_id' => $nameSpan->id,
            'type_id' => 'has_name',
            'connection_span_id' => $connectionSpan->id,
        ]);
    }
}

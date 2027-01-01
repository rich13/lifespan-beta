<?php

namespace Tests\Feature;

use App\Models\Connection;
use App\Models\Moment;
use App\Models\MomentRebuild;
use App\Models\Span;
use App\Models\User;
use Tests\TestCase;

class PrepareEchoDeployTest extends TestCase
{
    public function test_prepare_deploy_creates_empty_collections_and_stores_missing_moments(): void
    {
        $user = User::factory()->create();
        $person = Span::create([
            'name' => 'Deploy Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1980,
            'start_month' => 4,
            'start_day' => 12,
            'end_year' => 2020,
            'end_month' => 6,
            'end_day' => 3,
        ])->fresh();

        Moment::query()->where('subject_id', $person->id)->delete();
        MomentRebuild::query()->where('subject_id', $person->id)->delete();

        $this->artisan('echoes:prepare-deploy')->assertSuccessful();

        $echoCollection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Echo moments')
            ->first();
        $starterCollection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Starter moments')
            ->first();

        $this->assertNotNull($echoCollection);
        $this->assertNotNull($starterCollection);
        $this->assertSame(0, Connection::query()->where('parent_id', $echoCollection->id)->where('type_id', 'contains')->count());
        $this->assertSame(0, Connection::query()->where('parent_id', $starterCollection->id)->where('type_id', 'contains')->count());
        $this->assertTrue(MomentRebuild::query()->where('subject_id', $person->id)->exists());
        $this->assertTrue(
            Moment::query()
                ->where('subject_id', $person->id)
                ->where('relation', 'death')
                ->exists()
        );
    }

    public function test_later_prepare_deploy_leaves_stored_moments_and_collection_items_alone(): void
    {
        $user = User::factory()->create();
        $person = Span::create([
            'name' => 'Kept Person',
            'type_id' => 'person',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1976,
            'start_month' => 2,
            'start_day' => 13,
            'end_year' => 2024,
            'end_month' => 1,
            'end_day' => 1,
        ])->fresh();

        $this->artisan('echoes:prepare-deploy')->assertSuccessful();

        $echoCollection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', 'Echo moments')
            ->first();
        $album = Span::create([
            'name' => 'Kept Album',
            'type_id' => 'thing',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'start_year' => 1997,
            'start_month' => 4,
            'start_day' => 27,
            'metadata' => ['subtype' => 'album'],
        ]);
        $connectionSpan = Span::create([
            'name' => 'Echo moments contains Kept Album',
            'type_id' => 'connection',
            'owner_id' => $user->id,
            'updater_id' => $user->id,
            'access_level' => 'public',
            'metadata' => ['timeless' => true],
        ]);
        Connection::create([
            'parent_id' => $echoCollection->id,
            'child_id' => $album->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $rebuild = MomentRebuild::query()->where('subject_id', $person->id)->first();
        $momentIds = Moment::query()->where('subject_id', $person->id)->orderBy('id')->pluck('id')->all();
        $keptFingerprint = 'kept-fingerprint-for-deploy-test';
        $keptMoment = Moment::query()->where('subject_id', $person->id)->orderBy('id')->first();
        $this->assertNotNull($keptMoment);
        $keptMoment->update(['fingerprint' => $keptFingerprint]);

        $this->artisan('echoes:prepare-deploy')->assertSuccessful();

        $this->assertSame(
            $rebuild->rebuilt_at?->toDateTimeString(),
            MomentRebuild::query()->where('subject_id', $person->id)->first()?->rebuilt_at?->toDateTimeString()
        );
        $this->assertSame(
            $momentIds,
            Moment::query()->where('subject_id', $person->id)->orderBy('id')->pluck('id')->all()
        );
        $this->assertTrue(
            Moment::query()
                ->where('subject_id', $person->id)
                ->where('fingerprint', $keptFingerprint)
                ->exists()
        );
        $this->assertTrue(
            Connection::query()
                ->where('parent_id', $echoCollection->id)
                ->where('child_id', $album->id)
                ->where('type_id', 'contains')
                ->exists()
        );
    }
}

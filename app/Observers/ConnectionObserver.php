<?php

namespace App\Observers;

use App\Jobs\WarmPublicSpanPagesJob;
use App\Models\Connection;
use App\Models\Span;
use App\Services\CreatedConnectionDateService;
use App\Services\Lifespan\EpistemicRevisionRecorder;
use App\Services\MomentRebuildService;
use App\Services\PublicSpanCache;
use App\Services\RelationshipConnectionEndDateService;
use App\Services\StoryAccessService;
use Illuminate\Support\Facades\Log;

class ConnectionObserver
{
    public function __construct(
        protected PublicSpanCache $publicSpanCache,
        protected EpistemicRevisionRecorder $epistemicRevisionRecorder,
        protected MomentRebuildService $moments
    ) {}

    /** @var list<string> */
    private array $momentPeopleAfterDelete = [];

    /** @var list<string> */
    private array $momentGroupsAfterDelete = [];

    /**
     * Handle the Connection "creating" event.
     */
    public function creating(Connection $connection): void
    {
        if ($connection->type_id !== 'features') {
            return;
        }

        $parent = $connection->parent ?? Span::find($connection->parent_id);
        $child = $connection->child ?? Span::find($connection->child_id);
        if ($parent?->type_id === 'story' && $child) {
            app(StoryAccessService::class)->assertCanFeature($parent, $child);
        }
    }

    /**
     * Handle the Connection "created" event.
     */
    public function created(Connection $connection): void
    {
        $this->epistemicRevisionRecorder->recordConnectionIfChanged($connection);

        if ($connection->type_id === 'relationship') {
            app(RelationshipConnectionEndDateService::class)->endConnectionIfNeeded($connection);
        }

        app(CreatedConnectionDateService::class)->closeConnectionIfNeeded($connection);

        $this->invalidateAndRewarmAffectedSpans($connection);
        $this->moments->rebuildAffectedByConnection($connection);
    }

    /**
     * Handle the Connection "updated" event.
     * Invalidate both previous and current subject/object/connection span (in case they changed).
     */
    public function updated(Connection $connection): void
    {
        $this->epistemicRevisionRecorder->recordConnectionIfChanged($connection);

        app(CreatedConnectionDateService::class)->closeConnectionIfNeeded($connection);

        if (Connection::$skipCacheClearingDuringImport) {
            return;
        }
        $spanIds = $this->affectedSpanIdsForConnection($connection);
        if ($connection->wasChanged(['parent_id', 'child_id', 'connection_span_id'])) {
            $spanIds = array_unique(array_merge($spanIds, [
                $connection->getOriginal('parent_id'),
                $connection->getOriginal('child_id'),
                $connection->getOriginal('connection_span_id'),
            ]));
            $spanIds = array_values(array_filter($spanIds));
        }
        $this->invalidateAndRewarmSpanIds($spanIds);
        $this->moments->rebuildAffectedByConnection($connection);
    }

    /**
     * Handle the Connection "deleting" event (fires BEFORE deletion).
     * We use deleting instead of deleted because the connection must still exist
     * in the database for the foreign key constraint on connection_versions to work.
     */
    public function deleting(Connection $connection): void
    {
        // Create a final version snapshot before deletion
        // This allows us to restore or audit deleted connections
        try {
            $connection->createVersion('Connection deleted');

            Log::info('Created deletion version snapshot for connection', [
                'connection_id' => $connection->id,
                'type' => $connection->type_id,
                'subject_id' => $connection->parent_id,
                'object_id' => $connection->child_id
            ]);
        } catch (\Exception $e) {
            // Log error but don't prevent deletion
            Log::error('Failed to create deletion version snapshot for connection', [
                'connection_id' => $connection->id,
                'error' => $e->getMessage()
            ]);
        }

        $this->invalidateAndRewarmAffectedSpans($connection);

        $this->momentPeopleAfterDelete = $this->moments->peopleAffectedByConnection($connection)
            ->pluck('id')
            ->values()
            ->all();
        $this->momentGroupsAfterDelete = $this->moments->groupsAffectedByConnection($connection)
            ->pluck('id')
            ->values()
            ->all();
    }

    public function deleted(Connection $connection): void
    {
        foreach ($this->momentPeopleAfterDelete as $personId) {
            $person = Span::query()->find($personId);
            if ($person) {
                $this->moments->rebuildPerson($person);
            }
        }
        foreach ($this->momentGroupsAfterDelete as $groupId) {
            $group = Span::query()->find($groupId);
            if ($group) {
                $this->moments->rebuildGroup($group);
            }
        }
        $this->momentPeopleAfterDelete = [];
        $this->momentGroupsAfterDelete = [];
    }

    /**
     * Invalidate public page cache for subject, object, and connection span; then rewarm them.
     */
    private function invalidateAndRewarmAffectedSpans(Connection $connection): void
    {
        if (Connection::$skipCacheClearingDuringImport) {
            return;
        }
        $this->invalidateAndRewarmSpanIds($this->affectedSpanIdsForConnection($connection));
    }

    /**
     * @return array<int, string>
     */
    private function affectedSpanIdsForConnection(Connection $connection): array
    {
        return array_values(array_filter([
            $connection->parent_id,
            $connection->child_id,
            $connection->connection_span_id,
        ]));
    }

    /**
     * @param array<int, string> $spanIds
     */
    private function invalidateAndRewarmSpanIds(array $spanIds): void
    {
        if (empty($spanIds)) {
            return;
        }

        foreach ($spanIds as $id) {
            $this->publicSpanCache->invalidateSpan($id);
        }

        if (config('cache.warm_public_span_pages_on_invalidation', false)) {
            WarmPublicSpanPagesJob::dispatch($spanIds);
        }
    }
}


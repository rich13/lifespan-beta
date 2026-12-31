<?php

namespace App\Console\Commands;

use App\Models\Connection;
use App\Models\Span;
use App\Services\EcholocationStarterService;
use Illuminate\Console\Command;

class SyncEcholocationStarterMoments extends Command
{
    protected $signature = 'echolocation:sync-starter-moments';

    protected $description = 'Create or update the Starter moments collection from existing spans';

    public function handle(EcholocationStarterService $starter): int
    {
        $collection = $starter->collection();
        $this->info('Using collection '.$collection->name);

        $added = 0;
        $missing = 0;
        $owner = $collection->owner;

        foreach (config('echolocation.starter_items', []) as $item) {
            $span = $this->resolveItem($item);
            if (! $span) {
                $missing++;
                $this->warn('Missing: '.$this->describeItem($item));
                continue;
            }

            $candidate = [
                'span_id' => $span->id,
                'edge' => $item['edge'] ?? 'start',
                'kind' => $item['kind'] ?? 'same_date',
            ];

            if ($owner && $starter->addCandidate($collection, $candidate, $owner)) {
                $added++;
                $this->line('Added '.$this->describeItem($item));
            }
        }

        $collection->clearCollectionContentsCaches();

        $this->info("Starter moments ready. Added {$added}, missing {$missing}.");

        return 0;
    }

    private function resolveItem(array $item): ?Span
    {
        if (! empty($item['person']) && ! empty($item['other'])) {
            $person = Span::query()
                ->where('type_id', 'person')
                ->where('name', $item['person'])
                ->where('access_level', 'public')
                ->first();
            $other = Span::query()
                ->where('name', $item['other'])
                ->where('access_level', 'public')
                ->when(! empty($item['other_type']), fn ($query) => $query->where('type_id', $item['other_type']))
                ->first();

            if (! $person || ! $other) {
                return null;
            }

            $connection = Connection::query()
                ->where('type_id', $item['relation'])
                ->where('parent_id', $person->id)
                ->where('child_id', $other->id)
                ->with('connectionSpan')
                ->first();

            return $connection?->connectionSpan;
        }

        if (($item['kind'] ?? '') === 'same_age') {
            $person = Span::query()
                ->where('type_id', 'person')
                ->where('name', $item['person'])
                ->where('access_level', 'public')
                ->first();
            $work = Span::query()
                ->where('type_id', 'thing')
                ->where('name', $item['work'])
                ->where('access_level', 'public')
                ->when(! empty($item['subtype']), fn ($query) => $query->where('metadata->subtype', $item['subtype']))
                ->first();

            if (! $person || ! $work) {
                return null;
            }

            $connection = Connection::query()
                ->where('type_id', $item['relation'] ?? 'created')
                ->where('parent_id', $person->id)
                ->where('child_id', $work->id)
                ->with('connectionSpan')
                ->first();

            return $connection?->connectionSpan;
        }

        $query = Span::query()
            ->where('type_id', $item['type_id'])
            ->where('name', $item['name'])
            ->where('access_level', 'public');

        if (! empty($item['subtype'])) {
            $query->where('metadata->subtype', $item['subtype']);
        }

        return $query->first();
    }

    private function describeItem(array $item): string
    {
        if (! empty($item['person']) && ! empty($item['other'])) {
            return ($item['person'] ?? '?').' / '.($item['other'] ?? '?').' / '.($item['edge'] ?? 'start');
        }

        if (($item['kind'] ?? '') === 'same_age') {
            return ($item['person'] ?? '?').' / '.($item['work'] ?? '?');
        }

        return ($item['type_id'] ?? '?').' '.($item['name'] ?? '?');
    }
}

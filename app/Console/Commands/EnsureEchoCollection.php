<?php

namespace App\Console\Commands;

use App\Services\EchoCollectionService;
use Illuminate\Console\Command;

class EnsureEchoCollection extends Command
{
    protected $signature = 'echoes:ensure-collection {--seed : Fill an empty collection from starter people, works, and events}';

    protected $description = 'Create the Echo moments collection used by public Echoes';

    public function handle(EchoCollectionService $echoes): int
    {
        $collection = $echoes->collection();
        $this->info('Using collection '.$collection->name.' ('.$collection->slug.')');

        if ($this->option('seed')) {
            $added = $echoes->seedFromStarterIfEmpty();
            $this->info($added > 0
                ? 'Added '.$added.' starter spans.'
                : 'Collection already has items, so nothing was seeded.');
        }

        $this->info($echoes->items()->count().' items in the collection.');

        return 0;
    }
}

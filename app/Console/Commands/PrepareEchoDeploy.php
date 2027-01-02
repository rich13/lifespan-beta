<?php

namespace App\Console\Commands;

use App\Services\EchoCollectionService;
use App\Services\EcholocationStarterService;
use App\Services\MomentRebuildService;
use Illuminate\Console\Command;

class PrepareEchoDeploy extends Command
{
    protected $signature = 'echoes:prepare-deploy';

    protected $description = 'Create empty Echo collections and store moments for anyone missing or out of date';

    public function handle(
        EchoCollectionService $echoes,
        EcholocationStarterService $starter,
        MomentRebuildService $moments
    ): int {
        $echoCollection = $echoes->collection();
        $starterCollection = $starter->collection();

        $this->info('Echo moments collection: '.$echoCollection->name.' ('.$echoes->items()->count().' items)');
        $this->info('Starter moments collection: '.$starterCollection->name);

        $rebuilt = $moments->rebuildMissing();
        $this->info($rebuilt > 0
            ? 'Stored moments for '.$rebuilt.' subjects.'
            : 'Moments already stored, so nothing was rebuilt.');

        return 0;
    }
}

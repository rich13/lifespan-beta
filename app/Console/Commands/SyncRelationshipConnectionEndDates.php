<?php

namespace App\Console\Commands;

use App\Services\RelationshipConnectionEndDateService;
use Illuminate\Console\Command;

class SyncRelationshipConnectionEndDates extends Command
{
    protected $signature = 'sync:relationship-connection-end-dates {--dry-run : Only report what would be changed}';

    protected $description = 'End relationship connections when either person has died, without changing start dates';

    public function handle(RelationshipConnectionEndDateService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->syncAll($dryRun);

        if ($result['issues'] === []) {
            $this->info('All relationship connections already end on or before the first death.');

            return 0;
        }

        foreach ($result['issues'] as $issue) {
            $end = $issue['end_year'];
            if ($issue['end_month']) {
                $end .= '-'.str_pad((string) $issue['end_month'], 2, '0', STR_PAD_LEFT);
                if ($issue['end_day']) {
                    $end .= '-'.str_pad((string) $issue['end_day'], 2, '0', STR_PAD_LEFT);
                }
            }

            $this->line("{$issue['person']} ↔ {$issue['partner']}: end {$end}");
        }

        if ($dryRun) {
            $this->info('DRY RUN MODE - No changes were made');
            $this->info('Found '.count($result['issues']).' relationship connections that need an end date.');

            return 0;
        }

        $this->info("Updated {$result['updated']} relationship connections.");

        return 0;
    }
}

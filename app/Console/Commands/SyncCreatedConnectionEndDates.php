<?php

namespace App\Console\Commands;

use App\Services\CreatedConnectionDateService;
use Illuminate\Console\Command;

class SyncCreatedConnectionEndDates extends Command
{
    protected $signature = 'sync:created-connection-end-dates {--dry-run : Only report what would be changed}';

    protected $description = 'Close open-ended created connections by copying the start date onto the end';

    public function handle(CreatedConnectionDateService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $service->syncAll($dryRun);

        if ($result['issues'] === []) {
            $this->info('All dated created connections already have an end date.');

            return 0;
        }

        foreach ($result['issues'] as $issue) {
            $start = $this->formatDate($issue['start_year'], $issue['start_month'], $issue['start_day']);
            $this->line("{$issue['parent']} created {$issue['child']}: {$start} – open, will end {$start}");
        }

        if ($dryRun) {
            $this->info('DRY RUN MODE - No changes were made');
            $this->info('Found '.count($result['issues']).' created connections that need an end date.');

            return 0;
        }

        $this->info("Updated {$result['updated']} created connections.");

        return 0;
    }

    private function formatDate(?int $year, ?int $month, ?int $day): string
    {
        if ($year === null) {
            return 'undated';
        }

        $formatted = (string) $year;
        if ($month) {
            $formatted .= '-'.str_pad((string) $month, 2, '0', STR_PAD_LEFT);
            if ($day) {
                $formatted .= '-'.str_pad((string) $day, 2, '0', STR_PAD_LEFT);
            }
        }

        return $formatted;
    }
}

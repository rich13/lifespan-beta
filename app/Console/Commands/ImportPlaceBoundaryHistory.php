<?php

namespace App\Console\Commands;

use App\Models\Span;
use App\Services\BoundaryHistory\BoundaryHistoryImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ImportPlaceBoundaryHistory extends Command
{
    protected $signature = 'places:import-boundary-history
        {span : Place slug or id}';

    protected $description = 'Import prepared historical county outlines for a place, separately from OpenHistoricalMap';

    public function handle(BoundaryHistoryImporter $importer): int
    {
        $identifier = (string) $this->argument('span');
        $place = Span::query()
            ->where('type_id', 'place')
            ->where(function ($query) use ($identifier) {
                $query->where('slug', $identifier);
                if (Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
            })
            ->first();

        if (!$place) {
            $this->error('Place not found: '.$identifier);

            return self::FAILURE;
        }

        try {
            $report = $importer->import($place);
        } catch (InvalidArgumentException|RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($report['place'].': imported '.count($report['imported']).', already present '.count($report['already_present']).'.');
        foreach ($report['imported'] as $row) {
            $end = $row['end'] ?? 'present';
            $this->line($row['start'].' to '.$end.': '.$row['source'].' ('.$row['licence'].')');
            foreach ($row['flags'] as $flag) {
                $this->line('  '.$flag);
            }
        }

        if ($report['notes'] !== []) {
            $this->newLine();
            $this->info('Notes');
            foreach ($report['notes'] as $note) {
                $this->line($note);
            }
        }

        if ($report['gaps'] !== []) {
            $this->newLine();
            $this->info('Gaps, left without a geometry');
            foreach ($report['gaps'] as $gap) {
                $start = $gap['start'] ?? 'open start';
                $end = $gap['end'] ?? 'present';
                $this->line($start.' to '.$end.': '.$gap['reason']);
            }
        }

        return self::SUCCESS;
    }
}

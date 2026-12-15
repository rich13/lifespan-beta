<?php

namespace App\Console\Commands;

use App\Services\HeicPhotoConversion;
use Illuminate\Console\Command;

class ConvertHeicPhotos extends Command
{
    protected $signature = 'photos:convert-heic
        {--dry-run : List HEIC photos without converting them}
        {--span-id= : Convert one photo span}';

    protected $description = 'Convert uploaded HEIC photos to JPEG so browsers can display them';

    public function handle(HeicPhotoConversion $conversion): int
    {
        $spanId = $this->option('span-id') ?: null;
        $plan = $conversion->plan(is_string($spanId) ? $spanId : null);

        if ($plan->isEmpty()) {
            $this->info('No uploaded HEIC photos to convert.');

            return 0;
        }

        if ($this->option('dry-run')) {
            foreach ($plan as $row) {
                $this->line("{$row['span']->id} {$row['span']->name} ({$row['filename']}) {$row['action']}");
            }
            $this->info($plan->count().' HEIC photo(s) would be updated.');

            return 0;
        }

        $result = $conversion->apply(is_string($spanId) ? $spanId : null);

        foreach ($result['errors'] as $error) {
            $this->error($error);
        }

        $this->info("Converted {$result['converted']}, relinked {$result['relinked']}, failed {$result['failed']}.");

        return $result['failed'] > 0 ? 1 : 0;
    }
}

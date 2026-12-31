<?php

namespace App\Jobs;

use App\Models\ImportProgress;
use App\Models\Span;
use App\Models\User;
use App\Services\NasaSpaceflightImportService;
use App\Services\WikidataSpaceflightService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ImportNasaSpaceflightProgrammeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const IMPORT_TYPE = 'nasa_spaceflight';

    public int $timeout = 0;

    public int $tries = 1;

    public function __construct(
        private readonly string $userId,
        private readonly string $programmeId,
    ) {}

    public function handle(
        WikidataSpaceflightService $wikidata,
        NasaSpaceflightImportService $importer,
    ): void {
        $progress = $this->progress();
        $user = User::find($this->userId);
        if (! $user) {
            $progress->mergeProgress([
                'status' => 'failed',
                'error_message' => 'User not found',
            ]);

            return;
        }

        $progress->mergeProgress([
            'status' => 'running',
            'started_at' => now(),
            'programme_id' => $this->programmeId,
        ]);

        try {
            $importer->importProgramme($user, $this->programmeId);
            $missions = $wikidata->listMissions($this->programmeId);
            $total = count($missions);
            $progress->mergeProgress(['total_items' => $total]);

            $created = 0;
            $skipped = 0;
            $errors = 0;

            foreach ($missions as $index => $mission) {
                $progress->refresh();
                if ($progress->metadata['cancel_requested'] ?? false) {
                    $progress->mergeProgress([
                        'status' => 'cancelled',
                        'processed_items' => $index,
                        'created_items' => $created,
                        'skipped_items' => $skipped,
                        'error_count' => $errors,
                        'cancelled_at' => now()->toIso8601String(),
                    ]);

                    return;
                }

                $progress->mergeProgress([
                    'current_item' => $mission['name'],
                    'processed_items' => $index,
                    'progress_percentage' => $total > 0 ? round(($index / $total) * 100, 1) : 0,
                    'last_activity' => now()->toIso8601String(),
                ]);

                try {
                    $existing = Span::query()
                        ->where('type_id', 'journey')
                        ->whereJsonContains('metadata->wikidata_id', $mission['id'])
                        ->exists();
                    $importer->importMission($user, $mission['id'], $this->programmeId);
                    if ($existing) {
                        $skipped++;
                    } else {
                        $created++;
                    }
                } catch (\Throwable $e) {
                    $errors++;
                    Log::error('NASA spaceflight mission import failed', [
                        'mission_id' => $mission['id'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $progress->mergeProgress([
                'status' => 'completed',
                'processed_items' => $total,
                'created_items' => $created,
                'skipped_items' => $skipped,
                'error_count' => $errors,
                'progress_percentage' => 100,
                'completed_at' => now(),
                'current_item' => null,
            ]);
        } catch (\Throwable $e) {
            Log::error('NASA spaceflight programme import failed', [
                'programme_id' => $this->programmeId,
                'error' => $e->getMessage(),
            ]);
            $progress->mergeProgress([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'failed_at' => now()->toIso8601String(),
            ]);
        }
    }

    private function progress(): ImportProgress
    {
        $progress = ImportProgress::forNasaSpaceflight($this->userId);
        if ($progress) {
            return $progress;
        }

        return ImportProgress::create([
            'import_type' => self::IMPORT_TYPE,
            'user_id' => $this->userId,
            'total_items' => 0,
            'processed_items' => 0,
            'created_items' => 0,
            'skipped_items' => 0,
            'error_count' => 0,
            'status' => 'running',
            'metadata' => [
                'programme_id' => $this->programmeId,
            ],
        ]);
    }
}

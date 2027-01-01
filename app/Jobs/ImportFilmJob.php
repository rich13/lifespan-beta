<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\ImportProgress;
use App\Models\User;
use App\Services\FilmImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ImportFilmJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const IMPORT_TYPE = 'film';

    public int $timeout = 0;

    public int $tries = 1;

    public int $uniqueFor = 3600;

    public function __construct(
        private readonly string $userId,
        private readonly string $filmId,
        private readonly ?string $title = null,
    ) {
    }

    public function uniqueId(): string
    {
        return $this->filmId;
    }

    public function handle(FilmImportService $filmImportService): void
    {
        Connection::$skipCacheClearingDuringImport = true;

        try {
            $progress = $this->progress();
            if (($progress->metadata['cancel_requested'] ?? false) || $progress->status === 'cancelled') {
                return;
            }

            $user = User::find($this->userId);
            if (! $user) {
                $progress->mergeProgress([
                    'status' => 'failed',
                    'error_message' => 'User not found',
                    'failed_at' => now()->toIso8601String(),
                ]);

                return;
            }

            $progress->mergeProgress([
                'status' => 'running',
                'started_at' => now(),
                'current_item' => $this->title ?: $this->filmId,
                'phase' => 'importing',
                'last_activity' => now()->toIso8601String(),
            ]);

            $result = $filmImportService->importFilm($this->filmId, (string) $user->id);

            $progress->mergeProgress([
                'status' => 'completed',
                'processed_items' => 1,
                'created_items' => ($result['action'] ?? null) === 'created' ? 1 : 0,
                'skipped_items' => ($result['action'] ?? null) === 'skipped' ? 1 : 0,
                'progress_percentage' => 100,
                'completed_at' => now(),
                'current_item' => $this->title ?: $this->filmId,
                'phase' => 'completed',
                'span_id' => $result['span_id'] ?? null,
                'action' => $result['action'] ?? null,
                'message' => $result['message'] ?? 'Film imported',
                'last_activity' => now()->toIso8601String(),
            ]);
        } catch (\Throwable $e) {
            Log::error('ImportFilmJob failed', [
                'film_id' => $this->filmId,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->progress()->mergeProgress([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'failed_at' => now()->toIso8601String(),
                'phase' => 'failed',
            ]);

            throw $e;
        } finally {
            Connection::$skipCacheClearingDuringImport = false;
        }
    }

    public function failed(\Throwable $exception): void
    {
        $message = $exception instanceof MaxAttemptsExceededException
            ? 'The film import was interrupted. Start it again to continue.'
            : $exception->getMessage();

        $this->progress()->mergeProgress([
            'status' => 'failed',
            'error_message' => $message,
            'failed_at' => now()->toIso8601String(),
            'phase' => 'failed',
        ]);
    }

    private function progress(): ImportProgress
    {
        return ImportProgress::firstOrCreate(
            [
                'import_type' => self::IMPORT_TYPE,
                'plaque_type' => $this->filmId,
                'user_id' => $this->userId,
            ],
            [
                'total_items' => 1,
                'processed_items' => 0,
                'created_items' => 0,
                'skipped_items' => 0,
                'error_count' => 0,
                'status' => 'running',
                'started_at' => now(),
                'metadata' => [
                    'film_id' => $this->filmId,
                    'title' => $this->title,
                    'phase' => 'queued',
                ],
            ]
        );
    }
}

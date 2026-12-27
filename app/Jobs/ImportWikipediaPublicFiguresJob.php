<?php

namespace App\Jobs;

use App\Models\Connection;
use App\Models\ImportProgress;
use App\Models\Span;
use App\Models\User;
use App\Services\WikipediaImportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ImportWikipediaPublicFiguresJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const IMPORT_TYPE = 'wikipedia_public_figures';

    /**
     * Stay inside the queue worker's timeout. One person is processed, then the next job continues the run.
     */
    public int $timeout = 50;

    public int $tries = 3;

    private const PAUSE_SECONDS = 2;

    private const UNAVAILABLE_LIMIT = 3;

    public function __construct(
        private readonly string $userId,
        private readonly bool $retrySkipped = false,
        private readonly bool $respectBackoff = false,
    ) {}

    public function handle(WikipediaImportService $service): void
    {
        Connection::$skipCacheClearingDuringImport = true;

        try {
            $progress = $this->getOrCreateProgress();
            if ($this->runWasCancelled($progress)) {
                $this->updateProgress([
                    'status' => 'cancelled',
                    'processed_items' => (int) $progress->processed_items,
                    'cancelled_at' => now()->toIso8601String(),
                ]);

                return;
            }

            $user = User::find($this->userId);
            if (! $user) {
                $this->updateProgress(['status' => 'failed', 'error_message' => 'User not found']);

                return;
            }

            if ((int) $progress->total_items === 0 && (int) $progress->processed_items === 0) {
                $total = $this->eligibleQuery(false)->count();
                $this->updateProgress([
                    'status' => 'running',
                    'started_at' => $progress->started_at ?? now(),
                    'total_items' => $total,
                    'processed_items' => 0,
                    'created_items' => 0,
                    'skipped_items' => 0,
                    'error_count' => 0,
                    'progress_percentage' => $total > 0 ? 0 : 100,
                    'consecutive_unavailable' => 0,
                ]);
                $progress->refresh();
            }

            $span = $this->eligibleQuery($this->respectBackoff)->orderBy('name')->orderBy('id')->first();
            if (! $span) {
                $this->finishOrWait($progress);

                return;
            }

            $this->updateProgress([
                'status' => 'running',
                'current_item' => $span->name,
                'last_activity' => now()->toIso8601String(),
            ]);

            $result = $service->processSpan($span);
            $outcome = $this->outcomeFor($result);
            $consecutive = (int) ($progress->metadata['consecutive_unavailable'] ?? 0);

            if ($outcome === 'imported') {
                $this->rememberImport($span, 'complete');
                $created = (int) $progress->created_items + 1;
                $skipped = (int) $progress->skipped_items;
                $errors = (int) $progress->error_count;
                $consecutive = 0;
            } elseif ($outcome === 'not_found') {
                $service->skipSpan($span);
                $this->rememberImport($span, 'skipped', $result['message'] ?? null);
                $created = (int) $progress->created_items;
                $skipped = (int) $progress->skipped_items + 1;
                $errors = (int) $progress->error_count;
                $consecutive = 0;
            } else {
                $this->rememberImport(
                    $span,
                    'retry',
                    $result['message'] ?? null,
                    now()->addMinutes(15)->toIso8601String()
                );
                $created = (int) $progress->created_items;
                $skipped = (int) $progress->skipped_items;
                $errors = (int) $progress->error_count + 1;
                $consecutive++;
                Log::warning('Wikipedia import left a public figure for later', [
                    'span_id' => $span->id,
                    'span_name' => $span->name,
                    'outcome' => $outcome,
                    'message' => $result['message'] ?? null,
                ]);
            }

            $settled = $outcome === 'imported' || $outcome === 'not_found';
            $processed = (int) $progress->processed_items + ($settled ? 1 : 0);
            $total = max((int) $progress->total_items, $processed);

            $this->updateProgress([
                'status' => 'running',
                'total_items' => $total,
                'processed_items' => $processed,
                'created_items' => $created,
                'skipped_items' => $skipped,
                'error_count' => $errors,
                'progress_percentage' => $total > 0 ? min(100, round(($processed / $total) * 100, 1)) : 0,
                'current_item' => $span->name,
                'last_activity' => now()->toIso8601String(),
                'consecutive_unavailable' => $consecutive,
            ]);

            if ($consecutive >= self::UNAVAILABLE_LIMIT) {
                $this->updateProgress([
                    'status' => 'failed',
                    'error_message' => 'Wikipedia was unavailable. Nobody was marked as missing. Start the import again to continue.',
                    'failed_at' => now()->toIso8601String(),
                ]);

                return;
            }

            $progress->refresh();
            if ($this->runWasCancelled($progress)) {
                $this->updateProgress([
                    'status' => 'cancelled',
                    'cancelled_at' => now()->toIso8601String(),
                ]);

                return;
            }

            $this->dispatchNext();
        } catch (\Throwable $e) {
            Log::error('ImportWikipediaPublicFiguresJob failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $this->updateProgress([
                'status' => 'failed',
                'error_message' => $e->getMessage(),
                'failed_at' => now()->toIso8601String(),
            ]);

            throw $e;
        } finally {
            Connection::$skipCacheClearingDuringImport = false;
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function outcomeFor(array $result): string
    {
        $outcome = $result['outcome'] ?? null;
        if (is_string($outcome) && $outcome !== '') {
            return $outcome;
        }

        if ($result['success'] ?? false) {
            return 'imported';
        }

        if (str_contains((string) ($result['message'] ?? ''), 'No suitable description')) {
            return 'not_found';
        }

        return 'error';
    }

    private function rememberImport(Span $span, string $status, ?string $reason = null, ?string $retryAfter = null): void
    {
        $span->refresh();
        $metadata = $span->metadata ?? [];
        $record = [
            'status' => $status,
            'at' => now()->toIso8601String(),
        ];
        if ($reason) {
            $record['reason'] = $reason;
        }
        if ($retryAfter) {
            $record['retry_after'] = $retryAfter;
        }
        $metadata['wikipedia_import'] = $record;
        $span->metadata = $metadata;
        $span->save();
    }

    private function finishOrWait(ImportProgress $progress): void
    {
        $nextRetry = $this->respectBackoff ? $this->nextRetryAt() : null;
        if ($nextRetry instanceof Carbon) {
            $seconds = max(self::PAUSE_SECONDS, $nextRetry->getTimestamp() - now()->getTimestamp());
            self::dispatch($this->userId, $this->retrySkipped, true)
                ->delay(now()->addSeconds(min($seconds, 900)));

            return;
        }

        $processed = (int) $progress->processed_items;
        $total = max((int) $progress->total_items, $processed);
        $this->updateProgress([
            'status' => 'completed',
            'total_items' => $total,
            'processed_items' => $processed,
            'progress_percentage' => 100,
            'completed_at' => now(),
            'current_item' => $progress->metadata['current_item'] ?? null,
        ]);
    }

    private function nextRetryAt(): ?Carbon
    {
        $span = $this->baseQuery()
            ->where('metadata->wikipedia_import->status', 'retry')
            ->orderBy('metadata->wikipedia_import->retry_after')
            ->first();

        if (! $span) {
            return null;
        }

        $retryAfter = $span->metadata['wikipedia_import']['retry_after'] ?? null;
        if (! is_string($retryAfter) || $retryAfter === '') {
            return null;
        }

        $moment = Carbon::parse($retryAfter);

        return $moment->isFuture() ? $moment : null;
    }

    private function dispatchNext(): void
    {
        self::dispatch($this->userId, $this->retrySkipped, true)
            ->delay(now()->addSeconds(self::PAUSE_SECONDS));
    }

    private function eligibleQuery(bool $respectBackoff): Builder
    {
        $query = $this->baseQuery()
            ->where(function (Builder $query) {
                $query->whereNull('metadata->wikipedia_import->status')
                    ->orWhere('metadata->wikipedia_import->status', 'retry');
                if ($this->retrySkipped) {
                    $query->orWhere('metadata->wikipedia_import->status', 'skipped');
                }
            });

        if ($respectBackoff) {
            $query->where(function (Builder $query) {
                $query->whereNull('metadata->wikipedia_import->retry_after')
                    ->orWhere('metadata->wikipedia_import->retry_after', '<=', now()->toIso8601String());
            });
        }

        return $query;
    }

    private function baseQuery(): Builder
    {
        return Span::query()
            ->where('type_id', 'person')
            ->whereJsonContains('metadata->subtype', 'public_figure')
            ->where(function (Builder $query) {
                $query->whereNull('notes')
                    ->orWhere('notes', 'not like', '%[Wikipedia import complete%');
            });
    }

    private function runWasCancelled(ImportProgress $progress): bool
    {
        $progress->refresh();

        return $progress->status === 'cancelled' || (bool) ($progress->metadata['cancel_requested'] ?? false);
    }

    private ?ImportProgress $progressRow = null;

    private function getOrCreateProgress(): ImportProgress
    {
        if ($this->progressRow) {
            return $this->progressRow;
        }

        $this->progressRow = ImportProgress::firstOrCreate(
            [
                'import_type' => self::IMPORT_TYPE,
                'plaque_type' => null,
                'user_id' => $this->userId,
            ],
            [
                'total_items' => 0,
                'processed_items' => 0,
                'created_items' => 0,
                'skipped_items' => 0,
                'error_count' => 0,
                'status' => 'running',
                'started_at' => now(),
                'metadata' => [],
            ]
        );

        return $this->progressRow;
    }

    private function updateProgress(array $data): void
    {
        $this->getOrCreateProgress()->mergeProgress($data);
        $this->progressRow = null;
    }

    public function failed(\Throwable $exception): void
    {
        $message = $exception instanceof MaxAttemptsExceededException
            ? 'The import was interrupted. Start it again to continue.'
            : $exception->getMessage();

        $this->updateProgress([
            'status' => 'failed',
            'error_message' => $message,
            'failed_at' => now()->toIso8601String(),
        ]);
    }
}

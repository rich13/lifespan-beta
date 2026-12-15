<?php

namespace App\Console\Commands;

use App\Models\Connection;
use App\Models\Span;
use App\Services\YamlSpanService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class OrientConnectionDirection extends Command
{
    protected $signature = 'connections:orient-direction
        {span : Span slug or id whose connections should be checked}';

    protected $description = 'Swap connections whose subject and object contradict the connection type';

    public function handle(YamlSpanService $yamlSpanService): int
    {
        $identifier = (string) $this->argument('span');

        $span = Span::query()
            ->where(function ($query) use ($identifier) {
                $query->where('slug', $identifier);
                if (Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
            })
            ->first();

        if (!$span) {
            $this->error('Span not found: '.$identifier);

            return self::FAILURE;
        }

        $connections = Connection::query()
            ->where('parent_id', $span->id)
            ->orWhere('child_id', $span->id)
            ->with(['parent', 'child', 'type', 'connectionSpan'])
            ->get();

        $fixed = 0;
        foreach ($connections as $connection) {
            $previousSubject = $connection->parent?->name;
            $previousObject = $connection->child?->name;
            $predicate = $connection->type?->forward_predicate;

            if (!$yamlSpanService->orientStoredConnection($connection)) {
                continue;
            }

            $connection->refresh()->load(['parent', 'child', 'type']);
            $this->line(sprintf(
                '%s %s %s  →  %s %s %s',
                $previousSubject,
                $predicate,
                $previousObject,
                $connection->parent?->name,
                $connection->type?->forward_predicate,
                $connection->child?->name
            ));
            $fixed++;
        }

        $span->clearTimelineCaches();

        $this->info("Oriented {$fixed} connection(s) on {$span->name}.");

        return self::SUCCESS;
    }
}

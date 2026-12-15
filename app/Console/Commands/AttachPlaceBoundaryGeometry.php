<?php

namespace App\Console\Commands;

use App\Models\Span;
use App\Services\PlaceGeometryService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class AttachPlaceBoundaryGeometry extends Command
{
    protected $signature = 'places:attach-boundary-geometry
        {span : Place slug or id}
        {--start= : Start date of this boundary, YYYY-MM-DD}';

    protected $description = 'Copy a place\'s imported boundary onto a geometry span and connect it with has_geometry';

    public function handle(PlaceGeometryService $geometryService): int
    {
        $identifier = (string) $this->argument('span');
        $start = (string) $this->option('start');

        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $start, $matches) || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])) {
            $this->error('Pass a start date as --start=YYYY-MM-DD');

            return self::FAILURE;
        }

        $place = Span::query()
            ->where('type_id', 'place')
            ->where(function ($query) use ($identifier) {
                $query->where('slug', $identifier);
                if (\Illuminate\Support\Str::isUuid($identifier)) {
                    $query->orWhere('id', $identifier);
                }
            })
            ->first();

        if (!$place) {
            $this->error('Place not found: '.$identifier);

            return self::FAILURE;
        }

        try {
            $connection = $geometryService->attachImportedBoundary(
                $place,
                (int) $matches[1],
                (int) $matches[2],
                (int) $matches[3]
            );
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $connection->load(['child', 'connectionSpan']);
        $this->info('Geometry span: '.$connection->child->name.' ('.$connection->child->id.')');
        $this->info('Connection starts '.$connection->connectionSpan->human_readable_start_date);

        return self::SUCCESS;
    }
}

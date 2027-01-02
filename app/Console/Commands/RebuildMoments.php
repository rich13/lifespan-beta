<?php

namespace App\Console\Commands;

use App\Models\Span;
use App\Services\MomentRebuildService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class RebuildMoments extends Command
{
    protected $signature = 'moments:rebuild {--person= : Rebuild one person by id or slug}';

    protected $description = 'Rebuild stored Echo moments for one person, or for every person and group';

    public function handle(MomentRebuildService $moments): int
    {
        $personKey = $this->option('person');
        if (is_string($personKey) && $personKey !== '') {
            $person = Span::query()
                ->where('type_id', 'person')
                ->where(Str::isUuid($personKey) ? 'id' : 'slug', $personKey)
                ->first();

            if (! $person) {
                $this->error('No person matched '.$personKey);

                return 1;
            }

            $moments->rebuildPerson($person);
            $this->info('Rebuilt moments for '.$person->name);

            return 0;
        }

        $count = $moments->rebuildAll();
        $this->info('Rebuilt moments for '.$count.' subjects');

        return 0;
    }
}

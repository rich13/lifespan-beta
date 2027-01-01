<?php

namespace App\Services;

use App\Models\Connection;
use App\Models\Span;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class EchoCollectionService
{
    public function collection(?User $owner = null): Span
    {
        $collection = Span::query()
            ->where('type_id', 'collection')
            ->where('name', config('echoes.collection'))
            ->first();

        if ($collection) {
            return $collection;
        }

        $owner ??= $this->systemOwner();

        return Span::create([
            'name' => config('echoes.collection'),
            'type_id' => 'collection',
            'description' => 'People used for public Echoes.',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
        ]);
    }

    /**
     * @return Collection<int, Span>
     */
    public function items(): Collection
    {
        $collection = $this->collection();

        return Connection::query()
            ->where('parent_id', $collection->id)
            ->where('type_id', 'contains')
            ->with('child')
            ->get()
            ->pluck('child')
            ->filter(fn ($span) => $span instanceof Span)
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    public function people(): Collection
    {
        return $this->items()
            ->filter(fn (Span $span) => $span->type_id === 'person')
            ->values();
    }

    /**
     * @return Collection<int, Span>
     */
    public function worksAndEvents(): Collection
    {
        return $this->items()
            ->filter(fn (Span $span) => in_array($span->type_id, ['thing', 'event'], true))
            ->values();
    }

    public function add(Span $item, ?User $owner = null): bool
    {
        $collection = $this->collection($owner);
        $already = Connection::query()
            ->where('parent_id', $collection->id)
            ->where('child_id', $item->id)
            ->where('type_id', 'contains')
            ->exists();

        if ($already) {
            return false;
        }

        $owner ??= $collection->owner ?? $this->systemOwner();

        $connectionSpan = Span::create([
            'name' => $collection->name.' contains '.$item->name,
            'type_id' => 'connection',
            'owner_id' => $owner->id,
            'updater_id' => $owner->id,
            'state' => 'complete',
            'access_level' => 'public',
            'metadata' => ['timeless' => true],
        ]);

        Connection::create([
            'parent_id' => $collection->id,
            'child_id' => $item->id,
            'type_id' => 'contains',
            'connection_span_id' => $connectionSpan->id,
        ]);

        $collection->clearCollectionCaches($item);

        return true;
    }

    /**
     * Fill an empty collection from the starter people, works, and events.
     */
    public function seedFromStarterIfEmpty(?User $owner = null): int
    {
        if ($this->items()->isNotEmpty()) {
            return 0;
        }

        $added = 0;
        foreach ($this->starterSpans() as $span) {
            if ($this->add($span, $owner)) {
                $added++;
            }
        }

        return $added;
    }

    /**
     * @return Collection<int, Span>
     */
    public function starterSpans(): Collection
    {
        $spans = collect();

        foreach (config('echolocation.starter_items', []) as $item) {
            $span = $this->resolveStarterSpan($item);
            if ($span) {
                $spans->push($span);
            }
        }

        return $spans->unique('id')->values();
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function resolveStarterSpan(array $item): ?Span
    {
        if (($item['kind'] ?? '') === 'same_date') {
            return Span::query()
                ->where('type_id', $item['type_id'] ?? 'thing')
                ->where('name', $item['name'] ?? '')
                ->when(
                    isset($item['subtype']),
                    fn ($query) => $query->where('metadata->subtype', $item['subtype'])
                )
                ->first();
        }

        if (($item['kind'] ?? '') === 'same_age' && ! empty($item['person'])) {
            return Span::query()
                ->where('type_id', 'person')
                ->where('name', $item['person'])
                ->first();
        }

        return null;
    }

    private function systemOwner(): User
    {
        return User::firstOrCreate(
            ['email' => 'system@lifespan.app'],
            [
                'password' => bcrypt(Str::random(32)),
                'is_admin' => true,
                'email_verified_at' => now(),
            ]
        );
    }
}

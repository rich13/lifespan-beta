@props(['span', 'precomputedConnections' => null])

@php
    $subtype = $span->subtype ?? ($span->metadata['subtype'] ?? null);
    if ($span->type_id !== 'thing' || $subtype !== 'track') {
        return;
    }

    if ($precomputedConnections instanceof \App\Support\PrecomputedSpanConnections) {
        $albums = $precomputedConnections->getChildByType('contains')
            ->map(fn ($connection) => $connection->parent)
            ->filter(function ($parent) {
                return $parent
                    && $parent->type_id === 'thing'
                    && ($parent->metadata['subtype'] ?? $parent->subtype) === 'album';
            })
            ->unique('id')
            ->values();
    } else {
        $albums = $span->connectionsAsObjectWithAccess()
            ->where('type_id', 'contains')
            ->whereHas('parent', function ($query) {
                $query->where('type_id', 'thing')
                    ->whereJsonContains('metadata->subtype', 'album');
            })
            ->with(['parent'])
            ->get()
            ->map(fn ($connection) => $connection->parent)
            ->filter()
            ->unique('id')
            ->values();
    }

    if ($albums->isEmpty()) {
        return;
    }

    $albums = $albums->sortBy(function ($album) {
        return [
            $album->start_year ?? 9999,
            $album->name,
        ];
    })->values();
@endphp

<div class="card mb-4" data-track-album-card>
    <div class="card-header">
        <h6 class="card-title mb-0">
            <i class="bi bi-vinyl me-2"></i>{{ $albums->count() === 1 ? 'Album' : 'Albums' }}
        </h6>
    </div>
    <div class="card-body">
        <div class="vstack gap-3">
            @foreach($albums as $album)
                <a href="{{ route('spans.show', $album) }}" class="{{ \App\Support\SpanLink::classes($album, 'd-flex align-items-center gap-3 text-decoration-none') }}">
                    <x-spans.cover-art :album="$album" size="small" variant="did" :alt="$album->name . ' cover'" />
                    <div class="min-w-0">
                        <div class="fw-semibold">{{ $album->name }}</div>
                        @if($album->start_year)
                            <div class="text-muted small">{{ $album->start_year }}</div>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>
    </div>
</div>

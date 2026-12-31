@props(['span', 'precomputedConnections' => null])

@php
    if ($span->type_id !== 'project') {
        return;
    }

    if ($precomputedConnections instanceof \App\Support\PrecomputedSpanConnections) {
        $partConnections = $precomputedConnections->getChildByType('part_of');
    } else {
        $partConnections = $span->connectionsAsObjectWithAccess(auth()->user())
            ->where('type_id', 'part_of')
            ->with(['parent', 'connectionSpan'])
            ->get();
    }

    $parts = $partConnections
        ->filter(fn ($connection) => $connection->parent)
        ->unique(fn ($connection) => $connection->parent_id)
        ->sortBy(function ($connection) {
            $part = $connection->parent;

            return sprintf(
                '%08d-%02d-%02d-%s',
                $part->start_year ?? PHP_INT_MAX,
                $part->start_month ?? 0,
                $part->start_day ?? 0,
                $part->name ?? ''
            );
        })
        ->values();

    if ($parts->isEmpty()) {
        return;
    }
@endphp

<div class="card mb-4" data-project-parts-card>
    <div class="card-header d-flex justify-content-between align-items-center">
        <h6 class="card-title mb-0">
            <i class="bi bi-diagram-3 me-2"></i>
            <a href="{{ url('/spans/' . $span->id . '/included') }}" class="text-decoration-none">
                Parts
            </a>
        </h6>
    </div>
    <div class="card-body p-2">
        <div class="list-group list-group-flush">
            @foreach($parts as $connection)
                @php
                    $part = $connection->parent;
                    $dateText = $part->formatted_date_range;
                    $typeLabel = ucfirst((string) $part->type_id);
                @endphp
                <div class="list-group-item px-0 py-2 border-0 border-bottom" data-project-part-id="{{ $part->id }}">
                    <div class="d-flex align-items-start">
                        <div class="me-2 flex-shrink-0 text-muted">
                            <x-icon :span="$part" />
                        </div>
                        <div class="flex-grow-1">
                            <div class="d-flex align-items-center flex-wrap gap-2">
                                <x-span-link :span="$part" class="text-decoration-none fw-semibold" />
                                <span class="badge bg-light text-dark border">{{ $typeLabel }}</span>
                            </div>
                            @if($dateText)
                                <div class="text-muted small">
                                    {{ $dateText }}
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    </div>
</div>

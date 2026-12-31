@props(['span', 'precomputedConnections' => null])

@php
    if ($precomputedConnections instanceof \App\Support\PrecomputedSpanConnections) {
        $wholeConnections = $precomputedConnections->getParentByType('part_of');
    } else {
        $wholeConnections = $span->connectionsAsSubjectWithAccess(auth()->user())
            ->where('type_id', 'part_of')
            ->with(['child', 'connectionSpan'])
            ->get();
    }

    $wholes = $wholeConnections
        ->filter(fn ($connection) => $connection->child)
        ->unique(fn ($connection) => $connection->child_id)
        ->sortBy(function ($connection) {
            $whole = $connection->child;

            return sprintf(
                '%08d-%02d-%02d-%s',
                $whole->start_year ?? PHP_INT_MAX,
                $whole->start_month ?? 0,
                $whole->start_day ?? 0,
                $whole->name ?? ''
            );
        })
        ->values();

    if ($wholes->isEmpty()) {
        return;
    }
@endphp

<div class="card mb-4" data-part-of-card>
    <div class="card-header d-flex justify-content-between align-items-center">
        <h6 class="card-title mb-0">
            <i class="bi bi-diagram-3 me-2"></i>
            <a href="{{ url('/spans/' . $span->id . '/was-part-of') }}" class="text-decoration-none">
                Part of
            </a>
        </h6>
    </div>
    <div class="card-body p-2">
        <div class="list-group list-group-flush">
            @foreach($wholes as $connection)
                @php
                    $whole = $connection->child;
                    $dateText = $whole->formatted_date_range;
                    $typeLabel = ucfirst((string) $whole->type_id);
                @endphp
                <div class="list-group-item px-0 py-2 border-0 border-bottom" data-part-of-id="{{ $whole->id }}">
                    <div class="d-flex align-items-start">
                        <div class="me-2 flex-shrink-0 text-muted">
                            <x-icon :span="$whole" />
                        </div>
                        <div class="flex-grow-1">
                            <div class="d-flex align-items-center flex-wrap gap-2">
                                <x-span-link :span="$whole" class="text-decoration-none fw-semibold" />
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

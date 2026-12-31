@props(['span', 'precomputedConnections' => null])

@php
    if ($span->type_id !== 'person') {
        return;
    }

    if ($precomputedConnections instanceof \App\Support\PrecomputedSpanConnections) {
        $participationConnections = $precomputedConnections->getParentByType('participation');
    } else {
        $participationConnections = $span->connectionsAsSubjectWithAccess(auth()->user())
            ->where('type_id', 'participation')
            ->with(['child', 'connectionSpan'])
            ->get();
    }

    $journeys = $participationConnections
        ->filter(fn ($connection) => $connection->child && $connection->child->type_id === 'journey')
        ->unique(fn ($connection) => $connection->child_id)
        ->sortBy(function ($connection) {
            $journey = $connection->child;

            return sprintf(
                '%08d-%02d-%02d-%s',
                $journey->start_year ?? PHP_INT_MAX,
                $journey->start_month ?? 0,
                $journey->start_day ?? 0,
                $journey->name ?? ''
            );
        })
        ->values();

    if ($journeys->isEmpty()) {
        return;
    }
@endphp

<div class="card mb-4" data-person-journeys-card>
    <div class="card-header d-flex justify-content-between align-items-center">
        <h6 class="card-title mb-0">
            <i class="bi bi-signpost-split me-2"></i>
            <a href="{{ url('/spans/' . $span->id . '/participated-in') }}" class="text-decoration-none">
                Journeys
            </a>
        </h6>
    </div>
    <div class="card-body p-2">
        <div class="list-group list-group-flush">
            @foreach($journeys as $connection)
                @php
                    $journey = $connection->child;
                    $dateText = $journey->formatted_date_range;
                    $subtype = $journey->metadata['subtype'] ?? $journey->subtype ?? null;
                    $typeLabel = $subtype
                        ? ucfirst(str_replace('_', ' ', (string) $subtype))
                        : 'Journey';
                @endphp
                <div class="list-group-item px-0 py-2 border-0 border-bottom" data-person-journey-id="{{ $journey->id }}">
                    <div class="d-flex align-items-start">
                        <div class="me-2 flex-shrink-0 text-muted">
                            <x-icon :span="$journey" />
                        </div>
                        <div class="flex-grow-1">
                            <div class="d-flex align-items-center flex-wrap gap-2">
                                <x-span-link :span="$journey" class="text-decoration-none fw-semibold" />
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

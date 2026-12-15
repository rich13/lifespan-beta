@props(['span'])

@php
    use App\Helpers\DateHelper;

    $geometryConnections = $span->type_id === 'place'
        ? $span->connectionsAsSubject()
            ->where('type_id', 'has_geometry')
            ->with(['child', 'connectionSpan'])
            ->get()
            ->sortBy(function ($connection) {
                $connectionSpan = $connection->connectionSpan;

                return $connectionSpan && $connectionSpan->start_year
                    ? sprintf('%04d%02d%02d', $connectionSpan->start_year, $connectionSpan->start_month ?? 1, $connectionSpan->start_day ?? 1)
                    : '00000000';
            })
            ->values()
        : collect();

    $viewingDate = DateHelper::getCurrentDate();
    $hasImportedBoundary = $span->type_id === 'place' && $span->getImportedBoundary() !== null;
    $canImportBoundary = auth()->check() && auth()->user()->getEffectiveAdminStatus();
    $showBoundaryCard = $geometryConnections->isNotEmpty() || ($hasImportedBoundary && $canImportBoundary);
@endphp

@if($showBoundaryCard)
<div class="card mb-4" id="place-geometry-card">
    <div class="card-header d-flex justify-content-between align-items-center gap-2">
        <h6 class="card-title mb-0">
            <i class="bi bi-pentagon me-2"></i>
            Boundary
        </h6>
        @auth
            @if(Auth::user()->getEffectiveAdminStatus())
                <button type="button"
                        class="btn btn-sm btn-outline-primary flex-shrink-0"
                        id="place-geometry-ohm-find"
                        data-search-url="{{ route('places.ohm-boundaries.index', $span) }}"
                        data-import-url="{{ route('places.ohm-boundaries.store', $span) }}">
                    <span class="spinner-border spinner-border-sm me-1 d-none" id="place-geometry-ohm-spinner" role="status" aria-hidden="true"></span>
                    <span id="place-geometry-ohm-label">Find earlier boundaries</span>
                </button>
            @endif
        @endauth
    </div>
    <div class="card-body">
        <div class="list-group list-group-flush">
            @foreach($geometryConnections as $connection)
                @php
                    $geometrySpan = $connection->child;
                    $connectionSpan = $connection->connectionSpan;
                    $isCurrent = $connectionSpan && $span->isConnectionActiveOn($connection, $viewingDate);
                @endphp
                <div class="list-group-item px-0 py-2">
                    <div class="fw-semibold">
                        @if($geometrySpan)
                            <x-span-link :span="$geometrySpan" />
                            @if($ohmRelationId = (int) ($geometrySpan->metadata['ohm']['relation_id'] ?? 0))
                                <a href="https://www.openhistoricalmap.org/relation/{{ $ohmRelationId }}" class="small ms-2" target="_blank" rel="noopener">OpenHistoricalMap</a>
                            @endif
                        @endif
                        @if($isCurrent)
                            <span class="badge bg-primary ms-2">Current</span>
                        @endif
                    </div>
                    @if($connectionSpan)
                        <div class="small text-muted mt-1">
                            {{ $connectionSpan->human_readable_start_date ?? '…' }}
                            —
                            {{ $connectionSpan->human_readable_end_date ?? 'present' }}
                        </div>
                    @endif
                    @php
                        $boundaryHistory = $geometrySpan && is_array($geometrySpan->metadata['boundary_history'] ?? null)
                            ? $geometrySpan->metadata['boundary_history']
                            : null;
                    @endphp
                    @if(is_string($boundaryHistory['source'] ?? null) && is_string($boundaryHistory['licence'] ?? null))
                        <div class="small text-muted">{{ $boundaryHistory['source'] }} ({{ $boundaryHistory['licence'] }})</div>
                    @endif
                </div>
            @endforeach
            @if($geometryConnections->isEmpty())
                <div class="list-group-item px-0 py-2">
                    <div class="fw-semibold">Imported outline</div>
                    <div class="small text-muted mt-1">Not yet dated. This is the boundary stored on the place.</div>
                </div>
            @endif
        </div>
        @auth
            @if(Auth::user()->getEffectiveAdminStatus())
                <div id="place-geometry-ohm" class="d-none mt-3 border-top pt-3"></div>
            @endif
        @endauth
    </div>
</div>
@endif

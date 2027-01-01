@props(['span', 'parentConnections' => null, 'childConnections' => null, 'connectionForSpan' => null])

@php
    // If connections weren't passed in, fetch them with access control
    if (!$parentConnections) {
        $parentConnections = $span->connectionsAsSubjectWithAccess()
            ->whereNotNull('connection_span_id')
            ->whereHas('connectionSpan')
            ->with([
                'connectionSpan.type',
                'parent.type',
                'child.type',
                'type'
            ])
            ->get()
            ->sortBy(function ($connection) {
                return $connection->getEffectiveSortDate();
            });
    }

    if (!$childConnections) {
        $childConnections = $span->connectionsAsObjectWithAccess()
            ->whereNotNull('connection_span_id')
            ->whereHas('connectionSpan')
            ->with([
                'connectionSpan.type',
                'parent.type',
                'child.type',
                'type'
            ])
            ->get()
            ->sortBy(function ($connection) {
                return $connection->getEffectiveSortDate();
            });
    }
    
    // Special handling for connection spans - find the original connection this span represents (use shared connectionForSpan when provided)
    $originalConnection = null;
    if ($span->type_id === 'connection') {
        $originalConnection = $connectionForSpan ?? \App\Models\Connection::where('connection_span_id', $span->id)
            ->with([
                'parent.type',
                'child.type',
                'type',
                'connectionSpan.type'
            ])
            ->first();
    }

    // Preload "original" connections for connection spans that are parent of a connection (avoids 18+ N+1 in interactive-card)
    $originalConnectionsBySpanId = [];
    $connectionSpanIdsAsParent = collect($parentConnections ?? [])
        ->merge($childConnections ?? [])
        ->filter(fn ($c) => $c->parent && $c->parent->type_id === 'connection')
        ->pluck('parent.id')
        ->unique()
        ->values()
        ->all();
    if (!empty($connectionSpanIdsAsParent)) {
        $originals = \App\Models\Connection::whereIn('connection_span_id', $connectionSpanIdsAsParent)
            ->with(['parent.type', 'child.type', 'type'])
            ->get();
        $originalConnectionsBySpanId = $originals->keyBy(fn ($c) => (string) $c->connection_span_id)->all();
    }
    \Illuminate\Support\Facades\View::share('connectionOriginalConnectionsBySpanId', $originalConnectionsBySpanId);
@endphp

@if($span->type_id === 'connection' && $originalConnection)
    <!-- Special display for connection spans showing the full nested structure -->
    <div class="card mb-4">
        <div class="card-header">
            <h2 class="card-title h5 mb-0">Connection Structure</h2>
        </div>
        <div class="card-body">
            <!-- Show the original connection this span represents -->
            <div class="mb-3">
                <h6 class="text-muted mb-2">This connection represents:</h6>
                <x-connections.interactive-card :connection="$originalConnection" :isIncoming="false" />
            </div>
            
            <!-- Show nested connections if any -->
            @if($parentConnections->isNotEmpty() || $childConnections->isNotEmpty())
                <div class="mt-4">
                    <h6 class="text-muted mb-2">Additional connections from this connection span:</h6>
                    
                    @if($parentConnections->isNotEmpty())
                        <div class="mb-3">
                            <small class="text-muted">From this connection span:</small>
                            <div class="connection-spans">
                                @foreach($parentConnections as $connection)
                                    @if($connection->connectionSpan)
                                        <x-connections.interactive-card :connection="$connection" :isIncoming="false" :originalConnectionsBySpanId="$originalConnectionsBySpanId" />
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif

                    @if($childConnections->isNotEmpty())
                        <div class="mb-3">
                            <small class="text-muted">To this connection span:</small>
                            <div class="connection-spans">
                                @foreach($childConnections as $connection)
                                    @if($connection->connectionSpan)
                                        <x-connections.interactive-card :connection="$connection" :isIncoming="true" :originalConnectionsBySpanId="$originalConnectionsBySpanId" />
                                    @endif
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        </div>
    </div>
@elseif($parentConnections->isNotEmpty() || $childConnections->isNotEmpty())
    <div class="card mb-4" data-tour="span-connections">
        <div class="card-header d-flex justify-content-between align-items-center">
            <button class="btn btn-link text-decoration-none text-start p-0 d-flex align-items-center flex-grow-1 collapsed" 
                    type="button" 
                    data-bs-toggle="collapse" 
                    data-bs-target="#connectionsCollapse-{{ $span->id }}" 
                    aria-expanded="false" 
                    aria-controls="connectionsCollapse-{{ $span->id }}"
                    style="color: inherit; cursor: pointer;">
                <i class="bi bi-chevron-right me-2 collapse-chevron" style="transition: transform 0.2s ease;"></i>
                <h2 class="card-title h5 mb-0">Connections</h2>
            </button>
            <div class="d-flex gap-2">
                <a href="{{ route('spans.all-connections', $span) }}" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-clock-history me-1"></i>
                    Overview
                </a>
                @auth
                    @if(auth()->user()->can('update', $span))
                        <button type="button" class="btn btn-sm btn-outline-primary" 
                                data-bs-toggle="modal" data-bs-target="#addConnectionModal"
                                data-span-id="{{ $span->id }}" data-span-name="{{ $span->name }}" data-span-type="{{ $span->type_id }}" data-span-subtype="{{ $span->subtype }}">
                            <i class="bi bi-plus-lg"></i>
                        </button>
                    @endif
                @endauth
            </div>
        </div>
        
        <div class="collapse" id="connectionsCollapse-{{ $span->id }}">
            <div class="card-body">
            @if($parentConnections->isNotEmpty())
            <h3 class="h6 mb-2"><i class="bi bi-box-arrow-in-right me-2"></i>From this span</h3>
            <div class="connection-spans mb-4">
                    @foreach($parentConnections as $connection)
                        @if($connection->connectionSpan)
                            <x-connections.interactive-card :connection="$connection" :isIncoming="false" :originalConnectionsBySpanId="$originalConnectionsBySpanId" />
                        @endif
                    @endforeach
                </div>
            @endif

            @if($childConnections->isNotEmpty())
                <h3 class="h6 mb-2"><i class="bi bi-box-arrow-in-left me-2"></i>To this span</h3>
                <div class="connection-spans">
                    @foreach($childConnections as $connection)
                        @if($connection->connectionSpan)
                            <x-connections.interactive-card :connection="$connection" :isIncoming="true" :originalConnectionsBySpanId="$originalConnectionsBySpanId" />
                        @endif
                    @endforeach
                </div>
            @endif
            </div>
        </div>
    </div>
@else
    <!-- Show empty state with add button -->
    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="card-title h5 mb-0">Connections</h2>
            @auth
                @if(auth()->user()->can('update', $span))
                    <button type="button" class="btn btn-sm btn-outline-primary" 
                            data-bs-toggle="modal" data-bs-target="#addConnectionModal"
                            data-span-id="{{ $span->id }}" data-span-name="{{ $span->name }}" data-span-type="{{ $span->type_id }}" data-span-subtype="{{ $span->subtype }}">
                        <i class="bi bi-plus-lg"></i>
                    </button>
                @endif
            @endauth
        </div>
        <div class="card-body">
            <p class="text-muted mb-0">No connections yet.</p>
        </div>
    </div>
@endif

@if($parentConnections->isNotEmpty() || $childConnections->isNotEmpty())
    @once
    @push('styles')
    <style>
        /* Rotate chevron when NOT collapsed (i.e., when expanded) */
        button:not(.collapsed) .collapse-chevron {
            transform: rotate(90deg);
        }
        
        /* Chevron points right when collapsed */
        button.collapsed .collapse-chevron {
            transform: rotate(0deg);
        }
    </style>
    @endpush
    @endonce
@endif 
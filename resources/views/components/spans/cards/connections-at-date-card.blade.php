@props(['span', 'displayDate', 'ongoingConnections'])

<div class="card mb-4" data-connections-at-date-card>
    <div class="card-header">
        <h6 class="card-title mb-0">
            <i class="bi bi-link-45deg me-2"></i>
            On this date
        </h6>
    </div>
    <div class="card-body p-2">
        @if(count($ongoingConnections) > 0)
            <div class="list-group list-group-flush">
                @foreach($ongoingConnections as $connectionData)
                    @php
                        $connection = $connectionData['connection'];
                        $otherSpan = $connectionData['other_span'];
                        $direction = $connectionData['direction'];
                        $type = $connectionData['type'];
                        $predicate = $direction === 'outgoing'
                            ? ($type->forward_predicate ?? $type->type)
                            : ($type->inverse_predicate ?? $type->type);
                        $connectionSpan = $connection->connectionSpan;
                        $startDate = $connectionSpan?->getFormattedStartDateAttribute();
                        $endDate = $connectionSpan?->getFormattedEndDateAttribute();
                    @endphp
                    <div class="list-group-item px-2 py-2 border-0 border-bottom">
                        <div class="d-flex align-items-start">
                            <div class="me-2 flex-shrink-0 text-muted">
                                @if($otherSpan)
                                    <x-icon :span="$otherSpan" />
                                @endif
                            </div>
                            <div class="flex-grow-1">
                                @if($otherSpan)
                                    <x-span-link :span="$otherSpan" :label="$otherSpan->getDisplayTitle()" class="text-decoration-none fw-semibold" />
                                @endif
                                <div class="text-muted small">{{ $predicate }}</div>
                                @if($startDate || $endDate)
                                    <div class="text-muted small">
                                        @if($startDate && $endDate)
                                            @if($connectionSpan->hasIdenticalStartAndEndDates())
                                                {{ $startDate }}
                                            @else
                                                {{ $startDate }} – {{ $endDate }}
                                            @endif
                                        @elseif($startDate)
                                            From {{ $startDate }}
                                        @elseif($endDate)
                                            Until {{ $endDate }}
                                        @endif
                                    </div>
                                @endif
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        @else
            <p class="text-muted mb-0 px-2 py-2">
                No connections for {{ $span->getDisplayTitle() }} on {{ $displayDate }}.
            </p>
        @endif
    </div>
</div>

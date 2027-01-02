@props(['moments'])

@php
    $before = $moments['before'] ?? null;
    $after = $moments['after'] ?? null;
@endphp

<div class="card mb-4" data-nearby-moments-card>
    <div class="card-header">
        <h6 class="card-title mb-0">
            <i class="bi bi-clock-history me-2"></i>
            Nearby moments
        </h6>
    </div>
    <div class="card-body">
        @if($before)
            <div class="mb-3">
                <div class="small text-muted mb-1">Before</div>
                <a href="{{ $before['url'] }}" class="text-decoration-none">{{ $before['sentence'] }}</a>
            </div>
        @endif

        @if($after)
            <div class="{{ $before ? 'mb-0' : '' }}">
                <div class="small text-muted mb-1">After</div>
                <a href="{{ $after['url'] }}" class="text-decoration-none">{{ $after['sentence'] }}</a>
            </div>
        @endif

        @if(! $before && ! $after)
            <p class="text-muted mb-0">No nearby moments.</p>
        @endif
    </div>
</div>

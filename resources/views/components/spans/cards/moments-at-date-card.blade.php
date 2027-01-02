@props(['moments', 'displayDate', 'span' => null])

@php
    $onThisDay = $moments['on_this_day'] ?? [];
    $during = $moments['during'] ?? [];
    $hasMoments = $onThisDay !== [] || $during !== [];
@endphp

<div class="card mb-4" data-moments-at-date-card>
    <div class="card-header">
        <h6 class="card-title mb-0">
            <i class="bi bi-soundwave me-2"></i>
            Moments
        </h6>
    </div>
    <div class="card-body p-2">
        @if($hasMoments)
            @if($onThisDay !== [])
                <h6 class="small text-muted px-2 pt-2 mb-1">On {{ $displayDate }}</h6>
                <div class="list-group list-group-flush">
                    @foreach($onThisDay as $moment)
                        <x-spans.cards.moment-at-date-item :moment="$moment" :span="$span" />
                    @endforeach
                </div>
            @endif

            @if($during !== [])
                <h6 class="small text-muted px-2 pt-2 mb-1">Around this time</h6>
                <div class="list-group list-group-flush">
                    @foreach($during as $moment)
                        <x-spans.cards.moment-at-date-item :moment="$moment" :span="$span" />
                    @endforeach
                </div>
            @endif
        @else
            <p class="text-muted mb-0 px-2 py-2">No moments on this date.</p>
        @endif
    </div>
</div>

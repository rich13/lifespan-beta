@props([
    'span',
    'accessUrl' => null,
    'groupsUrl' => null,
])

@php
    $timeTravelDate = request()->cookie('time_travel_date');
    $isTimeTravel = ! empty($timeTravelDate);
@endphp

<div class="span-status-bar shadow-sm{{ $isTimeTravel ? ' span-status-bar--time-travel' : '' }}" data-span-status-bar>
    <div class="span-status-bar__inner">
        @if($span->getDisplayDateRange())
            <div class="span-status-bar__dates" data-span-status-dates>
                {{ $span->getDisplayDateRange() }}
            </div>
        @endif
        <x-spans.partials.status
            :span="$span"
            :access-url="$accessUrl"
            :groups-url="$groupsUrl"
        />
    </div>
</div>

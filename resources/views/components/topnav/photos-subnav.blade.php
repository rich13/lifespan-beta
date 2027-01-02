@php
    $timeTravelDate = request()->cookie('time_travel_date');
    $isTimeTravel = ! empty($timeTravelDate);
@endphp

<div class="span-status-bar shadow-sm{{ $isTimeTravel ? ' span-status-bar--time-travel' : '' }}" data-photos-subnav>
    <div class="span-status-bar__inner photos-subnav">
        {{ $slot }}
    </div>
</div>

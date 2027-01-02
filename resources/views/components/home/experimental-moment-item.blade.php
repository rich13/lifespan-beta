@props(['moment'])

@php
    $daysUntil = $moment['days_until'] ?? null;
    $subject = $moment['subject'] ?? null;
@endphp

<div class="list-group-item px-2 py-2 border-0 border-bottom">
    <div class="d-flex align-items-start gap-2">
        @if($daysUntil !== null)
            <span class="badge upcoming-anniversary-days-badge flex-shrink-0">
                @if((int) $daysUntil === 0)
                    Today
                @else
                    In {{ (int) $daysUntil }} {{ \Illuminate\Support\Str::plural('day', (int) $daysUntil) }}
                @endif
            </span>
        @endif
        <div class="flex-grow-1">
            <a href="{{ $moment['url'] }}" class="text-decoration-none">{{ $moment['sentence'] }}</a>
            @if($subject)
                <div class="small">
                    <x-span-link :span="$subject" class="text-decoration-none" />
                </div>
            @endif
        </div>
    </div>
</div>

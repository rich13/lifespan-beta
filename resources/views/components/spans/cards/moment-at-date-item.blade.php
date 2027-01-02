@props(['moment', 'span' => null])

@php
    $namedSpan = $moment['span'] ?? null;
    $subject = $moment['subject'] ?? null;
    $showNamedLink = $namedSpan
        && (! $subject || $namedSpan->id !== $subject->id)
        && (! $span || $namedSpan->id !== $span->id);
    $showSubjectLink = $subject && (! $span || $subject->id !== $span->id);
@endphp

<div class="list-group-item px-2 py-2 border-0 border-bottom" data-moment-id="{{ $moment['id'] }}">
    <div class="d-flex align-items-start">
        <div class="me-2 flex-shrink-0 text-muted">
            @if($showNamedLink)
                <x-icon :span="$namedSpan" />
            @else
                <i class="bi bi-soundwave" aria-hidden="true"></i>
            @endif
        </div>
        <div class="flex-grow-1">
            <div>{{ $moment['sentence'] }}</div>
            @if($showSubjectLink)
                <div class="small">
                    <x-span-link :span="$subject" class="text-decoration-none" />
                </div>
            @elseif($showNamedLink)
                <div class="small">
                    <x-span-link :span="$namedSpan" class="text-decoration-none" />
                </div>
            @endif
        </div>
    </div>
</div>

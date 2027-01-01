@props(['question'])

@php
    $span = $question['span'];
    $label = $question['question'];
    $canAnswer = ! empty($question['can_answer']);
    $kind = $question['kind'] ?? 'date';
    $linkClass = \App\Support\SpanLink::promptClasses('echo-question-answer');
    $questionKey = $question['key'] ?? ($span->id.'|'.$label);
@endphp

<div class="echo-question-mini-card" data-question-key="{{ $questionKey }}">
    <div class="echo-question-mini-card-text">
        <a href="{{ route('spans.show', $span) }}"
           class="{{ $linkClass }}"
           data-span-id="{{ $span->id }}"
           data-span-name="{{ $span->name }}"
           data-span-url="{{ route('spans.show', $span) }}"
           data-question="{{ $label }}"
           data-kind="{{ $kind }}"
           data-can-answer="{{ $canAnswer ? '1' : '0' }}"
           data-side="{{ $question['side'] ?? '' }}"
           data-start-year="{{ $question['start_year'] ?? $span->start_year }}"
           data-start-month="{{ $question['start_month'] ?? $span->start_month }}"
           data-start-day="{{ $question['start_day'] ?? $span->start_day }}"
           data-window-from="{{ $question['window_from'] ?? '' }}"
           data-window-to="{{ $question['window_to'] ?? '' }}"
           data-via="{{ $question['via'] ?? '' }}"
           data-save-url="{{ $canAnswer ? ($question['save_url'] ?? url('/api/spans/'.$span->id.'/start-date')) : '' }}">{{ $label }}</a>
    </div>
    <button type="button"
            class="echo-question-skip"
            aria-label="Skip this question">
        <i class="bi bi-x" aria-hidden="true"></i>
    </button>
</div>

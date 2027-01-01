@props(['span' => null, 'questions' => null])

@php
    if ($questions === null) {
        $viewer = auth()->user();
        $questions = $viewer && $span
            ? app(\App\Services\EchoService::class)->spanQuestions($viewer, $span)
            : collect();
    }
@endphp

@if($questions->isNotEmpty())
    <div class="card mb-4 echo-questions-card"
         id="span-echo-questions-card{{ $span ? '-'.$span->id : '' }}"
         data-user-id="{{ auth()->id() }}">
        <div class="card-header d-flex justify-content-between align-items-center gap-2">
            <h6 class="card-title mb-0">
                <i class="bi bi-question-circle me-2"></i>Questions
            </h6>
            <button type="button" class="btn btn-sm btn-outline-secondary echo-questions-reset d-none">
                Reset
            </button>
        </div>
        <div class="card-body">
            <div class="echo-question-bricks">
                @foreach($questions as $question)
                    <x-spans.echo-question :question="$question" />
                @endforeach
            </div>
            <p class="text-muted small mb-0 echo-questions-empty d-none">Skipped questions are hidden. Reset to bring them back.</p>
        </div>
    </div>
@endif

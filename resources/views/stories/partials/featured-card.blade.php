@php
    $span = $connection->child;
    $position = $connection->story_position;
    $note = $connection->connectionSpan?->description;
    $showNote = $canEdit || filled($note);
@endphp
<div class="card story-step mb-3" data-story-step data-connection-id="{{ $connection->id }}" data-position="{{ $position }}">
    <div class="card-body">
        <div class="d-flex align-items-start gap-3">
            @if($canEdit)
                <div class="story-step-handle" draggable="true" role="button" tabindex="0" aria-label="Drag to reorder" title="Drag to reorder">
                    <i class="bi bi-grip-vertical" aria-hidden="true"></i>
                    <span class="story-step-index">{{ $position }}</span>
                </div>
            @else
                <div class="story-step-index">{{ $position }}</div>
            @endif
            <div class="flex-grow-1 min-w-0">
                <div class="row g-3">
                    <div class="{{ $showNote ? 'col-md-6' : 'col-12' }}">
                        @if($span->type_id !== 'connection')
                            <div class="d-flex align-items-center gap-2 mb-2 text-muted small">
                                <x-icon :span="$span" />
                                <span>{{ $span->type->name ?? ucfirst($span->type_id) }}</span>
                            </div>
                        @endif
                        <h2 class="h5 card-title mb-0">
                            <a href="{{ $span->type_id === 'story' ? route('stories.show', $span) : route('spans.show', $span) }}" class="{{ \App\Support\SpanLink::classes($span, 'text-decoration-none') }}">
                                {{ $span->name }}
                            </a>
                        </h2>
                        @if($span->description)
                            <p class="card-text text-muted small mb-0 mt-2">{{ Str::limit($span->description, 160) }}</p>
                        @endif
                    </div>
                    @if($showNote)
                        <div class="col-md-6">
                            @if($canEdit)
                                <form class="story-step-form" data-update-url="{{ route('stories.features.update', ['span' => $story, 'connection' => $connection]) }}">
                                    <label class="visually-hidden" for="story-step-description-{{ $connection->id }}">Description</label>
                                    <textarea class="form-control" id="story-step-description-{{ $connection->id }}" name="description" rows="3">{{ $note }}</textarea>
                                    <div class="d-flex align-items-center gap-2 mt-2">
                                        <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                        <span class="small d-none story-step-status"></span>
                                    </div>
                                </form>
                            @else
                                <p class="mb-0">{{ $note }}</p>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>
    </div>
</div>

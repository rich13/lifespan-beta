@extends('layouts.app')

@section('title', 'Improve: ' . $span->name)

<x-shared.interactive-card-styles />

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => $span->name,
            'url' => route('spans.show', $span),
            'icon' => $span->type_id,
            'icon_category' => 'span'
        ],
        [
            'text' => 'Improve',
            'icon' => 'magic',
            'icon_category' => 'bootstrap'
        ]
    ]" />
@endsection

@section('page_tools')
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('spans.show', $span) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-left me-1"></i>Back to Span
        </a>
        <a href="{{ route('spans.edit', $span) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-pencil me-1"></i>Edit
        </a>
        <a href="{{ route('spans.yaml-editor', $span) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-code-slash me-1"></i>YAML
        </a>
        <a href="{{ route('spans.spanner', $span) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-table me-1"></i>Spanner
        </a>
        <a href="{{ route('research.show', $span) }}" class="btn btn-sm btn-outline-info">
            <i class="bi bi-search me-1"></i>Research
        </a>
    </div>
@endsection

@section('content')
<div class="container-fluid py-3" id="improve-span-page"
     data-span-id="{{ $span->id }}"
     data-span-name="{{ $span->name }}"
     data-span-type="{{ $span->type_id }}"
     data-approach="{{ $approach }}"
     data-ai-improve-url="{{ $approach === 'schema' ? route('ai-yaml-generator.improve-schema') : ($approach === 'relationships' ? route('ai-yaml-generator.improve-relationships') : route('ai-yaml-generator.improve')) }}"
     data-identify-url="{{ route('ai-yaml-generator.identify') }}"
     data-wikipedia-url="{{ route('wikipedia.search') }}"
     data-preview-url="{{ route('spans.improve.preview', $span) }}"
     data-apply-url="{{ route('spans.improve.apply', $span) }}"
     data-show-url="{{ route('spans.show', $span) }}"
     data-date-explore-base="{{ url('/date') }}">
    <script type="application/json" id="improve-existing-yaml">@json($yamlContent ?? '')</script>
    <script type="application/json" id="improve-span-context">@json($improveContext)</script>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h1 class="h5 mb-0">
                            <i class="bi bi-magic text-success me-2"></i>Improve {{ $span->name }}
                        </h1>
                        <small class="text-muted">
                            @if($approach === 'schema')
                                Schema-guided trial: the live span and connection schema is sent with this {{ $span->type_id }}
                            @elseif($approach === 'relationships')
                                Relationships: the live relationships are sent with this {{ $span->type_id }}, and the research rules stay
                            @else
                                Classic prompts: AI will research and suggest updates to this {{ $span->type_id }} span
                            @endif
                        </small>
                    </div>
                    <div class="improve-stage-indicator">
                        <span class="badge bg-secondary" id="stage-badge">Identifying</span>
                    </div>
                </div>
                <div class="card-body">
                    <div class="border rounded px-3 py-2 mb-3 d-flex flex-wrap align-items-center gap-2" id="research-approach">
                        <span class="small text-muted">Research approach</span>
                        <div class="btn-group btn-group-sm" role="group" aria-label="Research approach">
                            @if($relationshipsAvailable)
                                <a href="{{ route('spans.improve', ['span' => $span, 'approach' => 'relationships']) }}"
                                   class="btn {{ $approach === 'relationships' ? 'btn-success' : 'btn-outline-secondary' }}">Relationships</a>
                            @endif
                            @if($classicAvailable)
                                <a href="{{ route('spans.improve', ['span' => $span, 'approach' => 'classic']) }}"
                                   class="btn {{ $approach === 'classic' ? 'btn-success' : 'btn-outline-secondary' }}">Classic</a>
                            @endif
                            @if($schemaAvailable)
                                <a href="{{ route('spans.improve', ['span' => $span, 'approach' => 'schema']) }}"
                                   class="btn {{ $approach === 'schema' ? 'btn-success' : 'btn-outline-secondary' }}">Schema-guided</a>
                            @endif
                        </div>
                        <span class="small text-muted">
                            @if($approach === 'schema')
                                Uses the live span and connection schema. The page reloads when you switch.
                            @elseif($approach === 'relationships')
                                Uses the live relationships. Classic keeps the handwritten prompts. The page reloads when you switch.
                            @else
                                Uses the handwritten prompts. The page reloads when you switch.
                            @endif
                        </span>
                    </div>

                    <div class="improve-stage is-active" id="stage-identifying" data-stage="identifying">
                        <div class="improve-progress-panel">
                            <div class="spinner-border text-primary mb-3 improve-progress-spinner" role="status">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <h2 class="h5 text-muted mb-2">Working out which {{ $span->name }} this is…</h2>
                            <p class="text-muted mb-0">Looking for namesakes and Wikipedia matches. Nothing is saved yet.</p>
                        </div>
                    </div>

                    <div class="improve-stage" id="stage-confirm" data-stage="confirm">
                        <h2 class="h6 text-muted mb-1">Which {{ $span->name }} is this?</h2>
                        <p class="text-muted small">Pick a match, or edit the disambiguation hint, then research. The name and type stay as they are on this span. Nothing is saved until you apply.</p>
                        <div id="candidate-list" class="mb-3"></div>
                        <div id="wikipedia-matches" class="d-none mb-3">
                            <h3 class="h6 text-muted mb-2">Wikipedia</h3>
                            <div id="wikipedia-match-list"></div>
                        </div>
                        <div class="mb-3">
                            <label for="confirm-hint" class="form-label fw-medium">Disambiguation hint</label>
                            <input type="text" class="form-control" id="confirm-hint" maxlength="500" placeholder="e.g. the Apollo 11 command module pilot">
                            <div class="form-text">Use this to point research at the right namesake.</div>
                        </div>
                        <p class="small text-muted" id="confirm-summary"></p>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary" id="research-span-btn">
                                <i class="bi bi-magic me-1"></i>Research this
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="identify-again-btn">
                                <i class="bi bi-arrow-clockwise me-1"></i>Search again
                            </button>
                            <a href="{{ route('spans.show', $span) }}" class="btn btn-outline-secondary">
                                Cancel
                            </a>
                        </div>
                    </div>

                    <div class="improve-stage" id="stage-researching" data-stage="researching">
                        <div class="improve-progress-panel">
                            <div class="spinner-border text-success mb-3 improve-progress-spinner" role="status">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <h2 class="h5 text-muted mb-2">AI is researching…</h2>
                            <p class="text-muted mb-1">Finding out about <strong id="researching-span-name">{{ $span->name }}</strong></p>
                            <p class="text-muted small mb-1 d-none" id="researching-hint"></p>
                            <p class="text-muted small mb-0">
                                @if($approach === 'schema')
                                    Using the live schema. This can take a little while — hang tight.
                                @elseif($approach === 'relationships')
                                    Using the live relationships. This can take a little while — hang tight.
                                @else
                                    Using the classic prompts. This can take a little while — hang tight.
                                @endif
                            </p>
                        </div>
                    </div>

                    <div class="improve-stage" id="stage-error" data-stage="error">
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            <strong>Limited information</strong>
                            <span id="ai-error-message">AI could not improve this span.</span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary" id="retry-ai-error-btn">
                                <i class="bi bi-arrow-clockwise me-1"></i>Retry AI
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="error-choose-again-btn">
                                Choose a different match
                            </button>
                            <a href="{{ route('spans.edit', $span) }}" class="btn btn-outline-primary">
                                <i class="bi bi-pencil me-1"></i>Edit Manually
                            </a>
                            <a href="{{ route('spans.yaml-editor', $span) }}" class="btn btn-outline-primary">
                                <i class="bi bi-code-slash me-1"></i>YAML Editor
                            </a>
                            <a href="{{ route('spans.show', $span) }}" class="btn btn-outline-secondary">
                                Cancel
                            </a>
                        </div>
                    </div>

                    <div class="improve-stage" id="stage-preview" data-stage="preview">
                        <div class="mb-3">
                            <h2 class="h6 text-muted mb-1">Review research results</h2>
                            <p class="text-muted small mb-0">Existing spans that will be updated or linked, and new spans that will be created. Dates on connection cards are the association period (when they lived/worked/attended/created), not the other span’s own lifespan.</p>
                        </div>
                        <div id="preview-loading" class="text-center py-5 d-none">
                            <div class="spinner-border text-primary" role="status">
                                <span class="visually-hidden">Loading preview...</span>
                            </div>
                            <p class="mt-2 text-muted">Preparing preview…</p>
                        </div>
                        <div id="preview-content"></div>
                        <div id="preview-error" class="alert alert-danger d-none"></div>
                        <div class="d-flex flex-wrap gap-2 mt-3" id="preview-actions">
                            <button type="button" class="btn btn-outline-secondary" id="retry-ai-btn">
                                <i class="bi bi-arrow-clockwise me-1"></i>Retry AI
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="preview-choose-again-btn">
                                Choose a different match
                            </button>
                            <a href="{{ route('spans.show', $span) }}" class="btn btn-outline-secondary">
                                Cancel
                            </a>
                            <button type="button" class="btn btn-success" id="apply-improve-btn">
                                <i class="bi bi-check-circle me-1"></i>Apply Improvements
                            </button>
                        </div>
                    </div>

                    <div class="improve-stage" id="stage-done" data-stage="done">
                        <div class="alert alert-success">
                            <i class="bi bi-check-circle me-2"></i>
                            <strong>Span improved successfully.</strong>
                            The AI suggestions have been applied.
                        </div>
                        <a href="{{ route('spans.show', $span) }}" class="btn btn-primary" id="view-span-btn">
                            <i class="bi bi-eye me-1"></i>View Span
                        </a>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card shadow-sm mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">Span context</h2>
                </div>
                <div class="card-body">
                    <dl class="improve-context-list mb-0">
                        <dt>Name</dt>
                        <dd>{{ $span->name }}</dd>
                        <dt>Type</dt>
                        <dd><span class="badge bg-secondary">{{ $span->type_id }}</span></dd>
                        @if($span->subtype)
                            <dt>Subtype</dt>
                            <dd><span class="badge bg-secondary">{{ $span->subtype }}</span></dd>
                        @endif
                        <dt>Hint</dt>
                        <dd id="context-hint">None</dd>
                        <dt>State</dt>
                        <dd>{{ $span->state }}</dd>
                        @if($span->start_year || $span->end_year)
                            <dt>Dates</dt>
                            <dd>
                                @if($span->human_readable_start_date && $span->human_readable_end_date)
                                    @if($span->hasIdenticalStartAndEndDates())
                                        {{ $span->human_readable_start_date }}
                                    @else
                                        {{ $span->human_readable_start_date }} – {{ $span->human_readable_end_date }}
                                    @endif
                                @elseif($span->human_readable_start_date)
                                    {{ $span->human_readable_start_date }} – present
                                @elseif($span->human_readable_end_date)
                                    until {{ $span->human_readable_end_date }}
                                @endif
                            </dd>
                        @endif
                        @if($span->description)
                            <dt>Current description</dt>
                            <dd>{{ $span->description }}</dd>
                        @endif
                    </dl>
                </div>
            </div>
            <div class="card shadow-sm d-none" id="steer-card">
                <div class="card-header">
                    <h2 class="h6 mb-0">Steer the research</h2>
                </div>
                <div class="card-body">
                    <p class="text-muted small">Change the hint and research again. The preview updates before anything is saved.</p>
                    <div class="mb-3">
                        <label for="steer-hint" class="form-label small mb-1">Disambiguation hint</label>
                        <input type="text" class="form-control form-control-sm" id="steer-hint" maxlength="500">
                    </div>
                    <button type="button" class="btn btn-outline-primary btn-sm" id="steer-research-btn">
                        <i class="bi bi-arrow-clockwise me-1"></i>Research again
                    </button>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

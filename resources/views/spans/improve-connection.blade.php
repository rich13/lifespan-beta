@extends('layouts.app')

@section('title', 'Improve: ' . $span->name)

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Spans',
            'url' => route('spans.index'),
            'icon' => 'view',
            'icon_category' => 'action'
        ],
        [
            'text' => $span->name,
            'url' => $returnUrl,
            'icon' => 'connection',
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
    <a href="{{ $returnUrl }}" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Back to connection
    </a>
@endsection

@section('content')
<div class="container-fluid py-3" id="improve-connection-page"
     data-research-url="{{ route('spans.improve.connection', $span) }}"
     data-apply-url="{{ route('spans.improve.connection.apply', $span) }}"
     data-return-url="{{ $returnUrl }}">
    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-header">
                    <h1 class="h5 mb-0">
                        <i class="bi bi-wikipedia text-success me-2"></i>Improve {{ $span->name }}
                    </h1>
                    <small class="text-muted">Reads the Wikipedia article and copies the passages about this connection.</small>
                </div>
                <div class="card-body">
                    <div id="connection-stage-reading">
                        <div class="text-center py-5">
                            <div class="spinner-border text-success mb-3" role="status">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <h2 class="h5 text-muted mb-2">Reading the Wikipedia article…</h2>
                            <p class="text-muted mb-0">Looking for the part about {{ $subjectSpan->name }} and {{ $objectSpan->name }}.</p>
                        </div>
                    </div>

                    <div id="connection-stage-error" class="d-none">
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            <span id="connection-error-message">The article could not be read.</span>
                        </div>
                        <button type="button" class="btn btn-outline-secondary" id="connection-retry-btn">
                            <i class="bi bi-arrow-clockwise me-1"></i>Try again
                        </button>
                    </div>

                    <div id="connection-stage-empty" class="d-none">
                        <div class="alert alert-secondary" id="connection-empty-message"></div>
                        <p class="mb-3">
                            <a href="#" id="connection-empty-article" target="_blank" rel="noopener noreferrer"></a>
                        </p>
                        <button type="button" class="btn btn-outline-secondary" id="connection-empty-retry-btn">
                            <i class="bi bi-arrow-clockwise me-1"></i>Try again
                        </button>
                    </div>

                    <div id="connection-stage-preview" class="d-none">
                        <p class="text-muted small">
                            From <a href="#" id="connection-article-link" target="_blank" rel="noopener noreferrer"></a>.
                            The wording below is copied from the article. Saving replaces the description on this connection.
                        </p>
                        <div id="connection-current-description" class="d-none mb-3">
                            <h2 class="h6 text-muted">Current description</h2>
                            <div class="border rounded p-3 bg-light small" id="connection-current-description-text"></div>
                        </div>
                        <h2 class="h6">Passages</h2>
                        <div id="connection-passages" class="mb-3"></div>
                        <h2 class="h6">Other names in those passages</h2>
                        <p class="text-muted small mb-2">These are suggestions. Saving the description does not create them.</p>
                        <ul class="list-group mb-3" id="connection-suggestions"></ul>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary" id="connection-preview-retry-btn">
                                <i class="bi bi-arrow-clockwise me-1"></i>Try again
                            </button>
                            <a href="{{ $returnUrl }}" class="btn btn-outline-secondary">Cancel</a>
                            <button type="button" class="btn btn-success" id="connection-save-btn">
                                <i class="bi bi-check-circle me-1"></i>Save description
                            </button>
                        </div>
                        <div id="connection-save-error" class="alert alert-danger mt-3 d-none"></div>
                    </div>

                    <div id="connection-stage-done" class="d-none">
                        <div class="alert alert-success">
                            <i class="bi bi-check-circle me-2"></i>
                            Description saved from the Wikipedia article.
                        </div>
                        <a href="{{ $returnUrl }}" class="btn btn-primary">
                            <i class="bi bi-eye me-1"></i>View connection
                        </a>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card shadow-sm">
                <div class="card-header">
                    <h2 class="h6 mb-0">This connection</h2>
                </div>
                <div class="card-body">
                    <dl class="mb-0">
                        <dt>Subject</dt>
                        <dd>{{ $subjectSpan->name }}</dd>
                        <dt>Connection</dt>
                        <dd>{{ $connection->type->forward_predicate }}</dd>
                        <dt>Object</dt>
                        <dd class="mb-0">{{ $objectSpan->name }}</dd>
                    </dl>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

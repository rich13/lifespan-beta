@extends('layouts.app')

@section('title', 'Create New Span')

<x-shared.interactive-card-styles />

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'New Span',
        ]
    ]" />
@endsection

@section('page_tools')
    <a href="{{ route('spans.index') }}" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-x-circle me-1"></i>Cancel
    </a>
@endsection

@push('styles')
<style>
    .create-stage {
        display: none;
    }
    .create-stage.is-active {
        display: block;
    }
    .create-progress-panel {
        min-height: 280px;
        display: flex;
        flex-direction: column;
        align-items: center;
        justify-content: center;
        text-align: center;
        padding: 2rem 1rem;
    }
    .create-context-list dt {
        font-weight: 600;
        font-size: 0.8rem;
        text-transform: uppercase;
        letter-spacing: 0.02em;
        color: #6c757d;
    }
    .create-context-list dd {
        margin-bottom: 0.75rem;
    }
    .create-candidate {
        cursor: pointer;
        border: 2px solid #dee2e6;
    }
    .create-candidate.selected,
    .create-candidate:hover {
        border-color: #0d6efd;
    }
    .create-effect-notes {
        margin: 0.35rem 0 0.75rem 0.25rem;
        padding-left: 1rem;
        color: #6c757d;
        font-size: 0.85rem;
    }
    .create-action-badge {
        position: absolute;
        top: 0.5rem;
        right: 0.5rem;
        z-index: 3;
    }
    .create-preview-section .interactive-card-base {
        margin-bottom: 0.5rem;
        padding: 0.65rem 0.85rem;
    }
    .create-progress-item {
        position: relative;
        padding-left: 1.75rem;
    }
    .create-progress-mark {
        display: none;
        position: absolute;
        left: 0;
        top: 0.85rem;
        z-index: 4;
        width: 1.25rem;
        height: 1.25rem;
        border-radius: 50%;
        align-items: center;
        justify-content: center;
        background: #198754;
        color: #fff;
        font-size: 0.8rem;
    }
    .create-progress-item.is-current .create-progress-mark,
    .create-progress-item.is-done .create-progress-mark,
    .create-progress-item.is-failed .create-progress-mark {
        display: inline-flex;
    }
    .create-progress-item.is-current .interactive-card-base {
        box-shadow: 0 0 0 2px #0d6efd;
    }
    .create-progress-item.is-current .create-progress-mark {
        background: transparent;
        border: 2px solid #0d6efd;
        border-top-color: transparent;
        animation: create-progress-spin 0.8s linear infinite;
    }
    .create-progress-item.is-current .create-progress-mark i {
        visibility: hidden;
    }
    .create-progress-item.is-done {
        opacity: 0.72;
    }
    .create-progress-item.is-failed .interactive-card-base {
        box-shadow: 0 0 0 2px #dc3545;
    }
    .create-progress-item.is-failed .create-progress-mark {
        background: #dc3545;
    }
    .create-progress-item.is-waiting {
        opacity: 0.55;
    }
    @keyframes create-progress-spin {
        to { transform: rotate(360deg); }
    }
</style>
@endpush

@section('content')
<div class="container-fluid py-3" id="create-span-page"
     data-identify-url="{{ route('ai-yaml-generator.identify') }}"
     data-generate-url="{{ route('ai-yaml-generator.generate') }}"
     data-preview-url="{{ route('spans.create.preview') }}"
     data-existing-url="{{ route('spans.create.existing') }}"
     data-musicbrainz-url="{{ route('spans.create.musicbrainz') }}"
     data-youtube-lookup-url="{{ route('spans.create.youtube') }}"
     data-youtube-store-url="{{ route('spans.create.youtube.store') }}"
     data-store-url="{{ route('spans.store') }}"
     data-wikipedia-url="{{ route('wikipedia.search') }}"
     data-subtype-options-url="{{ route('spans.types.subtype-options', ['type' => '__TYPE__']) }}"
     data-date-explore-base="{{ url('/date') }}">
    <script type="application/json" id="create-ai-types">@json($aiSpanTypes)</script>
    <script type="application/json" id="create-classic-types">@json($classicSpanTypes)</script>
    <script type="application/json" id="create-timeless-types">@json(\App\Models\SpanType::getTimelessTypes())</script>

    <div class="row g-3">
        <div class="col-lg-8">
            <div class="card shadow-sm">
                <div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
                    <div>
                        <h1 class="h5 mb-0">
                            <i class="bi bi-plus-circle text-primary me-2"></i>Create a span
                        </h1>
                        <small class="text-muted">Describe something, check what the AI thinks it is, then create it. Nothing is saved until you choose Create.</small>
                    </div>
                    <div>
                        <span class="badge bg-secondary" id="stage-badge">Start</span>
                    </div>
                </div>
                <div class="card-body">
                    <div class="create-stage is-active" id="stage-prompt" data-stage="prompt">
                        <h2 class="h6 text-muted mb-3">What do you want to create?</h2>
                        <div class="mb-3">
                            <label for="create-query" class="form-label fw-medium">Name <span class="text-danger">*</span></label>
                            <input type="text" class="form-control" id="create-query" placeholder="For example, Ada Lovelace or the 2012 Olympics opening ceremony" required>
                        </div>
                        <div class="mb-3">
                            <label for="create-hint" class="form-label fw-medium">Disambiguation hint</label>
                            <input type="text" class="form-control" id="create-hint" placeholder="Optional. For example, the mathematician, or the Radiohead guitarist">
                            <div class="form-text">Use this when the name could mean more than one thing.</div>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary" id="find-span-btn">
                                <i class="bi bi-search me-1"></i>Find this
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="prompt-manual-btn">
                                <i class="bi bi-pencil me-1"></i>Create manually
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="prompt-link-btn">
                                <i class="bi bi-link-45deg me-1"></i>Import from a link
                            </button>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-link" data-stage="link">
                        <h2 class="h6 text-muted mb-3">Import from a link</h2>
                        <p class="text-muted small">Paste a YouTube video link. Other sources can be added later. Nothing is saved until you choose Create.</p>
                        <div class="mb-3">
                            <label for="create-link-url" class="form-label fw-medium">Link <span class="text-danger">*</span></label>
                            <input type="url" class="form-control" id="create-link-url" placeholder="https://www.youtube.com/watch?v=…" autocomplete="off">
                        </div>
                        <div id="create-link-error" class="alert alert-danger d-none"></div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary" id="create-link-back-btn">Back</button>
                            <button type="button" class="btn btn-primary" id="create-link-lookup-btn">
                                <i class="bi bi-search me-1"></i>Look up
                            </button>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-link-preview" data-stage="link-preview">
                        <h2 class="h6 text-muted mb-1">Review this video</h2>
                        <p class="text-muted small mb-3">The name comes from YouTube and can be edited. The date is a guess at when the video was recorded, from a recording date or from the title or description. The YouTube upload date is kept separately.</p>
                        <div id="create-link-existing" class="alert alert-warning d-none" role="status"></div>
                        <div id="create-link-thumb-wrap" class="text-center mb-3 d-none">
                            <img src="" alt="" id="create-link-thumb" class="img-fluid rounded create-link-preview-thumb">
                        </div>
                        <div class="mb-3">
                            <label for="create-link-name" class="form-label fw-medium">Name</label>
                            <input type="text" class="form-control" id="create-link-name" maxlength="255">
                        </div>
                        <dl class="row mb-3">
                            <dt class="col-sm-3">Type</dt>
                            <dd class="col-sm-9">Thing / video</dd>
                            <dt class="col-sm-3">Channel</dt>
                            <dd class="col-sm-9" id="create-link-channel"></dd>
                            <dt class="col-sm-3">YouTube ID</dt>
                            <dd class="col-sm-9" id="create-link-id"></dd>
                            <dt class="col-sm-3">Guessed date</dt>
                            <dd class="col-sm-9" id="create-link-date"></dd>
                            <dt class="col-sm-3">Uploaded</dt>
                            <dd class="col-sm-9" id="create-link-uploaded"></dd>
                        </dl>
                        <div id="create-link-preview-error" class="alert alert-danger d-none"></div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary" id="create-link-preview-back-btn">Back</button>
                            <button type="button" class="btn btn-success" id="create-link-store-btn">
                                <i class="bi bi-check-circle me-1"></i>Create span
                            </button>
                            <a href="#" class="btn btn-primary d-none" id="create-link-existing-btn">View existing span</a>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-identifying" data-stage="identifying">
                        <div class="create-progress-panel">
                            <div class="spinner-border text-primary mb-3" role="status" style="width: 3rem; height: 3rem;">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <h2 class="h5 text-muted mb-2">Working out what this is…</h2>
                            <p class="text-muted mb-0">Looking at <strong id="identifying-query"></strong></p>
                            <div id="identifying-existing" class="alert alert-warning d-none mt-4 mb-0 text-start" role="status"></div>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-confirm" data-stage="confirm">
                        <h2 class="h6 text-muted mb-1">Does this look right?</h2>
                        <p class="text-muted small">Pick a match, or change the name, type, and hint, then research it. Wikipedia articles are included here when we find them. Still nothing is saved.</p>
                        <div id="query-existing-notice" class="alert alert-warning d-none" role="status"></div>
                        <div id="candidate-list" class="mb-3"></div>
                        <div id="wikipedia-matches" class="d-none mb-3">
                            <h3 class="h6 text-muted mb-2">Wikipedia</h3>
                            <div id="wikipedia-match-list"></div>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="confirm-name" class="form-label fw-medium">Name</label>
                                <input type="text" class="form-control" id="confirm-name">
                            </div>
                            <div class="col-md-6">
                                <label for="confirm-type" class="form-label fw-medium">Type</label>
                                <select class="form-select" id="confirm-type">
                                    @foreach($aiSpanTypes as $type)
                                        <option value="{{ $type }}">{{ ucfirst($type) }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label for="confirm-hint" class="form-label fw-medium">Disambiguation hint</label>
                                <input type="text" class="form-control" id="confirm-hint">
                            </div>
                        </div>
                        <p class="small text-muted" id="confirm-summary"></p>
                        <div class="border rounded px-3 py-2 mb-3 d-flex flex-wrap align-items-center gap-2" id="create-research-approach">
                            <span class="small text-muted">Research approach</span>
                            <div class="btn-group btn-group-sm" role="group" aria-label="Research approach">
                                <button type="button" class="btn btn-success" id="approach-relationships" data-approach="relationships">Relationships</button>
                                <button type="button" class="btn btn-outline-secondary" id="approach-classic" data-approach="classic">Classic</button>
                            </div>
                            <span class="small text-muted" id="create-approach-note">Uses the live relationships. Switch to Classic to use the handwritten prompts.</span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-primary" id="research-span-btn">
                                <i class="bi bi-magic me-1"></i>Research this
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="identify-again-btn">
                                <i class="bi bi-arrow-clockwise me-1"></i>Search again
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="confirm-back-btn">
                                Back
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="confirm-manual-btn">
                                Create manually
                            </button>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-researching" data-stage="researching">
                        <div class="create-progress-panel">
                            <div class="spinner-border text-success mb-3" role="status" style="width: 3rem; height: 3rem;">
                                <span class="visually-hidden">Loading...</span>
                            </div>
                            <h2 class="h5 text-muted mb-2">AI is researching…</h2>
                            <p class="text-muted mb-1">Finding out about <strong id="researching-span-name"></strong></p>
                            <p class="text-muted small mb-1" id="researching-approach">Using the live relationships. Nothing is saved yet.</p>
                            <p class="text-muted small mb-0 d-none" id="researching-musicbrainz"></p>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-preview" data-stage="preview">
                        <div class="mb-3">
                            <h2 class="h6 text-muted mb-1" id="preview-heading">Review what will be created</h2>
                            <p class="text-muted small mb-0" id="preview-lead">Existing spans that will be updated or linked, and new spans that will be created. Dates on connection cards are the association period, not the other span’s own lifespan.</p>
                        </div>
                        <div id="existing-span-notice" class="alert alert-warning d-none"></div>
                        <div id="musicbrainz-notice" class="alert alert-info d-none"></div>
                        <div id="preview-loading" class="text-center py-5 d-none">
                            <div class="spinner-border text-primary" role="status">
                                <span class="visually-hidden">Loading preview...</span>
                            </div>
                            <p class="mt-2 text-muted">Preparing preview…</p>
                        </div>
                        <div id="preview-content"></div>
                        <div id="preview-error" class="alert alert-danger d-none"></div>
                        <details class="mt-3">
                            <summary class="small text-muted">Tweak the YAML</summary>
                            <textarea class="form-control font-monospace mt-2" id="create-yaml" rows="12"></textarea>
                            <button type="button" class="btn btn-outline-secondary btn-sm mt-2" id="refresh-preview-btn">
                                Update preview
                            </button>
                        </details>
                        <div class="mt-3">
                            <label for="create-state" class="form-label fw-medium">State</label>
                            <select class="form-select form-select-sm w-auto" id="create-state">
                                <option value="placeholder">Placeholder</option>
                                <option value="draft">Draft</option>
                                <option value="complete">Complete</option>
                            </select>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mt-3" id="preview-actions">
                            <button type="button" class="btn btn-outline-secondary" id="preview-back-btn">
                                Back
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="preview-research-btn">
                                <i class="bi bi-arrow-clockwise me-1"></i>Research again
                            </button>
                            <button type="button" class="btn btn-success" id="create-span-btn">
                                <i class="bi bi-check-circle me-1"></i>Create span
                            </button>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-merge" data-stage="merge">
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            A span with this name and type already exists. Merging updates that span. Nothing has been saved yet.
                        </div>
                        <p class="mb-3">
                            <strong id="merge-existing-name"></strong>
                            <span class="text-muted">(<span id="merge-existing-type"></span>)</span>
                        </p>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary" id="merge-back-btn">Back</button>
                            <button type="button" class="btn btn-primary" id="confirm-merge-btn">
                                <i class="bi bi-arrow-repeat me-1"></i>Merge and update
                            </button>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-manual" data-stage="manual">
                        <h2 class="h6 text-muted mb-3">Create manually</h2>
                        <form id="manual-span-form">
                            <div class="mb-3">
                                <label for="manual-name" class="form-label fw-medium">Name <span class="text-danger">*</span></label>
                                <input type="text" class="form-control" id="manual-name" name="name" required>
                                <div class="invalid-feedback" id="manual-name-error"></div>
                            </div>
                            <div class="row g-3 mb-3">
                                <div class="col-md-6">
                                    <label for="manual-type" class="form-label fw-medium">Type <span class="text-danger">*</span></label>
                                    <select class="form-select" id="manual-type" name="type_id" required>
                                        <option value="">Choose a type…</option>
                                        @foreach($spanTypes as $type)
                                            <option value="{{ $type->type_id }}">{{ ucfirst($type->name) }}</option>
                                        @endforeach
                                    </select>
                                    <div class="invalid-feedback" id="manual-type-error"></div>
                                </div>
                                <div class="col-md-6" id="manual-subtype-container" style="display: none;">
                                    <label for="manual-subtype" class="form-label fw-medium">Subtype</label>
                                    <select class="form-select" id="manual-subtype" name="subtype">
                                        <option value="">None (optional)</option>
                                    </select>
                                </div>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-medium">State <span class="text-danger">*</span></label>
                                <select class="form-select" id="manual-state" name="state">
                                    <option value="placeholder" selected>Placeholder</option>
                                    <option value="draft">Draft</option>
                                    <option value="complete">Complete</option>
                                </select>
                                <div class="form-text">Placeholder: no dates required. Draft and complete: a start year is required unless the type is timeless.</div>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-4">
                                    <label for="manual-start-year" class="form-label">Start year</label>
                                    <input type="number" class="form-control" id="manual-start-year" name="start_year">
                                    <div class="invalid-feedback" id="manual-start-year-error"></div>
                                </div>
                                <div class="col-4">
                                    <label for="manual-start-month" class="form-label">Month</label>
                                    <input type="number" class="form-control" id="manual-start-month" name="start_month" min="1" max="12">
                                </div>
                                <div class="col-4">
                                    <label for="manual-start-day" class="form-label">Day</label>
                                    <input type="number" class="form-control" id="manual-start-day" name="start_day" min="1" max="31">
                                </div>
                            </div>
                            <div class="row g-2 mb-3">
                                <div class="col-4">
                                    <label for="manual-end-year" class="form-label">End year</label>
                                    <input type="number" class="form-control" id="manual-end-year" name="end_year">
                                </div>
                                <div class="col-4">
                                    <label for="manual-end-month" class="form-label">Month</label>
                                    <input type="number" class="form-control" id="manual-end-month" name="end_month" min="1" max="12">
                                </div>
                                <div class="col-4">
                                    <label for="manual-end-day" class="form-label">Day</label>
                                    <input type="number" class="form-control" id="manual-end-day" name="end_day" min="1" max="31">
                                </div>
                            </div>
                            <div id="manual-form-error" class="alert alert-danger d-none"></div>
                            <div class="d-flex flex-wrap gap-2">
                                <button type="button" class="btn btn-outline-secondary" id="manual-back-btn">Back</button>
                                <button type="submit" class="btn btn-primary" id="manual-save-btn">
                                    <i class="bi bi-check-circle me-1"></i>Create span
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="create-stage" id="stage-error" data-stage="error">
                        <div class="alert alert-warning">
                            <i class="bi bi-exclamation-triangle me-2"></i>
                            <strong>Something went wrong.</strong>
                            <span id="create-error-message"></span>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary" id="error-back-btn">Back</button>
                            <button type="button" class="btn btn-outline-primary" id="error-manual-btn">Create manually</button>
                        </div>
                    </div>

                    <div class="create-stage" id="stage-done" data-stage="done">
                        <div class="alert alert-success">
                            <i class="bi bi-check-circle me-2"></i>
                            <strong>Span created.</strong>
                            Taking you there now.
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="card shadow-sm mb-3">
                <div class="card-header">
                    <h2 class="h6 mb-0">What we are creating</h2>
                </div>
                <div class="card-body">
                    <dl class="create-context-list mb-0">
                        <dt>Name</dt>
                        <dd id="context-name">Not chosen yet</dd>
                        <dt>Type</dt>
                        <dd id="context-type">Not chosen yet</dd>
                        <dt>Hint</dt>
                        <dd id="context-hint">None</dd>
                        <dt>Summary</dt>
                        <dd id="context-summary" class="mb-0">Enter a name to start.</dd>
                    </dl>
                </div>
            </div>
            <div class="card shadow-sm" id="steer-card">
                <div class="card-header">
                    <h2 class="h6 mb-0">Steer the research</h2>
                </div>
                <div class="card-body">
                    <p class="text-muted small">Change these and research again. The preview updates before anything is saved.</p>
                    <div class="mb-2">
                        <label for="steer-name" class="form-label small mb-1">Name</label>
                        <input type="text" class="form-control form-control-sm" id="steer-name">
                    </div>
                    <div class="mb-2">
                        <label for="steer-type" class="form-label small mb-1">Type</label>
                        <select class="form-select form-select-sm" id="steer-type">
                            @foreach($aiSpanTypes as $type)
                                <option value="{{ $type }}">{{ ucfirst($type) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="steer-hint" class="form-label small mb-1">Disambiguation hint</label>
                        <input type="text" class="form-control form-control-sm" id="steer-hint">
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

@push('scripts')
<script>
$(function () {
    const $page = $('#create-span-page');
    if (!$page.length) {
        return;
    }

    const identifyUrl = $page.data('identify-url');
    const generateUrl = $page.data('generate-url');
    const previewUrl = $page.data('preview-url');
    const existingUrl = $page.data('existing-url');
    const musicbrainzUrl = $page.data('musicbrainz-url');
    const storeUrl = $page.data('store-url');
    const wikipediaUrl = $page.data('wikipedia-url');
    const subtypeOptionsUrl = $page.data('subtype-options-url');
    const dateExploreBase = $page.data('date-explore-base') || '/date';
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    let researchApproach = 'relationships';
    let aiTypes = [];
    let classicTypes = [];
    let timelessTypes = [];
    try {
        aiTypes = JSON.parse($('#create-ai-types').text() || '[]');
        classicTypes = JSON.parse($('#create-classic-types').text() || '[]');
        timelessTypes = JSON.parse($('#create-timeless-types').text() || '[]');
    } catch (e) {
        aiTypes = [];
        classicTypes = [];
        timelessTypes = [];
    }

    const stageLabels = {
        prompt: 'Start',
        identifying: 'Identifying',
        confirm: 'Confirm',
        researching: 'Researching',
        preview: 'Preview',
        merge: 'Merge',
        manual: 'Manual',
        error: 'Error',
        done: 'Done'
    };

    let draft = {
        query: '',
        hint: '',
        name: '',
        type: '',
        disambiguation: '',
        summary: '',
        state: 'placeholder',
        yaml: '',
        candidates: [],
        wikipedia: [],
        existingMatches: [],
        existingSpan: null,
        nearMissAcceptances: [],
        musicbrainzId: '',
        previousStage: 'prompt'
    };
    let existingLookupToken = 0;
    let musicbrainzLookupToken = 0;

    function showStage(stage) {
        $('.create-stage').removeClass('is-active');
        $('#stage-' + stage).addClass('is-active');
        $('#stage-badge').text(stageLabels[stage] || stage);
    }

    function escapeHtml(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function ajaxErrorMessage(xhr, fallback) {
        const json = xhr.responseJSON || {};
        if (json.error) {
            return json.error;
        }
        if (json.errors) {
            const first = Object.values(json.errors)[0];
            if (Array.isArray(first) && first.length) {
                return first[0];
            }
        }
        if (json.message) {
            return json.message;
        }
        return fallback;
    }

    function showError(message, backStage) {
        draft.previousStage = backStage || 'prompt';
        $('#create-error-message').text(message || 'Please try again.');
        showStage('error');
    }

    function updateContext() {
        $('#context-name').text(draft.name || draft.query || 'Not chosen yet');
        $('#context-type').text(draft.type ? draft.type : 'Not chosen yet');
        $('#context-hint').text(draft.disambiguation || draft.hint || 'None');
        $('#context-summary').text(draft.summary || 'Enter a name to start.');
        $('#steer-name').val(draft.name || draft.query || '');
        if (draft.type) {
            $('#steer-type').val(draft.type);
            $('#confirm-type').val(draft.type);
        }
        $('#steer-hint').val(draft.disambiguation || draft.hint || '');
        syncApproachForType();
    }

    function setResearchApproach(approach) {
        researchApproach = approach === 'classic' ? 'classic' : 'relationships';
        $('#approach-relationships')
            .toggleClass('btn-success', researchApproach === 'relationships')
            .toggleClass('btn-outline-secondary', researchApproach !== 'relationships');
        $('#approach-classic')
            .toggleClass('btn-success', researchApproach === 'classic')
            .toggleClass('btn-outline-secondary', researchApproach !== 'classic');
        $('#create-approach-note').text(
            researchApproach === 'classic'
                ? 'Uses the handwritten prompts. Switch to Relationships to use the live relationships.'
                : 'Uses the live relationships. Switch to Classic to use the handwritten prompts.'
        );
    }

    function syncApproachForType() {
        const type = draft.type || $('#confirm-type').val() || $('#steer-type').val();
        const classicOk = !type || classicTypes.indexOf(type) !== -1;
        $('#approach-classic').prop('disabled', !classicOk);
        if (!classicOk && researchApproach === 'classic') {
            setResearchApproach('relationships');
        }
        if (!classicOk) {
            $('#create-approach-note').text('Uses the live relationships. Classic prompts cover person, organisation, place, event, thing, and band.');
        }
    }

    function readPrompt() {
        draft.query = $('#create-query').val().trim();
        draft.hint = $('#create-hint').val().trim();
        if (!draft.name) {
            draft.name = draft.query;
        }
        if (!draft.disambiguation) {
            draft.disambiguation = draft.hint;
        }
    }

    function applyCandidate(candidate) {
        draft.name = candidate.name || draft.name;
        draft.type = candidate.type || draft.type;
        draft.disambiguation = candidate.disambiguation || draft.disambiguation || draft.hint;
        draft.summary = candidate.summary || '';
        $('#confirm-name').val(draft.name);
        $('#confirm-type').val(draft.type);
        $('#confirm-hint').val(draft.disambiguation);
        $('#confirm-summary').text(draft.summary);
        updateContext();
        syncApproachForType();
    }

    function existingMatch(name, type) {
        const wanted = (name || '').trim().toLowerCase();
        const matches = (draft.existingMatches || []).filter(function (match) {
            return match.exists && (match.name || '').trim().toLowerCase() === wanted;
        });
        if (!matches.length) {
            return null;
        }
        if (type) {
            const typed = matches.find(function (match) {
                return match.type === type || (match.span && match.span.type === type);
            });
            if (typed) {
                return typed;
            }
        }
        return matches[0];
    }

    function existsBadge(match) {
        if (!match || !match.span) {
            return '';
        }
        return '<span class="badge bg-warning text-dark">Exists</span>';
    }

    function existsAction(match) {
        if (!match || !match.span) {
            return '';
        }
        if (match.span.improve_url) {
            return '<a href="' + escapeHtml(match.span.improve_url) + '" class="btn btn-sm btn-success text-nowrap align-self-center">Improve</a>';
        }
        return '<a href="' + escapeHtml(match.span.url) + '" class="btn btn-sm btn-outline-secondary text-nowrap align-self-center">View</a>';
    }

    function renderExistingAlert($el, match) {
        if (!match || !match.span) {
            $el.addClass('d-none').empty();
            return;
        }
        let html = '<span class="badge bg-warning text-dark me-1">Exists</span> ';
        html += '<strong>' + escapeHtml(match.span.name) + '</strong> is already a span. ';
        if (match.span.improve_url) {
            html += '<a href="' + escapeHtml(match.span.improve_url) + '" class="alert-link">Improve it</a> instead of creating another.';
        } else {
            html += '<a href="' + escapeHtml(match.span.url) + '" class="alert-link">View it</a> instead of creating another.';
        }
        $el.removeClass('d-none').html(html);
    }

    function rememberExistingMatches(matches) {
        draft.existingMatches = matches || [];
        renderExistingAlert($('#identifying-existing'), existingMatch(draft.query));
        renderExistingAlert($('#query-existing-notice'), existingMatch(draft.query) || existingMatch(draft.name));
    }

    function withExistsAction($card, match) {
        const action = existsAction(match);
        if (!action) {
            return $card;
        }
        const $row = $('<div class="d-flex align-items-stretch gap-2 mb-2"></div>');
        $card.removeClass('mb-2').addClass('flex-grow-1 mb-0');
        $row.append($card).append(action);
        return $row;
    }

    function lookupNames(names, callback) {
        const candidates = [];
        const seen = {};
        names.forEach(function (candidate) {
            const name = (candidate && candidate.name ? candidate.name : '').trim();
            if (!name) {
                return;
            }
            const key = name.toLowerCase() + '|' + (candidate.type || '');
            if (seen[key]) {
                return;
            }
            seen[key] = true;
            candidates.push({
                name: name,
                type: candidate.type || ''
            });
        });
        if (!candidates.length) {
            callback([]);
            return;
        }
        const token = ++existingLookupToken;
        $.ajax({
            url: existingUrl,
            method: 'POST',
            data: {
                candidates: candidates,
                _token: csrfToken
            },
            success: function (response) {
                if (token !== existingLookupToken) {
                    return;
                }
                callback(response.matches || []);
            },
            error: function () {
                if (token !== existingLookupToken) {
                    return;
                }
                callback(draft.existingMatches || []);
            }
        });
    }

    function lookupExisting(callback) {
        const names = [];
        if (draft.query) {
            names.push({ name: draft.query });
        }
        draft.candidates.forEach(function (candidate) {
            if (candidate.name) {
                names.push({
                    name: candidate.name,
                    type: candidate.type || ''
                });
            }
        });
        (draft.wikipedia || []).forEach(function (result) {
            if (result.title) {
                names.push({ name: result.title });
            }
        });
        if (!names.length) {
            rememberExistingMatches([]);
            callback();
            return;
        }
        lookupNames(names, function (matches) {
            rememberExistingMatches(matches);
            callback();
        });
    }

    function renderCandidates() {
        const $list = $('#candidate-list');
        $list.empty();
        draft.candidates.forEach(function (candidate, index) {
            const selected = index === 0 ? ' selected' : '';
            const summary = candidate.summary
                ? '<p class="small text-muted mb-0">' + escapeHtml(candidate.summary) + '</p>'
                : '';
            const match = existingMatch(candidate.name, candidate.type);
            const card = $(
                '<button type="button" class="card create-candidate w-100 text-start mb-2' + selected + '">' +
                    '<div class="card-body py-2">' +
                        '<div class="d-flex justify-content-between align-items-start gap-2">' +
                            '<strong>' + escapeHtml(candidate.name) + '</strong>' +
                            '<span class="d-flex flex-wrap gap-1 justify-content-end">' +
                                existsBadge(match) +
                                '<span class="badge bg-secondary">' + escapeHtml(candidate.type) + '</span>' +
                            '</span>' +
                        '</div>' +
                        summary +
                    '</div>' +
                '</button>'
            );
            card.on('click', function () {
                $('.create-candidate').removeClass('selected');
                card.addClass('selected');
                applyCandidate(candidate);
            });
            $list.append(withExistsAction(card, match));
        });
    }

    function renderWikipediaMatches() {
        const $wrap = $('#wikipedia-matches');
        const $list = $('#wikipedia-match-list');
        $list.empty();

        const knownNames = {};
        draft.candidates.forEach(function (candidate) {
            if (candidate.name) {
                knownNames[candidate.name.toLowerCase()] = true;
            }
        });

        const matches = (draft.wikipedia || []).filter(function (result) {
            const title = (result.title || '').trim();
            return title !== '' && !knownNames[title.toLowerCase()];
        }).slice(0, 5);

        if (!matches.length) {
            $wrap.addClass('d-none');
            return;
        }

        $wrap.removeClass('d-none');
        matches.forEach(function (result) {
            const description = result.description
                ? '<p class="small text-muted mb-0">' + escapeHtml(result.description) + '</p>'
                : '';
            const match = existingMatch(result.title);
            const card = $(
                '<button type="button" class="card create-candidate w-100 text-start mb-2">' +
                    '<div class="card-body py-2">' +
                        '<div class="d-flex justify-content-between align-items-start gap-2">' +
                            '<strong>' + escapeHtml(result.title) + '</strong>' +
                            '<span class="d-flex flex-wrap gap-1 justify-content-end">' +
                                existsBadge(match) +
                                '<span class="badge bg-light text-dark border">Wikipedia</span>' +
                            '</span>' +
                        '</div>' +
                        description +
                    '</div>' +
                '</button>'
            );
            card.on('click', function () {
                $('.create-candidate').removeClass('selected');
                card.addClass('selected');
                const hint = (result.description || '').trim().slice(0, 500);
                applyCandidate({
                    name: result.title,
                    type: draft.type || $('#confirm-type').val(),
                    summary: hint,
                    disambiguation: hint
                });
            });
            $list.append(withExistsAction(card, match));
        });
    }

    function showIdentification(aiResponse, wikiResults) {
        draft.wikipedia = wikiResults || [];
        const suggestion = aiResponse && aiResponse.success ? aiResponse.suggestion : null;

        if (suggestion) {
            draft.candidates = [suggestion].concat(aiResponse.alternatives || []);
        } else {
            const usable = draft.wikipedia.filter(function (result) {
                return (result.title || '').trim() !== '';
            });
            if (!usable.length) {
                showError((aiResponse && aiResponse.error) || 'Could not identify this.', 'prompt');
                return;
            }
            draft.candidates = [];
        }

        lookupExisting(function () {
            if (suggestion) {
                applyCandidate(suggestion);
                renderCandidates();
                renderWikipediaMatches();
                showStage('confirm');
                return;
            }

            $('#candidate-list').empty();
            renderWikipediaMatches();
            const first = draft.wikipedia.find(function (result) {
                return (result.title || '').trim() !== '';
            });
            const hint = ((first && first.description) || '').trim().slice(0, 500);
            applyCandidate({
                name: first.title,
                type: $('#confirm-type').val(),
                summary: hint,
                disambiguation: hint
            });
            $('#wikipedia-match-list .create-candidate').first().addClass('selected');
            showStage('confirm');
        });
    }

    function readConfirmFields() {
        draft.name = $('#confirm-name').val().trim();
        draft.type = $('#confirm-type').val();
        draft.disambiguation = $('#confirm-hint').val().trim();
        updateContext();
        syncApproachForType();
    }

    function readSteerFields() {
        draft.name = $('#steer-name').val().trim();
        draft.type = $('#steer-type').val();
        draft.disambiguation = $('#steer-hint').val().trim();
        $('#confirm-name').val(draft.name);
        $('#confirm-type').val(draft.type);
        $('#confirm-hint').val(draft.disambiguation);
        updateContext();
        syncApproachForType();
    }

    function identify() {
        if ($('#stage-confirm').hasClass('is-active')) {
            readConfirmFields();
            draft.query = draft.name;
            draft.hint = draft.disambiguation;
        } else {
            readPrompt();
            draft.name = draft.query;
            draft.disambiguation = draft.hint;
        }
        if (!draft.query) {
            $('#create-query').addClass('is-invalid').focus();
            return;
        }
        $('#create-query').removeClass('is-invalid');
        $('#identifying-query').text(draft.query);
        $('#identifying-existing').addClass('d-none').empty();
        showStage('identifying');
        updateContext();
        lookupNames([{ name: draft.query }], function (matches) {
            rememberExistingMatches(matches);
        });

        const wikiQuery = [draft.query, draft.hint].filter(Boolean).join(' ');
        let pending = 2;
        let aiResponse = null;
        let wikiResults = [];

        function finishIdentification() {
            pending -= 1;
            if (pending > 0) {
                return;
            }
            showIdentification(aiResponse, wikiResults);
        }

        $.ajax({
            url: identifyUrl,
            method: 'POST',
            data: {
                query: draft.query,
                hint: draft.hint,
                _token: csrfToken
            },
            success: function (response) {
                aiResponse = response;
            },
            error: function (xhr) {
                aiResponse = {
                    success: false,
                    error: ajaxErrorMessage(xhr, 'Failed to identify this.')
                };
            },
            complete: finishIdentification
        });

        $.ajax({
            url: wikipediaUrl,
            method: 'GET',
            data: { query: wikiQuery, limit: 5 },
            success: function (response) {
                if (response.success && response.results) {
                    wikiResults = response.results;
                }
            },
            complete: finishIdentification
        });
    }

    function iconClass(category, typeId) {
        if (typeof window.lifespanBootstrapIconSuffix === 'function') {
            return 'bi bi-' + window.lifespanBootstrapIconSuffix(category, typeId);
        }
        return 'bi bi-box';
    }

    function spanBtnClass(typeId, state) {
        return state === 'placeholder' ? 'btn-placeholder' : ('btn-' + (typeId || 'person'));
    }

    function actionBadge(action) {
        const isCreate = action === 'create';
        const badgeClass = isCreate ? 'bg-success' : (action === 'update' ? 'bg-primary' : 'bg-info');
        const badgeLabel = isCreate ? 'Create' : (action === 'update' ? 'Update' : 'Link');
        return '<span class="badge ' + badgeClass + ' create-action-badge">' + badgeLabel + '</span>';
    }

    function dateExploreUrl(link) {
        return dateExploreBase + '/' + encodeURIComponent(link);
    }

    function renderDateButtons(card) {
        if (!card.start) {
            return '';
        }
        const preposition = card.date_preposition || 'from';
        let html = '<button type="button" class="btn inactive">' + escapeHtml(preposition) + '</button>';
        html += '<a href="' + escapeHtml(dateExploreUrl(card.start.link)) + '" class="btn btn-outline-date">';
        html += escapeHtml(card.start.label) + '</a>';
        if (card.end) {
            html += '<button type="button" class="btn inactive">to</button>';
            html += '<a href="' + escapeHtml(dateExploreUrl(card.end.link)) + '" class="btn btn-outline-date">';
            html += escapeHtml(card.end.label) + '</a>';
        }
        return html;
    }

    function renderNotes(notes) {
        if (!notes || !notes.length) {
            return '';
        }
        let html = '<ul class="create-effect-notes">';
        notes.forEach(function (note) {
            html += '<li>' + escapeHtml(note) + '</li>';
        });
        html += '</ul>';
        return html;
    }

    function renderSubjectCard(item) {
        const card = item.card || {};
        const span = card.span || {
            name: item.name,
            type: item.type,
            state: 'placeholder',
            url: item.url,
            icon: null
        };
        const icon = span.icon ? ('bi bi-' + span.icon) : iconClass('span', span.type);
        const nameBtn = span.url
            ? '<a href="' + escapeHtml(span.url) + '" class="btn ' + spanBtnClass(span.type, span.state) + ' text-start">' + escapeHtml(span.name) + '</a>'
            : '<button type="button" class="btn ' + spanBtnClass(span.type, span.state) + ' text-start">' + escapeHtml(span.name) + '</button>';
        const iconBtn = span.url
            ? '<a href="' + escapeHtml(span.url) + '" class="btn btn-outline-' + escapeHtml(span.type || 'person') + '" style="min-width: 40px;"><i class="' + icon + '"></i></a>'
            : '<button type="button" class="btn btn-outline-' + escapeHtml(span.type || 'person') + '" style="min-width: 40px;"><i class="' + icon + '"></i></button>';

        let html = '<div class="interactive-card-base mb-2 position-relative">';
        html += actionBadge(item.action || 'create');
        html += '<div class="btn-group btn-group-sm" role="group">';
        html += iconBtn + nameBtn;
        if (card.start) {
            if (span.type === 'person') {
                if (card.end) {
                    html += '<button type="button" class="btn inactive">lived from</button>';
                    html += '<a href="' + escapeHtml(dateExploreUrl(card.start.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.start.label) + '</a>';
                    html += '<button type="button" class="btn inactive">to</button>';
                    html += '<a href="' + escapeHtml(dateExploreUrl(card.end.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.end.label) + '</a>';
                } else {
                    html += '<button type="button" class="btn inactive">was born</button>';
                    html += '<a href="' + escapeHtml(dateExploreUrl(card.start.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.start.label) + '</a>';
                }
            } else {
                html += renderDateButtons(card);
            }
        }
        html += '</div></div>';
        html += renderNotes(item.changes || []);
        html += renderNearMissPrompt(item);
        return html;
    }

    function renderConnectionCard(item) {
        const card = item.card;
        if (!card || card.kind !== 'connection') {
            return renderLegacyEffectCard(item);
        }
        const subject = card.subject || {};
        const predicate = card.predicate || {};
        const object = card.object || {};
        const connectionIcon = predicate.icon
            ? ('bi bi-' + predicate.icon)
            : iconClass('connection', predicate.type_id);

        let html = '<div class="interactive-card-base mb-2 position-relative">';
        html += actionBadge(card.action || item.action || 'link');
        html += '<div class="btn-group btn-group-sm" role="group">';
        if (predicate.url) {
            html += '<a href="' + escapeHtml(predicate.url) + '" class="btn btn-outline-' + escapeHtml(predicate.type_id || 'connection') + '" style="min-width: 40px;" title="' + escapeHtml(predicate.label || '') + '">';
            html += '<i class="' + connectionIcon + '"></i></a>';
        } else {
            html += '<button type="button" class="btn btn-outline-' + escapeHtml(predicate.type_id || 'connection') + '" style="min-width: 40px;">';
            html += '<i class="' + connectionIcon + '"></i></button>';
        }
        if (subject.url) {
            html += '<a href="' + escapeHtml(subject.url) + '" class="btn ' + spanBtnClass(subject.type, subject.state) + '">';
            html += escapeHtml(subject.name || '') + '</a>';
        } else {
            html += '<button type="button" class="btn ' + spanBtnClass(subject.type, subject.state || 'placeholder') + '">';
            html += escapeHtml(subject.name || '') + '</button>';
        }
        if (predicate.url) {
            html += '<a href="' + escapeHtml(predicate.url) + '" class="btn btn-' + escapeHtml(predicate.type_id || 'connection') + '">';
            html += escapeHtml(predicate.label || '') + '</a>';
        } else {
            html += '<button type="button" class="btn btn-' + escapeHtml(predicate.type_id || 'connection') + '">';
            html += escapeHtml(predicate.label || '') + '</button>';
        }
        if (object.url) {
            html += '<a href="' + escapeHtml(object.url) + '" class="btn ' + spanBtnClass(object.type, object.state) + '">';
            html += escapeHtml(object.name || '') + '</a>';
        } else {
            html += '<button type="button" class="btn ' + spanBtnClass(object.type, object.state || 'placeholder') + '">';
            html += escapeHtml(object.name || '') + '</button>';
        }
        html += renderDateButtons(card);
        html += '</div></div>';
        html += renderNotes(card.notes || item.changes || []);
        html += renderNearMissPrompt(item);
        return html;
    }

    function renderLegacyEffectCard(item) {
        const badgeClass = item.action === 'create' ? 'bg-success' : (item.action === 'update' ? 'bg-primary' : 'bg-info');
        const badgeLabel = item.action === 'create' ? 'Create' : (item.action === 'update' ? 'Update' : 'Link');
        const title = item.url
            ? '<a href="' + escapeHtml(item.url) + '" class="text-decoration-none">' + escapeHtml(item.name) + '</a>'
            : escapeHtml(item.name);
        let html = '<div class="interactive-card-base mb-2">';
        html += '<div class="d-flex justify-content-between align-items-start gap-2 mb-1">';
        html += '<div><strong>' + title + '</strong></div>';
        html += '<span class="badge ' + badgeClass + '">' + badgeLabel + '</span>';
        html += '</div>';
        html += renderNotes(item.changes || []);
        html += renderNearMissPrompt(item);
        html += '</div>';
        return html;
    }

    function renderNearMissPrompt(item) {
        const misses = item && item.near_misses ? item.near_misses : [];
        if (!misses.length || (item.action && item.action !== 'create')) {
            return '';
        }

        const question = misses.length === 1
            ? ('Do you mean ' + misses[0].name + '?')
            : 'Do you mean one of these?';

        let html = '<div class="improve-near-miss alert alert-warning py-2 px-3 mb-2">';
        html += '<p class="mb-2">' + escapeHtml(question) + '</p>';
        html += '<div class="d-flex flex-wrap gap-2">';
        misses.forEach(function (miss) {
            html += '<button type="button" class="btn btn-sm btn-outline-primary improve-near-miss-use"';
            html += ' data-proposed-name="' + escapeHtml(item.name || '') + '"';
            html += ' data-proposed-type="' + escapeHtml(item.type || '') + '"';
            html += ' data-span-id="' + escapeHtml(miss.id || '') + '">';
            html += 'Use ' + escapeHtml(miss.name || '') + '</button>';
        });
        html += '<button type="button" class="btn btn-sm btn-outline-secondary improve-near-miss-keep">Keep ' + escapeHtml(item.name || '') + '</button>';
        html += '</div></div>';

        return html;
    }

    function renderSpanEffectCard(item) {
        if (item.role === 'subject') {
            return renderSubjectCard(item);
        }
        return renderConnectionCard(item);
    }

    function progressKey(item) {
        return [item.role || '', item.name || '', item.type || '', item.connection_type || '']
            .map(function (part) {
                return String(part).trim().toLowerCase();
            })
            .join('|');
    }

    function progressItem(item) {
        const $item = $('<div class="create-progress-item"></div>');
        $item.attr('data-progress-key', progressKey(item));
        $item.append('<span class="create-progress-mark" aria-hidden="true"><i class="bi bi-check-lg"></i></span>');
        $item.append(renderSpanEffectCard(item));
        return $item;
    }

    function previewSection(title, iconClassName, badgeClass, items, emptyText) {
        const $card = $('<div class="card mb-3 create-preview-section"></div>');
        const $header = $('<div class="card-header d-flex justify-content-between align-items-center"></div>');
        $header.append('<h3 class="h6 mb-0"><i class="bi ' + iconClassName + ' me-2"></i>' + escapeHtml(title) + '</h3>');
        $header.append($('<span class="badge"></span>').addClass(badgeClass).text(items.length));
        const $body = $('<div class="card-body"></div>');
        if (!items.length) {
            $body.append($('<p class="text-muted mb-0 small"></p>').text(emptyText));
        } else {
            items.forEach(function (item) {
                $body.append(progressItem(item));
            });
        }
        $card.append($header).append($body);
        return $card;
    }

    function displayPreviewContent(previewData) {
        const effects = previewData.span_effects || { updated: [], created: [] };
        const updated = effects.updated || [];
        const created = effects.created || [];
        const $content = $('#preview-content');
        $content.empty();
        $content.append(previewSection(
            'Existing spans',
            'bi-pencil-square text-primary',
            'bg-primary',
            updated,
            'No existing spans will be updated or linked.'
        ));
        $content.append(previewSection(
            'New spans',
            'bi-plus-circle text-success',
            'bg-success',
            created,
            'No new spans will be created.'
        ));
    }

    function beginCreationProgress() {
        const $items = $('#preview-content .create-progress-item');
        $items.removeClass('is-done is-current is-failed is-waiting');
        $items.find('.create-progress-mark i').attr('class', 'bi bi-check-lg');
        $items.addClass('is-waiting');
        $items.first().removeClass('is-waiting').addClass('is-current');
        $('#preview-heading').text('Creating…');
        $('#preview-lead').text('Each item is ticked as it is saved.');
        $('#stage-badge').text('Creating');
        $('#preview-actions button, #refresh-preview-btn, #create-state').prop('disabled', true);
    }

    function resetCreationProgress() {
        $('#preview-content .create-progress-item')
            .removeClass('is-done is-current is-failed is-waiting')
            .find('.create-progress-mark i').attr('class', 'bi bi-check-lg');
        $('#preview-heading').text('Review what will be created');
        $('#preview-lead').text('Existing spans that will be updated or linked, and new spans that will be created. Dates on connection cards are the association period, not the other span’s own lifespan.');
        $('#stage-badge').text('Preview');
        $('#preview-actions button, #refresh-preview-btn, #create-state').prop('disabled', false);
    }

    function markProgress(event) {
        const key = event.key || progressKey(event);
        const $item = $('#preview-content .create-progress-item').filter(function () {
            return $(this).attr('data-progress-key') === key
                && !$(this).hasClass('is-done')
                && !$(this).hasClass('is-failed');
        }).first();
        if (!$item.length) {
            return;
        }
        $item.removeClass('is-waiting is-current');
        if (event.status === 'failed') {
            $item.addClass('is-failed');
            $item.find('.create-progress-mark i').attr('class', 'bi bi-x-lg');
        } else {
            $item.addClass('is-done');
        }
        const $next = $('#preview-content .create-progress-item.is-waiting').first();
        if ($next.length) {
            $next.removeClass('is-waiting').addClass('is-current');
        }
        if ($item[0] && $item[0].scrollIntoView) {
            $item[0].scrollIntoView({ block: 'nearest' });
        }
    }

    function currentYaml() {
        const edited = $('#create-yaml').val();
        return edited && edited.trim() ? edited : draft.yaml;
    }

    function setCreateButtonLabel() {
        $('#create-span-btn').html(
            draft.existingSpan
                ? '<i class="bi bi-arrow-repeat me-1"></i>Review merge'
                : '<i class="bi bi-check-circle me-1"></i>Create span'
        );
    }

    function loadPreview() {
        const yaml = currentYaml();
        if (!yaml) {
            showError('There is no research to preview yet.', 'confirm');
            return;
        }
        draft.yaml = yaml;
        $('#create-yaml').val(yaml);
        showStage('preview');
        $('#preview-content').empty();
        $('#preview-error').addClass('d-none').text('');
        $('#existing-span-notice').addClass('d-none').empty();
        $('#preview-loading').removeClass('d-none');
        $('#preview-actions').addClass('d-none');

        $.ajax({
            url: previewUrl,
            method: 'POST',
            data: {
                ai_yaml: yaml,
                near_miss_acceptances: draft.nearMissAcceptances,
                _token: csrfToken
            },
            success: function (response) {
                $('#preview-loading').addClass('d-none');
                $('#preview-actions').removeClass('d-none');
                if (!response.success) {
                    $('#preview-error').removeClass('d-none').text(response.error || 'Failed to generate preview.');
                    return;
                }
                draft.existingSpan = response.existing_span || null;
                if (response.yaml) {
                    draft.yaml = response.yaml;
                    $('#create-yaml').val(response.yaml);
                }
                if (response.parsed) {
                    if (response.parsed.name) {
                        draft.name = response.parsed.name;
                    }
                    if (response.parsed.type && aiTypes.indexOf(response.parsed.type) !== -1) {
                        draft.type = response.parsed.type;
                    }
                    if (response.parsed.state) {
                        draft.state = response.parsed.state;
                        $('#create-state').val(response.parsed.state);
                    }
                    updateContext();
                }
                if (draft.existingSpan) {
                    let notice = '<span class="badge bg-warning text-dark me-1">Exists</span> ';
                    notice += '<a href="' + escapeHtml(draft.existingSpan.url) + '">' + escapeHtml(draft.existingSpan.name) + '</a> is already a span.';
                    if (draft.existingSpan.improve_url) {
                        notice += ' <a href="' + escapeHtml(draft.existingSpan.improve_url) + '">Improve it</a> instead of creating another.';
                    }
                    notice += ' Nothing is saved yet.';
                    $('#existing-span-notice').removeClass('d-none').html(notice);
                }
                setCreateButtonLabel();
                displayPreviewContent(response);
                if (response.import_discography) {
                    lookupMusicBrainz();
                } else {
                    clearMusicBrainzLookup();
                }
            },
            error: function (xhr) {
                $('#preview-loading').addClass('d-none');
                $('#preview-actions').removeClass('d-none');
                $('#preview-error').removeClass('d-none').text(ajaxErrorMessage(xhr, 'Failed to generate preview.'));
            }
        });
    }

    function clearMusicBrainzLookup() {
        musicbrainzLookupToken++;
        draft.musicbrainzId = '';
        $('#musicbrainz-notice').addClass('d-none').empty();
        $('#researching-musicbrainz').addClass('d-none').text('');
    }

    function lookupMusicBrainz() {
        draft.musicbrainzId = '';
        $('#musicbrainz-notice').removeClass('d-none').text('Checking MusicBrainz for a discography…');
        const $status = $('#researching-musicbrainz');
        if (draft.type !== 'person' && draft.type !== 'band') {
            clearMusicBrainzLookup();
            return;
        }
        $status.removeClass('d-none').text('Checking MusicBrainz for a discography…');
        const token = ++musicbrainzLookupToken;
        $.ajax({
            url: musicbrainzUrl,
            method: 'POST',
            data: {
                name: draft.name,
                type: draft.type,
                _token: csrfToken
            },
            success: function (response) {
                if (token !== musicbrainzLookupToken) {
                    return;
                }
                if (response.matched && response.artist && response.artist.id) {
                    draft.musicbrainzId = response.artist.id;
                    const message = 'MusicBrainz matched ' + response.artist.name + '. The discography will be imported when you create this span.';
                    $status.text(message);
                    $('#musicbrainz-notice').removeClass('d-none').text(message);
                    return;
                }
                $status.addClass('d-none').text('');
                $('#musicbrainz-notice').addClass('d-none').empty();
            },
            error: function () {
                if (token !== musicbrainzLookupToken) {
                    return;
                }
                $status.addClass('d-none').text('');
                $('#musicbrainz-notice').addClass('d-none').empty();
            }
        });
    }

    function research(fromSteer) {
        if (fromSteer) {
            readSteerFields();
        } else {
            readConfirmFields();
        }
        if (!draft.name || !draft.type) {
            showError('Choose a name and a type before researching.', 'confirm');
            return;
        }
        syncApproachForType();
        $('#researching-span-name').text(draft.name);
        $('#researching-approach').text(
            researchApproach === 'classic'
                ? 'Using the handwritten prompts. Nothing is saved yet.'
                : 'Using the live relationships. Nothing is saved yet.'
        );
        showStage('researching');
        updateContext();
        clearMusicBrainzLookup();

        $.ajax({
            url: generateUrl,
            method: 'POST',
            data: {
                name: draft.name,
                span_type: draft.type,
                disambiguation: draft.disambiguation,
                approach: researchApproach,
                _token: csrfToken
            },
            success: function (response) {
                if (!response.success || !response.yaml) {
                    showError(response.error || 'AI returned no usable data.', 'confirm');
                    return;
                }
                if (response.valid === false) {
                    showError(response.validation_error || 'AI returned YAML that could not be read.', 'confirm');
                    return;
                }
                draft.yaml = response.yaml;
                draft.nearMissAcceptances = [];
                $('#create-yaml').val(response.yaml);
                loadPreview();
            },
            error: function (xhr) {
                showError(ajaxErrorMessage(xhr, 'Failed to research this span.'), 'confirm');
            }
        });
    }

    function handleStoreJson(response, ok, $btn, original) {
        $btn.prop('disabled', false).html(original);
        resetCreationProgress();
        if (response.merge_available) {
            draft.existingSpan = response.existing_span || draft.existingSpan;
            $('#merge-existing-name').text((draft.existingSpan && draft.existingSpan.name) || draft.name);
            $('#merge-existing-type').text((draft.existingSpan && (draft.existingSpan.type_id || draft.existingSpan.type)) || draft.type);
            showStage('merge');
            return;
        }
        if (response.span_id) {
            showStage('done');
            window.setTimeout(function () {
                window.location.href = '/spans/' + response.span_id;
            }, 800);
            return;
        }
        showError(response.error || 'The span was not created.', 'preview');
        if (!ok) {
            return;
        }
    }

    async function readCreationStream(response) {
        showStage('preview');
        beginCreationProgress();
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';
        let completedId = null;
        let failedMessage = null;
        let sawFailure = false;

        while (true) {
            const chunk = await reader.read();
            if (chunk.done) {
                break;
            }
            buffer += decoder.decode(chunk.value, { stream: true });
            const lines = buffer.split('\n');
            buffer = lines.pop();
            lines.forEach(function (line) {
                const trimmed = line.trim();
                if (!trimmed) {
                    return;
                }
                let event;
                try {
                    event = JSON.parse(trimmed);
                } catch (error) {
                    return;
                }
                if (event.event === 'item') {
                    if (event.status === 'failed') {
                        sawFailure = true;
                    }
                    markProgress(event);
                } else if (event.event === 'status' && event.message) {
                    $('#preview-lead').text(event.message);
                } else if (event.event === 'complete') {
                    completedId = event.span_id;
                } else if (event.event === 'error') {
                    failedMessage = event.message || 'Failed to create the span.';
                }
            });
        }

        return {
            completedId: completedId,
            failedMessage: failedMessage,
            sawFailure: sawFailure
        };
    }

    function storeSpan(confirmMerge) {
        const yaml = currentYaml();
        draft.state = $('#create-state').val() || 'placeholder';
        if (!draft.name || !draft.type || !yaml) {
            showError('Name, type, and research are required before creating.', 'preview');
            return;
        }
        const $btn = confirmMerge ? $('#confirm-merge-btn') : $('#create-span-btn');
        const original = $btn.html();
        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Creating…');
        $('#preview-error').addClass('d-none').text('');

        const body = new FormData();
        body.append('name', draft.name);
        body.append('type_id', draft.type);
        body.append('state', draft.state);
        body.append('ai_yaml', yaml);
        body.append('confirm_merge', confirmMerge ? '1' : '0');
        body.append('stream', '1');
        if (draft.musicbrainzId) {
            body.append('musicbrainz_id', draft.musicbrainzId);
        }
        body.append('_token', csrfToken);

        fetch(storeUrl, {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/x-ndjson, application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            const contentType = response.headers.get('content-type') || '';
            if (contentType.indexOf('application/json') !== -1 || !response.body) {
                return response.json().then(function (data) {
                    handleStoreJson(data, response.ok, $btn, original);
                });
            }
            return readCreationStream(response).then(function (result) {
                if (result.failedMessage) {
                    resetCreationProgress();
                    $btn.prop('disabled', false).html(original);
                    $('#preview-error').removeClass('d-none').text(result.failedMessage);
                    return;
                }
                if (result.completedId) {
                    $('#preview-heading').text('Created');
                    $('#preview-lead').text(result.sawFailure
                        ? 'Saved, with one or more items that could not be linked. Opening the span…'
                        : 'Opening the span…');
                    window.setTimeout(function () {
                        window.location.href = '/spans/' + result.completedId;
                    }, result.sawFailure ? 1400 : 700);
                    return;
                }
                resetCreationProgress();
                $btn.prop('disabled', false).html(original);
                showError('The span was not created.', 'preview');
            });
        }).catch(function () {
            resetCreationProgress();
            $btn.prop('disabled', false).html(original);
            showError('Failed to create the span.', 'preview');
        });
    }

    function openManual() {
        if ($('#stage-confirm').hasClass('is-active') || $('#stage-preview').hasClass('is-active')) {
            draft.previousStage = 'confirm';
        } else if (!$('#stage-error').hasClass('is-active')) {
            draft.previousStage = 'prompt';
        }
        $('#manual-name').val(draft.name || draft.query || '');
        if (draft.type) {
            $('#manual-type').val(draft.type).trigger('change');
        }
        showStage('manual');
    }

    function updateManualStartYearRequirement() {
        const typeId = $('#manual-type').val();
        const state = $('#manual-state').val();
        const timeless = timelessTypes.indexOf(typeId) !== -1;
        if (timeless || state === 'placeholder') {
            $('#manual-start-year').removeAttr('required');
        } else {
            $('#manual-start-year').attr('required', 'required');
        }
    }

    $('#find-span-btn').on('click', identify);
    $('#create-query, #create-hint').on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            identify();
        }
    });
    $('#identify-again-btn').on('click', function () {
        readConfirmFields();
        draft.query = draft.name;
        draft.hint = draft.disambiguation;
        $('#create-query').val(draft.query);
        $('#create-hint').val(draft.hint);
        identify();
    });
    $('#create-research-approach').on('click', '[data-approach]', function () {
        if ($(this).prop('disabled')) {
            return;
        }
        setResearchApproach($(this).data('approach'));
        syncApproachForType();
    });
    $('#confirm-type, #steer-type').on('change', function () {
        draft.type = $(this).val();
        $('#confirm-type').val(draft.type);
        $('#steer-type').val(draft.type);
        updateContext();
    });
    $('#research-span-btn').on('click', function () {
        research(false);
    });
    $('#steer-research-btn, #preview-research-btn').on('click', function () {
        research(true);
    });
    $('#preview-back-btn, #merge-back-btn').on('click', function () {
        showStage('confirm');
    });
    $('#confirm-back-btn').on('click', function () {
        showStage('prompt');
    });
    $('#manual-back-btn').on('click', function () {
        showStage(draft.previousStage === 'confirm' ? 'confirm' : 'prompt');
    });
    $('#error-back-btn').on('click', function () {
        showStage(draft.previousStage || 'prompt');
    });
    $('#prompt-manual-btn, #confirm-manual-btn, #error-manual-btn').on('click', openManual);
    $('#refresh-preview-btn').on('click', loadPreview);

    $('#preview-content').on('click', '.improve-near-miss-use', function () {
        const $btn = $(this);
        draft.nearMissAcceptances.push({
            name: $btn.attr('data-proposed-name') || '',
            type: $btn.attr('data-proposed-type') || '',
            span_id: $btn.attr('data-span-id') || ''
        });
        loadPreview();
    });
    $('#preview-content').on('click', '.improve-near-miss-keep', function () {
        $(this).closest('.improve-near-miss').addClass('d-none');
    });
    $('#create-span-btn').on('click', function () {
        storeSpan(false);
    });
    $('#confirm-merge-btn').on('click', function () {
        storeSpan(true);
    });

    $('#manual-type').on('change', function () {
        const typeId = $(this).val();
        const $container = $('#manual-subtype-container');
        const $select = $('#manual-subtype');
        $select.empty().append('<option value="">None (optional)</option>');
        $container.hide();
        updateManualStartYearRequirement();
        if (!typeId) {
            return;
        }
        $.get(subtypeOptionsUrl.replace('__TYPE__', encodeURIComponent(typeId)))
            .done(function (subtypes) {
                if (subtypes && subtypes.length) {
                    subtypes.forEach(function (subtype) {
                        $select.append('<option value="' + escapeHtml(subtype) + '">' + escapeHtml(subtype.charAt(0).toUpperCase() + subtype.slice(1)) + '</option>');
                    });
                    $container.show();
                }
            });
    });
    $('#manual-state').on('change', updateManualStartYearRequirement);

    $('#manual-span-form').on('submit', function (event) {
        event.preventDefault();
        const $btn = $('#manual-save-btn');
        const original = $btn.html();
        $('#manual-form-error').addClass('d-none').text('');
        $('.is-invalid').removeClass('is-invalid');
        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Creating…');

        const payload = {
            name: $('#manual-name').val().trim(),
            type_id: $('#manual-type').val(),
            state: $('#manual-state').val(),
            start_year: $('#manual-start-year').val(),
            start_month: $('#manual-start-month').val(),
            start_day: $('#manual-start-day').val(),
            end_year: $('#manual-end-year').val(),
            end_month: $('#manual-end-month').val(),
            end_day: $('#manual-end-day').val(),
            _token: csrfToken
        };
        ['start_year', 'start_month', 'start_day', 'end_year', 'end_month', 'end_day'].forEach(function (field) {
            if (payload[field] === '') {
                delete payload[field];
            }
        });
        const subtype = $('#manual-subtype').val();
        if (subtype) {
            payload['metadata[subtype]'] = subtype;
        }

        $.ajax({
            url: storeUrl,
            method: 'POST',
            data: payload,
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            success: function (response) {
                if (response.span_id) {
                    window.location.href = '/spans/' + response.span_id;
                    return;
                }
                $btn.prop('disabled', false).html(original);
                $('#manual-form-error').removeClass('d-none').text('The span was not created.');
            },
            error: function (xhr) {
                $btn.prop('disabled', false).html(original);
                if (xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors) {
                    const errors = xhr.responseJSON.errors;
                    if (errors.name) {
                        $('#manual-name').addClass('is-invalid');
                        $('#manual-name-error').text(errors.name[0]);
                    }
                    if (errors.type_id) {
                        $('#manual-type').addClass('is-invalid');
                        $('#manual-type-error').text(errors.type_id[0]);
                    }
                    if (errors.start_year) {
                        $('#manual-start-year').addClass('is-invalid');
                        $('#manual-start-year-error').text(errors.start_year[0]);
                    }
                    const first = Object.values(errors)[0];
                    $('#manual-form-error').removeClass('d-none').text(Array.isArray(first) ? first[0] : 'Please check the form.');
                    return;
                }
                $('#manual-form-error').removeClass('d-none').text(ajaxErrorMessage(xhr, 'Failed to create the span.'));
            }
        });
    });

    updateContext();
});
</script>
@endpush

@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Import', 'url' => route('admin.import.index')],
        ['text' => 'Import from Wikimedia Commons'],
    ]" />
@endsection

@section('content')
<div class="wikimedia-commons-import-page"
     data-search-url="{{ route('admin.import.wikimedia-commons.search') }}"
     data-search-by-year-url="{{ route('admin.import.wikimedia-commons.search-by-year') }}"
     data-image-data-url="{{ route('admin.import.wikimedia-commons.get-image-data') }}"
     data-preview-url="{{ route('admin.import.wikimedia-commons.preview-import') }}"
     data-import-url="{{ route('admin.import.wikimedia-commons.import-image') }}"
     data-clear-cache-url="{{ route('admin.import.wikimedia-commons.clear-cache') }}">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
        <div>
            @if($originatingSpan)
                <a href="{{ route('spans.show', $originatingSpan) }}" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-arrow-left me-1"></i>
                    {{ $originatingSpan->name }}
                </a>
            @endif
        </div>
        <div class="d-flex align-items-center gap-2">
            <button type="button" class="btn btn-outline-secondary btn-sm" id="wikimediaClearCache">
                <i class="bi bi-arrow-clockwise me-1"></i>
                Clear Cache
            </button>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <div class="wikimedia-commons-search-bar">
                <div class="wikimedia-commons-search-query">
                    <label for="searchQuery" class="form-label">Search by person name or keywords</label>
                    <input type="text" class="form-control" id="searchQuery" placeholder="e.g., Paul McCartney, Beatles, London" value="{{ $initialSearch }}">
                </div>
                <div class="wikimedia-commons-search-year">
                    <label for="searchYear" class="form-label">Year</label>
                    <input type="number" class="form-control" id="searchYear" placeholder="Optional" min="1800" max="{{ date('Y') + 1 }}">
                </div>
                <button type="button" class="btn btn-primary" id="wikimediaSearchButton">
                    <i class="bi bi-search me-1"></i>
                    Search
                </button>
            </div>
        </div>
    </div>

    <div class="card mb-3 d-none" id="searchResultsCard">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h2 class="h6 mb-0">Search Results</h2>
            <small class="text-muted" id="searchResultsSummary"></small>
        </div>
        <div class="card-body">
            <div id="searchResults" class="wikimedia-commons-results-grid"></div>
        </div>
        <div class="card-footer" id="searchPagination"></div>
    </div>

    <div class="modal fade" id="wikimediaImageModal" tabindex="-1" aria-labelledby="wikimediaImageModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-xl modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="wikimediaImageModalLabel">Image Details</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div id="imageDetails" class="mb-3"></div>

                    <div class="mb-3">
                        <label for="targetSpanId" class="form-label">Connect to Span (Optional)</label>
                        <select class="form-select" id="targetSpanId">
                            <option value="">No connection</option>
                        </select>
                        <small class="text-muted">This image will be connected to the selected span via a 'features' connection</small>
                    </div>

                    <input type="hidden" id="originatingSpanId" value="{{ $originatingSpanId }}">
                    <input type="hidden" id="originatingSpanName" value="{{ $originatingSpanName }}">
                    <input type="hidden" id="originatingSpanUuid" value="{{ $originatingSpanUuid }}">

                    <div id="importPreview" class="mb-0"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="button" class="btn btn-success" id="importButton">
                        <i class="bi bi-download me-1"></i>
                        Import Image
                    </button>
                </div>
            </div>
        </div>
    </div>

    <div id="loadingOverlay" class="wikimedia-commons-loading-overlay position-fixed top-0 start-0 w-100 h-100 d-none">
        <div class="d-flex justify-content-center align-items-center h-100">
            <div class="bg-white rounded p-4 text-center">
                <div class="spinner-border text-primary mb-3" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="mb-0" id="loadingMessage">Loading...</p>
            </div>
        </div>
    </div>
</div>
@endsection

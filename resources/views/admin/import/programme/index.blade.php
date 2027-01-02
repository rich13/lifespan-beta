@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Import', 'url' => route('admin.import.index')],
        ['text' => 'Programme Importer'],
    ]" />
@endsection

@section('content')
<div class="container-fluid admin-programme-import-page"
     data-search-url="{{ route('admin.import.programme.search') }}"
     data-preview-url="{{ route('admin.import.programme.preview') }}"
     data-import-url="{{ route('admin.import.programme.import') }}">
    <div class="card mb-4">
        <div class="card-header">
            <h3 class="card-title mb-0">
                <i class="bi bi-collection-play me-2"></i>
                Programme Importer
            </h3>
        </div>
        <div class="card-body">
            <div class="alert alert-info">
                <p class="mb-2">
                    Search a public catalogue for a programme or series, preview the episodes, then import all of them or only the ones you want.
                    This first version uses TVmaze, which is broader than a specialist feed such as Braggoscope and often less complete.
                </p>
                <p class="mb-0 small">
                    Episode data is provided by <a href="https://www.tvmaze.com" target="_blank" rel="noopener noreferrer">TVmaze</a>
                    under CC BY-SA. Guest names appear when the catalogue includes them in the episode title.
                </p>
            </div>

            <div class="row align-items-end mb-3">
                <div class="col-md-8 mb-2">
                    <label for="programmeSearchQuery" class="form-label">Programme or series name</label>
                    <input type="text"
                           class="form-control"
                           id="programmeSearchQuery"
                           placeholder="e.g. Parkinson, In Our Time, Desert Island Discs"
                           maxlength="200">
                </div>
                <div class="col-md-4 mb-2">
                    <button type="button" class="btn btn-primary w-100" id="programmeSearchButton">
                        <i class="bi bi-search me-2"></i>Search
                    </button>
                </div>
            </div>

            <div id="programmeImportLoading" class="text-center d-none mb-3">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden">Loading...</span>
                </div>
                <p class="mt-2 text-muted mb-0" id="programmeImportLoadingText">Searching...</p>
            </div>

            <div id="programmeImportError" class="alert alert-danger d-none"></div>
            <div id="programmeImportNotice" class="alert alert-success d-none"></div>
        </div>
    </div>

    <div class="card mb-4 d-none" id="programmeSearchResultsCard">
        <div class="card-header">
            <h5 class="card-title mb-0">Search results</h5>
        </div>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>Show</th>
                        <th>Network</th>
                        <th>Years</th>
                        <th>Local match</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody id="programmeSearchResultsBody"></tbody>
            </table>
        </div>
    </div>

    <div class="card d-none" id="programmePreviewCard">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0" id="programmePreviewTitle">Preview</h5>
            <a href="#" class="small" id="programmePreviewSourceLink" target="_blank" rel="noopener noreferrer">View on TVmaze</a>
        </div>
        <div class="card-body">
            <p class="text-muted" id="programmePreviewSummary"></p>

            <div class="row g-3 mb-3">
                <div class="col-md-6">
                    <label for="programmeParentChoice" class="form-label">Import episodes onto</label>
                    <select class="form-select" id="programmeParentChoice"></select>
                </div>
                <div class="col-md-3" id="programmeParentSubtypeWrap">
                    <label for="programmeParentSubtype" class="form-label">New span subtype</label>
                    <select class="form-select" id="programmeParentSubtype">
                        <option value="programme">programme</option>
                        <option value="series">series</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="programmeEpisodeFilter" class="form-label">Filter episodes</label>
                    <input type="text" class="form-control" id="programmeEpisodeFilter" placeholder="Guest, date, or title">
                </div>
            </div>

            <div class="d-flex flex-wrap gap-2 mb-3">
                <button type="button" class="btn btn-outline-secondary btn-sm" id="programmeSelectAllButton">Select all</button>
                <button type="button" class="btn btn-outline-secondary btn-sm" id="programmeSelectNoneButton">Select none</button>
                <button type="button" class="btn btn-success btn-sm" id="programmeImportSelectedButton">Import selected</button>
                <button type="button" class="btn btn-primary btn-sm" id="programmeImportAllButton">Import all</button>
            </div>

            <div class="table-responsive programme-import-episode-table">
                <table class="table table-sm align-middle">
                    <thead class="table-light">
                        <tr>
                            <th class="programme-import-select-col">
                                <input type="checkbox" class="form-check-input" id="programmeSelectAllCheckbox" aria-label="Select all episodes">
                            </th>
                            <th>Episode</th>
                            <th>Broadcast</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody id="programmePreviewEpisodesBody"></tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection

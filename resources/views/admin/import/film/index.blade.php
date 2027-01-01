@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Import', 'url' => route('admin.import.index')],
        ['text' => 'Import Films from Wikidata'],
    ]" />
@endsection

@section('content')
<div class="container-fluid admin-film-import-page"
     data-search-url="{{ route('admin.import.film.search') }}"
     data-details-url="{{ route('admin.import.film.details') }}"
     data-import-url="{{ route('admin.import.film.import') }}"
     data-import-background-url="{{ route('admin.import.film.import-background') }}"
     data-status-url="{{ route('admin.import.film.status') }}">
    <div class="row">
        <div class="col-md-3 mb-4">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0">
                        <i class="bi bi-collection me-2"></i>Imported Films
                        <span class="badge bg-secondary ms-2" id="importedFilmCount">{{ count($films) }}</span>
                    </h6>
                </div>
                <div class="card-body p-0">
                    <div id="importedFilmList" class="list-group list-group-flush film-import-sidebar-list">
                        @forelse($films as $film)
                            @php
                                $wikidataId = $film->metadata['wikidata_id'] ?? null;
                            @endphp
                            @if($wikidataId)
                                <a href="#" class="list-group-item list-group-item-action film-item"
                                   data-film-id="{{ $wikidataId }}"
                                   data-film-name="{{ $film->name }}">
                                    <div class="d-flex w-100 justify-content-between">
                                        <h6 class="mb-1">{{ $film->name }}</h6>
                                    </div>
                                    @if($film->start_year)
                                        <small class="text-muted">{{ $film->start_year }}</small>
                                    @endif
                                </a>
                            @else
                                <div class="list-group-item">
                                    <div class="d-flex w-100 justify-content-between">
                                        <h6 class="mb-1">{{ $film->name }}</h6>
                                    </div>
                                    @if($film->start_year)
                                        <small class="text-muted">{{ $film->start_year }}</small>
                                    @endif
                                    <small class="text-warning d-block mt-1">No Wikidata ID</small>
                                </div>
                            @endif
                        @empty
                            <div class="p-3 text-center text-muted" id="importedFilmEmpty">
                                <i class="bi bi-film fs-1 mb-2"></i>
                                <p class="small mb-0">No films imported yet</p>
                            </div>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>

        <div class="col-md-9">
            <div class="card mb-4 d-none" id="filmBackgroundImportsCard">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <h6 class="card-title mb-0">
                        <i class="bi bi-hourglass-split me-2"></i>Background imports
                    </h6>
                    <span class="badge bg-primary" id="filmBackgroundImportCount">0</span>
                </div>
                <div class="list-group list-group-flush" id="filmBackgroundImportList"></div>
            </div>

            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-film me-2"></i>Search for Films
                    </h5>
                </div>
                <div class="card-body">
                    <div class="row mb-4">
                        <div class="col-md-10">
                            <label for="filmSearch" class="form-label">Enter a film title:</label>
                            <input type="text" class="form-control" id="filmSearch" placeholder="e.g. The Matrix, Inception, Pulp Fiction">
                        </div>
                        <div class="col-md-2 d-grid">
                            <label class="form-label">&nbsp;</label>
                            <button class="btn btn-primary" id="searchButton">
                                <i class="bi bi-search me-2"></i>Search
                            </button>
                        </div>
                    </div>

                    <div id="loadingIndicator" class="text-center d-none mb-3">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="mt-2 text-muted">Searching Wikidata...</p>
                    </div>

                    <div id="errorMessage" class="alert alert-danger d-none"></div>
                    <div id="filmImportNotice" class="alert d-none"></div>

                    <div id="searchResults" class="d-none">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="mb-0">Search Results:</h6>
                            <div class="d-flex gap-2">
                                <button type="button" class="btn btn-sm btn-outline-secondary" id="selectAllFilmsButton">
                                    Select all
                                </button>
                                <button type="button" class="btn btn-sm btn-success" id="importSelectedFilmsButton" disabled>
                                    Import selected
                                </button>
                            </div>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-hover align-middle">
                                <thead class="table-light">
                                    <tr>
                                        <th class="film-import-select-col">
                                            <input type="checkbox" class="form-check-input" id="selectAllFilmsCheckbox" aria-label="Select all films">
                                        </th>
                                        <th class="film-import-icon-col"></th>
                                        <th>Title</th>
                                        <th>Release Date</th>
                                        <th>Overview</th>
                                        <th>Status</th>
                                        <th class="text-center">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="searchResultsBody">
                                </tbody>
                            </table>
                        </div>
                        <div id="paginationControls" class="d-none mt-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <button id="prevPageButton" class="btn btn-sm btn-outline-secondary">
                                        <i class="bi bi-chevron-left"></i> Previous
                                    </button>
                                    <span class="mx-2 text-muted">
                                        Page <span id="currentPage">1</span>
                                    </span>
                                    <button id="nextPageButton" class="btn btn-sm btn-outline-secondary">
                                        Next <i class="bi bi-chevron-right"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row mt-4 d-none" id="filmPreviewRow">
                <div class="col-12">
                    <div class="card border-success">
                        <div class="card-header bg-success text-white">
                            <h5 class="card-title mb-0">
                                <i class="bi bi-info-circle me-2"></i>Film Preview
                            </h5>
                        </div>
                        <div class="card-body">
                            <div id="filmPreviewContent"></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

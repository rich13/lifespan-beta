@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Import', 'url' => route('admin.import.index')],
        ['text' => 'Import Books from Wikidata'],
    ]" />
@endsection

@section('content')
<div class="container-fluid admin-book-import-page"
     data-search-url="{{ route('admin.import.book.search') }}"
     data-details-url="{{ route('admin.import.book.details') }}"
     data-import-url="{{ route('admin.import.book.import') }}">
    <div class="row">
        <!-- Left Sidebar: Existing Books -->
        <div class="col-md-3 mb-4">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0">
                        <i class="bi bi-collection me-2"></i>Imported Books
                        <span class="badge bg-secondary ms-2">{{ count($books) }}</span>
                    </h6>
                </div>
                <div class="card-body p-0">
                    @if(count($books) > 0)
                        <div class="list-group list-group-flush book-import-sidebar-list">
                            @foreach($books as $book)
                                @php
                                    $wikidataId = $book->metadata['wikidata_id'] ?? null;
                                @endphp
                                <a href="#" class="list-group-item list-group-item-action book-item"
                                   @if($wikidataId)
                                       data-book-id="{{ $wikidataId }}"
                                   @endif
                                   data-book-name="{{ $book->name }}"
                                   data-search-title="{{ $book->search_title }}"
                                   @if($book->search_author)
                                       data-search-author="{{ $book->search_author }}"
                                   @endif>
                                    <div class="d-flex w-100 justify-content-between">
                                        <h6 class="mb-1">{{ $book->name }}</h6>
                                    </div>
                                    @if($book->start_year)
                                        <small class="text-muted">{{ $book->start_year }}</small>
                                    @endif
                                    @if(!$wikidataId)
                                        <small class="text-warning d-block mt-1">No Wikidata ID - will search by title</small>
                                    @endif
                                </a>
                            @endforeach
                        </div>
                    @else
                        <div class="p-3 text-center text-muted">
                            <i class="bi bi-book fs-1 mb-2"></i>
                            <p class="small mb-0">No books imported yet</p>
                        </div>
                    @endif
                </div>
            </div>
        </div>
        
        <!-- Main Content: Search and Results -->
        <div class="col-md-9">
    <!-- Search Interface -->
    <div class="row">
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-book me-2"></i>Search for Books
                    </h5>
                </div>
                <div class="card-body">
                    <!-- Search Form -->
                    <div class="row mb-4">
                        <div class="col-md-10">
                            <label for="bookSearch" class="form-label">Enter a book title:</label>
                            <input type="text" class="form-control" id="bookSearch" placeholder="e.g. 1984, The Great Gatsby, Pride and Prejudice">
                        </div>
                        <div class="col-md-2 d-grid">
                            <label class="form-label">&nbsp;</label>
                            <button class="btn btn-primary" id="searchButton">
                                <i class="bi bi-search me-2"></i>Search
                            </button>
                        </div>
                    </div>

                    <!-- Loading Indicator -->
                    <div id="loadingIndicator" class="text-center d-none mb-3">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="mt-2 text-muted">Searching Wikidata...</p>
                    </div>

                    <!-- Error Messages -->
                    <div id="errorMessage" class="alert alert-danger d-none"></div>

                    <!-- Search Results -->
                    <div id="searchResults" class="d-none">
                        <h6 class="mb-3">Search Results:</h6>
                        <div class="table-responsive">
                            <table class="table table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th class="book-import-icon-col"></th>
                                        <th>Title</th>
                                        <th>Publication Date</th>
                                        <th>Description</th>
                                        <th class="text-center">Action</th>
                                    </tr>
                                </thead>
                                <tbody id="searchResultsBody">
                                    <!-- Results will be populated here -->
                                </tbody>
                            </table>
                        </div>
                        <!-- Pagination Controls -->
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
        </div>
    </div>

    <!-- Book Details Preview -->
    <div class="row mt-4 d-none" id="bookPreviewRow">
        <div class="col-12">
            <div class="card border-success">
                <div class="card-header bg-success text-white">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-info-circle me-2"></i>Book Preview
                    </h5>
                </div>
                <div class="card-body">
                    <div id="bookPreviewContent">
                        <!-- Book details will be populated here -->
                    </div>
                </div>
            </div>
        </div>
    </div>
        </div>
    </div>
</div>
@endsection

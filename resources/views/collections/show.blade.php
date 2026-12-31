@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Collections',
            'url' => route('collections.index'),
            'icon' => 'grid-3x3-gap',
            'icon_category' => 'bi'
        ],
        [
            'text' => $collection->name,
            'icon' => 'grid-3x3-gap',
            'icon_category' => 'bi'
        ]
    ]" />
@endsection

@section('page_tools')
    <div class="d-flex gap-2 align-items-center">
        @auth
            @if(Auth::user()->is_admin)
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#addItemModal">
                    <i class="bi bi-plus-circle me-1"></i>Add Item
                </button>
            @endif
        @endauth
        <a href="{{ route('collections.index') }}" class="btn btn-sm btn-secondary">
            <i class="bi bi-arrow-left me-1"></i>Back to Collections
        </a>
    </div>
@endsection

@section('content')
<div class="container-fluid collections-show-page"
     data-csrf="{{ csrf_token() }}"
     data-collection-id="{{ $collection->id }}"
     data-search-url="/api/spans/search"
     @auth
         @if(Auth::user()->is_admin)
             data-add-url="{{ route('admin.collections.add-item', $collection) }}"
             data-remove-url="{{ route('admin.collections.remove-item', $collection) }}"
             data-remove-items-url="{{ route('admin.collections.remove-items', $collection) }}"
             data-cover-search-url="{{ route('admin.collections.cover-photos.search', $collection) }}"
             data-cover-store-url="{{ route('admin.collections.cover-photo.store', $collection) }}"
             data-cover-remove-url="{{ route('admin.collections.cover-photo.destroy', $collection) }}"
         @endif
     @endauth
>
    @php
        $photoSpan = $coverPhotoSpan;
        $imageUrl = $photoSpan ? \App\Support\StoredImageUrl::forSpan($photoSpan, 'large') : null;
        $hasCover = (bool) $imageUrl;
        $canEditCover = Auth::check() && Auth::user()->is_admin;
    @endphp

    @if($hasCover)
        <div class="card mb-3 overflow-hidden">
            <div class="position-relative collection-cover-image">
                <img src="{{ $imageUrl }}"
                     alt="{{ $collection->name }}"
                     class="w-100 h-100 collection-cover-photo">
                <div class="position-absolute bottom-0 start-0 end-0 p-4 collection-cover-caption">
                    <h1 class="text-white mb-2">{{ $collection->name }}</h1>
                    @if($collection->description)
                        <p class="text-white mb-2">{{ $collection->description }}</p>
                    @endif
                    <div class="d-flex flex-wrap gap-3 align-items-center">
                        <div class="d-flex gap-3 text-white-50 small">
                            <span>
                                <i class="bi bi-collection me-1"></i>
                                <span class="collection-item-count">{{ $contents->count() }}</span>
                                <span class="collection-item-count-label">{{ Str::plural('item', $contents->count()) }}</span>
                            </span>
                            <span>
                                <i class="bi bi-eye me-1"></i>
                                Public Collection
                            </span>
                        </div>
                        <div class="ms-auto d-flex flex-wrap gap-2 collection-cover-actions">
                            <a href="{{ route('spans.show', $photoSpan) }}"
                               class="btn btn-sm btn-outline-light"
                               title="View cover photo">
                                <i class="bi bi-camera me-1"></i>Cover Photo
                            </a>
                            @if($canEditCover)
                                <button type="button"
                                        class="btn btn-sm btn-outline-light collection-cover-edit"
                                        data-bs-toggle="modal"
                                        data-bs-target="#coverPhotoModal">
                                    <i class="bi bi-pencil me-1"></i>Change cover
                                </button>
                                <button type="button"
                                        class="btn btn-sm btn-outline-light collection-cover-remove">
                                    <i class="bi bi-x-circle me-1"></i>Remove cover
                                </button>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @else
        <div class="card mb-3">
            <div class="card-body">
                <div class="d-flex align-items-start gap-3">
                    <div class="flex-shrink-0">
                        <button type="button" class="btn btn-lg btn-info disabled collection-header-icon">
                            <i class="bi bi-grid-3x3-gap fs-3"></i>
                        </button>
                    </div>
                    <div class="flex-grow-1">
                        <h2 class="mb-2">{{ $collection->name }}</h2>
                        @if($collection->description)
                            <p class="text-muted mb-2">{{ $collection->description }}</p>
                        @endif
                        <div class="d-flex flex-wrap gap-3 align-items-center">
                            <div class="d-flex gap-3 text-muted small">
                                <span>
                                    <i class="bi bi-collection me-1"></i>
                                    <span class="collection-item-count">{{ $contents->count() }}</span>
                                    <span class="collection-item-count-label">{{ Str::plural('item', $contents->count()) }}</span>
                                </span>
                                <span>
                                    <i class="bi bi-eye me-1"></i>
                                    Public Collection
                                </span>
                            </div>
                            @if($canEditCover)
                                <button type="button"
                                        class="btn btn-sm btn-outline-primary collection-cover-edit"
                                        data-bs-toggle="modal"
                                        data-bs-target="#coverPhotoModal">
                                    <i class="bi bi-image me-1"></i>Set cover photo
                                </button>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif

    <div class="card">
        <div class="card-header d-flex flex-wrap align-items-center gap-2">
            <button type="button" class="btn btn-sm btn-secondary disabled collection-header-icon-small">
                <i class="bi bi-grid-3x3-gap"></i>
            </button>
            <h5 class="card-title mb-0">Items in this Collection</h5>
            @auth
                @if(Auth::user()->is_admin && $contents->isNotEmpty())
                    <div class="collection-cleanup-bar ms-auto">
                        <div class="form-check mb-0">
                            <input class="form-check-input collection-select-all" type="checkbox" id="collection-select-all">
                            <label class="form-check-label" for="collection-select-all">Select all</label>
                        </div>
                        <button type="button" class="btn btn-sm btn-outline-danger collection-remove-selected" disabled>
                            Remove selected (<span class="collection-selected-count">0</span>)
                        </button>
                    </div>
                @endif
            @endauth
        </div>

        @if($contents->isEmpty())
            <div class="card-body text-center py-5">
                <i class="bi bi-inbox display-4 text-muted mb-3"></i>
                <h5 class="text-muted">No items in this collection</h5>
                <p class="text-muted mb-3">This collection is empty.</p>
                @auth
                    @if(Auth::user()->is_admin)
                        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addItemModal">
                            <i class="bi bi-plus-circle me-1"></i>Add First Item
                        </button>
                    @endif
                @endauth
            </div>
        @else
            <div class="card-body">
                <div class="row g-3">
                    @foreach($contents as $item)
                        @php
                            $span = $item->child;
                            if (! $span) {
                                continue;
                            }

                            $featuredPhoto = \App\Models\Connection::where('type_id', 'features')
                                ->where('child_id', $span->id)
                                ->whereHas('parent', function($q) {
                                    $q->where('type_id', 'thing')
                                      ->whereJsonContains('metadata->subtype', 'photo');
                                })
                                ->with('parent')
                                ->first();

                            $imageUrl = null;
                            if ($featuredPhoto && $featuredPhoto->parent) {
                                $imageUrl = \App\Support\StoredImageUrl::forSpan($featuredPhoto->parent, 'medium');
                            }

                            $edge = $item->connectionSpan?->metadata['echolocation_edge'] ?? null;
                        @endphp
                        <div class="col-6 col-sm-4 col-md-3 col-lg-2 collection-item" data-connection-id="{{ $item->id }}">
                            <div class="card h-100 position-relative collection-item-card">
                                @auth
                                    @if(Auth::user()->is_admin)
                                        <label class="collection-item-select">
                                            <input class="form-check-input collection-item-checkbox" type="checkbox" value="{{ $item->id }}" aria-label="Select {{ $span->name }}">
                                        </label>
                                    @endif
                                @endauth
                                @if($imageUrl)
                                    <a href="{{ route('spans.show', $span) }}" class="d-block overflow-hidden">
                                        <img src="{{ $imageUrl }}"
                                             class="card-img-top collection-item-image"
                                             alt="{{ $span->name }}">
                                    </a>
                                @else
                                    <div class="card-img-top bg-light d-flex align-items-center justify-content-center collection-item-placeholder">
                                        <i class="bi bi-image text-muted collection-item-placeholder-icon"></i>
                                    </div>
                                @endif

                                <div class="card-body d-flex flex-column p-2">
                                    <div class="mb-1 d-flex flex-wrap gap-1">
                                        <span class="badge bg-primary rounded-pill collection-item-type">
                                            {{ $span->type->name ?? ucfirst($span->type_id) }}
                                        </span>
                                        @if($edge)
                                            <span class="badge bg-secondary rounded-pill collection-item-type">
                                                {{ $edge === 'end' ? 'End' : 'Start' }}
                                            </span>
                                        @endif
                                    </div>
                                    <h6 class="card-title mb-1 collection-item-title">
                                        <a href="{{ route('spans.show', $span) }}" class="text-decoration-none text-dark">
                                            {{ Str::limit($span->name, 50) }}
                                        </a>
                                    </h6>
                                    @if($span->description)
                                        <p class="card-text text-muted mb-1 collection-item-description">{{ Str::limit($span->description, 60) }}</p>
                                    @endif
                                    <div class="mt-auto">
                                        @if($span->start_year)
                                            <div class="text-muted mb-1 collection-item-dates">
                                                <i class="bi bi-calendar me-1"></i>{{ $span->start_year }}@if($span->end_year && $span->end_year != $span->start_year)-{{ $span->end_year }}@endif
                                            </div>
                                        @endif
                                        <div class="d-flex gap-1">
                                            <a href="{{ route('spans.show', $span) }}" class="btn btn-sm btn-outline-primary flex-grow-1">
                                                <i class="bi bi-eye"></i>
                                            </a>
                                            @auth
                                                @if(Auth::user()->is_admin)
                                                    <button type="button" class="btn btn-sm btn-outline-danger remove-item-btn" data-connection-id="{{ $item->id }}" data-item-name="{{ $span->name }}" title="Remove from collection">
                                                        Remove
                                                    </button>
                                                @endif
                                            @endauth
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endif
    </div>
</div>

@auth
    @if(Auth::user()->is_admin)
        <div class="modal fade" id="coverPhotoModal" tabindex="-1" aria-labelledby="coverPhotoModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="coverPhotoModalLabel">
                            {{ $hasCover ? 'Change cover photo' : 'Set cover photo' }}
                        </h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="cover-photo-search-input" class="form-label">Search public photos</label>
                            <input type="search" class="form-control" id="cover-photo-search-input" placeholder="Type to search photos..." autocomplete="off">
                            <input type="hidden" id="cover_photo_id">
                            <div id="cover-photo-search-results" class="list-group mt-2"></div>
                        </div>
                        <div id="cover-photo-error" class="alert alert-danger d-none"></div>
                        <div id="cover-photo-success" class="alert alert-success d-none"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="cover-photo-submit" disabled>
                            {{ $hasCover ? 'Use as cover' : 'Set cover photo' }}
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="addItemModal" tabindex="-1" aria-labelledby="addItemModalLabel" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="addItemModalLabel">Add Item to Collection</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="item_id" class="form-label">Search for a span to add</label>
                            <input type="text" class="form-control" id="span-search-input" placeholder="Type to search..." autocomplete="off">
                            <input type="hidden" id="item_id">
                            <div id="search-results" class="list-group mt-2"></div>
                        </div>
                        <div id="add-item-error" class="alert alert-danger d-none"></div>
                        <div id="add-item-success" class="alert alert-success d-none"></div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="button" class="btn btn-primary" id="add-item-submit" disabled>Add to Collection</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endauth
@endsection

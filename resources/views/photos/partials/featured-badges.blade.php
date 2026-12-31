@php
    $overlay = $overlay ?? true;
    $featuredConnections = $featuredConnections ?? collect();
    $canEdit = $canEdit ?? false;
@endphp

@if($featuredConnections->isNotEmpty() || $canEdit)
    <div class="{{ $overlay ? 'position-absolute bottom-0 end-0' : '' }} p-2 d-flex flex-wrap gap-1 align-items-center {{ $overlay ? 'justify-content-end photo-show-featured-badges' : 'justify-content-start photo-show-featured-badges-inline' }}"
         id="photo-show-featured-badges"
         data-search-url="{{ $canEdit ? route('photos.features.search', $photo) : '' }}"
         data-add-url="{{ $canEdit ? route('photos.features.store', $photo) : '' }}">
        @foreach($featuredConnections->take(6) as $conn)
            @if($conn->child)
                <a href="{{ route('photos.of', $conn->child) }}" class="badge bg-secondary text-decoration-none">
                    <i class="bi bi-person me-1"></i>{{ Str::limit($conn->child->name, 15) }}
                </a>
            @endif
        @endforeach
        @if($featuredConnections->count() > 6)
            <span class="badge bg-light text-dark">+{{ $featuredConnections->count() - 6 }}</span>
        @endif
        @if($canEdit)
            <div class="photo-show-feature-add">
                <button type="button"
                        class="badge photo-show-feature-add-toggle"
                        id="photo-show-feature-add-toggle"
                        aria-expanded="false"
                        aria-controls="photo-show-feature-search"
                        title="Add a person">
                    <i class="bi bi-plus-lg"></i>
                    <span class="visually-hidden">Add a person</span>
                </button>
                <div class="photo-show-feature-search d-none" id="photo-show-feature-search">
                    <label for="photo-show-feature-query" class="form-label small mb-1">Add a person</label>
                    <input type="search"
                           class="form-control form-control-sm"
                           id="photo-show-feature-query"
                           placeholder="Type a name"
                           autocomplete="off">
                    <div class="list-group list-group-flush photo-show-feature-results d-none" id="photo-show-feature-results"></div>
                    <div class="small mt-2 d-none" id="photo-show-feature-message"></div>
                </div>
            </div>
        @endif
    </div>
@endif

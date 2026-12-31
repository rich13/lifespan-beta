@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Stories',
            'icon' => 'book',
            'icon_category' => 'bi'
        ]
    ]" />
@endsection

@section('page_tools')
    <div class="d-flex gap-2 align-items-center">
        @auth
            <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#createStoryModal">
                <i class="bi bi-plus-circle me-1"></i>New Story
            </button>
        @endauth
    </div>
@endsection

@section('content')
<div class="container-fluid">
    @if($stories->isNotEmpty())
        <div class="row">
            @foreach($stories as $story)
                <div class="col-md-6 col-lg-4 mb-4">
                    <div class="card h-100">
                        <div class="card-body d-flex flex-column">
                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                <h5 class="card-title mb-0">
                                    <a href="{{ route('stories.show', $story) }}" class="text-decoration-none">
                                        {{ $story->name }}
                                    </a>
                                </h5>
                                <span class="badge bg-{{ $story->access_level === 'public' ? 'success' : ($story->access_level === 'private' ? 'danger' : 'warning') }}">
                                    {{ ucfirst($story->access_level) }}
                                </span>
                            </div>

                            @if($story->description)
                                <p class="text-muted small mb-2">{{ Str::limit($story->description, 160) }}</p>
                            @endif

                            <div class="mt-auto">
                                <div class="text-muted small mb-2">
                                    <i class="bi bi-book me-1"></i>
                                    {{ $story->featured_count }} {{ Str::plural('featured span', $story->featured_count) }}
                                </div>
                                <a href="{{ route('stories.show', $story) }}" class="btn btn-sm btn-outline-primary w-100">
                                    <i class="bi bi-eye me-1"></i>View Story
                                </a>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @else
        <div class="card">
            <div class="card-body text-center py-5">
                <i class="bi bi-book display-4 text-muted mb-3"></i>
                <h5 class="text-muted">No stories yet</h5>
                <p class="text-muted mb-3">Stories can be public, private, or shared. A story can only include items its audience can see.</p>
                @auth
                    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createStoryModal">
                        <i class="bi bi-plus-circle me-1"></i>Create First Story
                    </button>
                @endauth
            </div>
        </div>
    @endif
</div>

@auth
    <div class="modal fade" id="createStoryModal" tabindex="-1" aria-labelledby="createStoryModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="createStoryModalLabel">Create New Story</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <form action="{{ route('stories.store') }}" method="POST">
                    @csrf
                    <div class="modal-body">
                        <div class="mb-3">
                            <label for="story-name" class="form-label">Story Name</label>
                            <input type="text" class="form-control" id="story-name" name="name" required>
                        </div>
                        <div class="mb-3">
                            <label for="story-description" class="form-label">Description</label>
                            <textarea class="form-control" id="story-description" name="description" rows="3"></textarea>
                        </div>
                        <div class="mb-3">
                            <label for="story-access-level" class="form-label">Access</label>
                            <select class="form-select" id="story-access-level" name="access_level">
                                <option value="private" selected>Private</option>
                                <option value="shared">Shared</option>
                                <option value="public">Public</option>
                            </select>
                            <div class="form-text">A story can only include items that its audience can already see.</div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create Story</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endauth
@endsection

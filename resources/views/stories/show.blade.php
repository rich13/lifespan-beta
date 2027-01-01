@extends('layouts.app')

@php
    $crumbs = [
        [
            'text' => 'Stories',
            'url' => route('stories.index'),
            'icon' => 'book',
            'icon_category' => 'bi',
        ],
        [
            'text' => $story->name,
            'icon' => 'book',
            'icon_category' => 'bi',
        ],
    ];
    if ($editing) {
        $crumbs[1]['url'] = route('stories.show', $story);
        $crumbs[] = ['text' => 'Edit'];
    }
@endphp

@section('page_title')
    <x-breadcrumb :items="$crumbs" />
@endsection

@section('page_tools')
    @if($editing)
        <a href="{{ route('stories.show', $story) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-eye me-1"></i>View
        </a>
    @elseif($canEdit)
        <a href="{{ route('stories.edit', $story) }}" class="btn btn-sm btn-outline-primary">
            <i class="bi bi-wrench me-1"></i>Edit
        </a>
    @endif
    <a href="{{ route('stories.index') }}" class="btn btn-sm btn-secondary">
        <i class="bi bi-arrow-left me-1"></i>Back to Stories
    </a>
@endsection

@section('content')
<div class="container-fluid">
    <div class="mb-4">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <h1 class="h3 mb-0">{{ $story->name }}</h1>
            <x-spans.partials.status
                :span="$story"
                :access-url="route('stories.access-level.update', $story)"
                :groups-url="route('stories.group-permissions.get', $story)"
            />
        </div>
        @if($story->description)
            <p class="text-muted mb-0">{{ $story->description }}</p>
        @endif
    </div>

    <div class="row mb-4">
        <div class="col-md-4">
            <x-spans.cards.echo-card :span="$story" />
            <x-spans.cards.echo-questions-card :span="$story" />
        </div>
    </div>

    <div class="row g-4">
        <div class="{{ $editing ? 'col-lg-8' : 'col-12' }}">
            <div class="{{ $featured->isEmpty() ? 'd-none' : '' }}" id="story-feature-cards">
                @foreach($featured as $connection)
                    @include('stories.partials.featured-card', [
                        'connection' => $connection,
                        'story' => $story,
                        'canEdit' => $editing,
                    ])
                @endforeach
            </div>

            <div id="story-feature-empty" class="{{ $featured->isEmpty() ? '' : 'd-none' }}">
                <div class="card">
                    <div class="card-body text-center py-5">
                        <i class="bi bi-book display-4 text-muted mb-3"></i>
                        <h5 class="text-muted">Nothing in this story yet</h5>
                        <p class="text-muted mb-0">
                            @if($editing)
                                Search on the right to add a span or a connection.
                            @else
                                Spans and connections appear here when this story features them.
                            @endif
                        </p>
                    </div>
                </div>
            </div>
        </div>

        @if($editing)
            <div class="col-lg-4">
                <div class="card story-feature-search" id="story-feature-search"
                     data-search-url="{{ route('stories.search', $story) }}"
                     data-add-url="{{ route('stories.features.store', $story) }}">
                    <div class="card-body">
                        <label for="story-feature-query" class="form-label">Add to this story</label>
                        <div class="position-relative">
                            <input type="search" class="form-control" id="story-feature-query"
                                   placeholder="Search for a span or a connection" autocomplete="off">
                            <div class="list-group position-absolute top-100 start-0 w-100 shadow-sm z-3 d-none" id="story-feature-results"></div>
                        </div>
                        <div class="small mt-2 d-none" id="story-feature-message"></div>
                    </div>
                </div>
            </div>
        @endif
    </div>
</div>
@endsection

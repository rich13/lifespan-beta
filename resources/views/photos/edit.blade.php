@extends('layouts.app')

@section('title', 'Edit Photo: ' . $photo->name)

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Photos',
            'url' => route('photos.index'),
            'icon' => 'image',
            'icon_category' => 'action',
        ],
        [
            'text' => $photo->name,
            'url' => route('photos.show', $photo),
            'icon' => 'image',
            'icon_category' => 'span',
            'span' => $photo,
        ],
        [
            'text' => 'Edit',
        ],
    ]" />
@endsection

@section('page_tools')
    <button type="submit" form="photo-edit-form" class="btn btn-sm btn-success">
        <i class="bi bi-check-circle me-1"></i>Update Photo
    </button>
    <a href="{{ route('photos.show', $photo) }}" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-eye me-1"></i>View
    </a>
@endsection

@section('content')
@php
    $imageUrl = \App\Support\StoredImageUrl::forSpan($photo, 'large');
@endphp

<div class="container-fluid photo-edit-page">
    <form id="photo-edit-form" action="{{ route('photos.update', $photo) }}" method="POST">
        @csrf
        @method('PUT')

        <div class="row g-3">
            <div class="col-lg-5">
                <div class="card photo-edit-preview-card">
                    <div class="card-body photo-edit-preview-body">
                        @if($imageUrl)
                            <img src="{{ $imageUrl }}"
                                 alt="{{ $photo->name }}"
                                 class="photo-edit-preview-image">
                        @else
                            <div class="photo-edit-preview-missing">
                                <i class="bi bi-image"></i>
                                <p class="text-muted mb-0">No image available</p>
                            </div>
                        @endif
                    </div>
                </div>
            </div>

            <div class="col-lg-7">
                <div class="card">
                    <div class="card-body">
                        <div class="mb-2">
                            <label for="name" class="form-label">Photo Name *</label>
                            <input type="text"
                                   class="form-control @error('name') is-invalid @enderror"
                                   id="name"
                                   name="name"
                                   value="{{ old('name', $photo->name) }}"
                                   required>
                            @error('name')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-2">
                            <label for="description" class="form-label">Description</label>
                            <textarea class="form-control @error('description') is-invalid @enderror"
                                      id="description"
                                      name="description"
                                      rows="3">{{ old('description', $photo->description) }}</textarea>
                            @error('description')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-2">
                            <label class="form-label">Date Taken</label>
                            <div class="row g-2">
                                <div class="col-4">
                                    <input type="text"
                                           class="form-control @error('start_day') is-invalid @enderror"
                                           name="start_day"
                                           placeholder="DD"
                                           inputmode="numeric"
                                           value="{{ old('start_day', $photo->start_day) }}">
                                    @error('start_day')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-4">
                                    <input type="text"
                                           class="form-control @error('start_month') is-invalid @enderror"
                                           name="start_month"
                                           placeholder="MM"
                                           inputmode="numeric"
                                           value="{{ old('start_month', $photo->start_month) }}">
                                    @error('start_month')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                                <div class="col-4">
                                    <input type="text"
                                           class="form-control @error('start_year') is-invalid @enderror"
                                           name="start_year"
                                           placeholder="YYYY"
                                           inputmode="numeric"
                                           value="{{ old('start_year', $photo->start_year) }}">
                                    @error('start_year')
                                        <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>
                            </div>
                            <div class="form-text">Leave the day or month blank when it is not known.</div>
                        </div>

                        <div class="mb-2">
                            <label for="camera" class="form-label">Camera</label>
                            <input type="text"
                                   class="form-control @error('metadata.camera') is-invalid @enderror"
                                   id="camera"
                                   name="metadata[camera]"
                                   value="{{ old('metadata.camera', $photo->metadata['camera'] ?? '') }}">
                            @error('metadata.camera')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-3">
                            <label for="source_url" class="form-label">Source URL</label>
                            <input type="url"
                                   class="form-control @error('metadata.source_url') is-invalid @enderror"
                                   id="source_url"
                                   name="metadata[source_url]"
                                   value="{{ old('metadata.source_url', $photo->metadata['source_url'] ?? '') }}"
                                   placeholder="https://example.com/photo">
                            @error('metadata.source_url')
                                <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="d-flex justify-content-between">
                            <a href="{{ route('photos.show', $photo) }}" class="btn btn-outline-secondary">
                                <i class="bi bi-x-circle me-1"></i>Cancel
                            </a>
                            <button type="submit" class="btn btn-primary">
                                <i class="bi bi-check-circle me-1"></i>Update Photo
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>
@endsection

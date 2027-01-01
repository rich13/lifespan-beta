@extends('layouts.app')

@section('page_title')
    @php
        $breadcrumbItems = [
            [
                'text' => 'Photos',
                'url' => route('photos.index'),
                'icon' => 'image',
                'icon_category' => 'action'
            ],
            [
                'text' => $photo->name,
                'url' => route('photos.show', $photo),
                'icon' => 'image',
                'icon_category' => 'span'
            ]
        ];
    @endphp
    
    <x-breadcrumb :items="$breadcrumbItems" />
@endsection

@section('page_tools')
    <x-spans.span-tools 
        :span="$photo" 
        idPrefix="photo" 
        label="photo" />
@endsection

@section('content')
<div class="container-fluid">
    <div class="row">
        <!-- Main Photo Content -->
        <div class="col-lg-8">

            <!-- Photo Image -->
            @php
                $imageUrl = \App\Support\StoredImageUrl::forSpan($photo, 'large');
                $featuredConnections = $featuredConnections ?? collect();
                $canEdit = $canEdit ?? false;
            @endphp
            
            @if($imageUrl)
                <div class="card mb-4">
                    <div class="card-body p-0 position-relative">
                        <img src="{{ $imageUrl }}" 
                             alt="{{ $photo->name }}" 
                             class="img-fluid w-100 photo-show-image">
                        @include('photos.partials.featured-badges', [
                            'photo' => $photo,
                            'featuredConnections' => $featuredConnections,
                            'canEdit' => $canEdit,
                            'overlay' => true,
                        ])
                    </div>
                </div>
            @else
                <div class="card mb-4">
                    <div class="card-body text-center py-5">
                        <i class="bi bi-image text-muted photo-show-missing-image"></i>
                        <p class="text-muted mt-3">No image available</p>
                    </div>
                    @include('photos.partials.featured-badges', [
                        'photo' => $photo,
                        'featuredConnections' => $featuredConnections,
                        'canEdit' => $canEdit,
                        'overlay' => false,
                    ])
                </div>
            @endif

            <!-- Photo Connections -->
            <x-spans.partials.connections :span="$photo" />

        </div>

        <!-- Sidebar -->
        <div class="col-lg-4">
            <!-- Story Card -->
            <x-spans.partials.story :span="$photo" />

            <x-spans.cards.echo-card :span="$photo" />

            <x-spans.cards.echo-questions-card :span="$photo" />
            
            <!-- Location Card (if location connections exist) -->
            @php
                $hasLocationConnections = $photo->connectionsAsSubject()->where('type_id', 'located')->exists();
            @endphp
            
            @if($hasLocationConnections)
                <x-spans.cards.unified-location-card :span="$photo" />
            @endif

            <!-- Licence & sources -->
            <x-photos.licence-and-sources-card :photo="$photo" />

            <!-- EXIF Data Card -->
            <x-photos.exif-data-card :photo="$photo" />

            <!-- Annotations/Notes Card -->
            <x-spans.cards.note-spans-card :span="$photo" />

            <!-- Photo Status -->
            <div class="card">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-info-circle me-2"></i>Status
                    </h5>
                </div>
                <div class="card-body">
                    <x-spans.partials.status :span="$photo" />
                </div>
            </div>
        </div>
    </div>
</div>
@endsection
@props(['span'])

@php
    $metadata = $span->metadata ?? [];
    $youtubeId = $metadata['youtube_id'] ?? null;
    $embedUrl = is_string($youtubeId) && $youtubeId !== ''
        ? \App\Support\YoutubeVideoUrl::embedUrl($youtubeId)
        : null;
@endphp

<div class="card mb-4">
    <div class="card-body p-0">
        @if($embedUrl)
            <div class="ratio ratio-16x9 video-show-embed">
                <iframe src="{{ $embedUrl }}"
                        title="{{ $span->name }}"
                        allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                        allowfullscreen
                        loading="lazy"
                        referrerpolicy="strict-origin-when-cross-origin"></iframe>
            </div>
        @else
            <div class="text-center py-5">
                <i class="bi bi-camera-video text-muted video-show-missing-embed"></i>
                <p class="text-muted mt-3 mb-0">No video available</p>
            </div>
        @endif
    </div>
</div>

@props(['span'])

@php
    $metadata = $span->metadata ?? [];
    $youtubeUrl = $metadata['youtube_url'] ?? null;
    $youtubeId = $metadata['youtube_id'] ?? null;
    $channelName = $metadata['youtube_channel'] ?? null;
    $channelUrl = $metadata['youtube_channel_url'] ?? null;
    $uploadedAt = $metadata['youtube_uploaded_at'] ?? null;
    $dateSource = $metadata['youtube_date_source'] ?? null;
    $dateSourceLabel = match ($dateSource) {
        'recording' => 'YouTube recording date',
        'title' => 'the title',
        'description' => 'the description',
        default => null,
    };
    $uploadedLabel = null;
    if (is_string($uploadedAt) && $uploadedAt !== '') {
        try {
            $uploadedLabel = \Carbon\Carbon::parse($uploadedAt)->utc()->format('j F Y');
        } catch (\Throwable) {
            $uploadedLabel = null;
        }
    }
@endphp

<div class="card mb-3">
    <div class="card-header">
        <h6 class="card-title mb-0">
            <i class="bi bi-camera-video me-2"></i>Video
        </h6>
    </div>
    <div class="card-body">
        @if($span->start_year)
            <div class="mb-3">
                <small class="text-muted d-block">Guessed date:</small>
                <span class="text-body">{{ $span->formatted_start_date }}</span>
                @if($dateSourceLabel)
                    <small class="text-muted d-block">From {{ $dateSourceLabel }}.</small>
                @endif
            </div>
        @endif

        @if($uploadedLabel)
            <div class="mb-3">
                <small class="text-muted d-block">Uploaded to YouTube:</small>
                <span class="text-body">{{ $uploadedLabel }}</span>
            </div>
        @endif

        @if($channelName)
            <div class="mb-3">
                <small class="text-muted d-block">Channel:</small>
                @if($channelUrl)
                    <a href="{{ $channelUrl }}" target="_blank" rel="noopener noreferrer" class="text-decoration-none">
                        {{ $channelName }}
                        <i class="bi bi-box-arrow-up-right ms-1 video-card-external-icon"></i>
                    </a>
                @else
                    <span class="text-body">{{ $channelName }}</span>
                @endif
            </div>
        @endif

        <div class="d-grid gap-2">
            @if($youtubeUrl)
                <a href="{{ $youtubeUrl }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="btn btn-outline-primary btn-sm">
                    <i class="bi bi-box-arrow-up-right me-1"></i>View on YouTube
                </a>
            @endif
        </div>

        @if($youtubeId)
            <div class="mt-2">
                <small class="text-muted">
                    YouTube ID: {{ $youtubeId }}
                </small>
            </div>
        @endif
    </div>
</div>

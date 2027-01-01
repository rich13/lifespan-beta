@props(['title', 'item' => null, 'showThumbnail' => false, 'visibilityReasons' => null])

@php
    $visibility = $item['visible'] ?? ['you' => true, 'guest' => false, 'groups' => []];
    $thumbnailUrl = $showThumbnail ? ($item['thumbnail_url'] ?? null) : null;
    $reasons = $visibilityReasons ?? ($item['visibility_reasons'] ?? ['you' => '', 'guest' => '', 'groups' => []]);
    $initialReason = $reasons['you'] ?? '';
@endphp

<div class="card h-100 privacy-span-card"
     @if($item) data-span-id="{{ $item['id'] }}" @endif
     data-visibility="{{ json_encode($visibility) }}"
     data-visibility-reasons="{{ json_encode($reasons) }}">
    <div class="card-body">
        @if($item)
            <div class="d-flex justify-content-between align-items-center gap-2">
                <div class="d-flex align-items-center gap-2 privacy-span-card-heading">
                    @if($thumbnailUrl)
                        <img src="{{ $thumbnailUrl }}" alt="" class="privacy-span-card-thumb" loading="lazy">
                    @endif
                    <div class="privacy-span-card-heading-text">
                        <a href="{{ $item['url'] }}" class="fw-semibold text-decoration-none d-block privacy-span-card-title">{{ $title }}</a>
                    </div>
                </div>
                <div class="d-flex gap-1 flex-shrink-0 privacy-span-card-actions">
                    <span class="privacy-visibility-info"
                          tabindex="0"
                          data-bs-toggle="tooltip"
                          data-bs-placement="top"
                          data-bs-custom-class="privacy-visibility-tooltip"
                          data-bs-title="{{ $initialReason }}"
                          aria-label="{{ $initialReason }}">
                        <i class="bi bi-info-circle" aria-hidden="true"></i>
                    </span>
                    <x-settings.privacy-access :item="$item" />
                </div>
            </div>
        @else
            <div class="d-flex justify-content-between align-items-center gap-2">
                <div>
                    <div class="fw-semibold">{{ $title }}</div>
                    <span class="badge bg-secondary mt-2">Missing</span>
                </div>
                <span class="privacy-visibility-info"
                      tabindex="0"
                      data-bs-toggle="tooltip"
                      data-bs-placement="top"
                      data-bs-custom-class="privacy-visibility-tooltip"
                      data-bs-title="{{ $initialReason }}"
                      aria-label="{{ $initialReason }}">
                    <i class="bi bi-info-circle" aria-hidden="true"></i>
                </span>
            </div>
        @endif
    </div>
</div>

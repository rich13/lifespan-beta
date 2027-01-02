@props(['overview'])

@php
    $levels = [
        'public' => ['label' => 'Public', 'icon' => 'globe', 'colour' => 'success', 'hint' => 'Anyone, signed in or not'],
        'shared' => ['label' => 'Shared', 'icon' => 'people', 'colour' => 'info', 'hint' => 'Some groups or people'],
        'private' => ['label' => 'Private', 'icon' => 'lock', 'colour' => 'danger', 'hint' => 'Only you'],
    ];
    $largest = max(1, collect($overview['types'])->max('total') ?? 1);
    $limit = $overview['personal_limit'];
@endphp

<div class="card mb-4" id="privacy-overview">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <h5 class="card-title mb-0">
            <i class="bi bi-shield-lock me-2"></i>Overview
        </h5>
        <span class="small text-muted">{{ number_format($overview['total']) }} {{ \Illuminate\Support\Str::plural('connection', $overview['total']) }}</span>
    </div>
    <div class="card-body">
        @if($limit)
            <div class="alert alert-info small d-flex gap-2 py-2 px-3">
                <i class="bi bi-info-circle" aria-hidden="true"></i>
                <span>
                    @if($limit['access'] === 'private')
                        <strong>Only you can see these connections, because your personal span is private.</strong>
                    @elseif($limit['group_names'])
                        <strong>Nothing is public, because your personal span is shared with {{ $limit['group_names'] }}.</strong>
                    @else
                        <strong>Nothing is public, because your personal span is shared, not public.</strong>
                    @endif
                    @if($limit['public_if_changed'] > 0)
                        Making it public would show {{ number_format($limit['public_if_changed']) }} {{ \Illuminate\Support\Str::plural('connection', $limit['public_if_changed']) }} to everyone.
                    @endif
                </span>
            </div>
        @endif

        <div class="privacy-overview-totals">
            @foreach($levels as $level => $meta)
                <button type="button"
                        class="privacy-overview-total privacy-overview-filter"
                        data-access="{{ $level }}"
                        data-label="{{ strtolower($meta['label']) }}"
                        aria-pressed="false"
                        @disabled($overview['totals'][$level] === 0)>
                    <span class="d-flex align-items-center gap-2">
                        <span class="badge bg-{{ $meta['colour'] }} privacy-icon-button"><i class="bi bi-{{ $meta['icon'] }}" aria-hidden="true"></i></span>
                        <span class="privacy-overview-number">{{ number_format($overview['totals'][$level]) }}</span>
                        <span class="fw-semibold">{{ $meta['label'] }}</span>
                    </span>
                    <span class="small text-muted d-block mt-1">{{ $meta['hint'] }}</span>
                </button>
            @endforeach
        </div>

        @if($overview['total'] > 0)
            <div class="privacy-overview-bar privacy-overview-bar-total" aria-hidden="true">
                @foreach($levels as $level => $meta)
                    @if($overview['totals'][$level] > 0)
                        <span class="bg-{{ $meta['colour'] }}" style="flex-grow: {{ $overview['totals'][$level] }}" title="{{ $meta['label'] }}: {{ number_format($overview['totals'][$level]) }}"></span>
                    @endif
                @endforeach
            </div>

            <div class="privacy-overview-types mt-3 small">
                <div class="privacy-overview-type text-muted" aria-hidden="true">
                    <span class="privacy-overview-type-name"></span>
                    <span class="privacy-overview-track"></span>
                    @foreach($levels as $meta)
                        <span class="privacy-overview-count" title="{{ $meta['label'] }}"><i class="bi bi-{{ $meta['icon'] }}"></i></span>
                    @endforeach
                </div>
                @foreach($overview['types'] as $type)
                    <div class="privacy-overview-type">
                        <span class="privacy-overview-type-name">
                            <x-icon type="{{ $type['id'] }}" category="span" class="me-1 text-{{ $type['id'] }}" />{{ $type['name'] }}
                        </span>
                        <span class="privacy-overview-track" aria-hidden="true">
                            <span class="privacy-overview-bar" style="width: {{ round($type['total'] / $largest * 100, 2) }}%">
                                @foreach($levels as $level => $meta)
                                    @if($type['counts'][$level] > 0)
                                        <span class="bg-{{ $meta['colour'] }}" style="flex-grow: {{ $type['counts'][$level] }}" title="{{ $meta['label'] }}: {{ number_format($type['counts'][$level]) }}"></span>
                                    @endif
                                @endforeach
                            </span>
                        </span>
                        @foreach($levels as $level => $meta)
                            <button type="button"
                                    class="privacy-overview-count privacy-overview-filter"
                                    data-access="{{ $level }}"
                                    data-span-type="{{ $type['id'] }}"
                                    data-label="{{ strtolower($meta['label']) }}"
                                    aria-pressed="false"
                                    aria-label="{{ $type['name'] }}, {{ strtolower($meta['label']) }}: {{ $type['counts'][$level] }}"
                                    @disabled($type['counts'][$level] === 0)>{{ number_format($type['counts'][$level]) }}</button>
                        @endforeach
                    </div>
                @endforeach
            </div>
        @endif

        @if(!empty($overview['shared_with']))
            <div class="d-flex flex-wrap align-items-center gap-2 border-top mt-3 pt-3">
                <span class="small text-muted">Shared with</span>
                @foreach($overview['shared_with'] as $audience)
                    <button type="button"
                            class="btn btn-sm btn-outline-secondary privacy-overview-filter"
                            data-shared-with="{{ $audience['key'] }}"
                            data-label="shared with {{ $audience['name'] }}"
                            aria-pressed="false">
                        <i class="bi bi-{{ $audience['kind'] === 'group' ? 'people' : 'person' }} me-1" aria-hidden="true"></i>{{ $audience['name'] }}
                        <span class="badge bg-secondary ms-1">{{ number_format($audience['count']) }}</span>
                    </button>
                @endforeach
            </div>
        @endif
    </div>
</div>

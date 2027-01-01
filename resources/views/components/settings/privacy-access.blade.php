@props(['item'])

@php
    $level = $item['access_level'] ?? 'private';
    $isPublic = $level === 'public';
    $isPrivate = $level === 'private';
    $btnClass = $isPublic ? 'btn-success' : ($isPrivate ? 'btn-danger' : 'btn-info');
    $icon = $isPublic ? 'globe' : ($isPrivate ? 'lock' : 'people');
    $accessLabel = 'Access: '.ucfirst($level);
    $groupCount = count($item['group_names'] ?? []);
    $groupsLabel = $groupCount.' '.($groupCount === 1 ? 'group' : 'groups');
    $overruled = $level !== 'public';
@endphp

@if(!empty($item['can_edit']))
    <button type="button"
            class="btn btn-sm {{ $btnClass }} privacy-access-button privacy-access-icon privacy-icon-button {{ $overruled ? 'privacy-access-overruled' : '' }}"
            data-model-id="{{ $item['id'] }}"
            data-span-id="{{ $item['id'] }}"
            data-model-class="App\Models\Span"
            data-current-level="{{ $level }}"
            data-access-level="{{ $level }}"
            data-access-url="{{ $item['access_url'] ?? route('settings.privacy.access.update', $item['id']) }}"
            data-icon-only="true"
            title="{{ $accessLabel }}"
            aria-label="{{ $accessLabel }}">
        <i class="bi bi-{{ $icon }}"></i>
    </button>
    @if($level === 'shared')
        <button type="button"
                class="btn btn-sm btn-outline-info privacy-groups-button privacy-icon-button"
                data-span-id="{{ $item['id'] }}"
                data-groups-url="{{ $item['groups_url'] ?? route('settings.privacy.groups', $item['id']) }}"
                data-icon-only="true"
                title="{{ $groupsLabel }}"
                aria-label="{{ $groupsLabel }}">
            <i class="bi bi-people"></i>
        </button>
    @endif
@else
    <span class="badge bg-{{ $isPublic ? 'success' : ($isPrivate ? 'danger' : 'info') }} privacy-access-icon privacy-icon-button {{ $overruled ? 'privacy-access-overruled' : '' }}"
          data-span-id="{{ $item['id'] }}"
          data-access-level="{{ $level }}"
          title="{{ $accessLabel }}"
          aria-label="{{ $accessLabel }}">
        <i class="bi bi-{{ $icon }}"></i>
    </span>
@endif

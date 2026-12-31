@props(['span', 'accessUrl' => null, 'groupsUrl' => null])

<style>
    .status-disabled {
        opacity: 0.7 !important;
        cursor: default !important;
        pointer-events: auto !important;
    }
    
    .status-disabled:hover {
        opacity: 0.8 !important;
    }
    
    .status-disabled:active {
        transform: none !important;
    }
    
    .status-disabled:focus {
        box-shadow: none !important;
    }
</style>

        <div class="btn-group btn-group-sm" role="group" data-component="status-buttons">
            <!-- Visibility (clickable to change if permitted) -->
            @php
                $canChangeAccess = auth()->check() && ($span->isEditableBy(auth()->user()) || auth()->user()->getEffectiveAdminStatus() || $span->owner_id === auth()->id());
                $level = $span->access_level ?? 'private';
                $isPublic = $level === 'public';
                $isPrivate = $level === 'private';
                $btnClass = $isPublic ? 'btn-success' : ($isPrivate ? 'btn-danger' : 'btn-info');
                $icon = $isPublic ? 'globe' : ($isPrivate ? 'lock' : 'people');
                $title = $isPublic
                    ? 'This span is publicly visible to all users'
                    : ($isPrivate ? 'This span is private and only visible to you' : 'This span is shared with a specific group');
            @endphp

            <button type="button"
                    class="btn {{ $btnClass }} {{ $canChangeAccess ? '' : 'status-disabled' }}"
                    data-bs-toggle="tooltip"
                    data-bs-placement="top"
                    data-bs-custom-class="tooltip-mini"
                    data-bs-title="{{ $title }}"
                    @if($canChangeAccess)
                        data-model-id="{{ $span->id }}"
                        data-model-class="App\\Models\\Span"
                        data-current-level="{{ $level }}"
                        @if($accessUrl)
                            data-access-url="{{ $accessUrl }}"
                        @endif
                        onclick="openAccessLevelModal(this)"
                    @endif>
                <i class="bi bi-{{ $icon }} me-1"></i>{{ ucfirst($level) }}
            </button>

            <!-- Shared Groups Count -->
            @if($span->access_level === 'shared')
                @php
                    $sharedGroupsCount = $span->spanPermissions()
                        ->whereNotNull('group_id')
                        ->pluck('group_id')
                        ->unique()
                        ->count();
                    $groupsList = $span->spanPermissions()
                        ->whereNotNull('group_id')
                        ->with('group')
                        ->get()
                        ->unique('group_id')
                        ->pluck('group.name')
                        ->join(', ');
                @endphp
                <button type="button" class="btn btn-sm btn-outline-info {{ $canChangeAccess ? '' : 'status-disabled' }}"
                        data-bs-toggle="tooltip" 
                        data-bs-placement="top" 
                        data-bs-custom-class="tooltip-mini"
                        data-bs-title="Shared with: {{ $groupsList }}"
                        @if($canChangeAccess)
                            data-span-id="{{ $span->id }}"
                            @if($groupsUrl)
                                data-groups-url="{{ $groupsUrl }}"
                            @endif
                            onclick="openGroupPermissionsModal(this)"
                        @endif>
                    <i class="bi bi-people me-1"></i>{{ $sharedGroupsCount }} {{ $sharedGroupsCount === 1 ? 'group' : 'groups' }}
                </button>
            @endif

            <!-- Personal Span Indicator -->
            @if($span->is_personal_span)
                <button type="button" class="btn btn-sm btn-outline-primary" disabled
                        data-bs-toggle="tooltip" 
                        data-bs-placement="top" 
                        data-bs-custom-class="tooltip-mini"
                        data-bs-title="This is your personal span">
                    <x-icon type="personal" category="status" class="me-1" />Personal
                </button>
            @endif

            <!-- Owner -->
            <button type="button" class="btn btn-sm btn-outline-secondary" disabled
                    data-bs-toggle="tooltip" 
                    data-bs-placement="top" 
                    data-bs-custom-class="tooltip-mini"
                    data-bs-title="Owner of this span">
                <x-icon type="owner" category="status" class="me-1" />{{ $span->owner->name }}
            </button>

            <!-- Version -->
            @php
                // Determine the current version number for this span, falling back to 1 if unavailable
                $currentVersion = null;
                if (method_exists($span, 'getLatestVersion')) {
                    $latestVersion = $span->getLatestVersion();
                    $currentVersion = $latestVersion ? $latestVersion->version_number : null;
                }
            @endphp
            <a href="{{ route('spans.history', $span) }}" 
               class="btn btn-sm btn-outline-secondary d-inline-flex align-items-center gap-1"
               data-bs-toggle="tooltip" 
               data-bs-placement="top" 
               data-bs-custom-class="tooltip-mini"
               data-bs-title="View version history">
                <i class="bi bi-clock-history"></i>
                <span class="small">Version</span>
                <span class="badge bg-light text-muted border">{{ $currentVersion ?? 1 }}</span>
            </a>

            <!-- State -->
            <button type="button" 
                    class="btn {{ $span->state === 'complete' ? 'btn-success' : ($span->state === 'draft' ? 'btn-warning' : 'btn-secondary') }} status-disabled" 
                    data-bs-toggle="tooltip" 
                    data-bs-placement="top" 
                    data-bs-custom-class="tooltip-mini"
                    data-bs-title="{{ $span->state === 'complete' ? 'This span is complete...' : ($span->state === 'draft' ? 'This span is a draft...' : 'This span is a placeholder...') }}">
                <i class="bi bi-{{ $span->state === 'complete' ? 'check-circle' : ($span->state === 'draft' ? 'pencil' : 'question-circle') }} me-1"></i>
                {{ ucfirst($span->state) }}
            </button>
        </div>

@push('scripts')
<script>
    document.addEventListener('DOMContentLoaded', function() {
        // Initialize tooltips for status buttons
        const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
        const tooltipList = [...tooltipTriggerList].map(tooltipTriggerEl => new bootstrap.Tooltip(tooltipTriggerEl));
    });
</script>
@endpush 
@props(['span' => null])

<!-- Mobile Right Navigation Offcanvas -->
<div class="offcanvas offcanvas-end" tabindex="-1" id="mobileRightNav" aria-labelledby="mobileRightNavLabel" data-tour="user-menu">
    <div class="offcanvas-header bg-light border-bottom">
        <h5 class="offcanvas-title" id="mobileRightNavLabel">
            <i class="bi bi-gear me-2"></i>Quick Actions
        </h5>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>
    <div class="offcanvas-body p-0">
        <!-- Mobile Global Search -->
        <div class="p-3 border-bottom">
            <h6 class="mb-3">
                <i class="bi bi-search me-2"></i>Search
            </h6>
            <div class="global-search-container position-relative w-100">
                <div class="d-flex align-items-center position-relative">
                    <i class="bi bi-search position-absolute ms-2 text-muted z-index-1" style="top: 50%; transform: translateY(-50%); font-size: 0.875rem;"></i>
                    <input type="text" id="mobile-global-search" class="form-control ps-4" placeholder="Search spans..." autocomplete="off">
                </div>
            </div>
        </div>

        <!-- Mobile Page Filters -->
        @if(trim($__env->yieldContent('page_filters')))
            <div class="p-3 border-bottom">
                <h6 class="mb-3">
                    <i class="bi bi-funnel me-2"></i>Filters
                </h6>
                <div class="d-grid gap-2">
                    @yield('page_filters')
                </div>
            </div>
        @endif

        <!-- Mobile Page Tools -->
        @if(trim($__env->yieldContent('page_tools')))
            <div class="p-3 border-bottom">
                <h6 class="mb-3">
                    <i class="bi bi-tools me-2"></i>Tools
                </h6>
                <div class="d-grid gap-2">
                    @yield('page_tools')
                </div>
            </div>
        @endif

        <!-- Mobile Action Buttons -->
        <div class="p-3 border-bottom">
            <h6 class="mb-3">
                <i class="bi bi-plus-circle me-2"></i>Actions
            </h6>
            <x-shared.action-buttons :span="$span" variant="mobile" />
        </div>

        <!-- Time Travel Status -->
        @php
            $timeTravelDate = request()->cookie('time_travel_date');
        @endphp
        <div class="p-3 border-bottom">
            <h6 class="mb-3">
                <i class="bi bi-clock-history me-2"></i>Time Travel
            </h6>
            <div class="d-grid gap-2">
                @if($timeTravelDate)
                    <button type="button" 
                            class="btn btn-sm btn-warning w-100 mb-2"
                            data-bs-toggle="modal" 
                            data-bs-target="#timeTravelModal">
                        <strong>Active:</strong> {{ date('j F Y', strtotime($timeTravelDate)) }}
                        <br><small>Tap to change date</small>
                    </button>
                    <a href="{{ route('time-travel.toggle', ['return' => request()->getRequestUri()]) }}" class="btn btn-sm btn-outline-warning">
                        <i class="bi bi-x me-1"></i> Exit Time Travel
                    </a>
                @else
                    <button type="button" 
                            class="btn btn-sm btn-outline-secondary"
                            data-bs-toggle="modal" 
                            data-bs-target="#timeTravelModal">
                        <i class="bi bi-clock me-1"></i> Start Time Travel
                    </button>
                @endif
            </div>
        </div>

        <!-- Mobile User Profile -->
        @auth
            <div class="p-3 border-bottom">
                <h6 class="mb-3">
                    <i class="bi bi-person-circle me-2"></i>Profile
                </h6>
                <div class="d-grid gap-2">
                    <x-shared.user-profile-info variant="mobile" />
                    @if(config('features.user_switcher_enabled'))
                        <x-shared.user-switcher variant="mobile" containerId="mobileUserSwitcherList" />
                    @endif
                </div>
            </div>
        @endauth
    </div>
</div>

<style>
    /* Mobile right nav scrolling */
    #mobileRightNav .offcanvas-body {
        overflow-y: auto;
        max-height: calc(100vh - 60px); /* Account for header height */
    }
    
    /* Mobile search dropdown positioning */
    #mobileRightNav .global-search-container {
        position: relative;
        width: 100%;
    }
    
    #mobileRightNav #mobile-global-search {
        width: 100%;
        font-size: 1rem;
        padding: 0.5rem 0.75rem;
        border-radius: 0.375rem;
        height: calc(1.5em + 1rem + 2px);
        line-height: 1.5;
    }
    
    #mobileRightNav #mobile-global-search-dropdown {
        position: absolute !important;
        top: 100% !important;
        left: 0 !important;
        right: 0 !important;
        z-index: 1050;
        box-shadow: 0 4px 6px rgba(0, 0, 0, 0.1);
        border: 1px solid rgba(0, 0, 0, 0.125);
        max-height: 300px;
        overflow-y: auto;
    }
    
    /* Ensure dropdown items are properly styled */
    #mobileRightNav #mobile-global-search-dropdown .dropdown-item {
        padding: 0.75rem 1rem;
        cursor: pointer;
        transition: all 0.15s ease;
        border-bottom: none;
        white-space: normal;
    }
    
    #mobileRightNav #mobile-global-search-dropdown .dropdown-item:hover {
        background-color: #f8f9fa;
        color: #495057;
    }
    
    #mobileRightNav #mobile-global-search-dropdown .dropdown-item.active {
        background-color: #0d6efd;
        color: white !important;
    }
    
    #mobileRightNav #mobile-global-search-dropdown .dropdown-item.active .fw-medium {
        color: white !important;
        font-weight: 600;
    }
    
    #mobileRightNav #mobile-global-search-dropdown .dropdown-item.active small {
        color: rgba(255, 255, 255, 0.8) !important;
    }

    #mobileRightNav .mobile-search-subtype {
        display: inline-flex;
        align-items: center;
        gap: 0.25rem;
    }

    #mobileRightNav .mobile-search-snippet {
        display: block;
        margin-top: 0.15rem;
        color: #6c757d;
        font-size: 0.8rem;
        line-height: 1.3;
        white-space: normal;
        overflow-wrap: anywhere;
    }

    #mobileRightNav #mobile-global-search-dropdown .dropdown-item.active .mobile-search-snippet {
        color: rgba(255, 255, 255, 0.85);
    }

    #mobileRightNav .mobile-search-match {
        padding: 0;
        background: #ffe08a;
        color: inherit;
    }

    #mobileRightNav #mobile-global-search-dropdown .dropdown-item.active .mobile-search-match {
        background: rgba(255, 255, 255, 0.28);
        color: #fff;
    }
    
    #mobileRightNav #mobile-global-search-dropdown .dropdown-item.active i {
        color: rgba(255, 255, 255, 0.9) !important;
    }
    
    /* Type group headers */
    #mobileRightNav #mobile-global-search-dropdown .dropdown-header {
        position: sticky;
        top: 0;
        z-index: 1;
        border-top: 1px solid rgba(0, 0, 0, 0.1);
        margin-top: 0;
        font-size: 0.75rem;
        background-color: #f8f9fa;
    }
    
    #mobileRightNav #mobile-global-search-dropdown .dropdown-header:first-child {
        border-top: none;
    }
    
    /* Mobile-specific styling for filters and tools */
    #mobileRightNav .btn-group {
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
    }
    
    #mobileRightNav .btn-group .btn {
        border-radius: 0.375rem !important;
        margin: 0 !important;
    }
    
    #mobileRightNav .btn-group-vertical {
        display: flex;
        flex-direction: column;
        gap: 0.5rem;
    }
    
    #mobileRightNav .btn-group-vertical .btn {
        border-radius: 0.375rem !important;
        margin: 0 !important;
    }
    
    /* Ensure form controls are full width in mobile nav */
    #mobileRightNav .form-control,
    #mobileRightNav .form-select {
        width: 100%;
    }
    
    /* Make sure any custom page filters/tools are mobile-friendly */
    #mobileRightNav .d-grid {
        gap: 0.5rem;
    }
    
    #mobileRightNav .d-grid .btn {
        width: 100%;
        justify-content: flex-start;
        text-align: left;
    }
</style>

<script>
$(document).ready(function() {
    const searchInput = $('#mobile-global-search');
    const searchContainer = $('#mobileRightNav .global-search-container');
    
    let searchTimeout;
    let selectedIndex = -1;
    let searchResults = [];

    // Get CSRF token from meta tag
    const csrfToken = $('meta[name="csrf-token"]').attr('content');

    // Create dropdown container
    const dropdown = $('<div class="dropdown-menu w-100 mt-1" id="mobile-global-search-dropdown"></div>');
    searchContainer.append(dropdown);

    // Handle input changes
    searchInput.on('input', function() {
        const query = $(this).val().trim();
        
        // Clear previous timeout
        clearTimeout(searchTimeout);
        
        // Hide dropdown if query is empty
        if (query.length === 0) {
            hideDropdown();
            return;
        }

        // Debounce search requests
        searchTimeout = setTimeout(() => {
            performSearch(query);
        }, 300);
    });

    // Handle keyboard navigation
    searchInput.on('keydown', function(e) {
        const dropdownVisible = $('#mobile-global-search-dropdown').is(':visible');
        
        switch(e.key) {
            case 'ArrowDown':
                e.preventDefault();
                if (dropdownVisible && searchResults.length > 0) {
                    selectNext();
                }
                break;
            case 'ArrowUp':
                e.preventDefault();
                if (dropdownVisible && searchResults.length > 0) {
                    selectPrevious();
                }
                break;
            case 'Enter':
                e.preventDefault();
                if (dropdownVisible && selectedIndex >= 0 && selectedIndex < searchResults.length) {
                    selectResult(searchResults[selectedIndex]);
                } else if (searchInput.val().trim()) {
                    // If no dropdown is visible but there's text, perform a search
                    performSearch(searchInput.val().trim());
                }
                break;
            case 'Escape':
                e.preventDefault();
                hideDropdown();
                searchInput.blur();
                break;
        }
    });

    // Handle clicks outside dropdown
    $(document).on('click', function(e) {
        if (!searchContainer.is(e.target) && searchContainer.has(e.target).length === 0) {
            hideDropdown();
        }
    });

    // Perform search
    function performSearch(query) {
        console.log('Performing mobile search for:', query);
        
        $.ajax({
            url: '/spans/search',
            method: 'GET',
            data: { q: query, mode: 'advanced' },
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            }
        })
        .done(function(response) {
            console.log('Mobile search results:', response);
            // Handle both array response and object with spans property
            const results = Array.isArray(response) ? response : (response.spans || []);
            displayResults(results);
        })
        .fail(function(xhr) {
            console.error('Mobile search failed:', xhr.responseText);
            console.error('Status:', xhr.status);
            hideDropdown();
        });
    }

    function mobileDisplayGroups(results) {
        const typeGroups = [];
        const typeIndex = {};

        results.forEach(result => {
            if (typeIndex[result.type_id] === undefined) {
                typeIndex[result.type_id] = typeGroups.length;
                typeGroups.push({
                    type_id: result.type_id,
                    type_name: result.type_name,
                    results: []
                });
            }
            typeGroups[typeIndex[result.type_id]].results.push(result);
        });

        const groups = [];
        typeGroups.forEach(typeGroup => {
            if (typeGroup.type_id !== 'thing' && typeGroup.type_id !== 'person') {
                groups.push({
                    label: typeGroup.type_name || typeGroup.type_id,
                    iconSuffix: window.lifespanSpanTypeIconSuffix(typeGroup.type_id),
                    results: typeGroup.results
                });
                return;
            }

            mobileSubtypeGroups(typeGroup).forEach(subtypeGroup => {
                groups.push({
                    label: mobileSubtypeLabel(subtypeGroup.subtype, typeGroup.type_name),
                    iconSuffix: subtypeGroup.subtype
                        ? window.lifespanBootstrapIconSuffix('subtype', subtypeGroup.subtype, typeGroup.type_id)
                        : window.lifespanSpanTypeIconSuffix(typeGroup.type_id),
                    results: subtypeGroup.results
                });
            });
        });

        return groups;
    }

    function mobileSubtypeGroups(typeGroup) {
        const groups = [];
        const index = {};

        typeGroup.results.forEach(result => {
            const subtype = mobileGroupSubtype(result);
            if (index[subtype] === undefined) {
                index[subtype] = groups.length;
                groups.push({
                    subtype: subtype,
                    results: []
                });
            }
            groups[index[subtype]].results.push(result);
        });

        return groups;
    }

    function mobileGroupSubtype(result) {
        if (result.type_id === 'person') {
            return result.subtype === 'public_figure' ? 'public_figure' : 'private_individual';
        }

        return result.subtype || '';
    }

    function mobileSubtypeLabel(subtype, typeName) {
        if (!subtype) {
            return typeName || 'Thing';
        }

        const label = subtype.replace(/_/g, ' ');
        return label.charAt(0).toUpperCase() + label.slice(1);
    }

    // Display search results
    function displayResults(results) {
        const dropdown = $('#mobile-global-search-dropdown');
        dropdown.empty();
        // Keyboard selection uses this list, so it must follow the grouped display order.
        searchResults = [];

        if (results.length === 0) {
            dropdown.append('<div class="dropdown-item text-muted">No results found</div>');
        } else {
            const query = searchInput.val().trim();

            // Type groups follow ranked order. Thing results are then split by subtype.
            mobileDisplayGroups(results).forEach(group => {
                const header = $('<div class="dropdown-header d-flex align-items-center gap-2 py-1 px-3 text-uppercase fw-bold"></div>');
                header.append($('<i class="text-muted"></i>').addClass('bi bi-' + group.iconSuffix));
                header.append(document.createTextNode(group.label));
                dropdown.append(header);

                group.results.forEach(result => {
                    const index = searchResults.length;
                    searchResults.push(result);

                    const item = $('<div class="dropdown-item d-flex align-items-center gap-2 ps-4"></div>')
                        .attr('data-index', index);
                    const body = $('<div class="flex-grow-1"></div>');
                    const title = $('<div class="fw-medium"></div>');
                    appendMobileHighlighted(title, result.name || '', query);

                    if (result.subtype) {
                        const subtypeCapitalized = mobileSubtypeLabel(result.subtype, '');
                        const subtypeMeta = $('<small class="text-muted mobile-search-subtype"></small>');
                        subtypeMeta.append(
                            $('<i aria-hidden="true"></i>').addClass(
                                'bi bi-' + window.lifespanBootstrapIconSuffix('subtype', result.subtype, result.type_id)
                            )
                        );
                        subtypeMeta.append(document.createTextNode(subtypeCapitalized));
                        title.append(document.createTextNode(' '));
                        title.append(subtypeMeta);
                    }

                    body.append(title);

                    if ((result.match_field === 'description' || result.match_field === 'connection') && result.match_snippet) {
                        const snippet = $('<small class="mobile-search-snippet"></small>');
                        appendMobileHighlighted(snippet, result.match_snippet, query);
                        body.append(snippet);
                    }

                    item.append(body);
                    
                    item.on('click', function() {
                        selectResult(result);
                    });
                    
                    item.on('mouseenter', function() {
                        selectedIndex = index;
                        updateSelection();
                    });
                    
                    dropdown.append(item);
                });
            });
        }

        dropdown.show();
        selectedIndex = -1;
    }

    // Select next item
    function selectNext() {
        if (searchResults.length === 0) return;
        
        if (selectedIndex < searchResults.length - 1) {
            selectedIndex++;
        } else {
            // Wrap to first item
            selectedIndex = 0;
        }
        updateSelection();
    }

    // Select previous item
    function selectPrevious() {
        if (searchResults.length === 0) return;
        
        if (selectedIndex === 0) {
            selectedIndex = -1;
            updateSelection();
            searchInput.focus();
            return;
        }

        if (selectedIndex > 0) {
            selectedIndex--;
        } else {
            // Wrap to last item
            selectedIndex = searchResults.length - 1;
        }
        updateSelection();
    }

    // Update visual selection
    function updateSelection() {
        $('#mobile-global-search-dropdown .dropdown-item').removeClass('active');
        if (selectedIndex >= 0 && selectedIndex < searchResults.length) {
            $(`#mobile-global-search-dropdown .dropdown-item[data-index="${selectedIndex}"]`).addClass('active');
        }
    }

    function mobileHighlightTerms(query) {
        return String(query || '')
            .split('+')
            .map(term => term.trim())
            .filter(term => term.length > 0)
            .sort((left, right) => right.length - left.length);
    }

    function appendMobileHighlighted(target, text, query) {
        const source = String(text || '');
        const terms = mobileHighlightTerms(query);
        if (terms.length === 0) {
            target.text(source);
            return;
        }

        const lowerSource = source.toLowerCase();
        const ranges = [];
        terms.forEach(term => {
            const needle = term.toLowerCase();
            let cursor = 0;
            let matchAt = lowerSource.indexOf(needle, cursor);
            while (matchAt !== -1) {
                ranges.push([matchAt, matchAt + needle.length]);
                cursor = matchAt + needle.length;
                matchAt = lowerSource.indexOf(needle, cursor);
            }
        });

        if (ranges.length === 0) {
            target.text(source);
            return;
        }

        ranges.sort((left, right) => left[0] - right[0] || right[1] - left[1]);
        const merged = [];
        ranges.forEach(range => {
            const last = merged[merged.length - 1];
            if (last && range[0] <= last[1]) {
                last[1] = Math.max(last[1], range[1]);
                return;
            }
            merged.push(range.slice());
        });

        let cursor = 0;
        merged.forEach(range => {
            if (range[0] > cursor) {
                target.append(document.createTextNode(source.slice(cursor, range[0])));
            }
            target.append(
                $('<mark class="mobile-search-match"></mark>').text(source.slice(range[0], range[1]))
            );
            cursor = range[1];
        });

        if (cursor < source.length) {
            target.append(document.createTextNode(source.slice(cursor)));
        }
    }

    // Select a result
    function selectResult(result) {
        console.log('Selected mobile search result:', result);
        // Close the offcanvas and navigate to the span
        $('#mobileRightNav').offcanvas('hide');
        setTimeout(() => {
            window.location.href = `/spans/${result.id}`;
        }, 300);
    }

    // Hide dropdown
    function hideDropdown() {
        $('#mobile-global-search-dropdown').hide();
        selectedIndex = -1;
    }

    // Load user switcher list for admin users
    @if(Auth::user() && Auth::user()->is_admin)
        // (Moved to resources/js/mobile-right-nav.js)
    @endif
});
</script> 
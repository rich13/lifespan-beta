$(function () {
    const $page = $('.admin-create-user-from-span-page');
    if (!$page.length) {
        return;
    }

    let searchTimeout;
    const $searchInput = $('#span_search');
    const $searchResults = $('#search_results');
    const $spanIdInput = $('#span_id');
    const $selectedSpanDisplay = $('#selected_span_display');
    const $selectedSpanName = $('#selected_span_name');
    const searchUrl = $page.data('search-url');
    const spanUrlTemplate = $page.data('span-url-template');
    const csrf = $('meta[name="csrf-token"]').attr('content');

    function escapeHtml(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function showResults() {
        $searchResults.removeClass('d-none');
    }

    function hideResults() {
        $searchResults.addClass('d-none');
    }

    $searchInput.on('input', function () {
        const query = $(this).val().trim();

        clearTimeout(searchTimeout);

        if (query.length < 2) {
            hideResults();
            return;
        }

        searchTimeout = setTimeout(function () {
            performSearch(query);
        }, 300);
    });

    $(document).on('click', function (e) {
        if (!$(e.target).closest('.admin-create-user-from-span-search').length) {
            hideResults();
        }
    });

    $searchInput.on('keydown', function (e) {
        const $visibleResults = $searchResults.find('.search-result-item:visible');

        if (e.key === 'ArrowDown') {
            e.preventDefault();
            const $currentFocus = $searchResults.find('.search-result-item:focus');
            if ($currentFocus.length) {
                $currentFocus.next('.search-result-item:visible').focus();
            } else {
                $visibleResults.first().focus();
            }
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            const $currentFocus = $searchResults.find('.search-result-item:focus');
            if ($currentFocus.length) {
                $currentFocus.prev('.search-result-item:visible').focus();
            } else {
                $visibleResults.last().focus();
            }
        } else if (e.key === 'Enter') {
            e.preventDefault();
            const $focusedResult = $searchResults.find('.search-result-item:focus');
            if ($focusedResult.length) {
                selectSpan($focusedResult);
            }
        } else if (e.key === 'Escape') {
            hideResults();
        }
    });

    $('#clear_span_selection').on('click', function () {
        clearSelection();
    });

    function performSearch(query) {
        $searchResults.html('<div class="p-3 text-muted">Searching...</div>');
        showResults();

        $.ajax({
            url: searchUrl,
            method: 'GET',
            data: {
                q: query,
                type: 'person',
                exclude_sets: true,
                exclude_personal_spans: true
            },
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf
            },
            success: function (data) {
                displaySearchResults(data);
            },
            error: function (xhr) {
                console.error('Search error:', xhr);
                $searchResults.html('<div class="p-3 text-danger">Error searching spans</div>');
                showResults();
            }
        });
    }

    function displaySearchResults(data) {
        const spans = data && data.spans ? data.spans : [];

        if (!spans.length) {
            $searchResults.html('<div class="p-3 text-muted">No person spans found</div>');
            showResults();
            return;
        }

        let html = '';
        spans.forEach(function (span) {
            const yearInfo = span.start_year ? ` (${escapeHtml(span.start_year)})` : '';
            const accessLevel = span.access_level
                ? ` - ${escapeHtml(span.access_level.charAt(0).toUpperCase() + span.access_level.slice(1))}`
                : '';

            html += `
                <div class="search-result-item p-2 border-bottom"
                     data-span-id="${escapeHtml(span.id)}"
                     data-span-name="${escapeHtml(span.name)}"
                     tabindex="0">
                    <div class="fw-bold">${escapeHtml(span.name)}${yearInfo}</div>
                    <div class="small text-muted">${escapeHtml(span.type_name)}${accessLevel}</div>
                </div>
            `;
        });

        $searchResults.html(html);
        showResults();

        $searchResults.find('.search-result-item').on('click', function () {
            selectSpan($(this));
        });

        $searchResults.find('.search-result-item').on('focus', function () {
            $(this).addClass('bg-light');
        }).on('blur', function () {
            $(this).removeClass('bg-light');
        });
    }

    function selectSpan($resultElement) {
        $spanIdInput.val($resultElement.data('span-id'));
        $selectedSpanName.text($resultElement.data('span-name'));
        $selectedSpanDisplay.removeClass('d-none');
        $searchInput.val('');
        hideResults();
        $searchInput.removeClass('is-invalid');
    }

    function clearSelection() {
        $spanIdInput.val('');
        $selectedSpanDisplay.addClass('d-none');
        $searchInput.focus();
    }

    const oldSpanId = $page.data('old-span-id');
    if (oldSpanId) {
        $.ajax({
            url: spanUrlTemplate.replace('__SPAN_ID__', oldSpanId),
            method: 'GET',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrf
            },
            success: function (data) {
                const name = data.name || (data.span && data.span.name) || (data.data && data.data.name);
                if (name) {
                    $selectedSpanName.text(name);
                    $selectedSpanDisplay.removeClass('d-none');
                }
            }
        });
    }
});

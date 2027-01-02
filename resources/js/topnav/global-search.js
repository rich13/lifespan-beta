const $ = window.jQuery;

if (typeof $ === 'function') {
    $(document).ready(function () {
        const searchInput = $('#global-search');
        const searchContainer = $('.topnav-global-search');

        if (!searchInput.length || !searchContainer.length) {
            return;
        }

        let searchTimeout;
        let selectedIndex = -1;
        let searchResults = [];

        const csrfToken = $('meta[name="csrf-token"]').attr('content');
        const panel = $('#global-search-dropdown');

        $(document).on('keydown', function (e) {
            if ((e.metaKey || e.ctrlKey) && e.key === 'f') {
                e.preventDefault();
                searchInput.focus();
                searchInput.select();
            }
        });

        searchInput.on('input', function () {
            const query = $(this).val().trim();

            clearTimeout(searchTimeout);

            if (query.length === 0) {
                hidePanel();
                return;
            }

            searchTimeout = setTimeout(() => {
                performSearch(query);
            }, 300);
        });

        searchContainer.on('keydown', function (e) {
            const panelVisible = panel.hasClass('is-open');

            switch (e.key) {
                case 'ArrowDown':
                    e.preventDefault();
                    if (panelVisible && searchResults.length > 0) {
                        selectVertical(1);
                    }
                    break;
                case 'ArrowUp':
                    e.preventDefault();
                    if (panelVisible && searchResults.length > 0) {
                        selectVertical(-1);
                    }
                    break;
                case 'ArrowRight':
                    if (panelVisible && searchResults.length > 0) {
                        e.preventDefault();
                        selectHorizontal(1);
                    }
                    break;
                case 'ArrowLeft':
                    if (panelVisible && searchResults.length > 0) {
                        e.preventDefault();
                        selectHorizontal(-1);
                    }
                    break;
                case 'Enter':
                    e.preventDefault();
                    if (panelVisible && selectedIndex >= 0 && selectedIndex < searchResults.length) {
                        selectResult(searchResults[selectedIndex]);
                    } else if (searchInput.val().trim()) {
                        performSearch(searchInput.val().trim());
                    }
                    break;
                case 'Escape':
                    e.preventDefault();
                    hidePanel();
                    searchInput.blur();
                    break;
            }
        });

        $(document).on('click', function (e) {
            if (!searchContainer.is(e.target) && searchContainer.has(e.target).length === 0) {
                hidePanel();
            }
        });

        function performSearch(query) {
            $.ajax({
                url: '/spans/search',
                method: 'GET',
                data: { q: query, limit: 30 },
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                }
            })
            .done(function (response) {
                const results = Array.isArray(response) ? response : (response.spans || []);
                displayResults(results);
            })
            .fail(function () {
                hidePanel();
            });
        }

        function displayResults(results) {
            panel.empty();
            // Keyboard selection uses this list, so it must follow the grouped display order.
            searchResults = [];

            if (results.length === 0) {
                panel.append($('<div class="global-search-empty"></div>').text('No results found'));
            } else {
                const groupedResults = {};
                results.forEach(result => {
                    if (!groupedResults[result.type_id]) {
                        groupedResults[result.type_id] = {
                            type_name: result.type_name,
                            results: []
                        };
                    }
                    groupedResults[result.type_id].results.push(result);
                });

                const sortedTypeKeys = Object.keys(groupedResults).sort((a, b) => {
                    if (a === 'person') return -1;
                    if (b === 'person') return 1;
                    return a.localeCompare(b);
                });

                sortedTypeKeys.forEach(typeId => {
                    const group = groupedResults[typeId];

                    group.results.sort((a, b) => {
                        if (a.subtype && !b.subtype) return -1;
                        if (!a.subtype && b.subtype) return 1;
                        if (a.subtype && b.subtype) {
                            return a.subtype.localeCompare(b.subtype);
                        }
                        return a.name.localeCompare(b.name);
                    });

                    const card = $('<section class="global-search-type-card"></section>')
                        .attr('role', 'group')
                        .attr('aria-label', group.type_name || typeId);
                    const header = $('<div class="global-search-type-header"></div>');
                    header.append(
                        $('<i class="text-muted"></i>').addClass('bi bi-' + window.lifespanSpanTypeIconSuffix(typeId))
                    );
                    header.append(document.createTextNode(group.type_name || typeId));
                    card.append(header);

                    group.results.forEach((result, withinGroupIndex) => {
                        const index = searchResults.length;
                        searchResults.push(result);
                        card.append(buildResultRow(result, index, typeId, withinGroupIndex % 2));
                    });

                    panel.append(card);
                });
            }

            showPanel();
            selectedIndex = -1;
            searchInput.removeAttr('aria-activedescendant');
        }

        function buildResultRow(result, index, typeId, column) {
            const row = $('<a class="global-search-result"></a>')
                .attr('href', '/spans/' + encodeURIComponent(result.id))
                .attr('data-index', index)
                .attr('data-group', typeId)
                .attr('data-column', column)
                .attr('id', 'global-search-result-' + index)
                .attr('role', 'option')
                .attr('aria-selected', 'false')
                .attr('tabindex', '-1');

            if (result.thumbnail_url) {
                const thumb = $('<img class="global-search-result-thumb" alt="">')
                    .attr('src', result.thumbnail_url);
                thumb.on('error', function () {
                    $(this).replaceWith(typeIcon(result.type_id));
                });
                row.append(thumb);
            } else {
                row.append(typeIcon(result.type_id));
            }

            const body = $('<span class="global-search-result-body"></span>');
            body.append($('<span class="global-search-result-title"></span>').text(result.name || ''));

            const meta = $('<span class="global-search-result-meta"></span>');
            if (result.subtype) {
                const subtype = result.subtype.charAt(0).toUpperCase() + result.subtype.slice(1);
                meta.append($('<span class="global-search-result-subtype"></span>').text(subtype));
            }

            const years = yearRange(result);
            if (years) {
                meta.append($('<span class="global-search-result-years"></span>').text(years));
            }

            if (meta.children().length) {
                body.append(meta);
            }

            row.append(body);

            row.on('click', function (e) {
                e.preventDefault();
                selectResult(result);
            });

            row.on('mouseenter', function () {
                selectedIndex = index;
                updateSelection();
            });

            return row;
        }

        function typeIcon(typeId) {
            return $('<span class="global-search-result-icon"></span>').append(
                $('<i></i>').addClass('bi bi-' + window.lifespanSpanTypeIconSuffix(typeId))
            );
        }

        function yearRange(result) {
            const start = result.start_year;
            const end = result.end_year;
            const hasStart = start !== null && start !== undefined && start !== '';
            const hasEnd = end !== null && end !== undefined && end !== '';

            if (hasStart && hasEnd && Number(start) !== Number(end)) {
                return start + '–' + end;
            }
            if (hasStart) {
                return String(start);
            }
            if (hasEnd) {
                return String(end);
            }
            return '';
        }

        function selectVertical(direction) {
            if (searchResults.length === 0) return;

            if (selectedIndex < 0) {
                selectedIndex = direction > 0 ? 0 : searchResults.length - 1;
                updateSelection();
                searchInput.focus();
                return;
            }

            const current = panel.find('.global-search-result[data-index="' + selectedIndex + '"]');
            const column = current.attr('data-column') || '0';
            const columnResults = panel.find('.global-search-result[data-column="' + column + '"]');
            const currentPos = columnResults.index(current);

            if (currentPos < 0 || columnResults.length === 0) {
                return;
            }

            let nextPos;
            if (direction > 0) {
                nextPos = currentPos < columnResults.length - 1 ? currentPos + 1 : 0;
            } else {
                nextPos = currentPos > 0 ? currentPos - 1 : columnResults.length - 1;
            }

            selectedIndex = parseInt(columnResults.eq(nextPos).attr('data-index'), 10);
            updateSelection();
            searchInput.focus();
        }

        function selectHorizontal(direction) {
            if (searchResults.length === 0) return;

            if (selectedIndex < 0) {
                selectedIndex = 0;
                updateSelection();
                searchInput.focus();
                return;
            }

            const current = panel.find('.global-search-result[data-index="' + selectedIndex + '"]');
            const groupId = current.attr('data-group');
            const column = parseInt(current.attr('data-column') || '0', 10);
            const targetColumn = column + direction;

            if (!current.length || targetColumn < 0 || targetColumn > 1) {
                return;
            }

            const groupResults = panel.find('.global-search-result[data-group="' + groupId + '"]');
            const withinGroupIndex = groupResults.index(current);
            if (withinGroupIndex < 0) {
                return;
            }

            const targetWithinGroup = (Math.floor(withinGroupIndex / 2) * 2) + targetColumn;
            if (targetWithinGroup >= groupResults.length) {
                return;
            }

            selectedIndex = parseInt(groupResults.eq(targetWithinGroup).attr('data-index'), 10);
            updateSelection();
            searchInput.focus();
        }

        function updateSelection() {
            const rows = panel.find('.global-search-result');
            rows.removeClass('active').attr('aria-selected', 'false');
            searchInput.removeAttr('aria-activedescendant');

            if (selectedIndex >= 0 && selectedIndex < searchResults.length) {
                const active = panel.find('.global-search-result[data-index="' + selectedIndex + '"]');
                active.addClass('active').attr('aria-selected', 'true');
                if (active.length) {
                    searchInput.attr('aria-activedescendant', active.attr('id'));
                    scrollResultIntoView(active[0]);
                }
            }
        }

        function scrollResultIntoView(resultEl) {
            const panelEl = panel[0];
            const card = resultEl.closest('.global-search-type-card');
            const header = card ? card.querySelector('.global-search-type-header') : null;
            const headerHeight = header ? header.offsetHeight : 0;
            const panelRect = panelEl.getBoundingClientRect();
            const resultRect = resultEl.getBoundingClientRect();

            if (resultRect.top < panelRect.top + headerHeight) {
                panelEl.scrollTop -= (panelRect.top + headerHeight - resultRect.top);
            } else if (resultRect.bottom > panelRect.bottom) {
                panelEl.scrollTop += (resultRect.bottom - panelRect.bottom);
            }
        }

        function selectResult(result) {
            window.location.href = '/spans/' + result.id;
        }

        function showPanel() {
            panel.removeAttr('hidden').addClass('is-open');
            searchInput.attr('aria-expanded', 'true');
        }

        function hidePanel() {
            panel.removeClass('is-open').attr('hidden', true);
            searchInput.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
            selectedIndex = -1;
        }
    });
}

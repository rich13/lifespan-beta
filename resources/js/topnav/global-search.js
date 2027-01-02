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
        let lastQuery = '';
        let activeTab = 'spans';
        let spanResults = [];
        let momentResults = [];
        let spansFailed = false;
        let momentsFailed = false;
        let searchSerial = 0;
        const includedStates = {
            placeholder: true,
            draft: true,
            complete: true
        };
        const includedAccess = {
            public: true,
            shared: true,
            private: true
        };

        const csrfToken = $('meta[name="csrf-token"]').attr('content');
        const panel = $('#global-search-dropdown');
        const resultsPanel = $('#global-search-results');
        const searchSpinner = searchContainer.find('.global-search-spinner');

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
                searchSerial += 1;
                setSearching(false);
                hidePanel();
                return;
            }

            setSearching(true);
            searchTimeout = setTimeout(() => {
                performSearch(query);
            }, 300);
        });

        panel.on('mousedown', '.global-search-tool, .global-search-tab', function (e) {
            // Keep focus in the search field so keyboard selection still works.
            e.preventDefault();
        });

        panel.on('click', '.global-search-tool', function () {
            const state = $(this).attr('data-search-state');
            const access = $(this).attr('data-search-access');

            if (state && Object.prototype.hasOwnProperty.call(includedStates, state)) {
                includedStates[state] = !includedStates[state];
            } else if (access && Object.prototype.hasOwnProperty.call(includedAccess, access)) {
                includedAccess[access] = !includedAccess[access];
            } else {
                return;
            }

            updateFilterTools();

            const query = searchInput.val().trim();
            if (query.length > 0) {
                setSearching(true);
                performSearch(query);
            }
        });

        panel.on('click', '.global-search-tab', function () {
            const tab = $(this).attr('data-search-tab');
            if (tab !== 'spans' && tab !== 'moments') {
                return;
            }

            activeTab = tab;
            updateTabs();
            renderActiveTab();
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
                // Left and right belong to the text cursor until a result is selected.
                case 'ArrowRight':
                    if (panelVisible && activeTab === 'spans' && selectedIndex >= 0) {
                        e.preventDefault();
                        selectHorizontal(1);
                    }
                    break;
                case 'ArrowLeft':
                    if (panelVisible && activeTab === 'spans' && selectedIndex >= 0) {
                        e.preventDefault();
                        selectHorizontal(-1);
                    }
                    break;
                case 'Enter':
                    e.preventDefault();
                    if (panelVisible && selectedIndex >= 0 && selectedIndex < searchResults.length) {
                        selectResult(searchResults[selectedIndex]);
                    } else if (searchInput.val().trim()) {
                        setSearching(true);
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

        function selectedStates() {
            return Object.keys(includedStates).filter(function (state) {
                return includedStates[state];
            });
        }

        function selectedAccess() {
            return Object.keys(includedAccess).filter(function (access) {
                return includedAccess[access];
            });
        }

        function updateFilterTools() {
            panel.find('.global-search-tool').each(function () {
                const state = $(this).attr('data-search-state');
                const access = $(this).attr('data-search-access');
                let included = false;

                if (state && Object.prototype.hasOwnProperty.call(includedStates, state)) {
                    included = !!includedStates[state];
                } else if (access && Object.prototype.hasOwnProperty.call(includedAccess, access)) {
                    included = !!includedAccess[access];
                }

                $(this).toggleClass('is-on', included).attr('aria-pressed', included ? 'true' : 'false');
            });
        }

        function performSearch(query) {
            lastQuery = query;
            const states = selectedStates();
            const access = selectedAccess();
            const serial = ++searchSerial;

            if (states.length === 0 || access.length === 0) {
                spanResults = [];
                momentResults = [];
                spansFailed = false;
                momentsFailed = false;
                setSearching(false);
                updateTabs();
                renderActiveTab();
                return;
            }

            const requestData = {
                q: query,
                limit: 30,
                states: states.join(','),
                access: access.join(',')
            };
            const headers = {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            };

            const spanRequest = $.ajax({
                url: '/spans/search',
                method: 'GET',
                data: Object.assign({}, requestData, { mode: 'advanced' }),
                headers: headers
            });
            const momentRequest = $.ajax({
                url: '/moments/search',
                method: 'GET',
                data: requestData,
                headers: headers
            });

            // One search failing must not hide the other one's results.
            $.when(resultsOrNull(spanRequest, 'spans'), resultsOrNull(momentRequest, 'moments'))
                .done(function (spans, moments) {
                    if (serial !== searchSerial) {
                        return;
                    }

                    spansFailed = spans === null;
                    momentsFailed = moments === null;
                    spanResults = spans || [];
                    momentResults = moments || [];
                    setSearching(false);

                    if (spansFailed && momentsFailed) {
                        hidePanel();
                        return;
                    }

                    updateTabs();
                    renderActiveTab();
                });
        }

        function resultsOrNull(request, key) {
            return request.then(
                function (payload) {
                    return Array.isArray(payload) ? payload : ((payload && payload[key]) || []);
                },
                function () {
                    return $.Deferred().resolve(null);
                }
            );
        }

        function setSearching(isSearching) {
            searchContainer.toggleClass('is-searching', isSearching);
            searchSpinner.prop('hidden', !isSearching);
            searchInput.attr('aria-busy', isSearching ? 'true' : 'false');
        }

        function updateTabs() {
            panel.find('.global-search-tab').each(function () {
                const tab = $(this).attr('data-search-tab');
                const selected = tab === activeTab;
                const count = tab === 'moments' ? momentResults.length : spanResults.length;
                const label = tab === 'moments' ? 'Moments' : 'Spans';

                $(this)
                    .toggleClass('is-on', selected)
                    .attr('aria-selected', selected ? 'true' : 'false')
                    .text(label + ' (' + count + ')');
            });
        }

        function renderActiveTab() {
            resultsPanel.empty();
            // Keyboard selection uses this list, so it must follow the visible display order.
            searchResults = [];

            if (activeTab === 'moments') {
                renderMomentResults();
            } else {
                renderSpanResults();
            }

            showPanel();
            selectedIndex = -1;
            searchInput.removeAttr('aria-activedescendant');
        }

        function renderSpanResults() {
            if (spanResults.length === 0) {
                resultsPanel.append($('<div class="global-search-empty"></div>').text(
                    spansFailed ? 'Spans could not be searched just now' : 'No results found'
                ));
                return;
            }

            displayGroups(spanResults).forEach(group => {
                const card = $('<section class="global-search-type-card"></section>')
                    .attr('role', 'group')
                    .attr('aria-label', group.label);
                const header = $('<div class="global-search-type-header"></div>');
                header.append(
                    $('<i class="text-muted"></i>').addClass('bi bi-' + group.iconSuffix)
                );
                header.append(document.createTextNode(group.label));
                card.append(header);

                group.results.forEach((result, withinGroupIndex) => {
                    const index = searchResults.length;
                    searchResults.push(result);
                    card.append(buildResultRow(result, index, group.key, withinGroupIndex % 2));
                });

                resultsPanel.append(card);
            });
        }

        function renderMomentResults() {
            if (momentResults.length === 0) {
                resultsPanel.append($('<div class="global-search-empty"></div>').text(
                    momentsFailed ? 'Moments could not be searched just now' : 'No moments found'
                ));
                return;
            }

            momentResults.forEach(result => {
                const index = searchResults.length;
                searchResults.push(result);
                resultsPanel.append(buildMomentRow(result, index));
            });
        }

        function displayGroups(results) {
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
                // Results arrive ranked, so the first time a type appears is its best match.
                typeGroups[typeIndex[result.type_id]].results.push(result);
            });

            const groups = [];
            typeGroups.forEach(typeGroup => {
                if (typeGroup.type_id !== 'thing' && typeGroup.type_id !== 'person') {
                    groups.push({
                        key: typeGroup.type_id,
                        label: typeGroup.type_name || typeGroup.type_id,
                        iconSuffix: window.lifespanSpanTypeIconSuffix(typeGroup.type_id),
                        results: typeGroup.results
                    });
                    return;
                }

                subtypeGroups(typeGroup).forEach(subtypeGroup => {
                    groups.push({
                        key: typeGroup.type_id + ':' + subtypeGroup.subtype,
                        label: subtypeLabel(subtypeGroup.subtype, typeGroup.type_name),
                        iconSuffix: subtypeGroup.subtype
                            ? window.lifespanBootstrapIconSuffix('subtype', subtypeGroup.subtype, typeGroup.type_id)
                            : window.lifespanSpanTypeIconSuffix(typeGroup.type_id),
                        results: subtypeGroup.results
                    });
                });
            });

            return groups;
        }

        function subtypeGroups(typeGroup) {
            const groups = [];
            const index = {};

            typeGroup.results.forEach(result => {
                const subtype = groupSubtype(result);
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

        function groupSubtype(result) {
            if (result.type_id === 'person') {
                return result.subtype === 'public_figure' ? 'public_figure' : 'private_individual';
            }

            return result.subtype || '';
        }

        function subtypeLabel(subtype, typeName) {
            if (!subtype) {
                return typeName || 'Thing';
            }

            const label = subtype.replace(/_/g, ' ');
            return label.charAt(0).toUpperCase() + label.slice(1);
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
                    $(this).replaceWith(resultIcon(result));
                });
                row.append(thumb);
            } else {
                row.append(resultIcon(result));
            }

            const body = $('<span class="global-search-result-body"></span>');
            const title = $('<span class="global-search-result-title"></span>');
            appendHighlighted(title, result.name || '', lastQuery);
            body.append(title);

            if ((result.match_field === 'description' || result.match_field === 'connection') && result.match_snippet) {
                const snippet = $('<span class="global-search-result-snippet"></span>');
                appendHighlighted(snippet, result.match_snippet, lastQuery);
                body.append(snippet);
            }

            const meta = $('<span class="global-search-result-meta"></span>');
            if (result.subtype) {
                const subtype = subtypeLabel(result.subtype, '');
                const subtypeMeta = $('<span class="global-search-result-subtype"></span>');
                subtypeMeta.append(
                    $('<i aria-hidden="true"></i>').addClass('bi bi-' + subtypeIconSuffix(result))
                );
                subtypeMeta.append(document.createTextNode(subtype));
                meta.append(subtypeMeta);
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

        function buildMomentRow(result, index) {
            const row = $('<a class="global-search-result is-moment"></a>')
                .attr('href', result.url || ('/spans/' + encodeURIComponent(result.subject_id)))
                .attr('data-index', index)
                .attr('data-group', 'moments')
                .attr('data-column', '0')
                .attr('id', 'global-search-result-' + index)
                .attr('role', 'option')
                .attr('aria-selected', 'false')
                .attr('tabindex', '-1');

            row.append(
                $('<span class="global-search-result-icon"></span>').append(
                    $('<i></i>').addClass('bi bi-clock-history')
                )
            );

            const body = $('<span class="global-search-result-body"></span>');
            const title = $('<span class="global-search-result-title"></span>');
            appendHighlighted(title, result.sentence || '', lastQuery);
            body.append(title);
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

        function highlightTerms(query) {
            return String(query || '')
                .split('+')
                .map(term => term.trim())
                .filter(term => term.length > 0)
                .sort((left, right) => right.length - left.length);
        }

        function appendHighlighted(target, text, query) {
            const source = String(text || '');
            const terms = highlightTerms(query);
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
                    $('<mark class="global-search-match"></mark>').text(source.slice(range[0], range[1]))
                );
                cursor = range[1];
            });

            if (cursor < source.length) {
                target.append(document.createTextNode(source.slice(cursor)));
            }
        }

        function subtypeIconSuffix(result) {
            return window.lifespanBootstrapIconSuffix('subtype', result.subtype, result.type_id);
        }

        function resultIcon(result) {
            const suffix = result.subtype
                ? subtypeIconSuffix(result)
                : window.lifespanSpanTypeIconSuffix(result.type_id);

            return $('<span class="global-search-result-icon"></span>').append(
                $('<i></i>').addClass('bi bi-' + suffix)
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

            if (direction < 0 && currentPos === 0) {
                selectedIndex = -1;
                updateSelection();
                searchInput.focus();
                return;
            }

            let nextPos;
            if (direction > 0) {
                nextPos = currentPos < columnResults.length - 1 ? currentPos + 1 : 0;
            } else {
                nextPos = currentPos - 1;
            }

            selectedIndex = parseInt(columnResults.eq(nextPos).attr('data-index'), 10);
            updateSelection();
            searchInput.focus();
        }

        function selectHorizontal(direction) {
            if (selectedIndex < 0) return;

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
            const resultsEl = resultsPanel[0];
            const card = resultEl.closest('.global-search-type-card');
            const header = card ? card.querySelector('.global-search-type-header') : null;
            const headerHeight = header ? header.offsetHeight : 0;
            const resultsRect = resultsEl.getBoundingClientRect();
            const resultRect = resultEl.getBoundingClientRect();

            if (resultRect.top < resultsRect.top + headerHeight) {
                resultsEl.scrollTop -= (resultsRect.top + headerHeight - resultRect.top);
            } else if (resultRect.bottom > resultsRect.bottom) {
                resultsEl.scrollTop += (resultRect.bottom - resultsRect.bottom);
            }
        }

        function selectResult(result) {
            window.location.href = result.url || ('/spans/' + result.id);
        }

        function showPanel() {
            panel.removeAttr('hidden').addClass('is-open');
            searchContainer.addClass('is-panel-open');
            searchInput.attr('aria-expanded', 'true');
        }

        function hidePanel() {
            panel.removeClass('is-open').attr('hidden', true);
            searchContainer.removeClass('is-panel-open');
            searchInput.attr('aria-expanded', 'false').removeAttr('aria-activedescendant');
            selectedIndex = -1;
            activeTab = 'spans';
            updateTabs();
        }
    });
}

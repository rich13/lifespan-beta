$(function () {
    const $page = $('#settings-privacy');
    if (!$page.length) {
        return;
    }

    const ALL = 'all';
    let audience = 'you';
    let overviewFilter = null;
    let groupId = $page.find('input[name="privacy-group"]:checked').val() || null;

    function spanVisible(visibility) {
        if (!visibility) {
            return false;
        }
        if (audience === 'you') {
            return true;
        }
        if (audience === 'guest') {
            return !!visibility.guest;
        }
        return !!(visibility.groups && groupId && visibility.groups[groupId]);
    }

    function rowIsVisible(audiences) {
        if (audience === 'you') {
            return true;
        }
        if (audience === 'guest') {
            return !!audiences.guest;
        }
        return !!(audiences.groups && groupId && audiences.groups[groupId]);
    }

    function accessOverruled(cardVisible, accessLevel) {
        if (!cardVisible || accessLevel === 'public') {
            return false;
        }
        if (audience === 'you') {
            return true;
        }
        if (audience === 'guest') {
            return true;
        }
        return accessLevel === 'private';
    }

    function visibilityReason($card) {
        const reasons = $card.data('visibilityReasons') || {};
        if (audience === 'group') {
            return (reasons.groups && groupId && reasons.groups[groupId]) || '';
        }
        return reasons[audience] || '';
    }

    function setVisibilityReason($card, reason) {
        const $icon = $card.find('.privacy-visibility-info');
        if (!$icon.length) {
            return;
        }

        $icon.attr('data-bs-title', reason);
        $icon.attr('aria-label', reason);

        const icon = $icon.get(0);
        if (!icon || !window.bootstrap || !bootstrap.Tooltip) {
            return;
        }

        let tooltip = bootstrap.Tooltip.getInstance(icon);
        if (!tooltip) {
            tooltip = new bootstrap.Tooltip(icon);
        } else {
            tooltip.setContent({ '.tooltip-inner': reason });
        }
    }

    function rowLabel(labels) {
        if (audience === 'group') {
            return (labels.groups && groupId && labels.groups[groupId]) || 'Hidden';
        }
        return labels[audience] || 'Hidden';
    }

    function selectedSpanType() {
        return String($page.find('.privacy-span-type-toggle:checked').val() || '');
    }

    function selectedConnectionType() {
        return String($page.find('.privacy-connection-type-toggle:checked').val() || '');
    }

    function selectedSubtype() {
        if ($page.find('.privacy-subtype-filters').hasClass('d-none')) {
            return '';
        }
        return String($page.find('.privacy-subtype-toggle:checked').val() || '');
    }

    function rowSubtype($row) {
        return String($row.attr('data-subtype') || 'no_subtype');
    }

    function rowMatchesOverview($row) {
        if (!overviewFilter || $row.data('overviewKeep')) {
            return true;
        }
        if (overviewFilter.sharedWith) {
            return ($row.data('sharedWith') || []).indexOf(overviewFilter.sharedWith) !== -1;
        }
        return String($row.attr('data-access') || '') === overviewFilter.access;
    }

    function overviewFilterFromButton($button) {
        return {
            access: String($button.attr('data-access') || ''),
            sharedWith: String($button.attr('data-shared-with') || ''),
            label: String($button.attr('data-label') || '')
        };
    }

    function selectSpanType(spanType) {
        $page.find('.privacy-span-type-toggle').prop('checked', false).filter(function () {
            return String($(this).val()) === spanType;
        }).prop('checked', true);
    }

    function syncOverview() {
        $page.find('#privacy-overview .privacy-overview-filter').each(function () {
            const $button = $(this);
            const filter = overviewFilterFromButton($button);
            const spanType = String($button.attr('data-span-type') || '');
            const pressed = !!overviewFilter
                && filter.access === overviewFilter.access
                && filter.sharedWith === overviewFilter.sharedWith
                && (!spanType || spanType === selectedSpanType());
            $button.attr('aria-pressed', pressed ? 'true' : 'false').toggleClass('active', pressed && $button.hasClass('btn'));
        });

        const counts = {};
        $page.find('.privacy-connection').each(function () {
            const $row = $(this);
            if (rowMatchesOverview($row)) {
                const spanType = String($row.attr('data-span-type') || '');
                counts[spanType] = (counts[spanType] || 0) + 1;
            }
        });
        $page.find('.privacy-span-type-toggle').each(function () {
            $(this).next('label').find('.privacy-span-type-count').text(counts[String($(this).val())] || 0);
        });

        const $clear = $page.find('#privacy-overview-clear');
        $clear.toggleClass('d-none', !overviewFilter);
        $clear.find('.privacy-overview-clear-label').text(overviewFilter ? overviewFilter.label : '');

        return counts;
    }

    function setOverviewFilter(filter, spanType) {
        overviewFilter = filter;
        $page.find('.privacy-connection').removeData('overviewKeep');
        if (spanType) {
            selectSpanType(spanType);
        }

        const counts = syncOverview();
        if (!counts[selectedSpanType()]) {
            const $available = $page.find('.privacy-span-type-toggle').filter(function () {
                return counts[String($(this).val())] > 0;
            });
            if ($available.length) {
                selectSpanType(String($available.first().val()));
            }
        }

        syncSubtypeToggles();
        syncConnectionTypeToggles();
        apply();
    }

    function restoreFiltersFromUrl() {
        const params = new URLSearchParams(window.location.search);
        const requestedAccess = params.get('access') || '';
        const requestedSharedWith = params.get('shared_with') || '';
        if (requestedAccess || requestedSharedWith) {
            const $button = $page.find('#privacy-overview .privacy-overview-filter').filter(function () {
                const filter = overviewFilterFromButton($(this));
                return !this.disabled && filter.access === requestedAccess && filter.sharedWith === requestedSharedWith;
            });
            if ($button.length) {
                overviewFilter = overviewFilterFromButton($button.first());
            }
        }

        const requestedAudience = params.get('audience');
        if (requestedAudience === 'you' || requestedAudience === 'guest' || requestedAudience === 'group') {
            const $audience = $page.find('input[name="privacy-audience"]').filter(function () {
                return String($(this).val()) === requestedAudience;
            });
            if ($audience.length && !$audience.prop('disabled')) {
                $page.find('input[name="privacy-audience"]').prop('checked', false);
                $audience.prop('checked', true);
                audience = requestedAudience;
            }
        }

        const requestedGroup = params.get('group');
        if (requestedGroup) {
            const $group = $page.find('input[name="privacy-group"]').filter(function () {
                return String($(this).val()) === requestedGroup;
            });
            if ($group.length) {
                $page.find('input[name="privacy-group"]').prop('checked', false);
                $group.prop('checked', true);
                groupId = requestedGroup;
            }
        }

        const requestedSpanType = params.get('span_type');
        if (requestedSpanType) {
            const $spanType = $page.find('.privacy-span-type-toggle').filter(function () {
                return String($(this).val()) === requestedSpanType;
            });
            if ($spanType.length) {
                $page.find('.privacy-span-type-toggle').prop('checked', false);
                $spanType.prop('checked', true);
            }
        }

        const requestedSubtype = params.get('subtype');
        if (requestedSubtype) {
            const spanType = selectedSpanType();
            const $subtype = $page.find('.privacy-subtype-filter').filter(function () {
                return String($(this).attr('data-span-type') || '') === spanType;
            }).find('.privacy-subtype-toggle').add('#privacy-subtype-all').filter(function () {
                return String($(this).val()) === requestedSubtype;
            });
            if ($subtype.length) {
                $page.find('.privacy-subtype-toggle').prop('checked', false);
                $subtype.prop('checked', true);
            }
        }

        const requestedConnectionType = params.get('connection_type');
        if (requestedConnectionType) {
            const $connectionType = $page.find('.privacy-connection-type-toggle').filter(function () {
                return String($(this).val()) === requestedConnectionType;
            });
            if ($connectionType.length) {
                $page.find('.privacy-connection-type-toggle').prop('checked', false);
                $connectionType.prop('checked', true);
            }
        }

        const requestedSearch = params.get('q');
        if (requestedSearch) {
            $page.find('#privacy-search').val(requestedSearch);
        }
    }

    function writeFiltersToUrl() {
        const params = new URLSearchParams();
        if (audience && audience !== 'you') {
            params.set('audience', audience);
        }
        if (audience === 'group' && groupId) {
            params.set('group', groupId);
        }

        if (overviewFilter && overviewFilter.sharedWith) {
            params.set('shared_with', overviewFilter.sharedWith);
        } else if (overviewFilter) {
            params.set('access', overviewFilter.access);
        }

        const spanType = selectedSpanType();
        if (spanType) {
            params.set('span_type', spanType);
        }

        const subtype = selectedSubtype();
        if (subtype) {
            params.set('subtype', subtype);
        }

        const connectionType = selectedConnectionType();
        if (connectionType) {
            params.set('connection_type', connectionType);
        }

        const query = String($page.find('#privacy-search').val() || '').trim();
        if (query) {
            params.set('q', query);
        }

        const next = params.toString();
        const url = window.location.pathname + (next ? '?' + next : '') + window.location.hash;
        window.history.replaceState(null, '', url);
    }

    function syncSubtypeToggles() {
        const spanType = selectedSpanType();
        const counts = {};
        const currentSubtype = String($page.find('.privacy-subtype-toggle:checked').val() || '');
        let firstAvailable = '';
        let namedCount = 0;
        let visibleCount = 0;
        let totalCount = 0;

        $page.find('.privacy-connection').each(function () {
            const $row = $(this);
            if (!rowMatchesOverview($row) || (spanType && String($row.attr('data-span-type') || '') !== spanType)) {
                return;
            }
            const subtype = rowSubtype($row);
            counts[subtype] = (counts[subtype] || 0) + 1;
            totalCount += 1;
        });
        $page.find('.privacy-subtype-all-count').text(totalCount);

        $page.find('.privacy-subtype-filter').each(function () {
            const $filter = $(this);
            const matchesSpanType = !spanType || String($filter.attr('data-span-type') || '') === spanType;
            const $toggle = $filter.find('.privacy-subtype-toggle');
            const subtype = String($toggle.val() || '');
            const count = matchesSpanType ? (counts[subtype] || 0) : 0;
            $filter.toggleClass('d-none', !matchesSpanType || count === 0);
            $filter.find('.privacy-subtype-count').text(count);
            if (matchesSpanType && count > 0) {
                visibleCount += 1;
                if (subtype !== 'no_subtype') {
                    namedCount += 1;
                }
                if (!firstAvailable) {
                    firstAvailable = subtype;
                }
            }
        });

        const showSubtypeFilters = namedCount > 0 && visibleCount > 0;
        $page.find('.privacy-subtype-filters').toggleClass('d-none', !showSubtypeFilters);
        if (currentSubtype === ALL) {
            return;
        }
        if (!showSubtypeFilters) {
            $page.find('.privacy-subtype-toggle').prop('checked', false);
            return;
        }

        const keepCurrent = currentSubtype && (counts[currentSubtype] || 0) > 0;
        const nextSubtype = keepCurrent ? currentSubtype : firstAvailable;
        $page.find('.privacy-subtype-toggle').prop('checked', false);
        if (nextSubtype) {
            $page.find('.privacy-subtype-filter').filter(function () {
                return String($(this).attr('data-span-type') || '') === spanType;
            }).find('.privacy-subtype-toggle').filter(function () {
                return String($(this).val()) === nextSubtype;
            }).prop('checked', true);
        }
    }

    function syncConnectionTypeToggles() {
        const spanType = selectedSpanType();
        const subtype = selectedSubtype();
        const counts = {};
        const currentType = selectedConnectionType();
        let firstAvailable = '';
        let totalCount = 0;

        $page.find('.privacy-connection').each(function () {
            const $row = $(this);
            if (!rowMatchesOverview($row) || (spanType && String($row.attr('data-span-type') || '') !== spanType)) {
                return;
            }
            if (subtype && subtype !== ALL && rowSubtype($row) !== subtype) {
                return;
            }
            const connectionType = String($row.attr('data-connection-type') || '');
            counts[connectionType] = (counts[connectionType] || 0) + 1;
            totalCount += 1;
        });
        $page.find('.privacy-connection-type-all-count').text(totalCount);

        $page.find('.privacy-connection-type-filter').each(function () {
            const $filter = $(this);
            const $toggle = $filter.find('.privacy-connection-type-toggle');
            const connectionType = String($toggle.val() || '');
            const count = counts[connectionType] || 0;
            $filter.toggleClass('d-none', count === 0);
            $filter.find('.privacy-connection-type-count').text(count);
            if (count > 0 && !firstAvailable) {
                firstAvailable = connectionType;
            }
        });

        if (currentType === ALL) {
            return;
        }

        const keepCurrent = currentType && (counts[currentType] || 0) > 0;
        const nextType = keepCurrent ? currentType : firstAvailable;
        $page.find('.privacy-connection-type-toggle').prop('checked', false);
        if (nextType) {
            $page.find('.privacy-connection-type-toggle').filter(function () {
                return String($(this).val()) === nextType;
            }).prop('checked', true);
        }
    }

    function apply() {
        const query = String($page.find('#privacy-search').val() || '').trim().toLowerCase();
        const spanType = selectedSpanType();
        const subtype = selectedSubtype();
        const connectionTypeSelected = selectedConnectionType();
        const hasSpanTypeToggles = $page.find('.privacy-span-type-toggle').length > 0;
        const hasConnectionTypeToggles = $page.find('.privacy-connection-type-toggle').length > 0;
        let shownCount = 0;

        $page.find('.privacy-connection').each(function () {
            const $row = $(this);
            const audiences = $row.data('audiences') || {};
            const labels = $row.data('labels') || {};
            const isVisible = rowIsVisible(audiences);
            const search = String($row.data('search') || '');
            const rowSpanType = String($row.attr('data-span-type') || '');
            const connectionType = String($row.attr('data-connection-type') || '');
            const matchesQuery = !query || search.indexOf(query) !== -1;
            const matchesSpanType = !hasSpanTypeToggles || rowSpanType === spanType;
            const matchesSubtype = !subtype || subtype === ALL || rowSubtype($row) === subtype;
            const matchesConnectionType = !hasConnectionTypeToggles || connectionTypeSelected === ALL || connectionType === connectionTypeSelected;
            const matchesTypes = matchesSpanType && matchesSubtype && matchesConnectionType;

            $row.attr('title', rowLabel(labels));
            $row.toggleClass('privacy-connection-hidden', !isVisible);
            $row.toggleClass('privacy-connection-visible', isVisible);

            const shown = matchesQuery && matchesTypes && rowMatchesOverview($row);
            $row.toggleClass('d-none', !shown);
            if (shown) {
                shownCount += 1;
            }
        });

        $page.find('#privacy-no-matches').toggleClass('d-none', shownCount > 0 || $page.find('.privacy-connection').length === 0);

        $page.find('.privacy-group').each(function () {
            const $group = $(this);
            const shown = $group.find('.privacy-connection').not('.d-none').length;
            $group.toggleClass('d-none', shown === 0);
        });

        syncSharedSubjects();
        syncOverview();

        $page.find('.privacy-span-card').each(function () {
            const $card = $(this);
            const visibility = $card.data('visibility') || {};
            const cardVisible = spanVisible(visibility);
            $card.toggleClass('privacy-span-card-hidden', !cardVisible);
            $card.toggleClass('privacy-span-card-visible', cardVisible);

            const $access = $card.find('.privacy-access-icon');
            const accessLevel = String($access.attr('data-access-level') || $access.attr('data-current-level') || '');
            $access.toggleClass('privacy-access-overruled', accessOverruled(cardVisible, accessLevel));
            setVisibilityReason($card, visibilityReason($card));
        });

        $page.find('input[name="privacy-group"]').prop('disabled', audience !== 'group');
        writeFiltersToUrl();
    }

    $page.on('click', '.privacy-overview-filter', function () {
        const $button = $(this);
        if ($button.attr('aria-pressed') === 'true') {
            setOverviewFilter(null);
            return;
        }

        setOverviewFilter(overviewFilterFromButton($button), String($button.attr('data-span-type') || ''));

        const connections = $page.find('#privacy-connections').get(0);
        if (connections && connections.getBoundingClientRect().top > window.innerHeight * 0.6) {
            connections.scrollIntoView({ block: 'start' });
        }
    });

    $page.on('click', '#privacy-overview-clear', function () {
        setOverviewFilter(null);
    });

    $page.on('change', 'input[name="privacy-audience"]', function () {
        audience = $(this).val();
        apply();
    });

    $page.on('change', 'input[name="privacy-group"]', function () {
        groupId = $(this).val();
        if (audience === 'group') {
            apply();
        }
    });

    $page.on('change', '.privacy-span-type-toggle', function () {
        $page.find('.privacy-subtype-toggle').not('#privacy-subtype-all').prop('checked', false);
        syncSubtypeToggles();
        syncConnectionTypeToggles();
        apply();
    });

    $page.on('change', '.privacy-subtype-toggle', function () {
        syncConnectionTypeToggles();
        apply();
    });

    $page.on('change', '.privacy-connection-type-toggle', apply);

    $page.on('input', '#privacy-search', apply);

    function restoreSharedSubject($group) {
        const $slot = $group.find('.privacy-shared-subject');
        const $card = $slot.children('.privacy-span-card');
        const $homeCol = $card.data('homeCol');

        if ($card.length && $homeCol && $homeCol.length) {
            $homeCol.append($card);
        }

        $slot.addClass('d-none').empty();
        $group.find('.privacy-group-rows').removeClass('privacy-group-rows-shared');
        $group.find('.privacy-subject-col').removeClass('d-none');
        $group.find('.privacy-connection-col, .privacy-object-col')
            .removeClass('col-md-6')
            .addClass('col-md-4');
    }

    function syncSharedSubjects() {
        $page.find('.privacy-group').each(function () {
            const $group = $(this);
            restoreSharedSubject($group);

            const $shown = $group.find('.privacy-connection').not('.d-none');
            if ($shown.length < 2) {
                return;
            }

            const subjectIds = {};
            $shown.each(function () {
                subjectIds[String($(this).attr('data-subject-id') || '')] = true;
            });
            if (Object.keys(subjectIds).length !== 1) {
                return;
            }

            const $sourceCol = $shown.first().find('.privacy-subject-col');
            const $card = $sourceCol.children('.privacy-span-card');
            if (!$card.length) {
                return;
            }

            $card.data('homeCol', $sourceCol);
            $group.find('.privacy-shared-subject').append($card).removeClass('d-none');
            $group.find('.privacy-group-rows').addClass('privacy-group-rows-shared');
            $shown.find('.privacy-subject-col').addClass('d-none');
            $shown.find('.privacy-connection-col, .privacy-object-col')
                .removeClass('col-md-4')
                .addClass('col-md-6');
        });
    }

    const $popover = $('#privacy-access-popover');
    let popoverButton = null;
    let popoverKind = null;
    let groupsDirty = false;
    let groupsSaving = false;
    let groupsSaveRequest = null;

    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    }

    function hideAccessPopover() {
        const pendingSave = groupsSaveRequest;

        $popover.addClass('d-none').empty();
        popoverButton = null;
        popoverKind = null;
        groupsDirty = false;

        if (pendingSave) {
            pendingSave.finally(function () {
                groupsSaving = false;
            });
        }
    }

    function accessLevelMeta(level) {
        if (level === 'public') {
            return { btnClass: 'btn-success', icon: 'globe', label: 'Access: Public' };
        }
        if (level === 'shared') {
            return { btnClass: 'btn-info', icon: 'people', label: 'Access: Shared' };
        }
        return { btnClass: 'btn-danger', icon: 'lock', label: 'Access: Private' };
    }

    function groupsLabel(item) {
        const groupCount = (item.group_names || []).length;
        return groupCount + ' ' + (groupCount === 1 ? 'group' : 'groups');
    }

    function accessButtonHtml(item) {
        const level = item.access_level || 'private';
        const meta = accessLevelMeta(level);
        return '<button type="button"'
            + ' class="btn btn-sm ' + meta.btnClass + ' privacy-access-button privacy-access-icon privacy-icon-button"'
            + ' data-model-id="' + item.id + '"'
            + ' data-span-id="' + item.id + '"'
            + ' data-model-class="App\\Models\\Span"'
            + ' data-current-level="' + level + '"'
            + ' data-access-level="' + level + '"'
            + ' data-access-url="' + item.access_url + '"'
            + ' data-icon-only="true"'
            + ' title="' + meta.label + '"'
            + ' aria-label="' + meta.label + '">'
            + '<i class="bi bi-' + meta.icon + '"></i>'
            + '</button>';
    }

    function groupsButtonHtml(item) {
        const label = groupsLabel(item);
        return '<button type="button"'
            + ' class="btn btn-sm btn-outline-info privacy-groups-button privacy-icon-button"'
            + ' data-span-id="' + item.id + '"'
            + ' data-groups-url="' + item.groups_url + '"'
            + ' data-icon-only="true"'
            + ' title="' + label + '"'
            + ' aria-label="' + label + '">'
            + '<i class="bi bi-people"></i>'
            + '</button>';
    }

    function accessBadgeHtml(item) {
        const level = item.access_level || 'private';
        const meta = accessLevelMeta(level);
        const badgeClass = level === 'public' ? 'success' : (level === 'shared' ? 'info' : 'danger');
        return '<span class="badge bg-' + badgeClass + ' privacy-access-icon privacy-icon-button"'
            + ' data-span-id="' + item.id + '"'
            + ' data-access-level="' + level + '"'
            + ' title="' + meta.label + '"'
            + ' aria-label="' + meta.label + '">'
            + '<i class="bi bi-' + meta.icon + '"></i>'
            + '</span>';
    }

    function syncAccessControls($card, item) {
        const $actions = $card.find('.privacy-span-card-actions');
        if (!$actions.length || !item) {
            return;
        }

        if (!item.can_edit) {
            $actions.find('.privacy-access-button, .privacy-groups-button, .privacy-access-icon').remove();
            $actions.append(accessBadgeHtml(item));
            return;
        }

        $actions.find('.badge.privacy-access-icon').remove();

        let $access = $actions.find('.privacy-access-button');
        if (!$access.length) {
            $actions.append(accessButtonHtml(item));
            $access = $actions.find('.privacy-access-button');
        } else {
            const level = item.access_level || 'private';
            const meta = accessLevelMeta(level);
            $access
                .removeClass('btn-success btn-danger btn-info')
                .addClass(meta.btnClass)
                .attr('data-current-level', level)
                .attr('data-access-level', level)
                .attr('data-access-url', item.access_url)
                .attr('title', meta.label)
                .attr('aria-label', meta.label);
            $access.find('i').attr('class', 'bi bi-' + meta.icon);
        }

        const $groups = $actions.find('.privacy-groups-button');
        if (item.access_level === 'shared') {
            if ($groups.length) {
                const label = groupsLabel(item);
                $groups.attr('title', label).attr('aria-label', label).attr('data-groups-url', item.groups_url);
            } else {
                $access.after(groupsButtonHtml(item));
            }
            return;
        }

        if ($groups.length) {
            if (popoverButton === $groups.get(0)) {
                hideAccessPopover();
            }
            $groups.remove();
        }
    }

    function setCardState($card, visibility, reasons) {
        $card.data('visibility', visibility || {});
        $card.attr('data-visibility', JSON.stringify(visibility || {}));
        $card.data('visibilityReasons', reasons || {});
        $card.attr('data-visibility-reasons', JSON.stringify(reasons || {}));
    }

    function spanSummariesFromDashboard(dashboard) {
        const spans = {};
        if (dashboard.personal && dashboard.personal.id) {
            spans[dashboard.personal.id] = dashboard.personal;
        }
        (dashboard.connections || []).forEach(function (row) {
            ['subject', 'object', 'connection_span'].forEach(function (key) {
                if (row[key] && row[key].id) {
                    spans[row[key].id] = row[key];
                }
            });
        });
        return spans;
    }

    function refreshPrivacyDashboard(dashboard) {
        if (!dashboard) {
            return;
        }

        $page.find('#privacy-overview').replaceWith(dashboard.overview_html);

        const spans = spanSummariesFromDashboard(dashboard);
        const rowsById = {};
        (dashboard.connections || []).forEach(function (row) {
            rowsById[String(row.id)] = row;
        });

        $page.find('.privacy-connection').each(function () {
            const $row = $(this);
            const row = rowsById[String($row.attr('data-connection-id') || '')];
            if (!row) {
                return;
            }

            // Keep a row in view while it is being edited, even if it no longer matches the overview filter.
            if (overviewFilter && !$row.hasClass('d-none')) {
                $row.data('overviewKeep', true);
            }
            const sharedWith = row.reach.shared_with.map(function (audienceItem) {
                return audienceItem.key;
            });
            $row.attr('data-access', row.reach.access);
            $row.data('sharedWith', sharedWith);
            $row.attr('data-shared-with', JSON.stringify(sharedWith));

            $row.data('audiences', row.audiences || {});
            $row.attr('data-audiences', JSON.stringify(row.audiences || {}));
            $row.data('labels', row.labels || {});
            $row.attr('data-labels', JSON.stringify(row.labels || {}));

            const $connectionCard = $row.find('.privacy-connection-col .privacy-span-card');
            if (row.connection_span) {
                setCardState($connectionCard, row.connection_span.visible, row.connection_span.visibility_reasons);
            } else {
                setCardState(
                    $connectionCard,
                    $connectionCard.data('visibility') || {},
                    row.missing_connection_reasons || {}
                );
            }
        });

        $page.find('.privacy-span-card[data-span-id]').each(function () {
            const $card = $(this);
            const item = spans[String($card.attr('data-span-id') || '')];
            if (!item) {
                return;
            }
            setCardState($card, item.visible, item.visibility_reasons);
            syncAccessControls($card, item);
        });

        syncSubtypeToggles();
        syncConnectionTypeToggles();
        apply();

        if (popoverButton && !$popover.hasClass('d-none')) {
            positionAccessPopover(popoverButton);
        }
    }

    function positionAccessPopover(button) {
        const rect = button.getBoundingClientRect();
        const popoverWidth = $popover.outerWidth() || 208;
        const popoverHeight = $popover.outerHeight() || 0;
        let left = rect.right - popoverWidth;
        let top = rect.bottom + 6;

        if (left < 8) {
            left = 8;
        }
        if (left + popoverWidth > window.innerWidth - 8) {
            left = window.innerWidth - popoverWidth - 8;
        }
        if (top + popoverHeight > window.innerHeight - 8) {
            top = Math.max(8, rect.top - popoverHeight - 6);
        }

        $popover.css({
            top: top + 'px',
            left: left + 'px'
        });
    }

    function showAccessPopover(button, kind, content) {
        popoverButton = button;
        popoverKind = kind;
        groupsDirty = false;
        $popover.html(content).removeClass('d-none');
        positionAccessPopover(button);
    }

    function accessPopoverContent(currentLevel) {
        const options = [
            { level: 'private', icon: 'lock', colour: 'text-danger', label: 'Private', hint: 'Only you' },
            { level: 'shared', icon: 'people', colour: 'text-info', label: 'Shared', hint: 'Granted groups' },
            { level: 'public', icon: 'globe', colour: 'text-success', label: 'Public', hint: 'Everyone' }
        ];

        return options.map(function (option) {
            const currentClass = option.level === currentLevel ? ' is-current' : '';
            return '<button type="button" class="privacy-access-popover-option' + currentClass + '" data-access-level="' + option.level + '">'
                + '<i class="bi bi-' + option.icon + ' ' + option.colour + '"></i>'
                + '<span><strong>' + option.label + '</strong><span class="d-block small text-muted">' + option.hint + '</span></span>'
                + '</button>';
        }).join('');
    }

    function groupPopoverContent(groups) {
        if (!groups || groups.length === 0) {
            return '<p class="small text-muted mb-0 px-1">You are not a member of any groups yet.</p>';
        }

        return '<div class="privacy-access-popover-groups">' + groups.map(function (group) {
            const checked = group.has_permission ? ' checked' : '';
            const name = $('<div>').text(group.name).html();
            return '<label class="privacy-access-popover-group">'
                + '<input type="checkbox" class="form-check-input privacy-group-permission" value="' + group.id + '"' + checked + '>'
                + '<span>' + name + '</span>'
                + '</label>';
        }).join('') + '</div>';
    }

    function savePrivacyAccess(button, newLevel) {
        const currentLevel = button.getAttribute('data-current-level');
        if (newLevel === currentLevel) {
            hideAccessPopover();
            return;
        }

        const accessUrl = button.getAttribute('data-access-url');
        fetch(accessUrl, {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken()
            },
            body: JSON.stringify({
                access_level: newLevel
            })
        })
        .then(function (response) {
            return response.json();
        })
        .then(function (data) {
            if (data.success) {
                hideAccessPopover();
                refreshPrivacyDashboard(data.dashboard);
                return;
            }
            alert('Failed to update access level: ' + (data.message || 'Unknown error'));
        })
        .catch(function () {
            alert('Error updating access level');
        });
    }

    function savePrivacyGroups(button) {
        if (!button || groupsSaving) {
            return;
        }

        const selectedGroups = $popover.find('.privacy-group-permission:checked').map(function () {
            return $(this).val();
        }).get();

        groupsSaving = true;
        groupsSaveRequest = fetch(button.getAttribute('data-groups-url'), {
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken()
            },
            body: JSON.stringify({
                groups: selectedGroups
            })
        })
        .then(function (response) {
            return response.json();
        })
        .then(function (data) {
            groupsSaving = false;
            if (data.success) {
                groupsDirty = true;
                refreshPrivacyDashboard(data.dashboard);
                return;
            }
            alert('Failed to update group permissions: ' + (data.message || 'Unknown error'));
        })
        .catch(function () {
            groupsSaving = false;
            alert('Error updating permissions. Please try again.');
        });
    }

    $page.on('click', '.privacy-access-button', function (event) {
        event.preventDefault();
        event.stopPropagation();
        if (popoverButton === this && popoverKind === 'access') {
            hideAccessPopover();
            return;
        }
        hideAccessPopover();
        showAccessPopover(this, 'access', accessPopoverContent(this.getAttribute('data-current-level')));
    });

    $page.on('click', '.privacy-groups-button', function (event) {
        event.preventDefault();
        event.stopPropagation();
        const button = this;
        if (popoverButton === button && popoverKind === 'groups') {
            hideAccessPopover();
            return;
        }
        hideAccessPopover();
        showAccessPopover(button, 'groups', '<p class="small text-muted mb-0 px-1">Loading groups...</p>');

        fetch(button.getAttribute('data-groups-url'), {
            method: 'GET',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken()
            }
        })
        .then(function (response) {
            return response.json();
        })
        .then(function (data) {
            if (popoverButton !== button || popoverKind !== 'groups') {
                return;
            }
            if (data.success) {
                showAccessPopover(button, 'groups', groupPopoverContent(data.groups));
                return;
            }
            showAccessPopover(button, 'groups', '<p class="small text-danger mb-0 px-1">Failed to load groups.</p>');
        })
        .catch(function () {
            if (popoverButton === button && popoverKind === 'groups') {
                showAccessPopover(button, 'groups', '<p class="small text-danger mb-0 px-1">Failed to load groups.</p>');
            }
        });
    });

    $popover.on('click', '.privacy-access-popover-option', function (event) {
        event.preventDefault();
        event.stopPropagation();
        if (!popoverButton) {
            return;
        }
        savePrivacyAccess(popoverButton, String($(this).attr('data-access-level') || ''));
    });

    $popover.on('change', '.privacy-group-permission', function () {
        if (popoverButton) {
            savePrivacyGroups(popoverButton);
        }
    });

    $popover.on('click', function (event) {
        event.stopPropagation();
    });

    $(document).on('click.privacyAccessPopover', function () {
        if (!$popover.hasClass('d-none')) {
            hideAccessPopover();
        }
    });

    $(document).on('keydown.privacyAccessPopover', function (event) {
        if (event.key === 'Escape' && !$popover.hasClass('d-none')) {
            hideAccessPopover();
        }
    });

    $(window).on('resize.privacyAccessPopover scroll.privacyAccessPopover', function () {
        if (popoverButton && !$popover.hasClass('d-none')) {
            positionAccessPopover(popoverButton);
        }
    });

    restoreFiltersFromUrl();
    syncOverview();
    syncSubtypeToggles();
    syncConnectionTypeToggles();
    apply();
});

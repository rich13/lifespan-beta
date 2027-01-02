$(function () {
    const $page = $('.admin-programme-import-page');
    if (!$page.length) {
        return;
    }

    const csrf = $('meta[name="csrf-token"]').attr('content');
    const urls = {
        search: $page.data('search-url'),
        preview: $page.data('preview-url'),
        import: $page.data('import-url'),
    };

    const $query = $('#programmeSearchQuery');
    const $searchButton = $('#programmeSearchButton');
    const $loading = $('#programmeImportLoading');
    const $loadingText = $('#programmeImportLoadingText');
    const $error = $('#programmeImportError');
    const $notice = $('#programmeImportNotice');
    const $resultsCard = $('#programmeSearchResultsCard');
    const $resultsBody = $('#programmeSearchResultsBody');
    const $previewCard = $('#programmePreviewCard');
    const $previewTitle = $('#programmePreviewTitle');
    const $previewSummary = $('#programmePreviewSummary');
    const $previewSourceLink = $('#programmePreviewSourceLink');
    const $parentChoice = $('#programmeParentChoice');
    const $parentSubtype = $('#programmeParentSubtype');
    const $parentSubtypeWrap = $('#programmeParentSubtypeWrap');
    const $episodeFilter = $('#programmeEpisodeFilter');
    const $episodesBody = $('#programmePreviewEpisodesBody');
    const $selectAllCheckbox = $('#programmeSelectAllCheckbox');

    let currentPreview = null;

    function escapeHtml(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function post(url, data) {
        return $.ajax({
            url: url,
            method: 'POST',
            data: JSON.stringify(data),
            contentType: 'application/json',
            headers: {
                'X-CSRF-TOKEN': csrf,
                'Accept': 'application/json',
            },
        });
    }

    function showLoading(text) {
        $loadingText.text(text);
        $loading.removeClass('d-none');
        $searchButton.prop('disabled', true);
    }

    function hideLoading() {
        $loading.addClass('d-none');
        $searchButton.prop('disabled', false);
    }

    function showError(message) {
        $error.text(message).removeClass('d-none');
    }

    function hideMessages() {
        $error.addClass('d-none').text('');
        $notice.addClass('d-none').text('');
    }

    function yearsLabel(show) {
        const start = show.premiered ? String(show.premiered).slice(0, 4) : '';
        const end = show.ended ? String(show.ended).slice(0, 4) : '';
        if (start && end && start !== end) {
            return start + '–' + end;
        }
        return start || end || '—';
    }

    function localMatchLabel(show) {
        const matches = show.local_matches || [];
        if (!matches.length) {
            return '<span class="text-muted">None</span>';
        }

        return matches.map(function (match) {
            return '<a href="' + escapeHtml(match.url) + '">' + escapeHtml(match.name) + '</a>'
                + ' <span class="text-muted">(' + escapeHtml(match.subtype || 'thing') + ')</span>';
        }).join('<br>');
    }

    function renderSearchResults(shows) {
        $resultsBody.empty();
        if (!shows.length) {
            $resultsCard.removeClass('d-none');
            $resultsBody.append('<tr><td colspan="5" class="text-muted">No shows found.</td></tr>');
            return;
        }

        shows.forEach(function (show) {
            const imported = show.imported_episode_count
                ? '<div class="small text-muted">' + escapeHtml(show.imported_episode_count) + ' already imported</div>'
                : '';
            const row = $(
                '<tr>'
                + '<td><strong>' + escapeHtml(show.name) + '</strong>'
                + '<div class="small text-muted">' + escapeHtml(show.type || 'Show') + '</div>'
                + imported + '</td>'
                + '<td>' + escapeHtml(show.network || '—') + '</td>'
                + '<td>' + escapeHtml(yearsLabel(show)) + '</td>'
                + '<td>' + localMatchLabel(show) + '</td>'
                + '<td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary programme-preview-button">Preview</button></td>'
                + '</tr>'
            );
            row.find('.programme-preview-button').on('click', function () {
                previewShow(show.source_id);
            });
            $resultsBody.append(row);
        });

        $resultsCard.removeClass('d-none');
    }

    function parentOptions(preview) {
        const options = [];
        (preview.local_matches || []).forEach(function (match) {
            options.push(
                '<option value="' + escapeHtml(match.id) + '">Existing: '
                + escapeHtml(match.name) + ' (' + escapeHtml(match.subtype || 'thing') + ')</option>'
            );
        });
        options.push('<option value="">Create a new span</option>');
        return options.join('');
    }

    function updateParentSubtypeVisibility() {
        if ($parentChoice.val()) {
            $parentSubtypeWrap.addClass('d-none');
        } else {
            $parentSubtypeWrap.removeClass('d-none');
        }
    }

    function visibleEpisodeRows() {
        return $episodesBody.find('tr').filter(function () {
            return !$(this).hasClass('d-none');
        });
    }

    function renderEpisodes(episodes) {
        $episodesBody.empty();
        episodes.forEach(function (episode) {
            const season = episode.season != null && episode.number != null
                ? 'S' + episode.season + 'E' + episode.number
                : '';
            const status = episode.already_imported
                ? '<a href="' + escapeHtml(episode.existing_span_url) + '">Already imported</a>'
                : '<span class="text-muted">Not imported</span>';
            const filterText = [episode.name, episode.span_name, episode.airdate, season].join(' ').toLowerCase();
            const row = $(
                '<tr data-filter="' + escapeHtml(filterText) + '">'
                + '<td><input type="checkbox" class="form-check-input programme-episode-checkbox" value="'
                + escapeHtml(episode.source_id) + '"'
                + (episode.already_imported ? '' : ' checked')
                + '></td>'
                + '<td><div>' + escapeHtml(episode.name) + '</div>'
                + '<div class="small text-muted">' + escapeHtml(season) + '</div></td>'
                + '<td>' + escapeHtml(episode.airdate || '—') + '</td>'
                + '<td>' + status + '</td>'
                + '</tr>'
            );
            $episodesBody.append(row);
        });
        $selectAllCheckbox.prop('checked', true);
    }

    function applyEpisodeFilter() {
        const needle = String($episodeFilter.val() || '').toLowerCase().trim();
        $episodesBody.find('tr').each(function () {
            const haystack = String($(this).data('filter') || '');
            $(this).toggleClass('d-none', needle !== '' && haystack.indexOf(needle) === -1);
        });
    }

    function selectedEpisodeIds() {
        return visibleEpisodeRows().find('.programme-episode-checkbox:checked').map(function () {
            return String($(this).val());
        }).get();
    }

    function setVisibleChecked(checked) {
        visibleEpisodeRows().find('.programme-episode-checkbox').prop('checked', checked);
        $selectAllCheckbox.prop('checked', checked);
    }

    function renderPreview(preview) {
        currentPreview = preview;
        const show = preview.show || {};
        $previewTitle.text(show.name || 'Preview');
        $previewSummary.text(
            [show.network, yearsLabel(show), preview.episode_count + ' episodes', preview.imported_episode_count + ' already imported']
                .filter(Boolean)
                .join(' · ')
        );
        $previewSourceLink.attr('href', show.url || 'https://www.tvmaze.com');
        $parentChoice.html(parentOptions(preview));
        if (preview.default_parent_span_id) {
            $parentChoice.val(preview.default_parent_span_id);
        }
        $parentSubtype.val(preview.default_parent_subtype || 'programme');
        updateParentSubtypeVisibility();
        $episodeFilter.val('');
        renderEpisodes(preview.episodes || []);
        $previewCard.removeClass('d-none');
    }

    function previewShow(sourceId, keepNotice) {
        if (!keepNotice) {
            hideMessages();
        } else {
            $error.addClass('d-none').text('');
        }
        showLoading('Loading episodes...');
        post(urls.preview, { source: 'tvmaze', source_id: String(sourceId) })
            .done(function (response) {
                renderPreview(response.preview || {});
            })
            .fail(function (xhr) {
                showError(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Could not load that show.');
            })
            .always(hideLoading);
    }

    function importEpisodes(importAll) {
        if (!currentPreview || !currentPreview.show) {
            return;
        }

        const episodeIds = importAll ? [] : selectedEpisodeIds();
        if (!importAll && !episodeIds.length) {
            showError('Select at least one episode to import.');
            return;
        }

        hideMessages();
        showLoading(importAll ? 'Importing all episodes...' : 'Importing selected episodes...');

        post(urls.import, {
            source: 'tvmaze',
            source_id: String(currentPreview.show.source_id),
            import_all: importAll,
            episode_ids: episodeIds,
            parent_span_id: $parentChoice.val() || null,
            parent_subtype: $parentSubtype.val() || 'programme',
        }).done(function (response) {
            const result = response.result || {};
            const parent = result.parent || {};
            $notice.html(
                'Imported onto <a href="' + escapeHtml(parent.url) + '">' + escapeHtml(parent.name) + '</a>. '
                + 'Created ' + escapeHtml(result.created || 0)
                + ', skipped ' + escapeHtml(result.skipped || 0) + '.'
            ).removeClass('d-none');
            previewShow(currentPreview.show.source_id, true);
        }).fail(function (xhr) {
            showError(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Import failed.');
            hideLoading();
        });
    }

    function searchShows() {
        const query = String($query.val() || '').trim();
        if (!query) {
            showError('Enter a programme or series name.');
            return;
        }

        hideMessages();
        $previewCard.addClass('d-none');
        showLoading('Searching TVmaze...');
        post(urls.search, { source: 'tvmaze', query: query })
            .done(function (response) {
                renderSearchResults(response.shows || []);
            })
            .fail(function (xhr) {
                showError(xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Search failed.');
            })
            .always(hideLoading);
    }

    $searchButton.on('click', searchShows);
    $query.on('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            searchShows();
        }
    });
    $parentChoice.on('change', updateParentSubtypeVisibility);
    $episodeFilter.on('input', applyEpisodeFilter);
    $selectAllCheckbox.on('change', function () {
        setVisibleChecked($(this).is(':checked'));
    });
    $('#programmeSelectAllButton').on('click', function () {
        setVisibleChecked(true);
    });
    $('#programmeSelectNoneButton').on('click', function () {
        setVisibleChecked(false);
    });
    $('#programmeImportSelectedButton').on('click', function () {
        importEpisodes(false);
    });
    $('#programmeImportAllButton').on('click', function () {
        importEpisodes(true);
    });
});

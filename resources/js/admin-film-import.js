$(function () {
    const $page = $('.admin-film-import-page');
    if (!$page.length) {
        return;
    }

    const csrf = $('meta[name="csrf-token"]').attr('content');
    const urls = {
        search: $page.data('search-url'),
        details: $page.data('details-url'),
        import: $page.data('import-url'),
        importBackground: $page.data('import-background-url'),
        status: $page.data('status-url'),
    };

    const $filmSearch = $('#filmSearch');
    const $searchButton = $('#searchButton');
    const $searchResults = $('#searchResults');
    const $searchResultsBody = $('#searchResultsBody');
    const $loadingIndicator = $('#loadingIndicator');
    const $errorMessage = $('#errorMessage');
    const $notice = $('#filmImportNotice');
    const $filmPreviewRow = $('#filmPreviewRow');
    const $filmPreviewContent = $('#filmPreviewContent');
    const $paginationControls = $('#paginationControls');
    const $prevPageButton = $('#prevPageButton');
    const $nextPageButton = $('#nextPageButton');
    const $currentPage = $('#currentPage');
    const $importSelectedButton = $('#importSelectedFilmsButton');
    const $selectAllCheckbox = $('#selectAllFilmsCheckbox');
    const $backgroundCard = $('#filmBackgroundImportsCard');
    const $backgroundList = $('#filmBackgroundImportList');
    const $backgroundCount = $('#filmBackgroundImportCount');

    let currentPersonSearch = {
        personId: null,
        role: null,
        personName: null,
        page: 1,
        perPage: 50,
        hasMore: false,
    };
    let statusTimer = null;
    let latestImports = {};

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

    function showLoading() {
        $loadingIndicator.removeClass('d-none');
        $searchButton.prop('disabled', true);
    }

    function hideLoading() {
        $loadingIndicator.addClass('d-none');
        $searchButton.prop('disabled', false);
    }

    function showError(message) {
        $errorMessage.text(message).removeClass('d-none');
    }

    function hideError() {
        $errorMessage.addClass('d-none');
    }

    function showNotice(type, message) {
        $notice.removeClass('d-none alert-success alert-danger alert-info alert-warning')
            .addClass('alert-' + type)
            .text(message);
    }

    function hideResults() {
        $searchResults.addClass('d-none');
    }

    function hidePreview() {
        $filmPreviewRow.addClass('d-none');
    }

    function selectedFilmRows() {
        return $searchResultsBody.find('.film-select-checkbox:checked');
    }

    function updateImportSelectedState() {
        const selectedCount = selectedFilmRows().length;
        $importSelectedButton.prop('disabled', selectedCount === 0);
        const total = $searchResultsBody.find('.film-select-checkbox').length;
        $selectAllCheckbox.prop('checked', total > 0 && selectedCount === total);
    }

    function importStatusBadge(filmId, exists) {
        const current = latestImports[filmId];
        if (current && current.status === 'running') {
            const label = current.phase === 'queued' ? 'Queued' : 'Importing';
            return '<span class="badge bg-primary film-import-status" data-film-id="' + escapeHtml(filmId) + '">' + label + '</span>';
        }
        if (current && current.status === 'failed') {
            return '<span class="badge bg-danger film-import-status" data-film-id="' + escapeHtml(filmId) + '">Failed</span>';
        }
        if ((current && current.status === 'completed') || exists) {
            return '<span class="badge bg-success film-import-status" data-film-id="' + escapeHtml(filmId) + '">Imported</span>';
        }
        return '<span class="badge bg-secondary film-import-status" data-film-id="' + escapeHtml(filmId) + '">Not imported</span>';
    }

    function actionButtons(film) {
        const filmId = film.entity_id || film.id;
        const current = latestImports[filmId];
        const running = current && current.status === 'running';
        const imported = film.exists || (current && current.status === 'completed');
        const importLabel = imported ? 'Update' : 'Import';
        const importDisabled = running ? ' disabled' : '';

        return '' +
            '<div class="btn-group btn-group-sm">' +
                '<button type="button" class="btn btn-success film-import-button" data-film-id="' + escapeHtml(filmId) + '" data-film-title="' + escapeHtml(film.title || '') + '"' + importDisabled + '>' +
                    importLabel +
                '</button>' +
                '<button type="button" class="btn btn-outline-primary film-details-button" data-film-id="' + escapeHtml(filmId) + '">' +
                    'View Details' +
                '</button>' +
            '</div>';
    }

    function displaySearchResults(films, paginationInfo) {
        $searchResultsBody.empty();

        const filmsMap = new Map();
        films.forEach(function (film) {
            const entityId = film.entity_id || film.id;
            if (entityId && !filmsMap.has(entityId)) {
                filmsMap.set(entityId, film);
            }
        });

        Array.from(filmsMap.values()).forEach(function (film) {
            const filmId = film.entity_id || film.id;
            const releaseDate = film.release_date || 'Unknown';
            const description = film.description
                ? (film.description.length > 150 ? film.description.substring(0, 150) + '...' : film.description)
                : 'No description available';

            const $row = $('<tr>')
                .attr('data-film-id', filmId)
                .attr('data-exists', film.exists ? '1' : '0');
            $row.append(
                $('<td>').append(
                    $('<input type="checkbox" class="form-check-input film-select-checkbox">')
                        .attr('data-film-id', filmId)
                        .attr('data-film-title', film.title || '')
                        .attr('aria-label', 'Select ' + (film.title || 'film'))
                )
            );
            $row.append(
                $('<td>').append(
                    $('<div>').addClass('text-center').append(
                        $('<i>').addClass('bi bi-film film-result-icon')
                    )
                )
            );
            $row.append($('<td>').append($('<strong>').text(film.title)));
            $row.append($('<td>').text(releaseDate));
            $row.append($('<td>').append($('<small>').text(description)));
            $row.append($('<td>').html(importStatusBadge(filmId, !!film.exists)));
            $row.append($('<td>').addClass('text-center').html(actionButtons(film)));
            $searchResultsBody.append($row);
        });

        $searchResults.removeClass('d-none');
        updateImportSelectedState();

        if (paginationInfo && currentPersonSearch.personId) {
            if (paginationInfo.page !== undefined) {
                currentPersonSearch.page = paginationInfo.page;
            }
            if (paginationInfo.has_more !== undefined) {
                currentPersonSearch.hasMore = paginationInfo.has_more;
            }

            $currentPage.text(currentPersonSearch.page);
            $prevPageButton.prop('disabled', currentPersonSearch.page <= 1);
            $nextPageButton.prop('disabled', !currentPersonSearch.hasMore);
            $paginationControls.removeClass('d-none');
        } else {
            $paginationControls.addClass('d-none');
        }
    }

    function refreshVisibleImportState() {
        $searchResultsBody.find('tr[data-film-id]').each(function () {
            const $row = $(this);
            const filmId = $row.attr('data-film-id');
            const exists = $row.attr('data-exists') === '1' || (latestImports[filmId] && latestImports[filmId].status === 'completed');
            if (exists) {
                $row.attr('data-exists', '1');
            }
            $row.find('td').eq(5).html(importStatusBadge(filmId, exists));
            const title = $row.find('.film-import-button').data('film-title') || $row.find('strong').text();
            $row.find('td').eq(6).html(actionButtons({
                entity_id: filmId,
                title: title,
                exists: exists,
            }));
        });
        updateImportSelectedState();
    }

    function renderBackgroundImports(imports) {
        const visible = (imports || []).filter(function (item) {
            return item.status === 'running' || item.status === 'failed' || item.status === 'completed';
        }).slice(0, 20);

        $backgroundList.empty();
        if (!visible.length) {
            $backgroundCard.addClass('d-none');
            $backgroundCount.text('0');
            return;
        }

        visible.forEach(function (item) {
            let badgeClass = 'bg-secondary';
            let label = item.status;
            if (item.status === 'running') {
                badgeClass = 'bg-primary';
                label = item.phase === 'queued' ? 'Queued' : 'Importing';
            } else if (item.status === 'completed') {
                badgeClass = 'bg-success';
                label = 'Imported';
            } else if (item.status === 'failed') {
                badgeClass = 'bg-danger';
                label = 'Failed';
            }

            const $item = $('<div class="list-group-item d-flex justify-content-between align-items-center">');
            const $text = $('<div>');
            $text.append($('<div>').text(item.title || item.film_id));
            if (item.message) {
                $text.append($('<small class="text-muted">').text(item.message));
            }
            $item.append($text);
            const $right = $('<div class="d-flex align-items-center gap-2">');
            $right.append($('<span>').addClass('badge ' + badgeClass).text(label));
            if (item.span_id) {
                $right.append(
                    $('<a class="badge bg-info text-decoration-none">')
                        .attr('href', '/spans/' + item.span_id)
                        .attr('target', '_blank')
                        .text('View')
                );
            }
            $item.append($right);
            $backgroundList.append($item);
        });

        const runningCount = visible.filter(function (item) {
            return item.status === 'running';
        }).length;
        $backgroundCount.text(String(runningCount || visible.length));
        $backgroundCard.removeClass('d-none');
    }

    function renderImportedFilms(films) {
        const $list = $('#importedFilmList');
        $list.empty();
        $('#importedFilmCount').text(String((films || []).length));

        if (!films || !films.length) {
            $list.append(
                '<div class="p-3 text-center text-muted" id="importedFilmEmpty">' +
                    '<i class="bi bi-film fs-1 mb-2"></i>' +
                    '<p class="small mb-0">No films imported yet</p>' +
                '</div>'
            );
            return;
        }

        films.forEach(function (film) {
            if (film.wikidata_id) {
                const $link = $('<a href="#" class="list-group-item list-group-item-action film-item">')
                    .attr('data-film-id', film.wikidata_id)
                    .attr('data-film-name', film.name);
                $link.append($('<div class="d-flex w-100 justify-content-between">').append($('<h6 class="mb-1">').text(film.name)));
                if (film.start_year) {
                    $link.append($('<small class="text-muted">').text(film.start_year));
                }
                $list.append($link);
            } else {
                const $item = $('<div class="list-group-item">');
                $item.append($('<div class="d-flex w-100 justify-content-between">').append($('<h6 class="mb-1">').text(film.name)));
                if (film.start_year) {
                    $item.append($('<small class="text-muted">').text(film.start_year));
                }
                $item.append('<small class="text-warning d-block mt-1">No Wikidata ID</small>');
                $list.append($item);
            }
        });
    }

    function pollStatus() {
        $.getJSON(urls.status)
            .done(function (response) {
                latestImports = {};
                (response.imports || []).forEach(function (item) {
                    latestImports[item.film_id] = item;
                });
                renderBackgroundImports(response.imports || []);
                if (response.imported_films) {
                    renderImportedFilms(response.imported_films);
                }
                refreshVisibleImportState();

                if (response.is_importing) {
                    statusTimer = window.setTimeout(pollStatus, 2000);
                    return;
                }

                statusTimer = null;
            })
            .fail(function () {
                statusTimer = window.setTimeout(pollStatus, 4000);
            });
    }

    function startStatusPolling() {
        if (statusTimer) {
            window.clearTimeout(statusTimer);
        }
        pollStatus();
    }

    function queueFilmImports(films) {
        if (!films.length) {
            return;
        }

        const filmIds = films.map(function (film) {
            return film.id;
        });
        const titles = {};
        films.forEach(function (film) {
            titles[film.id] = film.title;
            latestImports[film.id] = {
                film_id: film.id,
                title: film.title,
                status: 'running',
                phase: 'queued',
            };
        });
        refreshVisibleImportState();

        post(urls.importBackground, {
            film_ids: filmIds,
            titles: titles,
        })
            .done(function (response) {
                showNotice('info', response.message || 'Film imports started in the background.');
                startStatusPolling();
            })
            .fail(function (xhr) {
                const message = xhr.responseJSON && (xhr.responseJSON.error || xhr.responseJSON.message)
                    ? (xhr.responseJSON.error || xhr.responseJSON.message)
                    : 'Could not start the film import.';
                showError(message);
            });
    }

    function loadFilmDetails(filmId) {
        showLoading();
        hidePreview();
        hideResults();

        post(urls.details, { film_id: filmId })
            .done(function (data) {
                if (data.success && data.film) {
                    displayFilmPreview(data.film);
                } else {
                    showError(data.error || 'Failed to load film details.');
                }
            })
            .fail(function () {
                showError('Failed to load film details. Please try again.');
            })
            .always(function () {
                hideLoading();
            });
    }

    function displayFilmPreview(film) {
        let html = '<div class="film-details-grid">';

        html += '<div>';
        html += '<div class="text-center mb-3">';
        html += '<i class="bi bi-film film-preview-icon"></i>';
        html += '</div>';
        if (film.wikipedia_url) {
            html += '<a href="' + escapeHtml(film.wikipedia_url) + '" target="_blank" class="btn btn-sm btn-outline-primary w-100 mb-2">View on Wikipedia</a>';
        }
        if (film.exists) {
            html += '<button class="btn btn-primary w-100" id="importFilmButton" data-film-id="' + escapeHtml(film.wikidata_id || film.id) + '">';
            html += '<i class="bi bi-arrow-clockwise me-2"></i>Update Film & Import People';
            html += '</button>';
        } else {
            html += '<button class="btn btn-success w-100" id="importFilmButton" data-film-id="' + escapeHtml(film.wikidata_id || film.id) + '">';
            html += '<i class="bi bi-box-arrow-in-down me-2"></i>Import Film';
            html += '</button>';
        }
        html += '</div>';

        html += '<div>';
        html += '<h4>' + escapeHtml(film.title) + '</h4>';

        html += '<p class="film-status-badge">';
        if (film.exists) {
            html += '<span class="badge bg-success me-2">Film Already Imported</span>';
            if (film.span_id) {
                html += '<a href="/spans/' + escapeHtml(film.span_id) + '" target="_blank" class="badge bg-info text-decoration-none">View Span</a>';
            }
        } else {
            html += '<span class="badge bg-warning">Film Needs Import</span>';
        }
        html += '</p>';

        if (film.description) {
            html += '<p class="text-muted">' + escapeHtml(film.description) + '</p>';
        }

        if (film.release_date) {
            const releaseYear = new Date(film.release_date).getFullYear();
            html += '<p><strong>Release Date:</strong> ' + escapeHtml(film.release_date) + ' (' + releaseYear + ')</p>';
        }

        if (film.runtime) {
            html += '<p><strong>Runtime:</strong> ' + escapeHtml(film.runtime) + ' minutes</p>';
        }

        if (film.genres && film.genres.length > 0) {
            html += '<p><strong>Genres:</strong> ';
            const validGenres = film.genres.filter(function (g) {
                return g && g.trim() !== '';
            });
            html += validGenres.map(function (g) {
                return '<span class="badge bg-secondary me-1">' + escapeHtml(g.trim()) + '</span>';
            }).join(' ');
            html += '</p>';
        }

        if (film.director) {
            html += '<div class="mb-3">';
            html += '<strong>Director:</strong><br>';
            html += '<div class="d-flex align-items-center mt-2">';
            html += '<div class="director-profile director-profile-placeholder bg-light d-flex align-items-center justify-content-center me-2"><i class="bi bi-person director-profile-icon"></i></div>';
            html += '<div>';
            if (film.director.exists && film.director.span_id) {
                html += '<a href="/spans/' + escapeHtml(film.director.span_id) + '" target="_blank" class="' + window.lifespanSpanLinkClass(film.director.state, 'text-decoration-none') + '"><strong>' + escapeHtml(film.director.name) + '</strong></a>';
            } else {
                html += '<strong>' + escapeHtml(film.director.name) + '</strong>';
            }
            html += ' <button class="btn btn-sm btn-outline-secondary ms-2 search-person-films" data-person-id="' + escapeHtml(film.director.id) + '" data-role="director" data-person-name="' + escapeHtml(film.director.name) + '" title="Search for other films directed by ' + escapeHtml(film.director.name) + '">';
            html += '<i class="bi bi-search"></i>';
            html += '</button>';
            html += ' <span class="badge ms-2 director-span-badge" data-director-id="' + escapeHtml(film.director.id || '') + '">';
            html += film.director.exists
                ? '<span class="badge bg-success">Span Exists</span>'
                : '<span class="badge bg-warning">Will Create Span</span>';
            html += '</span>';
            html += ' <span class="badge ms-2 director-connection-badge" data-director-id="' + escapeHtml(film.director.id || '') + '">';
            if (film.director.connection_exists) {
                html += '<span class="badge bg-success">Connection Exists</span>';
            } else if (film.director.exists && film.exists) {
                html += '<span class="badge bg-warning">Needs Connection</span>';
            } else {
                html += '<span class="badge bg-secondary">Will Create Connection</span>';
            }
            html += '</span>';
            if (film.director.birth_date || film.director.death_date) {
                html += '<div class="small mt-1">';
                if (film.director.birth_date) {
                    html += '<span class="text-muted">Born: ' + escapeHtml(film.director.birth_date) + '</span>';
                }
                if (film.director.death_date) {
                    if (film.director.birth_date) {
                        html += ' <span class="text-muted">|</span> ';
                    }
                    html += '<span class="text-muted">Died: ' + escapeHtml(film.director.death_date) + '</span>';
                }
                html += '</div>';
            }
            if (film.director.description) {
                html += '<div class="small text-muted mt-1">' + escapeHtml(film.director.description) + '</div>';
            }
            html += '</div>';
            html += '</div>';
            html += '</div>';
        }

        if (film.actors && film.actors.length > 0) {
            html += '<div class="mb-3">';
            html += '<strong>Main Actors:</strong><br>';
            html += '<div class="d-flex flex-wrap gap-3 mt-2">';
            film.actors.forEach(function (actor) {
                const actorName = actor && actor.name ? actor.name : 'Unknown';
                let characterName = null;
                if (actor && actor.character) {
                    if (typeof actor.character === 'string') {
                        characterName = actor.character;
                    } else if (actor.character && typeof actor.character === 'object' && actor.character.text) {
                        characterName = actor.character.text;
                    }
                }

                html += '<div class="text-center actor-card">';
                html += '<div class="actor-profile actor-profile-placeholder bg-light d-flex align-items-center justify-content-center mb-1 mx-auto"><i class="bi bi-person"></i></div>';
                if (actor.exists && actor.span_id) {
                    html += '<div class="small"><a href="/spans/' + escapeHtml(actor.span_id) + '" target="_blank" class="' + window.lifespanSpanLinkClass(actor.state, 'text-decoration-none') + '"><strong>' + escapeHtml(actorName) + '</strong></a></div>';
                } else {
                    html += '<div class="small"><strong>' + escapeHtml(actorName) + '</strong></div>';
                }
                if (characterName) {
                    html += '<div class="small text-primary fst-italic mt-1 actor-character-name">as ' + escapeHtml(characterName) + '</div>';
                }
                html += '<div class="small mt-1">';
                html += '<button class="btn btn-sm btn-outline-secondary search-person-films search-person-films-compact" data-person-id="' + escapeHtml(actor.id || '') + '" data-role="actor" data-person-name="' + escapeHtml(actorName) + '" title="Search for other films featuring ' + escapeHtml(actorName) + '">';
                html += '<i class="bi bi-search"></i> Films';
                html += '</button>';
                html += '</div>';
                if (actor.birth_date || actor.death_date) {
                    html += '<div class="small text-muted mt-1">';
                    if (actor.birth_date) {
                        html += 'Born: ' + escapeHtml(actor.birth_date);
                    }
                    if (actor.death_date) {
                        if (actor.birth_date) {
                            html += '<br>';
                        }
                        html += 'Died: ' + escapeHtml(actor.death_date);
                    }
                    html += '</div>';
                }
                html += '<div class="small mt-1">';
                html += '<span class="badge actor-span-badge me-1" data-actor-id="' + escapeHtml(actor.id || '') + '">';
                html += actor.exists
                    ? '<span class="badge bg-success">Span Exists</span>'
                    : '<span class="badge bg-warning">Will Create Span</span>';
                html += '</span>';
                html += '<span class="badge actor-connection-badge" data-actor-id="' + escapeHtml(actor.id || '') + '">';
                if (actor.connection_exists) {
                    html += '<span class="badge bg-success">Connection Exists</span>';
                } else if (actor.exists && film.exists) {
                    html += '<span class="badge bg-warning">Needs Connection</span>';
                } else {
                    html += '<span class="badge bg-secondary">Will Create Connection</span>';
                }
                html += '</span>';
                html += '</div>';
                html += '</div>';
            });
            html += '</div>';
            html += '</div>';
        }

        html += '</div>';
        html += '</div>';

        $filmPreviewContent.html(html);
        $filmPreviewRow.removeClass('d-none');

        $('html, body').animate({
            scrollTop: $filmPreviewRow.offset().top - 20,
        }, 500);
    }

    function searchForPersonFilms(personId, role, personName, page) {
        page = page || 1;
        if (!personId) {
            $filmSearch.val(personName);
            hidePreview();
            hideResults();
            $searchButton.trigger('click');
            return;
        }

        const perPage = role === 'actor' ? 100 : 50;
        currentPersonSearch = {
            personId: personId,
            role: role,
            personName: personName,
            page: page,
            perPage: perPage,
            hasMore: false,
        };

        showLoading();
        hideError();
        hideResults();
        hidePreview();

        post(urls.search, {
            person_id: personId,
            role: role,
            page: page,
            per_page: perPage,
        })
            .done(function (data) {
                if (data.success && data.films && data.films.length > 0) {
                    $filmSearch.val(personName + ' (' + role + ')');
                    displaySearchResults(data.films, {
                        page: data.page || page,
                        has_more: data.has_more !== undefined ? data.has_more : false,
                    });
                } else {
                    showError(data.error || ('No films found ' + (role === 'director' ? 'directed by ' : 'featuring ') + personName + '.'));
                }
            })
            .fail(function () {
                showError('Failed to search for films. Please try again.');
            })
            .always(function () {
                hideLoading();
            });
    }

    function importFilm(filmId) {
        const $importButton = $('#importFilmButton');
        const originalText = $importButton.html();

        $importButton.prop('disabled', true);
        $importButton.html('<span class="spinner-border spinner-border-sm me-2"></span>Importing...');

        post(urls.import, { film_id: filmId })
            .done(function (data) {
                if (data.success) {
                    if (data.action === 'created' || data.action === 'updated') {
                        updateFilmBadge(true, data.span_id);
                    }

                    if (data.director) {
                        updateDirectorSpanBadge(data.director.wikidata_id, true, data.director.span_id);
                        if (data.director.connection_id) {
                            updateDirectorConnectionBadge(data.director.wikidata_id, true);
                        }
                    }

                    if (data.actors && data.actors.length > 0) {
                        data.actors.forEach(function (actor) {
                            updateActorSpanBadge(actor.wikidata_id, true, actor.span_id);
                        });
                    }

                    if (data.actor_connections && data.actor_connections.length > 0) {
                        data.actor_connections.forEach(function (conn) {
                            updateActorConnectionBadge(conn.wikidata_id, true);
                        });
                    }

                    let message = data.message;
                    if (data.action === 'created' || data.action === 'updated') {
                        message += ' (Span ID: ' + data.span_id + ')';
                    }

                    $filmPreviewContent.prepend(
                        '<div class="alert alert-success alert-dismissible fade show" role="alert">' +
                            '<strong>Success!</strong> ' + escapeHtml(message) +
                            '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>' +
                        '</div>'
                    );

                    if (data.action === 'skipped') {
                        $importButton.removeClass('btn-success').addClass('btn-secondary');
                        $importButton.html('<i class="bi bi-check-circle me-2"></i>Already Imported');
                    } else {
                        $importButton.html('<i class="bi bi-check-circle me-2"></i>Imported');
                        window.setTimeout(function () {
                            $importButton.prop('disabled', false);
                            $importButton.html(originalText);
                        }, 2000);
                    }
                    startStatusPolling();
                } else {
                    showError(data.error || 'Failed to import film.');
                    $importButton.prop('disabled', false);
                    $importButton.html(originalText);
                }
            })
            .fail(function () {
                showError('Failed to import film. Please try again.');
                $importButton.prop('disabled', false);
                $importButton.html(originalText);
            });
    }

    function updateFilmBadge(exists, spanId) {
        const $filmStatus = $('.film-status-badge');
        if (exists) {
            let html = '<span class="badge bg-success me-2">Film Already Imported</span>';
            if (spanId) {
                html += '<a href="/spans/' + escapeHtml(spanId) + '" target="_blank" class="badge bg-info text-decoration-none">View Span</a>';
            }
            $filmStatus.html(html);
        }
    }

    function updateDirectorSpanBadge(wikidataId, exists, spanId) {
        const $badge = $('.director-span-badge[data-director-id="' + wikidataId + '"]');
        if ($badge.length && exists) {
            let html = '<span class="badge bg-success">Span Exists</span>';
            if (spanId) {
                html += ' <a href="/spans/' + escapeHtml(spanId) + '" target="_blank" class="badge bg-info text-decoration-none">View</a>';
            }
            $badge.html(html);
        }
    }

    function updateDirectorConnectionBadge(wikidataId, exists) {
        const $badge = $('.director-connection-badge[data-director-id="' + wikidataId + '"]');
        if ($badge.length && exists) {
            $badge.html('<span class="badge bg-success">Connection Exists</span>');
        }
    }

    function updateActorSpanBadge(wikidataId, exists, spanId) {
        const $badge = $('.actor-span-badge[data-actor-id="' + wikidataId + '"]');
        if ($badge.length && exists) {
            let html = '<span class="badge bg-success">Span Exists</span>';
            if (spanId) {
                html += ' <a href="/spans/' + escapeHtml(spanId) + '" target="_blank" class="badge bg-info text-decoration-none ms-1">View</a>';
            }
            $badge.html(html);
        }
    }

    function updateActorConnectionBadge(wikidataId, exists) {
        const $badge = $('.actor-connection-badge[data-actor-id="' + wikidataId + '"]');
        if ($badge.length && exists) {
            $badge.html('<span class="badge bg-success">Connection Exists</span>');
        }
    }

    $page.on('click', '.film-item', function (e) {
        e.preventDefault();
        const filmId = $(this).data('film-id');

        if (filmId) {
            $('.film-item').removeClass('active');
            $(this).addClass('active');
            loadFilmDetails(filmId);
        } else {
            showError('This film does not have a Wikidata ID. Please search for it to import.');
        }
    });

    $filmSearch.on('keypress', function (e) {
        if (e.which === 13) {
            e.preventDefault();
            $searchButton.trigger('click');
        }
    });

    $searchButton.on('click', function () {
        const query = $filmSearch.val().trim();

        if (!query) {
            showError('Please enter a film title to search');
            return;
        }

        showLoading();
        hideError();
        hideResults();
        hidePreview();

        post(urls.search, { query: query })
            .done(function (data) {
                if (data.success && data.films && data.films.length > 0) {
                    currentPersonSearch = {
                        personId: null,
                        role: null,
                        personName: null,
                        page: 1,
                        perPage: 50,
                        hasMore: false,
                    };
                    displaySearchResults(data.films);
                } else {
                    showError(data.error || 'No films found. Please try a different search term.');
                }
            })
            .fail(function () {
                showError('Failed to search for films. Please try again.');
            })
            .always(function () {
                hideLoading();
            });
    });

    $page.on('click', '.film-details-button', function () {
        loadFilmDetails($(this).data('film-id'));
    });

    $page.on('click', '.film-import-button', function () {
        queueFilmImports([{
            id: String($(this).data('film-id')),
            title: String($(this).data('film-title') || ''),
        }]);
    });

    $page.on('change', '.film-select-checkbox, #selectAllFilmsCheckbox', function () {
        if (this.id === 'selectAllFilmsCheckbox') {
            $searchResultsBody.find('.film-select-checkbox').prop('checked', $(this).is(':checked'));
        }
        updateImportSelectedState();
    });

    $('#selectAllFilmsButton').on('click', function () {
        $searchResultsBody.find('.film-select-checkbox').prop('checked', true);
        $selectAllCheckbox.prop('checked', true);
        updateImportSelectedState();
    });

    $importSelectedButton.on('click', function () {
        const films = [];
        selectedFilmRows().each(function () {
            films.push({
                id: String($(this).data('film-id')),
                title: String($(this).data('film-title') || ''),
            });
        });
        queueFilmImports(films);
    });

    $page.on('click', '#importFilmButton', function () {
        importFilm($(this).data('film-id'));
    });

    $page.on('click', '.search-person-films', function () {
        searchForPersonFilms($(this).data('person-id'), $(this).data('role'), $(this).data('person-name'));
    });

    $prevPageButton.on('click', function () {
        if (currentPersonSearch.personId && currentPersonSearch.page > 1) {
            searchForPersonFilms(
                currentPersonSearch.personId,
                currentPersonSearch.role,
                currentPersonSearch.personName,
                currentPersonSearch.page - 1
            );
        }
    });

    $nextPageButton.on('click', function () {
        if (currentPersonSearch.personId && currentPersonSearch.hasMore) {
            searchForPersonFilms(
                currentPersonSearch.personId,
                currentPersonSearch.role,
                currentPersonSearch.personName,
                currentPersonSearch.page + 1
            );
        }
    });

    startStatusPolling();
});

$(function () {
    const $page = $('#flickr-import-page');
    if (!$page.length) {
        return;
    }

    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    const previewPhotosUrl = $page.data('preview-photos-url');
    const previewPhotosetUrl = $page.data('preview-photoset-url');
    const importedPhotosUrl = $page.data('imported-photos-url');
    const photosetsUrl = $page.data('photosets-url');
    const importPhotosUrl = $page.data('import-photos-url');
    const importPhotosetUrl = $page.data('import-photoset-url');
    const testConnectionUrl = $page.data('test-connection-url');
    const hasCredentials = String($page.data('has-credentials')) === '1';

    let photosPage = 1;
    let photosPages = 1;
    let albumPhotosPage = 1;
    let albumPhotosPages = 1;
    let albumsLoaded = false;
    let previewModal = null;
    const selectedPhotoIds = new Set();
    const selectedAlbumPhotoIds = new Set();
    let currentPhotoPageIds = [];
    let currentAlbumPhotoPageIds = [];
    let importInProgress = false;

    function escapeHtml(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function photoDateLabel(photo) {
        if (photo.date_taken) {
            return String(photo.date_taken).slice(0, 10);
        }
        if (photo.start_year) {
            return photo.start_year + (photo.start_month ? '-' + photo.start_month : '');
        }
        return '';
    }

    function flickrPhotoId(photo) {
        return String(photo.flickr_id || photo.id || '');
    }

    function showStatus($el, message, isError) {
        $el.toggleClass('text-danger', !!isError).toggleClass('text-muted', !isError).text(message || '');
    }

    function updateImportButtons() {
        const photoCount = selectedPhotoIds.size;
        const albumCount = selectedAlbumPhotoIds.size;
        $('#importBtn').prop('disabled', photoCount === 0).html(
            '<i class="bi bi-cloud-download me-1"></i>' + (photoCount ? 'Import selected (' + photoCount + ')' : 'Import selected')
        );
        $('#photosetImportBtn').prop('disabled', albumCount === 0).html(
            '<i class="bi bi-download me-1"></i>' + (albumCount ? 'Import selected (' + albumCount + ')' : 'Import selected')
        );
    }

    function renderPhotoGrid($grid, photos, emptyMessage, options) {
        const selectable = !!(options && options.selectable);
        const selectedIds = (options && options.selectedIds) || new Set();

        if (!photos || photos.length === 0) {
            $grid.html('<p class="text-muted mb-0">' + escapeHtml(emptyMessage) + '</p>');
            return [];
        }

        const pageIds = [];
        const html = photos.map(function (photo) {
            const title = photo.title || photo.name || 'Untitled photo';
            const thumbnail = photo.thumbnail_url || photo.medium_url || '';
            const date = photoDateLabel(photo);
            const imported = !!photo.imported;
            const spanId = photo.span_id || '';
            const previewUrl = photo.medium_url || photo.large_url || thumbnail;
            const flickrUrl = photo.flickr_url || '';
            const photoId = flickrPhotoId(photo);
            const canSelect = selectable && !imported && photoId;
            const selected = canSelect && selectedIds.has(photoId);

            if (canSelect) {
                pageIds.push(photoId);
            }

            return `
                <div class="flickr-import-photo-card${canSelect ? ' flickr-import-photo-card-selectable' : ''}${selected ? ' flickr-import-photo-card-selected' : ''}${imported ? ' flickr-import-photo-card-imported' : ''}"
                     tabindex="0"
                     role="button"
                     data-flickr-id="${escapeHtml(photoId)}"
                     data-title="${escapeHtml(title)}"
                     data-preview-url="${escapeHtml(previewUrl)}"
                     data-date="${escapeHtml(date)}"
                     data-flickr-url="${escapeHtml(flickrUrl)}"
                     data-span-id="${escapeHtml(spanId)}"
                     data-imported="${imported ? '1' : '0'}"
                     data-selectable="${canSelect ? '1' : '0'}">
                    <span class="flickr-import-photo-thumb-wrap">
                        ${thumbnail ? `<img src="${escapeHtml(thumbnail)}" alt="${escapeHtml(title)}" class="flickr-import-photo-thumb" loading="lazy">` : '<span class="flickr-import-photo-missing"><i class="bi bi-image"></i></span>'}
                        ${canSelect ? `<span class="flickr-import-photo-select-mark" aria-hidden="true"><i class="bi ${selected ? 'bi-check-lg' : 'bi-plus-lg'}"></i></span>` : ''}
                        ${imported ? '<span class="badge text-bg-success flickr-import-photo-badge">Imported</span>' : ''}
                        <button type="button" class="flickr-import-photo-preview-btn" aria-label="Preview ${escapeHtml(title)}">
                            <i class="bi bi-eye"></i>
                        </button>
                    </span>
                    <span class="flickr-import-photo-caption">
                        <span class="flickr-import-photo-title">${escapeHtml(title)}</span>
                        ${date ? `<span class="flickr-import-photo-date">${escapeHtml(date)}</span>` : ''}
                    </span>
                </div>
            `;
        }).join('');

        $grid.html(html);
        return pageIds;
    }

    function updatePager($pager, $label, $prev, $next, page, pages) {
        if (!pages || pages <= 1) {
            $pager.addClass('d-none');
            return;
        }

        $pager.removeClass('d-none');
        $label.text('Page ' + page + ' of ' + pages);
        $prev.prop('disabled', page <= 1);
        $next.prop('disabled', page >= pages);
    }

    function photosStatusText(total) {
        const selected = selectedPhotoIds.size;
        return total + ' photos not yet imported' + (selected ? ' · ' + selected + ' selected' : '');
    }

    function albumStatusText(total) {
        const selected = selectedAlbumPhotoIds.size;
        return total + ' photos in this album' + (selected ? ' · ' + selected + ' selected' : '');
    }

    function loadFlickrPhotos(page, resetSelection) {
        if (!hasCredentials) {
            showStatus($('#flickrPhotosStatus'), 'Save a Flickr user ID to browse photos.', true);
            $('#flickrPhotosGrid').empty();
            return;
        }

        if (resetSelection) {
            selectedPhotoIds.clear();
            updateImportButtons();
        }

        photosPage = page || 1;
        showStatus($('#flickrPhotosStatus'), 'Loading photos from Flickr…');
        $('#flickrPhotosGrid').html('<p class="text-muted mb-0">Loading photos…</p>');

        $.ajax({
            url: previewPhotosUrl,
            method: 'GET',
            data: {
                page: photosPage,
                per_page: 48,
                import_private: $('#import_private').is(':checked') ? 1 : 0
            },
            success: function (response) {
                const photos = response.photos || [];
                photosPages = response.pages || 1;
                photosPage = response.page || photosPage;
                currentPhotoPageIds = renderPhotoGrid($('#flickrPhotosGrid'), photos, 'No photos left to import. Already imported photos are in the Imported tab.', {
                    selectable: true,
                    selectedIds: selectedPhotoIds
                });
                showStatus($('#flickrPhotosStatus'), photosStatusText(response.total || photos.length));
                updatePager($('#flickrPhotosPager'), $('#flickrPhotosPageLabel'), $('#flickrPhotosPrevBtn'), $('#flickrPhotosNextBtn'), photosPage, photosPages);
            },
            error: function (xhr) {
                const message = xhr.responseJSON?.message || 'Failed to load Flickr photos';
                showStatus($('#flickrPhotosStatus'), message, true);
                $('#flickrPhotosGrid').html('<p class="text-danger mb-0">' + escapeHtml(message) + '</p>');
                $('#flickrPhotosPager').addClass('d-none');
            }
        });
    }

    function loadImportedPhotos() {
        showStatus($('#importedPhotosStatus'), 'Loading imported photos…');

        $.ajax({
            url: importedPhotosUrl,
            method: 'GET',
            success: function (response) {
                const photos = (response.photos || []).map(function (photo) {
                    return Object.assign({}, photo, {
                        title: photo.name,
                        imported: true,
                        span_id: photo.id
                    });
                });
                renderPhotoGrid($('#importedPhotosContainer'), photos, 'No Flickr photos imported yet');
                showStatus($('#importedPhotosStatus'), photos.length ? photos.length + ' recently imported Flickr photos' : '');
            },
            error: function () {
                showStatus($('#importedPhotosStatus'), 'Failed to load imported photos', true);
                $('#importedPhotosContainer').html('<p class="text-danger mb-0">Failed to load photos</p>');
            }
        });
    }

    function loadAlbums() {
        if (!hasCredentials) {
            $('#photosetsList').html('<p class="text-muted mb-0">Save a Flickr user ID to browse albums.</p>');
            return;
        }

        const $btn = $('#loadPhotosetsBtn');
        const originalText = $btn.html();
        $btn.prop('disabled', true).html('<i class="bi bi-hourglass-split me-1"></i>Loading…');
        $('#photosetsList').html('<p class="text-muted mb-0">Loading albums…</p>');

        $.ajax({
            url: photosetsUrl,
            method: 'GET',
            success: function (response) {
                if (!(response.success && response.photosets)) {
                    $('#photosetsList').html('<p class="text-danger mb-0">' + escapeHtml(response.message || 'Failed to load albums') + '</p>');
                    return;
                }

                if (response.photosets.length === 0) {
                    $('#photosetsList').html('<p class="text-muted mb-0">No albums found.</p>');
                    albumsLoaded = true;
                    return;
                }

                const html = response.photosets.map(function (photoset) {
                    const cover = photoset.cover_url || '';
                    return `
                        <button type="button" class="flickr-import-album-card select-photoset"
                                data-photoset-id="${escapeHtml(photoset.id)}"
                                data-photoset-title="${escapeHtml(photoset.title)}">
                            <span class="flickr-import-album-cover-wrap">
                                ${cover ? `<img src="${escapeHtml(cover)}" alt="${escapeHtml(photoset.title)}" class="flickr-import-album-cover" loading="lazy">` : '<span class="flickr-import-photo-missing"><i class="bi bi-collection"></i></span>'}
                            </span>
                            <span class="flickr-import-album-body">
                                <span class="flickr-import-album-title">${escapeHtml(photoset.title)}</span>
                                <span class="flickr-import-album-meta">${escapeHtml(photoset.photo_count)} photos</span>
                            </span>
                        </button>
                    `;
                }).join('');

                $('#photosetsList').html(html);
                albumsLoaded = true;
            },
            error: function (xhr) {
                const message = xhr.responseJSON?.message || 'Failed to load albums';
                $('#photosetsList').html('<p class="text-danger mb-0">' + escapeHtml(message) + '</p>');
            },
            complete: function () {
                $btn.prop('disabled', false).html(originalText);
            }
        });
    }

    function loadAlbumPhotos(page, resetSelection) {
        const photosetId = $('#selectedPhotosetId').val();
        if (!photosetId) {
            return;
        }

        if (resetSelection) {
            selectedAlbumPhotoIds.clear();
            updateImportButtons();
        }

        albumPhotosPage = page || 1;
        showStatus($('#flickrAlbumPhotosStatus'), 'Loading album photos…');
        $('#flickrAlbumPhotosGrid').html('<p class="text-muted mb-0">Loading photos…</p>');

        $.ajax({
            url: previewPhotosetUrl,
            method: 'GET',
            data: {
                photoset_id: photosetId,
                page: albumPhotosPage,
                per_page: 100,
                import_private: $('#photoset_import_private').is(':checked') ? 1 : 0
            },
            success: function (response) {
                const photos = response.photos || [];
                albumPhotosPages = response.pages || 1;
                albumPhotosPage = response.page || albumPhotosPage;
                if (response.title) {
                    $('#flickrAlbumTitle').text(response.title);
                }
                currentAlbumPhotoPageIds = renderPhotoGrid($('#flickrAlbumPhotosGrid'), photos, 'No photos found in this album.', {
                    selectable: true,
                    selectedIds: selectedAlbumPhotoIds
                });
                showStatus($('#flickrAlbumPhotosStatus'), albumStatusText(response.total || photos.length));
                updatePager($('#flickrAlbumPhotosPager'), $('#flickrAlbumPhotosPageLabel'), $('#flickrAlbumPhotosPrevBtn'), $('#flickrAlbumPhotosNextBtn'), albumPhotosPage, albumPhotosPages);
            },
            error: function (xhr) {
                const message = xhr.responseJSON?.message || 'Failed to load album photos';
                showStatus($('#flickrAlbumPhotosStatus'), message, true);
                $('#flickrAlbumPhotosGrid').html('<p class="text-danger mb-0">' + escapeHtml(message) + '</p>');
                $('#flickrAlbumPhotosPager').addClass('d-none');
            }
        });
    }

    function showAlbumList() {
        $('#flickrAlbumDetailView').addClass('d-none');
        $('#flickrAlbumsListView').removeClass('d-none');
    }

    function openPreview($card) {
        const title = $card.attr('data-title') || 'Photo preview';
        const previewUrl = $card.attr('data-preview-url') || '';
        const date = $card.attr('data-date') || '';
        const flickrUrl = $card.attr('data-flickr-url') || '';
        const spanId = $card.attr('data-span-id') || '';
        const imported = $card.attr('data-imported') === '1';

        $('#flickrImportPreviewTitle').text(title);
        $('#flickrImportPreviewImage').attr('src', previewUrl).attr('alt', title);
        $('#flickrImportPreviewMeta').text(date);
        $('#flickrImportPreviewFlickrLink').attr('href', flickrUrl || '#').toggleClass('d-none', !flickrUrl);

        if (imported && spanId) {
            $('#flickrImportPreviewLifespanLink').attr('href', '/spans/' + spanId).removeClass('d-none');
        } else {
            $('#flickrImportPreviewLifespanLink').addClass('d-none');
        }

        if (!previewModal) {
            previewModal = new bootstrap.Modal(document.getElementById('flickrImportPreviewModal'));
        }
        previewModal.show();
    }

    function togglePhotoSelection($card) {
        if (importInProgress) {
            return;
        }
        if ($card.attr('data-selectable') !== '1') {
            openPreview($card);
            return;
        }

        const photoId = String($card.attr('data-flickr-id') || '');
        if (!photoId) {
            return;
        }

        const inAlbum = $card.closest('#flickrAlbumPhotosGrid').length > 0;
        const selectedIds = inAlbum ? selectedAlbumPhotoIds : selectedPhotoIds;
        const maxSelected = inAlbum ? 500 : 100;

        if (selectedIds.has(photoId)) {
            selectedIds.delete(photoId);
        } else if (selectedIds.size >= maxSelected) {
            return;
        } else {
            selectedIds.add(photoId);
        }

        const selected = selectedIds.has(photoId);
        $card.toggleClass('flickr-import-photo-card-selected', selected);
        $card.find('.flickr-import-photo-select-mark i').attr('class', selected ? 'bi bi-check-lg' : 'bi bi-plus-lg');
        updateImportButtons();

        if (inAlbum) {
            const totalText = $('#flickrAlbumPhotosStatus').text().split(' · ')[0];
            const total = parseInt(totalText, 10);
            if (!isNaN(total)) {
                showStatus($('#flickrAlbumPhotosStatus'), albumStatusText(total));
            }
        } else {
            const totalText = $('#flickrPhotosStatus').text().split(' · ')[0];
            const total = parseInt(totalText, 10);
            if (!isNaN(total)) {
                showStatus($('#flickrPhotosStatus'), photosStatusText(total));
            }
        }
    }

    function selectPage(pageIds, selectedIds, maxSelected) {
        pageIds.forEach(function (photoId) {
            if (selectedIds.size < maxSelected) {
                selectedIds.add(photoId);
            }
        });
        updateImportButtons();
    }

    function appendPhotoIds(formData, selectedIds) {
        selectedIds.forEach(function (photoId) {
            formData.append('photo_ids[]', photoId);
        });
        return formData;
    }

    function fillImportDetails($details, $list, response) {
        $list.empty();
        if (response.imported_count > 0) {
            $list.append('<li>Imported: ' + response.imported_count + ' photos</li>');
        }
        if (response.updated_count > 0) {
            $list.append('<li>Updated: ' + response.updated_count + ' photos</li>');
        }
        (response.errors || []).forEach(function (error) {
            $list.append('<li class="text-danger">' + escapeHtml(error) + '</li>');
        });
        $details.toggleClass('d-none', $list.children().length === 0);
    }

    function photoCard($grid, flickrId) {
        return $grid.find('.flickr-import-photo-card').filter(function () {
            return String($(this).attr('data-flickr-id') || '') === String(flickrId);
        });
    }

    function markPhotoImporting($grid, flickrId) {
        const $card = photoCard($grid, flickrId);
        if (!$card.length) {
            return;
        }
        $card.addClass('flickr-import-photo-card-importing');
        $card.find('.flickr-import-photo-select-mark i').attr('class', 'bi bi-hourglass-split');
    }

    function markPhotoImported($grid, flickrId, spanId) {
        const $card = photoCard($grid, flickrId);
        if (!$card.length) {
            return;
        }
        $card.removeClass('flickr-import-photo-card-selectable flickr-import-photo-card-selected flickr-import-photo-card-importing flickr-import-photo-card-failed');
        $card.addClass('flickr-import-photo-card-imported');
        $card.attr({
            'data-imported': '1',
            'data-selectable': '0',
            'data-span-id': spanId || $card.attr('data-span-id') || ''
        });
        $card.find('.flickr-import-photo-select-mark').remove();
        if (!$card.find('.flickr-import-photo-badge').length) {
            $card.find('.flickr-import-photo-thumb-wrap').append('<span class="badge text-bg-success flickr-import-photo-badge">Imported</span>');
        }
    }

    function markPhotoFailed($grid, flickrId) {
        const $card = photoCard($grid, flickrId);
        if (!$card.length) {
            return;
        }
        $card.removeClass('flickr-import-photo-card-importing');
        $card.addClass('flickr-import-photo-card-failed');
        $card.find('.flickr-import-photo-select-mark i').attr('class', 'bi bi-x-lg');
    }

    function setImportProgress($progress, $text, $count, $bar, processed, total, message) {
        $progress.removeClass('d-none');
        if (message) {
            $text.text(message);
        }
        if (total > 0) {
            const percent = Math.max(0, Math.min(100, Math.round((processed / total) * 100)));
            $count.text(processed + ' of ' + total);
            $bar.css('width', percent + '%');
            $progress.find('.progress').attr('aria-valuenow', percent);
        } else {
            $count.text('');
            $bar.css('width', '0%');
            $progress.find('.progress').attr('aria-valuenow', 0);
        }
    }

    function hideImportProgress($progress, $bar) {
        $progress.addClass('d-none');
        $bar.css('width', '0%');
    }

    function readImportStream(response, onEvent) {
        const reader = response.body.getReader();
        const decoder = new TextDecoder();
        let buffer = '';

        function consumeLines(lines) {
            lines.forEach(function (line) {
                const trimmed = line.trim();
                if (!trimmed) {
                    return;
                }
                try {
                    onEvent(JSON.parse(trimmed));
                } catch (error) {
                    // Ignore incomplete JSON fragments.
                }
            });
        }

        function pump() {
            return reader.read().then(function (chunk) {
                if (chunk.done) {
                    buffer += decoder.decode();
                    if (buffer.trim()) {
                        consumeLines([buffer]);
                    }
                    return;
                }
                buffer += decoder.decode(chunk.value, { stream: true });
                const lines = buffer.split('\n');
                buffer = lines.pop();
                consumeLines(lines);
                return pump();
            });
        }

        return pump();
    }

    function importSelectedPhotos(options) {
        const formData = appendPhotoIds(new FormData(options.form), options.selectedIds);
        formData.append('stream', '1');

        return fetch(options.url, {
            method: 'POST',
            body: formData,
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/x-ndjson, application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            const contentType = response.headers.get('content-type') || '';
            if (contentType.indexOf('application/json') !== -1 || !response.body) {
                return response.json().then(function (data) {
                    if (!response.ok || data.success === false) {
                        throw new Error(data.message || 'Import failed');
                    }
                    return data;
                });
            }

            let completed = null;
            let failedMessage = null;

            return readImportStream(response, function (event) {
                if (event.event === 'error') {
                    failedMessage = event.message || 'Import failed';
                    return;
                }
                if (event.event === 'complete') {
                    completed = event;
                    return;
                }
                options.onEvent(event);
            }).then(function () {
                if (failedMessage) {
                    throw new Error(failedMessage);
                }
                if (!completed) {
                    throw new Error('Import failed');
                }
                return completed;
            });
        });
    }

    updateImportButtons();
    loadFlickrPhotos(1, true);
    loadImportedPhotos();

    $('#reloadPhotosBtn').on('click', function () {
        loadFlickrPhotos(photosPage, false);
    });

    $('#import_private').on('change', function () {
        loadFlickrPhotos(1, true);
    });

    $('#flickrPhotosPrevBtn').on('click', function () {
        if (photosPage > 1) {
            loadFlickrPhotos(photosPage - 1, false);
        }
    });

    $('#flickrPhotosNextBtn').on('click', function () {
        if (photosPage < photosPages) {
            loadFlickrPhotos(photosPage + 1, false);
        }
    });

    $('#selectPhotosPageBtn').on('click', function () {
        selectPage(currentPhotoPageIds, selectedPhotoIds, 100);
        loadFlickrPhotos(photosPage, false);
    });

    $('#clearPhotosSelectionBtn').on('click', function () {
        selectedPhotoIds.clear();
        updateImportButtons();
        loadFlickrPhotos(photosPage, false);
    });

    $('#flickr-albums-tab').on('shown.bs.tab', function () {
        if (!albumsLoaded) {
            loadAlbums();
        }
    });

    $('#loadPhotosetsBtn').on('click', function () {
        loadAlbums();
    });

    $(document).on('click', '.select-photoset', function () {
        const photosetId = $(this).data('photoset-id');
        const photosetTitle = $(this).data('photoset-title');

        $('#selectedPhotosetId').val(photosetId);
        $('#flickrAlbumTitle').text(photosetTitle);
        $('#flickrAlbumsListView').addClass('d-none');
        $('#flickrAlbumDetailView').removeClass('d-none');
        $('#photosetImportResult').addClass('d-none');
        loadAlbumPhotos(1, true);
    });

    $('#flickrAlbumBackBtn').on('click', function () {
        showAlbumList();
    });

    $('#photoset_import_private').on('change', function () {
        loadAlbumPhotos(1, true);
    });

    $('#flickrAlbumPhotosPrevBtn').on('click', function () {
        if (albumPhotosPage > 1) {
            loadAlbumPhotos(albumPhotosPage - 1, false);
        }
    });

    $('#flickrAlbumPhotosNextBtn').on('click', function () {
        if (albumPhotosPage < albumPhotosPages) {
            loadAlbumPhotos(albumPhotosPage + 1, false);
        }
    });

    $('#selectAlbumPhotosPageBtn').on('click', function () {
        selectPage(currentAlbumPhotoPageIds, selectedAlbumPhotoIds, 500);
        loadAlbumPhotos(albumPhotosPage, false);
    });

    $('#clearAlbumPhotosSelectionBtn').on('click', function () {
        selectedAlbumPhotoIds.clear();
        updateImportButtons();
        loadAlbumPhotos(albumPhotosPage, false);
    });

    $(document).on('click', '.flickr-import-photo-preview-btn', function (event) {
        event.preventDefault();
        event.stopPropagation();
        openPreview($(this).closest('.flickr-import-photo-card'));
    });

    $(document).on('click', '.flickr-import-photo-card', function () {
        togglePhotoSelection($(this));
    });

    $(document).on('keydown', '.flickr-import-photo-card', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            togglePhotoSelection($(this));
        }
    });

    $('#testConnectionBtn').on('click', function () {
        const $btn = $(this);
        const originalText = $btn.html();

        $btn.prop('disabled', true).html('Testing…');

        $.ajax({
            url: testConnectionUrl,
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': csrfToken
            },
            success: function (response) {
                $('#connectionAlert').removeClass('alert-danger').addClass('alert-success');
                $('#connectionMessage').html('<i class="bi bi-check-circle me-2"></i>' + escapeHtml(response.message));
                $('#connectionResult').removeClass('d-none');
            },
            error: function (xhr) {
                const response = xhr.responseJSON;
                $('#connectionAlert').removeClass('alert-success').addClass('alert-danger');
                $('#connectionMessage').html('<i class="bi bi-exclamation-triangle me-2"></i>' + escapeHtml(response?.message || 'Connection test failed'));
                $('#connectionResult').removeClass('d-none');
            },
            complete: function () {
                $btn.prop('disabled', false).html(originalText);
            }
        });
    });

    $('#photosetImportFormElement').on('submit', function (e) {
        e.preventDefault();

        if (importInProgress || selectedAlbumPhotoIds.size === 0) {
            return;
        }

        const $btn = $('#photosetImportBtn');
        const $grid = $('#flickrAlbumPhotosGrid');
        const totalSelected = selectedAlbumPhotoIds.size;
        importInProgress = true;
        $btn.prop('disabled', true).html('<i class="bi bi-hourglass-split me-1"></i>Importing…');
        $('#photosetImportResult').addClass('d-none');
        setImportProgress(
            $('#flickrAlbumImportProgress'),
            $('#flickrAlbumImportProgressText'),
            $('#flickrAlbumImportProgressCount'),
            $('#flickrAlbumImportProgressBar'),
            0,
            totalSelected,
            'Fetching album photos from Flickr…'
        );

        importSelectedPhotos({
            url: importPhotosetUrl,
            form: this,
            selectedIds: selectedAlbumPhotoIds,
            onEvent: function (event) {
                if (event.event === 'status') {
                    setImportProgress(
                        $('#flickrAlbumImportProgress'),
                        $('#flickrAlbumImportProgressText'),
                        $('#flickrAlbumImportProgressCount'),
                        $('#flickrAlbumImportProgressBar'),
                        0,
                        event.total || totalSelected,
                        event.message
                    );
                    return;
                }
                if (event.event !== 'photo') {
                    return;
                }
                if (event.status === 'importing') {
                    markPhotoImporting($grid, event.flickr_id);
                    setImportProgress(
                        $('#flickrAlbumImportProgress'),
                        $('#flickrAlbumImportProgressText'),
                        $('#flickrAlbumImportProgressCount'),
                        $('#flickrAlbumImportProgressBar'),
                        event.processed || 0,
                        event.total || totalSelected,
                        'Importing ' + (event.title || 'photo') + '…'
                    );
                    return;
                }
                if (event.status === 'imported' || event.status === 'updated') {
                    markPhotoImported($grid, event.flickr_id, event.span_id);
                    selectedAlbumPhotoIds.delete(String(event.flickr_id));
                } else if (event.status === 'failed') {
                    markPhotoFailed($grid, event.flickr_id);
                }
                setImportProgress(
                    $('#flickrAlbumImportProgress'),
                    $('#flickrAlbumImportProgressText'),
                    $('#flickrAlbumImportProgressCount'),
                    $('#flickrAlbumImportProgressBar'),
                    event.processed || 0,
                    event.total || totalSelected,
                    event.status === 'failed'
                        ? 'Could not import ' + (event.title || 'photo')
                        : 'Imported ' + (event.title || 'photo')
                );
            }
        }).then(function (response) {
            $('#photosetImportAlert').removeClass('alert-danger').addClass('alert-success');
            $('#photosetImportMessage').html('<i class="bi bi-check-circle me-2"></i>' + escapeHtml(response.message));
            fillImportDetails($('#photosetImportDetails'), $('#photosetImportDetailsList'), response);
            $('#photosetImportResult').removeClass('d-none');
            hideImportProgress($('#flickrAlbumImportProgress'), $('#flickrAlbumImportProgressBar'));

            if (response.imported_count > 0 || response.updated_count > 0) {
                selectedAlbumPhotoIds.clear();
                updateImportButtons();
                loadImportedPhotos();
                loadAlbumPhotos(albumPhotosPage, false);
                loadFlickrPhotos(photosPage, true);
            }
        }).catch(function (error) {
            $('#photosetImportAlert').removeClass('alert-success').addClass('alert-danger');
            $('#photosetImportMessage').html('<i class="bi bi-exclamation-triangle me-2"></i>' + escapeHtml(error.message || 'Import failed'));
            $('#photosetImportResult').removeClass('d-none');
            hideImportProgress($('#flickrAlbumImportProgress'), $('#flickrAlbumImportProgressBar'));
        }).finally(function () {
            importInProgress = false;
            updateImportButtons();
        });
    });

    $('#importForm').on('submit', function (e) {
        e.preventDefault();

        if (importInProgress || selectedPhotoIds.size === 0) {
            return;
        }

        const $btn = $('#importBtn');
        const $grid = $('#flickrPhotosGrid');
        const totalSelected = selectedPhotoIds.size;
        importInProgress = true;
        $btn.prop('disabled', true).html('<i class="bi bi-hourglass-split me-1"></i>Importing…');
        $('#importResult').addClass('d-none');
        setImportProgress(
            $('#flickrPhotosImportProgress'),
            $('#flickrPhotosImportProgressText'),
            $('#flickrPhotosImportProgressCount'),
            $('#flickrPhotosImportProgressBar'),
            0,
            totalSelected,
            'Fetching photos from Flickr…'
        );

        importSelectedPhotos({
            url: importPhotosUrl,
            form: this,
            selectedIds: selectedPhotoIds,
            onEvent: function (event) {
                if (event.event === 'status') {
                    setImportProgress(
                        $('#flickrPhotosImportProgress'),
                        $('#flickrPhotosImportProgressText'),
                        $('#flickrPhotosImportProgressCount'),
                        $('#flickrPhotosImportProgressBar'),
                        0,
                        event.total || totalSelected,
                        event.message
                    );
                    return;
                }
                if (event.event !== 'photo') {
                    return;
                }
                if (event.status === 'importing') {
                    markPhotoImporting($grid, event.flickr_id);
                    setImportProgress(
                        $('#flickrPhotosImportProgress'),
                        $('#flickrPhotosImportProgressText'),
                        $('#flickrPhotosImportProgressCount'),
                        $('#flickrPhotosImportProgressBar'),
                        event.processed || 0,
                        event.total || totalSelected,
                        'Importing ' + (event.title || 'photo') + '…'
                    );
                    return;
                }
                if (event.status === 'imported' || event.status === 'updated') {
                    markPhotoImported($grid, event.flickr_id, event.span_id);
                    selectedPhotoIds.delete(String(event.flickr_id));
                } else if (event.status === 'failed') {
                    markPhotoFailed($grid, event.flickr_id);
                }
                setImportProgress(
                    $('#flickrPhotosImportProgress'),
                    $('#flickrPhotosImportProgressText'),
                    $('#flickrPhotosImportProgressCount'),
                    $('#flickrPhotosImportProgressBar'),
                    event.processed || 0,
                    event.total || totalSelected,
                    event.status === 'failed'
                        ? 'Could not import ' + (event.title || 'photo')
                        : 'Imported ' + (event.title || 'photo')
                );
            }
        }).then(function (response) {
            $('#importAlert').removeClass('alert-danger').addClass('alert-success');
            $('#importMessage').html('<i class="bi bi-check-circle me-2"></i>' + escapeHtml(response.message));
            fillImportDetails($('#importDetails'), $('#importDetailsList'), response);
            $('#importResult').removeClass('d-none');
            hideImportProgress($('#flickrPhotosImportProgress'), $('#flickrPhotosImportProgressBar'));

            if (response.imported_count > 0 || response.updated_count > 0) {
                selectedPhotoIds.clear();
                updateImportButtons();
                loadImportedPhotos();
                loadFlickrPhotos(1, true);
            }
        }).catch(function (error) {
            $('#importAlert').removeClass('alert-success').addClass('alert-danger');
            $('#importMessage').html('<i class="bi bi-exclamation-triangle me-2"></i>' + escapeHtml(error.message || 'Import failed'));
            $('#importResult').removeClass('d-none');
            hideImportProgress($('#flickrPhotosImportProgress'), $('#flickrPhotosImportProgressBar'));
        }).finally(function () {
            importInProgress = false;
            updateImportButtons();
        });
    });
});

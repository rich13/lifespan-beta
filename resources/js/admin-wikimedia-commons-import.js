$(function () {
    const $page = $('.wikimedia-commons-import-page');
    if (!$page.length) {
        return;
    }

    const csrf = $('meta[name="csrf-token"]').attr('content');
    const urls = {
        search: $page.data('search-url'),
        searchByYear: $page.data('search-by-year-url'),
        imageData: $page.data('image-data-url'),
        preview: $page.data('preview-url'),
        importImage: $page.data('import-url'),
        clearCache: $page.data('clear-cache-url'),
    };
    const perPage = 48;

    let currentSearchResults = [];
    let currentImageData = null;
    let currentPage = 1;
    let totalPages = 1;
    let totalResults = 0;

    function post(url, data) {
        return $.ajax({
            url: url,
            method: 'POST',
            data: JSON.stringify(data || {}),
            contentType: 'application/json',
            headers: {
                'X-CSRF-TOKEN': csrf,
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });
    }

    function showLoading(message) {
        $('#loadingMessage').text(message);
        $('#loadingOverlay').removeClass('d-none');
    }

    function hideLoading() {
        $('#loadingOverlay').addClass('d-none');
    }

    function errorMessage(xhr, fallback) {
        const message = xhr && xhr.responseJSON && xhr.responseJSON.message;
        return message || fallback;
    }

    function imageName(title) {
        return String(title || '')
            .replace(/^File:/, '')
            .replace(/\.[^/.]+$/, '')
            .replace(/_/g, ' ');
    }

    function imageModal() {
        return window.bootstrap.Modal.getOrCreateInstance($('#wikimediaImageModal')[0]);
    }

    function showImageModal() {
        imageModal().show();
    }

    function hideImageModal() {
        const modal = window.bootstrap.Modal.getInstance($('#wikimediaImageModal')[0]);
        if (modal) {
            modal.hide();
        }
    }

    function formatFileSize(bytes) {
        if (!bytes) {
            return '0 Bytes';
        }

        const k = 1024;
        const sizes = ['Bytes', 'KB', 'MB', 'GB'];
        const i = Math.floor(Math.log(bytes) / Math.log(k));

        return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
    }

    function searchImages(page) {
        const query = $('#searchQuery').val().trim();
        const year = $('#searchYear').val().trim();

        if (!query) {
            alert('Please enter a search query');
            return;
        }

        currentPage = page || 1;
        hideImageModal();
        showLoading('Searching for images...');

        const searchData = {
            query: query,
            page: currentPage,
            per_page: perPage,
        };
        let url = urls.search;

        if (year) {
            searchData.year = parseInt(year, 10);
            url = urls.searchByYear;
        }

        post(url, searchData)
            .done(function (data) {
                hideLoading();

                if (!data.success) {
                    alert('Search failed: ' + (data.message || 'Unknown error'));
                    return;
                }

                currentSearchResults = data.data.images || [];
                currentPage = data.data.page;
                totalResults = data.data.total || 0;
                totalPages = Math.ceil(totalResults / (data.data.per_page || perPage)) || 1;

                displaySearchResults();
                $('#searchResultsCard').removeClass('d-none');
            })
            .fail(function (xhr) {
                hideLoading();
                alert('Search failed: ' + errorMessage(xhr, 'Unknown error'));
            });
    }

    function displaySearchResults() {
        const $container = $('#searchResults');
        $container.empty();

        const start = totalResults === 0 ? 0 : ((currentPage - 1) * perPage) + 1;
        const end = Math.min(currentPage * perPage, totalResults);
        $('#searchResultsSummary').text(
            totalResults === 0
                ? 'No images found'
                : start + '–' + end + ' of ' + totalResults
        );

        if (currentSearchResults.length === 0) {
            $container.append(
                $('<div class="text-center text-muted py-4">').text('No images found')
            );
            $('#searchPagination').empty();
            return;
        }

        currentSearchResults.forEach(function (image) {
            const name = imageName(image.title);
            const caption = image.date_label || name;
            const $button = $('<button type="button" class="wikimedia-commons-result">')
                .attr('data-image-id', image.id)
                .attr('title', image.date_label ? name + ' — ' + image.date_label : name);

            if (image.thumbnail_url) {
                $button.append(
                    $('<img class="wikimedia-commons-result-thumb" loading="lazy">')
                        .attr('src', image.thumbnail_url)
                        .attr('alt', name)
                );
            } else {
                $button.append(
                    $('<span class="wikimedia-commons-result-thumb d-flex align-items-center justify-content-center text-muted">')
                        .append('<i class="bi bi-image"></i>')
                );
            }

            $button.append($('<span class="wikimedia-commons-result-name">').text(caption));
            $container.append($button);
        });

        displayPagination();
    }

    function displayPagination() {
        const $container = $('#searchPagination');
        $container.empty();

        if (totalPages <= 1) {
            return;
        }

        const $row = $('<div class="d-flex justify-content-between align-items-center">');
        const $prev = $('<button type="button" class="btn btn-sm btn-outline-primary">').text('Previous');
        const $next = $('<button type="button" class="btn btn-sm btn-outline-primary">').text('Next');

        if (currentPage > 1) {
            $prev.on('click', function () {
                searchImages(currentPage - 1);
            });
        } else {
            $prev.prop('disabled', true).removeClass('btn-outline-primary').addClass('btn-outline-secondary');
        }

        if (currentPage < totalPages) {
            $next.on('click', function () {
                searchImages(currentPage + 1);
            });
        } else {
            $next.prop('disabled', true).removeClass('btn-outline-primary').addClass('btn-outline-secondary');
        }

        $row.append($prev);
        $row.append($('<span class="text-muted">').text('Page ' + currentPage + ' of ' + totalPages));
        $row.append($next);
        $container.append($row);
    }

    function selectImage(image) {
        showLoading('Loading image details...');

        post(urls.imageData, { image_id: String(image.id) })
            .done(function (data) {
                hideLoading();

                if (!data.success) {
                    alert('Failed to load image details: ' + (data.message || 'Unknown error'));
                    return;
                }

                currentImageData = data.data;
                displayImageDetails();
                showImageModal();
                previewImport();
            })
            .fail(function (xhr) {
                hideLoading();
                alert('Failed to load image details: ' + errorMessage(xhr, 'Unknown error'));
            });
    }

    function displayImageDetails() {
        const name = imageName(currentImageData.title);
        const $container = $('#imageDetails');
        $container.empty();
        $('#wikimediaImageModalLabel').text(name);

        const $row = $('<div class="row g-3">');
        const $imageCol = $('<div class="col-md-6 text-center">');
        $imageCol.append(
            $('<img class="wikimedia-commons-modal-image rounded">')
                .attr('src', currentImageData.url)
                .attr('alt', name)
        );

        const $metaCol = $('<div class="col-md-6">');
        $metaCol.append($('<h3 class="h5">').text(name));
        $metaCol.append(
            $('<p class="text-muted">').text(
                (currentImageData.metadata && currentImageData.metadata.description) || 'No description available'
            )
        );

        const $details = $('<ul class="list-unstyled">');
        $details.append($('<li>').html('<strong>Size:</strong> ').append(document.createTextNode((currentImageData.width || '?') + ' × ' + (currentImageData.height || '?'))));
        $details.append($('<li>').html('<strong>File size:</strong> ').append(document.createTextNode(formatFileSize(currentImageData.size))));
        $details.append($('<li>').html('<strong>Date:</strong> ').append(document.createTextNode((currentImageData.metadata && currentImageData.metadata.date) || 'Unknown')));
        $details.append($('<li>').html('<strong>Author:</strong> ').append(document.createTextNode((currentImageData.metadata && currentImageData.metadata.author) || 'Unknown')));
        $details.append($('<li>').html('<strong>License:</strong> ').append(document.createTextNode((currentImageData.metadata && currentImageData.metadata.license) || 'Unknown')));
        $metaCol.append($('<div class="mb-3">').append('<strong>Details:</strong>').append($details));

        const $source = $('<div class="mb-3">').append('<strong>Source:</strong><br>');
        $source.append(
            $('<a target="_blank" class="text-decoration-none">')
                .attr('href', currentImageData.description_url)
                .append('<i class="bi bi-external-link me-1"></i>')
                .append(document.createTextNode('View on Wikimedia Commons'))
        );
        $metaCol.append($source);

        $row.append($imageCol).append($metaCol);
        $container.append($row);
    }

    function previewImport() {
        if (!currentImageData) {
            return;
        }

        showLoading('Previewing import...');

        post(urls.preview, { image_id: currentImageData.id })
            .done(function (data) {
                hideLoading();

                if (!data.success) {
                    alert('Failed to preview import: ' + data.message);
                    return;
                }

                displayImportPreview(data.data);
                loadPotentialSpans(data.data.potential_spans);
            })
            .fail(function (xhr) {
                hideLoading();
                alert('Failed to preview import: ' + errorMessage(xhr, 'Unknown error'));
            });
    }

    function displayImportPreview(preview) {
        const $container = $('#importPreview');
        $container.empty();

        const $alert = $('<div class="alert alert-info">');
        $alert.append('<h6>Import Preview:</h6>');
        const $list = $('<ul class="mb-0">');

        if (preview.will_create_image) {
            $list.append($('<li>').text('Will create new image span'));
        } else {
            $list.append($('<li>').text('Will use existing image: ' + preview.existing_image.name));
        }

        const plan = preview.import_plan || {};
        $list.append($('<li>').append('<strong>Name:</strong> ').append(document.createTextNode(plan.image_name || '')));
        $list.append($('<li>').append('<strong>Description:</strong> ').append(document.createTextNode(plan.image_description || '')));

        if (plan.image_date && plan.image_date.year) {
            let dateText = String(plan.image_date.year);
            if (plan.image_date.month) {
                dateText += '-' + plan.image_date.month;
            }
            if (plan.image_date.day) {
                dateText += '-' + plan.image_date.day;
            }
            $list.append($('<li>').append('<strong>Date:</strong> ').append(document.createTextNode(dateText)));
        }

        $list.append($('<li>').append('<strong>Author:</strong> ').append(document.createTextNode(plan.image_author || '')));
        $list.append($('<li>').append('<strong>License:</strong> ').append(document.createTextNode(plan.image_license || '')));

        $alert.append($list);
        $container.append($alert);
    }

    function loadPotentialSpans(potentialSpans) {
        const $select = $('#targetSpanId');
        const originatingSpanUuid = $('#originatingSpanUuid').val();
        const originatingSpanName = $('#originatingSpanName').val();

        $select.empty().append($('<option value="">').text('No connection'));

        if (originatingSpanUuid && originatingSpanName) {
            $select.append(
                $('<option>')
                    .val(originatingSpanUuid)
                    .text(originatingSpanName + ' (originating span)')
                    .prop('selected', true)
            );
        }

        if (potentialSpans && potentialSpans.length > 0) {
            potentialSpans.forEach(function (span) {
                if (originatingSpanName && span.name === originatingSpanName) {
                    return;
                }

                $select.append(
                    $('<option>')
                        .val(span.id)
                        .text(span.name + ' (' + span.type_id + ') - Score: ' + span.relevance_score)
                );
            });
        }
    }

    function importImage() {
        if (!currentImageData) {
            alert('No image selected');
            return;
        }

        showLoading('Importing image...');

        post(urls.importImage, {
            image_id: currentImageData.id,
            target_span_id: $('#targetSpanId').val() || null,
        })
            .done(function (data) {
                hideLoading();

                if (!data.success) {
                    alert('Import failed: ' + data.message);
                    return;
                }

                alert('Image imported successfully!');
                $('#targetSpanId').val('');
                $('#importPreview').empty();
                hideImageModal();
                currentImageData = null;
            })
            .fail(function (xhr) {
                hideLoading();
                alert('Import failed: ' + errorMessage(xhr, 'Unknown error'));
            });
    }

    function clearCache() {
        showLoading('Clearing cache...');

        post(urls.clearCache, {})
            .done(function (data) {
                hideLoading();

                if (data.success) {
                    alert('Cache cleared successfully');
                } else {
                    alert('Failed to clear cache: ' + (data.message || 'Unknown error'));
                }
            })
            .fail(function (xhr) {
                hideLoading();
                alert('Failed to clear cache: ' + errorMessage(xhr, 'Unknown error'));
            });
    }

    $('#wikimediaSearchButton').on('click', function () {
        searchImages(1);
    });

    $('#searchQuery, #searchYear').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            searchImages(1);
        }
    });

    $('#searchResults').on('click', '.wikimedia-commons-result', function () {
        const imageId = String($(this).data('image-id'));
        const image = currentSearchResults.find(function (result) {
            return String(result.id) === imageId;
        });

        $('.wikimedia-commons-result').removeClass('is-selected');
        $(this).addClass('is-selected');

        if (image) {
            selectImage(image);
        }
    });

    $('#importButton').on('click', importImage);
    $('#wikimediaClearCache').on('click', clearCache);

    $('#wikimediaImageModal').on('hidden.bs.modal', function () {
        $('.wikimedia-commons-result').removeClass('is-selected');
        currentImageData = null;
        $('#imageDetails').empty();
        $('#importPreview').empty();
        $('#wikimediaImageModalLabel').text('Image Details');
    });

    if ($('#searchQuery').val().trim()) {
        searchImages(1);
    }
});

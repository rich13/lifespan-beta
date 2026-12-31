$(function () {
    const $page = $('.collections-show-page');
    if (!$page.length) {
        return;
    }

    const csrf = $page.data('csrf');
    const addUrl = $page.data('add-url');
    const removeUrl = $page.data('remove-url');
    const removeItemsUrl = $page.data('remove-items-url');
    const searchUrl = $page.data('search-url');
    const collectionId = $page.data('collection-id');
    const coverSearchUrl = $page.data('cover-search-url');
    const coverStoreUrl = $page.data('cover-store-url');
    const coverRemoveUrl = $page.data('cover-remove-url');
    const coverSubmitLabel = $('#cover-photo-submit').text();
    let searchTimeout;
    let coverSearchTimeout;

    function selectedIds() {
        return $page.find('.collection-item-checkbox:checked').map(function () {
            return $(this).val();
        }).get();
    }

    function updateSelectionState() {
        const count = selectedIds().length;
        const total = $page.find('.collection-item-checkbox').length;
        $page.find('.collection-selected-count').text(count);
        $page.find('.collection-remove-selected').prop('disabled', count === 0);
        $page.find('.collection-select-all').prop('checked', total > 0 && count === total);
    }

    function updateItemCount() {
        const count = $page.find('.collection-item').length;
        $page.find('.collection-item-count').text(count);
        $page.find('.collection-item-count-label').text(count === 1 ? 'item' : 'items');
    }

    function removeCards(connectionIds) {
        connectionIds.forEach(function (connectionId) {
            $page.find('.collection-item[data-connection-id="' + connectionId + '"]').fadeOut(200, function () {
                $(this).remove();
                updateItemCount();
                updateSelectionState();
                if ($page.find('.collection-item').length === 0) {
                    window.location.reload();
                }
            });
        });
    }

    $('#addItemModal').on('hidden.bs.modal', function () {
        $('#span-search-input').val('');
        $('#item_id').val('');
        $('#search-results').empty();
        $('#add-item-submit').prop('disabled', true);
        $('#add-item-error').addClass('d-none');
        $('#add-item-success').addClass('d-none');
    });

    $('#span-search-input').on('input', function () {
        clearTimeout(searchTimeout);
        const query = $(this).val();

        if (query.length < 2) {
            $('#search-results').empty();
            return;
        }

        searchTimeout = setTimeout(function () {
            $.ajax({
                url: searchUrl,
                method: 'GET',
                data: {
                    q: query,
                    exclude: collectionId
                },
                success: function (response) {
                    $('#search-results').empty();
                    const spans = response.spans || response || [];
                    const filteredSpans = spans.filter(function (span) {
                        return span.type_id !== 'collection';
                    });

                    if (filteredSpans.length > 0) {
                        filteredSpans.forEach(function (span) {
                            const typeName = span.type_name || span.type_id;
                            const item = $('<button type="button" class="list-group-item list-group-item-action"></button>')
                                .text(span.name + ' (' + typeName + ')')
                                .data('span-id', span.id)
                                .on('click', function () {
                                    $('#item_id').val(span.id);
                                    $('#span-search-input').val(span.name);
                                    $('#search-results').empty();
                                    $('#add-item-submit').prop('disabled', false);
                                });
                            $('#search-results').append(item);
                        });
                    } else {
                        $('#search-results').html('<div class="text-muted p-2">No results found</div>');
                    }
                },
                error: function () {
                    $('#search-results').html('<div class="text-danger p-2">Error searching for spans</div>');
                }
            });
        }, 300);
    });

    $('#add-item-submit').on('click', function () {
        const itemId = $('#item_id').val();
        const button = $(this);

        if (!itemId) {
            $('#add-item-error').text('Please select a span to add').removeClass('d-none');
            return;
        }

        button.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Adding...');
        $('#add-item-error').addClass('d-none');
        $('#add-item-success').addClass('d-none');

        $.ajax({
            url: addUrl,
            method: 'POST',
            data: {
                _token: csrf,
                item_id: itemId
            },
            success: function (response) {
                if (response.success) {
                    $('#add-item-success').text('Item added successfully! Reloading...').removeClass('d-none');
                    setTimeout(function () {
                        window.location.reload();
                    }, 1500);
                } else {
                    $('#add-item-error').text(response.message || 'Failed to add item').removeClass('d-none');
                    button.prop('disabled', false).html('Add to Collection');
                }
            },
            error: function (xhr) {
                const message = xhr.responseJSON?.message || 'An error occurred while adding the item.';
                $('#add-item-error').text(message).removeClass('d-none');
                button.prop('disabled', false).html('Add to Collection');
            }
        });
    });

    $page.on('change', '.collection-item-checkbox, .collection-select-all', function () {
        if ($(this).hasClass('collection-select-all')) {
            $page.find('.collection-item-checkbox').prop('checked', $(this).is(':checked'));
        }
        updateSelectionState();
    });

    $page.on('click', '.remove-item-btn', function () {
        const $button = $(this);
        const connectionId = $button.data('connection-id');
        const name = $button.data('item-name');

        if (!confirm('Remove ' + name + ' from this collection?')) {
            return;
        }

        $button.prop('disabled', true);

        $.ajax({
            url: removeUrl,
            method: 'DELETE',
            data: {
                _token: csrf,
                connection_id: connectionId
            },
            success: function (response) {
                if (response.success) {
                    removeCards([connectionId]);
                } else {
                    alert('Failed to remove item: ' + response.message);
                    $button.prop('disabled', false);
                }
            },
            error: function (xhr, textStatus) {
                if (textStatus === 'abort' || xhr.status === 0) {
                    return;
                }

                const message = xhr.responseJSON?.message || 'An error occurred while removing the item.';
                alert(message);
                $button.prop('disabled', false);
            }
        });
    });

    $page.on('click', '.collection-remove-selected', function () {
        const connectionIds = selectedIds();
        const $button = $(this);

        if (connectionIds.length === 0) {
            return;
        }

        const label = connectionIds.length === 1 ? '1 item' : connectionIds.length + ' items';
        if (!confirm('Remove ' + label + ' from this collection?')) {
            return;
        }

        $button.prop('disabled', true);

        $.ajax({
            url: removeItemsUrl,
            method: 'DELETE',
            data: {
                _token: csrf,
                connection_ids: connectionIds
            },
            success: function (response) {
                if (response.success) {
                    removeCards(connectionIds);
                } else {
                    alert('Failed to remove items: ' + response.message);
                    updateSelectionState();
                }
            },
            error: function (xhr, textStatus) {
                if (textStatus === 'abort' || xhr.status === 0) {
                    return;
                }

                const message = xhr.responseJSON?.message || 'An error occurred while removing the items.';
                alert(message);
                updateSelectionState();
            }
        });
    });

    function resetCoverPhotoModal() {
        $('#cover-photo-search-input').val('');
        $('#cover_photo_id').val('');
        $('#cover-photo-search-results').empty();
        $('#cover-photo-submit').prop('disabled', true);
        $('#cover-photo-error').addClass('d-none');
        $('#cover-photo-success').addClass('d-none');
    }

    function renderCoverPhotoResults(photos) {
        const $results = $('#cover-photo-search-results');
        $results.empty();

        if (!photos.length) {
            $results.html('<div class="text-muted p-2">No photos found</div>');
            return;
        }

        photos.forEach(function (photo) {
            const $item = $('<button type="button" class="list-group-item list-group-item-action collection-cover-search-result d-flex align-items-center gap-2"></button>');
            const $thumb = $('<img class="collection-cover-search-thumb rounded" alt="">')
                .attr('src', photo.thumbnail_url)
                .attr('alt', photo.name);
            const $name = $('<span class="text-truncate"></span>').text(photo.name);

            $item.append($thumb, $name)
                .data('photo-id', photo.id)
                .on('click', function () {
                    $('#cover_photo_id').val(photo.id);
                    $results.find('.collection-cover-search-result').removeClass('is-selected active');
                    $item.addClass('is-selected active');
                    $('#cover-photo-submit').prop('disabled', false);
                });

            $results.append($item);
        });
    }

    function searchCoverPhotos(query) {
        if (!coverSearchUrl) {
            return;
        }

        $.ajax({
            url: coverSearchUrl,
            method: 'GET',
            data: { q: query },
            success: function (response) {
                renderCoverPhotoResults(response.photos || []);
            },
            error: function () {
                $('#cover-photo-search-results').html('<div class="text-danger p-2">Error searching for photos</div>');
            }
        });
    }

    $('#coverPhotoModal').on('shown.bs.modal', function () {
        searchCoverPhotos('');
        $('#cover-photo-search-input').trigger('focus');
    });

    $('#coverPhotoModal').on('hidden.bs.modal', function () {
        resetCoverPhotoModal();
    });

    $('#cover-photo-search-input').on('input', function () {
        clearTimeout(coverSearchTimeout);
        const query = $(this).val();
        $('#cover_photo_id').val('');
        $('#cover-photo-submit').prop('disabled', true);

        coverSearchTimeout = setTimeout(function () {
            searchCoverPhotos(query);
        }, 300);
    });

    $('#cover-photo-submit').on('click', function () {
        const photoId = $('#cover_photo_id').val();
        const $button = $(this);

        if (!photoId) {
            $('#cover-photo-error').text('Please select a photo').removeClass('d-none');
            return;
        }

        $button.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Saving...');
        $('#cover-photo-error').addClass('d-none');
        $('#cover-photo-success').addClass('d-none');

        $.ajax({
            url: coverStoreUrl,
            method: 'POST',
            data: {
                _token: csrf,
                photo_id: photoId
            },
            success: function (response) {
                if (response.success) {
                    $('#cover-photo-success').text('Cover photo saved. Reloading...').removeClass('d-none');
                    setTimeout(function () {
                        window.location.reload();
                    }, 800);
                } else {
                    $('#cover-photo-error').text(response.message || 'Failed to set cover photo').removeClass('d-none');
                    $button.prop('disabled', false).text(coverSubmitLabel);
                }
            },
            error: function (xhr) {
                const message = xhr.responseJSON?.message || 'An error occurred while setting the cover photo.';
                $('#cover-photo-error').text(message).removeClass('d-none');
                $button.prop('disabled', false).text(coverSubmitLabel);
            }
        });
    });

    $page.on('click', '.collection-cover-remove', function () {
        const $button = $(this);

        if (!confirm('Remove the cover photo from this collection?')) {
            return;
        }

        $button.prop('disabled', true);

        $.ajax({
            url: coverRemoveUrl,
            method: 'DELETE',
            data: {
                _token: csrf
            },
            success: function (response) {
                if (response.success) {
                    window.location.reload();
                } else {
                    alert('Failed to remove cover photo: ' + response.message);
                    $button.prop('disabled', false);
                }
            },
            error: function (xhr, textStatus) {
                if (textStatus === 'abort' || xhr.status === 0) {
                    return;
                }

                const message = xhr.responseJSON?.message || 'An error occurred while removing the cover photo.';
                alert(message);
                $button.prop('disabled', false);
            }
        });
    });

    updateSelectionState();
});

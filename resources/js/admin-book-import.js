$(function () {
    const $page = $('.admin-book-import-page');
    if (!$page.length) {
        return;
    }

    const csrf = $('meta[name="csrf-token"]').attr('content');
    const urls = {
        search: $page.data('search-url'),
        details: $page.data('details-url'),
        import: $page.data('import-url'),
    };

    const $bookSearch = $('#bookSearch');
    const $searchButton = $('#searchButton');
    const $searchResults = $('#searchResults');
    const $searchResultsBody = $('#searchResultsBody');
    const $loadingIndicator = $('#loadingIndicator');
    const $errorMessage = $('#errorMessage');
    const $bookPreviewRow = $('#bookPreviewRow');
    const $bookPreviewContent = $('#bookPreviewContent');
    const $paginationControls = $('#paginationControls');
    const $prevPageButton = $('#prevPageButton');
    const $nextPageButton = $('#nextPageButton');
    const $currentPage = $('#currentPage');

    let currentAuthorSearch = {
        authorId: null,
        authorName: null,
        page: 1,
        perPage: 50,
        hasMore: false,
    };
    let searchRequestId = 0;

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

    function hideResults() {
        $searchResults.addClass('d-none');
    }

    function hidePreview() {
        $bookPreviewRow.addClass('d-none');
    }

    function showPreview() {
        $bookPreviewRow.removeClass('d-none');
    }

    function runTitleSearch(query, author, openClearMatch) {
        const requestId = ++searchRequestId;

        showLoading();
        hideError();
        hideResults();
        hidePreview();

        const payload = { query: query };
        if (author) {
            payload.author = author;
        }

        post(urls.search, payload)
            .done(function (data) {
                if (requestId !== searchRequestId) {
                    return;
                }

                if (data.success && data.books && data.books.length > 0) {
                    currentAuthorSearch = {
                        authorId: null,
                        authorName: null,
                        page: 1,
                        perPage: 50,
                        hasMore: false,
                    };

                    if (openClearMatch && data.clear_match) {
                        loadBookDetails(data.clear_match, requestId);
                        return;
                    }

                    displaySearchResults(data.books);
                    hideLoading();
                } else {
                    showError(data.error || 'No books found. Please try a different search term.');
                    hideLoading();
                }
            })
            .fail(function () {
                if (requestId !== searchRequestId) {
                    return;
                }
                showError('Failed to search for books. Please try again.');
                hideLoading();
            });
    }

    $page.on('click', '.book-item', function (e) {
        e.preventDefault();
        e.stopPropagation();

        const $item = $(this);
        const bookId = $item.attr('data-book-id');
        const searchTitle = $item.attr('data-search-title') || $item.attr('data-book-name');
        const searchAuthor = $item.attr('data-search-author') || '';

        $('.book-item').removeClass('active');
        $item.addClass('active');

        if (bookId) {
            loadBookDetails(bookId);
            return;
        }

        if (searchTitle) {
            $bookSearch.val(searchTitle);
            runTitleSearch(searchTitle, searchAuthor, true);
            return;
        }

        showError('Unable to load book details. Please search for this book manually.');
    });

    $bookSearch.on('keypress', function (e) {
        if (e.which === 13) {
            e.preventDefault();
            $searchButton.trigger('click');
        }
    });

    $searchButton.on('click', function () {
        const query = $bookSearch.val().trim();

        if (!query) {
            showError('Please enter a book title to search');
            return;
        }

        runTitleSearch(query, '', false);
    });

    function displaySearchResults(books, paginationInfo) {
        $searchResultsBody.empty();

        const booksMap = new Map();
        books.forEach(function (book) {
            const entityId = book.entity_id || book.id;
            if (entityId && !booksMap.has(entityId)) {
                booksMap.set(entityId, book);
            }
        });

        Array.from(booksMap.values()).forEach(function (book) {
            const description = book.description
                ? (book.description.length > 150 ? book.description.substring(0, 150) + '...' : book.description)
                : 'No description available';
            const publicationDate = book.publication_date || 'Unknown';
            const entityId = book.entity_id || book.id;

            const $row = $('<tr>')
                .append($('<td>')
                    .append($('<div>')
                        .addClass('text-center')
                        .append($('<i>').addClass('bi bi-book book-result-icon'))))
                .append($('<td>').append($('<strong>').text(book.title)))
                .append($('<td>').text(publicationDate))
                .append($('<td>').append($('<small>').text(description)))
                .append($('<td>')
                    .addClass('text-center')
                    .append($('<button>')
                        .addClass('btn btn-sm btn-primary book-details-button')
                        .attr('type', 'button')
                        .attr('data-book-id', entityId)
                        .text('View Details')));

            $searchResultsBody.append($row);
        });

        $searchResults.removeClass('d-none');

        if (paginationInfo && currentAuthorSearch.authorId) {
            if (paginationInfo.page !== undefined) {
                currentAuthorSearch.page = paginationInfo.page;
            }
            if (paginationInfo.has_more !== undefined) {
                currentAuthorSearch.hasMore = paginationInfo.has_more;
            }

            $currentPage.text(currentAuthorSearch.page);
            $prevPageButton.prop('disabled', currentAuthorSearch.page <= 1);
            $nextPageButton.prop('disabled', !currentAuthorSearch.hasMore);
            $paginationControls.removeClass('d-none');
        } else {
            $paginationControls.addClass('d-none');
        }
    }

    $page.on('click', '.book-details-button', function () {
        loadBookDetails($(this).attr('data-book-id'));
    });

    function loadBookDetails(bookId, parentRequestId) {
        const requestId = parentRequestId || ++searchRequestId;

        showLoading();
        hidePreview();
        hideResults();

        post(urls.details, { book_id: bookId })
            .done(function (data) {
                if (requestId !== searchRequestId) {
                    return;
                }

                if (data.success && data.book) {
                    displayBookPreview(data.book);
                } else {
                    showError(data.error || 'Failed to load book details.');
                }
            })
            .fail(function () {
                if (requestId !== searchRequestId) {
                    return;
                }
                showError('Failed to load book details. Please try again.');
            })
            .always(function () {
                if (requestId === searchRequestId) {
                    hideLoading();
                }
            });
    }

    function displayBookPreview(book) {
        let html = '<div class="book-details-grid">';

        html += '<div>';
        html += '<div class="text-center mb-3">';
        html += '<i class="bi bi-book book-preview-icon"></i>';
        html += '</div>';
        if (book.wikipedia_url) {
            html += '<a href="' + escapeHtml(book.wikipedia_url) + '" target="_blank" class="btn btn-sm btn-outline-primary w-100 mb-2">View on Wikipedia</a>';
        }
        if (book.exists) {
            html += '<button class="btn btn-primary w-100" id="importBookButton" data-book-id="' + escapeHtml(book.wikidata_id || book.id) + '">';
            html += '<i class="bi bi-arrow-clockwise me-2"></i>Update Book & Import Author';
            html += '</button>';
        } else {
            html += '<button class="btn btn-success w-100" id="importBookButton" data-book-id="' + escapeHtml(book.wikidata_id || book.id) + '">';
            html += '<i class="bi bi-box-arrow-in-down me-2"></i>Import Book';
            html += '</button>';
        }
        html += '</div>';

        html += '<div>';
        html += '<h4>' + escapeHtml(book.title) + '</h4>';

        html += '<p class="book-status-badge">';
        if (book.exists) {
            html += '<span class="badge bg-success me-2">Book Already Imported</span>';
            if (book.span_id) {
                html += '<a href="/spans/' + escapeHtml(book.span_id) + '" target="_blank" class="badge bg-info text-decoration-none">View Span</a>';
            }
        } else {
            html += '<span class="badge bg-warning">Book Needs Import</span>';
        }
        html += '</p>';

        if (book.description) {
            html += '<p class="text-muted">' + escapeHtml(book.description) + '</p>';
        }

        if (book.publication_date) {
            html += '<p><strong>Publication Date:</strong> ' + escapeHtml(book.publication_date) + '</p>';
        }

        if (book.isbn) {
            html += '<p><strong>ISBN:</strong> ' + escapeHtml(book.isbn) + '</p>';
        }

        if (book.genres && book.genres.length > 0) {
            html += '<p><strong>Genres:</strong> ';
            const validGenres = book.genres.filter(function (g) { return g && g.trim() !== ''; });
            html += validGenres.map(function (g) {
                return '<span class="badge bg-secondary me-1">' + escapeHtml(g.trim()) + '</span>';
            }).join(' ');
            html += '</p>';
        }

        if (book.author) {
            html += '<div class="mb-3">';
            html += '<strong>Author:</strong><br>';
            html += '<div class="d-flex align-items-center mt-2">';
            html += '<div class="author-profile bg-light d-flex align-items-center justify-content-center me-2 author-profile-placeholder"><i class="bi bi-person author-profile-icon"></i></div>';
            html += '<div>';
            if (book.author.exists && book.author.span_id) {
                html += '<a href="/spans/' + escapeHtml(book.author.span_id) + '" target="_blank" class="' + window.lifespanSpanLinkClass(book.author.state, 'text-decoration-none') + '"><strong>' + escapeHtml(book.author.name) + '</strong></a>';
            } else {
                html += '<strong>' + escapeHtml(book.author.name) + '</strong>';
            }
            if (book.author.id) {
                html += ' <button class="btn btn-sm btn-outline-secondary ms-2 search-author-books" data-author-id="' + escapeHtml(book.author.id) + '" data-author-name="' + escapeHtml(book.author.name) + '" title="Search for other books by ' + escapeHtml(book.author.name) + '">';
                html += '<i class="bi bi-search"></i>';
                html += '</button>';
            }
            html += ' <span class="badge ms-2 author-span-badge" data-author-id="' + escapeHtml(book.author.id || '') + '">';
            if (book.author.exists) {
                html += '<span class="badge bg-success">Span Exists</span>';
            } else {
                html += '<span class="badge bg-warning">Will Create Span</span>';
            }
            html += '</span>';

            html += ' <span class="badge ms-2 author-connection-badge" data-author-id="' + escapeHtml(book.author.id || '') + '">';
            if (book.author.connection_exists) {
                html += '<span class="badge bg-success">Connection Exists</span>';
            } else if (book.author.exists && book.exists) {
                html += '<span class="badge bg-warning">Needs Connection</span>';
            } else {
                html += '<span class="badge bg-secondary">Will Create Connection</span>';
            }
            html += '</span>';
            if (book.author.birth_date || book.author.death_date) {
                html += '<div class="small mt-1">';
                if (book.author.birth_date) {
                    html += '<span class="text-muted">Born: ' + escapeHtml(book.author.birth_date) + '</span>';
                }
                if (book.author.death_date) {
                    if (book.author.birth_date) {
                        html += ' <span class="text-muted">|</span> ';
                    }
                    html += '<span class="text-muted">Died: ' + escapeHtml(book.author.death_date) + '</span>';
                }
                html += '</div>';
            }
            if (book.author.description) {
                html += '<div class="small text-muted mt-1">' + escapeHtml(book.author.description) + '</div>';
            }
            html += '</div>';
            html += '</div>';
            html += '</div>';
        }

        if (book.authors && book.authors.length > 1) {
            html += '<div class="mb-3">';
            html += '<strong>Authors:</strong><br>';
            html += '<div class="d-flex flex-wrap gap-3 mt-2">';
            book.authors.forEach(function (author) {
                html += '<div class="text-center author-card">';
                html += '<div class="author-profile bg-light d-flex align-items-center justify-content-center mb-1 mx-auto author-card-placeholder"><i class="bi bi-person"></i></div>';
                if (author.exists && author.span_id) {
                    html += '<div class="small"><a href="/spans/' + escapeHtml(author.span_id) + '" target="_blank" class="' + window.lifespanSpanLinkClass(author.state, 'text-decoration-none') + '"><strong>' + escapeHtml(author.name) + '</strong></a></div>';
                } else {
                    html += '<div class="small"><strong>' + escapeHtml(author.name) + '</strong></div>';
                }
                if (author.id) {
                    html += '<div class="small mt-1">';
                    html += '<button class="btn btn-sm btn-outline-secondary search-author-books search-author-books-compact" data-author-id="' + escapeHtml(author.id) + '" data-author-name="' + escapeHtml(author.name) + '" title="Search for other books by ' + escapeHtml(author.name) + '">';
                    html += '<i class="bi bi-search"></i> Books';
                    html += '</button>';
                    html += '</div>';
                }
                html += '<div class="small mt-1">';
                html += '<span class="badge author-span-badge me-1" data-author-id="' + escapeHtml(author.id || '') + '">';
                if (author.exists) {
                    html += '<span class="badge bg-success">Span Exists</span>';
                } else {
                    html += '<span class="badge bg-warning">Will Create Span</span>';
                }
                html += '</span>';

                html += '<span class="badge author-connection-badge" data-author-id="' + escapeHtml(author.id || '') + '">';
                if (author.connection_exists) {
                    html += '<span class="badge bg-success">Connection Exists</span>';
                } else if (author.exists && book.exists) {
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

        $bookPreviewContent.html(html);
        showPreview();

        $('html, body').animate({
            scrollTop: $bookPreviewRow.offset().top - 20,
        }, 500);
    }

    $page.on('click', '#importBookButton', function () {
        importBook($(this).attr('data-book-id'));
    });

    $page.on('click', '.search-author-books', function () {
        searchForAuthorBooks($(this).attr('data-author-id'), $(this).attr('data-author-name'));
    });

    function searchForAuthorBooks(authorId, authorName, page) {
        page = page || 1;

        if (!authorId) {
            $bookSearch.val(authorName);
            hidePreview();
            hideResults();
            $searchButton.trigger('click');
            return;
        }

        const perPage = 50;
        const requestId = ++searchRequestId;

        currentAuthorSearch = {
            authorId: authorId,
            authorName: authorName,
            page: page,
            perPage: perPage,
            hasMore: false,
        };

        showLoading();
        hideError();
        hideResults();
        hidePreview();

        post(urls.search, {
            author_id: authorId,
            page: page,
            per_page: perPage,
        })
            .done(function (data) {
                if (requestId !== searchRequestId) {
                    return;
                }

                if (data.success && data.books && data.books.length > 0) {
                    $bookSearch.val(authorName + ' (author)');
                    displaySearchResults(data.books, {
                        page: data.page || page,
                        has_more: data.has_more !== undefined ? data.has_more : false,
                    });
                } else {
                    showError(data.error || 'No books found by ' + authorName + '.');
                }
            })
            .fail(function () {
                if (requestId !== searchRequestId) {
                    return;
                }
                showError('Failed to search for books. Please try again.');
            })
            .always(function () {
                if (requestId === searchRequestId) {
                    hideLoading();
                }
            });
    }

    $prevPageButton.on('click', function () {
        if (currentAuthorSearch.authorId && currentAuthorSearch.page > 1) {
            searchForAuthorBooks(
                currentAuthorSearch.authorId,
                currentAuthorSearch.authorName,
                currentAuthorSearch.page - 1
            );
        }
    });

    $nextPageButton.on('click', function () {
        if (currentAuthorSearch.authorId && currentAuthorSearch.hasMore) {
            searchForAuthorBooks(
                currentAuthorSearch.authorId,
                currentAuthorSearch.authorName,
                currentAuthorSearch.page + 1
            );
        }
    });

    function importBook(bookId) {
        const $importButton = $('#importBookButton');
        const originalText = $importButton.html();

        $importButton.prop('disabled', true);
        $importButton.html('<span class="spinner-border spinner-border-sm me-2"></span>Importing...');

        post(urls.import, { book_id: bookId })
            .done(function (data) {
                if (data.success) {
                    if (data.action === 'created' || data.action === 'updated') {
                        updateBookBadge(true, data.span_id);
                    }

                    if (data.author) {
                        updateAuthorSpanBadge(data.author.wikidata_id, true, data.author.span_id);
                        if (data.author.connection_id) {
                            updateAuthorConnectionBadge(data.author.wikidata_id, true);
                        }
                    }

                    if (data.authors && data.authors.length > 0) {
                        data.authors.forEach(function (author) {
                            updateAuthorSpanBadge(author.wikidata_id, true, author.span_id);
                            if (author.connection_id) {
                                updateAuthorConnectionBadge(author.wikidata_id, true);
                            }
                        });
                    }

                    let message = data.message;
                    if (data.action === 'created' || data.action === 'updated') {
                        message += ' (Span ID: ' + data.span_id + ')';
                    }

                    const alertHtml = '<div class="alert alert-success alert-dismissible fade show" role="alert">' +
                        '<strong>Success!</strong> ' + escapeHtml(message) +
                        '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>' +
                        '</div>';
                    $bookPreviewContent.prepend(alertHtml);

                    if (data.action === 'skipped') {
                        $importButton.removeClass('btn-success').addClass('btn-secondary');
                        $importButton.html('<i class="bi bi-check-circle me-2"></i>Already Imported');
                    } else {
                        $importButton.html('<i class="bi bi-check-circle me-2"></i>Imported');
                        setTimeout(function () {
                            $importButton.prop('disabled', false);
                            $importButton.html(originalText);
                        }, 2000);
                    }
                } else {
                    showError(data.error || 'Failed to import book.');
                    $importButton.prop('disabled', false);
                    $importButton.html(originalText);
                }
            })
            .fail(function () {
                showError('Failed to import book. Please try again.');
                $importButton.prop('disabled', false);
                $importButton.html(originalText);
            });
    }

    function updateBookBadge(exists, spanId) {
        const $bookStatus = $('.book-status-badge');
        if (exists) {
            let html = '<span class="badge bg-success me-2">Book Already Imported</span>';
            if (spanId) {
                html += '<a href="/spans/' + escapeHtml(spanId) + '" target="_blank" class="badge bg-info text-decoration-none">View Span</a>';
            }
            $bookStatus.html(html);
        }
    }

    function updateAuthorSpanBadge(wikidataId, exists, spanId) {
        const $badge = $('.author-span-badge[data-author-id="' + wikidataId + '"]');
        if ($badge.length && exists) {
            let html = '<span class="badge bg-success">Span Exists</span>';
            if (spanId) {
                html += ' <a href="/spans/' + escapeHtml(spanId) + '" target="_blank" class="badge bg-info text-decoration-none">View</a>';
            }
            $badge.html(html);
        }
    }

    function updateAuthorConnectionBadge(wikidataId, exists) {
        const $badge = $('.author-connection-badge[data-author-id="' + wikidataId + '"]');
        if ($badge.length && exists) {
            $badge.html('<span class="badge bg-success">Connection Exists</span>');
        }
    }
});

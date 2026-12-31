$(function () {
    const $badges = $('#photo-show-featured-badges');
    if (!$badges.length || !$badges.data('add-url')) {
        return;
    }

    const searchUrl = $badges.data('search-url');
    const addUrl = $badges.data('add-url');
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    let timer = null;
    let request = null;

    function $toggle() {
        return $('#photo-show-feature-add-toggle');
    }

    function $search() {
        return $('#photo-show-feature-search');
    }

    function $query() {
        return $('#photo-show-feature-query');
    }

    function $results() {
        return $('#photo-show-feature-results');
    }

    function $message() {
        return $('#photo-show-feature-message');
    }

    function showMessage(text, kind) {
        $message()
            .removeClass('d-none text-danger text-success')
            .addClass(kind === 'success' ? 'text-success' : 'text-danger')
            .text(text);
    }

    function clearMessage() {
        $message().addClass('d-none').text('');
    }

    function closeSearch() {
        $search().addClass('d-none');
        $toggle().attr('aria-expanded', 'false');
        $results().addClass('d-none').empty();
        $query().val('');
        clearMessage();
    }

    function openSearch() {
        $search().removeClass('d-none');
        $toggle().attr('aria-expanded', 'true');
        $query().trigger('focus');
    }

    function resultRow(item) {
        const $row = $('<div class="list-group-item d-flex align-items-center gap-2 py-2"></div>');
        const $text = $('<div class="flex-grow-1 min-w-0"></div>');
        $text.append($('<div class="fw-semibold text-truncate"></div>').text(item.name));
        if (item.is_placeholder) {
            $text.append($('<div class="text-muted small"></div>').text('Placeholder'));
        }
        const $button = $('<button type="button" class="btn btn-sm btn-outline-primary flex-shrink-0">Add</button>');
        $button.on('click', function () {
            addPerson({ person_id: item.id }, $button);
        });
        $row.append($text, $button);
        return $row;
    }

    function createRow(name) {
        const $row = $('<div class="list-group-item d-flex align-items-center gap-2 py-2"></div>');
        const $text = $('<div class="flex-grow-1 min-w-0"></div>');
        $text.append($('<div class="fw-semibold text-truncate"></div>').text(name));
        $text.append($('<div class="text-muted small"></div>').text('Create as placeholder'));
        const $button = $('<button type="button" class="btn btn-sm btn-outline-primary flex-shrink-0">Add</button>');
        $button.on('click', function () {
            addPerson({ name: name }, $button);
        });
        $row.append($text, $button);
        return $row;
    }

    function renderResults(response) {
        const items = response.results || [];
        const query = $.trim(response.query || $query().val());
        $results().empty();

        items.forEach(function (item) {
            $results().append(resultRow(item));
        });

        if (response.can_create && query) {
            $results().append(createRow(query));
        }

        if (!$results().children().length) {
            $results().append($('<div class="list-group-item text-muted small"></div>').text('No matches'));
        }

        $results().removeClass('d-none');
    }

    function addPerson(payload, $button) {
        $button.prop('disabled', true);
        clearMessage();
        $.ajax({
            url: addUrl,
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            data: payload
        }).done(function (response) {
            const $current = $('#photo-show-featured-badges');
            $current.replaceWith(response.badges);
            bindBadgeEvents();
            openSearch();
            showMessage(response.created_placeholder ? 'Placeholder person added.' : 'Person added.', 'success');
        }).fail(function (xhr) {
            const data = xhr.responseJSON || {};
            if (data.results && data.results.length) {
                renderResults({
                    results: data.results,
                    can_create: false,
                    query: $query().val()
                });
            }
            showMessage(data.message || 'Could not add that person.', 'danger');
            $button.prop('disabled', false);
        });
    }

    function searchPeople() {
        const term = $.trim($query().val());
        clearMessage();
        if (timer) {
            clearTimeout(timer);
        }
        if (request) {
            request.abort();
            request = null;
        }
        if (!term) {
            $results().addClass('d-none').empty();
            return;
        }
        timer = setTimeout(function () {
            request = $.ajax({
                url: searchUrl,
                method: 'GET',
                dataType: 'json',
                data: { q: term }
            }).done(function (response) {
                renderResults(response);
            }).fail(function (xhr) {
                if (xhr.statusText === 'abort') {
                    return;
                }
                showMessage('Search failed.', 'danger');
            });
        }, 300);
    }

    function bindBadgeEvents() {
        $toggle().off('click.photoFeature').on('click.photoFeature', function (event) {
            event.preventDefault();
            event.stopPropagation();
            if ($search().hasClass('d-none')) {
                openSearch();
            } else {
                closeSearch();
            }
        });

        $query().off('input.photoFeature').on('input.photoFeature', searchPeople);

        $search().off('click.photoFeature').on('click.photoFeature', function (event) {
            event.stopPropagation();
        });
    }

    bindBadgeEvents();

    $(document).off('click.photoFeature').on('click.photoFeature', function () {
        if (!$search().hasClass('d-none')) {
            closeSearch();
        }
    });
});

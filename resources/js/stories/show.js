$(function () {
    const $search = $('#story-feature-search');
    if (!$search.length) {
        return;
    }

    const searchUrl = $search.data('search-url');
    const addUrl = $search.data('add-url');
    const $query = $('#story-feature-query');
    const $results = $('#story-feature-results');
    const $message = $('#story-feature-message');
    const $cards = $('#story-feature-cards');
    const $empty = $('#story-feature-empty');
    let timer = null;
    let request = null;

    const csrfToken = $('meta[name="csrf-token"]').attr('content');

    function showMessage(text, kind) {
        $message
            .removeClass('d-none text-danger text-success')
            .addClass(kind === 'success' ? 'text-success' : 'text-danger')
            .text(text);
    }

    function clearMessage() {
        $message.addClass('d-none').text('');
    }

    function renderResults(items) {
        $results.empty();
        if (!items.length) {
            $results
                .append($('<div class="list-group-item text-muted small"></div>').text('No matches'))
                .removeClass('d-none');
            return;
        }

        items.forEach(function (item) {
            const $row = $('<div class="list-group-item d-flex align-items-center gap-3"></div>');
            const $text = $('<div class="flex-grow-1 min-w-0"></div>');
            $text.append($('<div class="fw-semibold text-truncate"></div>').text(item.name));
            $text.append($('<div class="text-muted small"></div>').text(item.type_name));
            const $button = $('<button type="button" class="btn btn-sm btn-outline-primary flex-shrink-0">Add</button>');
            $button.on('click', function () {
                addItem(item, $button);
            });
            $row.append($text, $button);
            $results.append($row);
        });
        $results.removeClass('d-none');
    }

    function addItem(item, $button) {
        $button.prop('disabled', true);
        clearMessage();
        $.ajax({
            url: addUrl,
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            data: {
                kind: item.kind,
                id: item.id
            }
        }).done(function (response) {
            $cards.removeClass('d-none').append(response.card);
            applySteps(response.steps || []);
            $empty.addClass('d-none');
            $query.val('');
            $results.addClass('d-none').empty();
            showMessage('Added to this story.', 'success');
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.message
                ? xhr.responseJSON.message
                : 'Could not add that to the story.';
            showMessage(message, 'danger');
            $button.prop('disabled', false);
        });
    }

    let dragged = null;

    function renumber() {
        $cards.children('[data-story-step]').each(function (index) {
            $(this).find('.story-step-index').text(index + 1);
        });
    }

    function applySteps(steps) {
        steps.forEach(function (step) {
            const $step = $cards.find('[data-story-step][data-connection-id="' + step.id + '"]');
            if (!$step.length) {
                return;
            }
            $step.attr('data-position', step.position);
            $step.find('.story-step-index').text(step.position);
            $cards.append($step);
        });
    }

    function restoreOrder() {
        const steps = $cards.children('[data-story-step]').get().sort(function (a, b) {
            return Number($(a).attr('data-position')) - Number($(b).attr('data-position'));
        });
        $(steps).appendTo($cards);
        renumber();
    }

    function persistOrder($step) {
        const position = $cards.children('[data-story-step]').index($step) + 1;
        if (position < 1 || position === Number($step.attr('data-position'))) {
            return;
        }
        $.ajax({
            url: $step.find('.story-step-form').data('update-url'),
            method: 'PATCH',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            data: { position: position }
        }).done(function (response) {
            applySteps(response.steps || []);
        }).fail(function () {
            restoreOrder();
            showMessage('Could not save the new order.', 'danger');
        });
    }

    $cards.on('dragstart', '.story-step-handle', function (event) {
        dragged = $(this).closest('[data-story-step]').get(0);
        event.originalEvent.dataTransfer.effectAllowed = 'move';
        event.originalEvent.dataTransfer.setData('text/plain', $(dragged).attr('data-connection-id'));
        $(dragged).addClass('story-step-dragging');
    });

    $cards.on('dragover', function (event) {
        if (!dragged) {
            return;
        }
        event.preventDefault();
        const y = event.originalEvent.clientY;
        let placed = false;
        $cards.children('[data-story-step]').each(function () {
            if (this === dragged) {
                return;
            }
            const rect = this.getBoundingClientRect();
            if (y < rect.top + rect.height / 2) {
                if (this !== dragged.nextElementSibling) {
                    $(this).before(dragged);
                    renumber();
                }
                placed = true;
                return false;
            }
        });
        if (!placed && $cards.children('[data-story-step]').last().get(0) !== dragged) {
            $cards.append(dragged);
            renumber();
        }
    });

    $cards.on('drop', function (event) {
        event.preventDefault();
    });

    $cards.on('dragend', '.story-step-handle', function () {
        if (!dragged) {
            return;
        }
        const $step = $(dragged);
        $step.removeClass('story-step-dragging');
        dragged = null;
        persistOrder($step);
    });

    $cards.on('submit', '.story-step-form', function (event) {
        event.preventDefault();
        const $form = $(this);
        const $step = $form.closest('[data-story-step]');
        const $status = $form.find('.story-step-status');
        const $button = $form.find('button[type="submit"]');
        $button.prop('disabled', true);
        $status.addClass('d-none').text('');
        $.ajax({
            url: $form.data('update-url'),
            method: 'PATCH',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            data: {
                description: $form.find('[name="description"]').val(),
                position: $step.attr('data-position')
            }
        }).done(function (response) {
            applySteps(response.steps || []);
            $status.removeClass('d-none text-danger').addClass('text-success').text('Saved.');
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.message
                ? xhr.responseJSON.message
                : 'Could not save this step.';
            $status.removeClass('d-none text-success').addClass('text-danger').text(message);
        }).always(function () {
            $button.prop('disabled', false);
        });
    });

    $query.on('input', function () {
        const term = $.trim($query.val());
        clearMessage();
        if (timer) {
            clearTimeout(timer);
        }
        if (request) {
            request.abort();
            request = null;
        }
        if (term.length < 2) {
            $results.addClass('d-none').empty();
            return;
        }
        timer = setTimeout(function () {
            request = $.ajax({
                url: searchUrl,
                method: 'GET',
                dataType: 'json',
                data: { q: term }
            }).done(function (response) {
                renderResults(response.results || []);
            }).fail(function (xhr) {
                if (xhr.statusText === 'abort') {
                    return;
                }
                showMessage('Search failed.', 'danger');
            });
        }, 300);
    });
});

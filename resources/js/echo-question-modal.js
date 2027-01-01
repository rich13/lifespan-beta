$(function () {
    const $modal = $('#echoQuestionModal');
    if (!$modal.length) {
        return;
    }

    const modal = window.bootstrap.Modal.getOrCreateInstance($modal[0]);
    const $form = $('#echoQuestionForm');
    const $question = $('#echoQuestionText');
    const $year = $('#echoQuestionYear');
    const $month = $('#echoQuestionMonth');
    const $day = $('#echoQuestionDay');
    const $error = $('#echoQuestionError');
    const $save = $('#echoQuestionSave');
    const $hint = $('#echoQuestionHint');
    const $dateFields = $('#echoQuestionDateFields');
    const $placeFields = $('#echoQuestionPlaceFields');
    const $placeName = $('#echoQuestionPlaceName');
    const $placeId = $('#echoQuestionPlaceId');
    const $placeResults = $('#echoQuestionPlaceResults');
    const $still = $('#echoQuestionStill');
    const $blocked = $('#echoQuestionBlocked');
    const $spanWrap = $('#echoQuestionSpanWrap');
    const $spanLink = $('#echoQuestionSpanLink');
    let saveUrl = null;
    let kind = 'date';
    let side = '';
    let canAnswer = true;
    let yearLocked = false;
    let monthLocked = false;
    let windowFrom = '';
    let windowTo = '';
    let via = '';
    let searchTimer = null;

    function hidePlaceResults() {
        $placeResults.addClass('d-none').empty();
    }

    function resetModal() {
        saveUrl = null;
        kind = 'date';
        side = '';
        canAnswer = true;
        yearLocked = false;
        monthLocked = false;
        windowFrom = '';
        windowTo = '';
        via = '';
        $form[0].reset();
        $year.prop('readOnly', false);
        $month.prop('readOnly', false);
        $hint.removeClass('d-none').text('A year is enough. Add a month and day if you know them.');
        $error.addClass('d-none').text('');
        $year.removeClass('is-invalid');
        $month.removeClass('is-invalid');
        $day.removeClass('is-invalid');
        $placeName.removeClass('is-invalid');
        $save.removeClass('d-none').prop('disabled', false).text('Save');
        $dateFields.removeClass('d-none');
        $placeFields.addClass('d-none');
        $still.addClass('d-none');
        $blocked.addClass('d-none');
        $spanWrap.addClass('d-none');
        $spanLink.attr('href', '#').text('Open this span');
        hidePlaceResults();
    }

    function showError(message) {
        $error.removeClass('d-none').text(message);
    }

    function saveStay(payload) {
        $save.prop('disabled', true).text('Saving...');
        $.ajax({
            url: saveUrl,
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            },
            data: JSON.stringify(payload)
        }).done(function (response) {
            if (response.success) {
                window.location.reload();
                return;
            }

            $save.prop('disabled', false).text('Save');
            showError(response.message || 'Could not save that date.');
        }).fail(function (xhr) {
            $save.prop('disabled', false).text('Save');
            const payload = xhr.responseJSON || {};
            showError(payload.message || 'Could not save that date.');
        });
    }

    $(document).on('click', '.echo-question-answer', function (event) {
        event.preventDefault();
        const $link = $(this);
        resetModal();
        saveUrl = $link.data('save-url');
        kind = $link.data('kind') || 'date';
        side = $link.data('side') || '';
        canAnswer = String($link.attr('data-can-answer')) !== '0';
        windowFrom = $link.data('window-from') || '';
        windowTo = $link.data('window-to') || '';
        via = $link.data('via') || '';
        $question.text($link.data('question') || 'When did this begin?');

        if (!canAnswer) {
            $dateFields.addClass('d-none');
            $placeFields.addClass('d-none');
            $hint.addClass('d-none');
            $save.addClass('d-none');
            $blocked.removeClass('d-none');
            $spanLink
                .attr('href', $link.attr('data-span-url') || $link.attr('href'))
                .text('Open ' + ($link.attr('data-span-name') || 'this span'));
            $spanWrap.removeClass('d-none');
            modal.show();
            return;
        }

        if (kind === 'place') {
            $dateFields.addClass('d-none');
            $placeFields.removeClass('d-none');
            $hint.text('Name the place you were living then.');
            modal.show();
            setTimeout(function () {
                $placeName.trigger('focus');
            }, 150);
            return;
        }

        const knownYear = $link.data('start-year');
        const knownMonth = $link.data('start-month');
        const knownDay = $link.data('start-day');
        if (knownYear) {
            $year.val(knownYear);
        }
        if (knownMonth) {
            $month.val(knownMonth);
        }
        if (knownDay) {
            $day.val(knownDay);
        }
        if (kind !== 'stay' && knownYear && !knownMonth) {
            yearLocked = true;
            $year.prop('readOnly', true);
            $hint.text('The year is already known. Add a month, and a day if you know it.');
        }
        if (kind !== 'stay' && knownYear && knownMonth && !knownDay) {
            yearLocked = true;
            monthLocked = true;
            $year.prop('readOnly', true);
            $month.prop('readOnly', true);
            $hint.text('The month is already known. Add the day.');
        }
        if (kind === 'stay' && side === 'after') {
            $still.removeClass('d-none');
        }
        modal.show();
        setTimeout(function () {
            (monthLocked ? $day : (yearLocked ? $month : $year)).trigger('focus');
        }, 150);
    });

    $placeName.on('input', function () {
        $placeId.val('');
        const query = $.trim($placeName.val());
        window.clearTimeout(searchTimer);

        if (query.length < 2) {
            hidePlaceResults();
            return;
        }

        searchTimer = window.setTimeout(function () {
            $.ajax({
                url: '/explore/echolocation/places',
                method: 'GET',
                data: { q: query },
                headers: { Accept: 'application/json' }
            }).done(function (response) {
                const places = response.places || [];
                $placeResults.empty();

                if (!places.length) {
                    hidePlaceResults();
                    return;
                }

                places.forEach(function (place) {
                    const $item = $('<button type="button" class="list-group-item list-group-item-action"></button>');
                    $item.text(place.name);
                    $item.on('click', function () {
                        $placeId.val(place.id);
                        $placeName.val(place.name);
                        hidePlaceResults();
                    });
                    $placeResults.append($item);
                });

                $placeResults.removeClass('d-none');
            }).fail(function () {
                hidePlaceResults();
            });
        }, 200);
    });

    $still.on('click', function () {
        if (!saveUrl || kind !== 'stay') {
            return;
        }

        saveStay({
            side: side,
            still: true
        });
    });

    $modal.on('hidden.bs.modal', function () {
        resetModal();
    });

    $form.on('submit', function (event) {
        event.preventDefault();
        if (!canAnswer || !saveUrl) {
            return;
        }

        $error.addClass('d-none').text('');

        if (kind === 'place') {
            const placeName = $.trim($placeName.val());
            $placeName.removeClass('is-invalid');
            if (!placeName) {
                $placeName.addClass('is-invalid');
                showError('Please name a place.');
                return;
            }

            $save.prop('disabled', true).text('Saving...');
            $.ajax({
                url: saveUrl,
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                },
                data: JSON.stringify({
                    place_name: placeName,
                    place_id: $placeId.val() || null,
                    window_from: windowFrom,
                    window_to: windowTo || windowFrom,
                    via: via
                })
            }).done(function (response) {
                if (response.success) {
                    window.location.reload();
                    return;
                }

                $save.prop('disabled', false).text('Save');
                showError(response.message || 'Could not save that place.');
            }).fail(function (xhr) {
                $save.prop('disabled', false).text('Save');
                const payload = xhr.responseJSON || {};
                showError(payload.message || 'Could not save that place.');
            });
            return;
        }

        const year = $year.val() ? parseInt($year.val(), 10) : null;
        const month = $month.val() ? parseInt($month.val(), 10) : null;
        const day = $day.val() ? parseInt($day.val(), 10) : null;

        $year.removeClass('is-invalid');
        $month.removeClass('is-invalid');
        $day.removeClass('is-invalid');

        if (!year) {
            $year.addClass('is-invalid');
            showError('Please enter a year.');
            return;
        }

        if (yearLocked && !month) {
            $month.addClass('is-invalid');
            showError('Please add a month.');
            return;
        }

        if (monthLocked && !day) {
            $day.addClass('is-invalid');
            showError('Please add a day.');
            return;
        }

        if (day && !month) {
            $month.addClass('is-invalid');
            showError('Please enter a month if you add a day.');
            return;
        }

        if (kind === 'stay') {
            saveStay({
                side: side,
                year: year,
                month: month,
                day: day
            });
            return;
        }

        $save.prop('disabled', true).text('Saving...');

        $.ajax({
            url: saveUrl,
            method: 'PUT',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
            },
            data: JSON.stringify({
                start_year: year,
                start_month: month,
                start_day: day
            })
        }).done(function (response) {
            if (response.success) {
                window.location.reload();
                return;
            }

            $save.prop('disabled', false).text('Save');
            showError(response.message || 'Could not save that date.');
        }).fail(function (xhr) {
            $save.prop('disabled', false).text('Save');
            const payload = xhr.responseJSON || {};
            const firstError = payload.errors
                ? Object.values(payload.errors)[0]
                : null;
            const message = (firstError && firstError[0])
                || payload.message
                || 'Could not save that date.';
            showError(message);
        });
    });
});

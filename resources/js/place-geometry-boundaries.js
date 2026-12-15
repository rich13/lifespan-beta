$(function () {
    const $find = $('#place-geometry-ohm-find');
    const $panel = $('#place-geometry-ohm');
    if (!$find.length || !$panel.length) {
        return;
    }

    const token = function () {
        return $('meta[name="csrf-token"]').attr('content');
    };

    const setBusy = function (isBusy, label) {
        $find.prop('disabled', isBusy);
        $('#place-geometry-ohm-spinner').toggleClass('d-none', !isBusy);
        if (label) {
            $('#place-geometry-ohm-label').text(label);
        }
    };

    const showMessage = function (message, kind) {
        $panel.removeClass('d-none').empty()
            .append($('<p class="small mb-0"></p>').addClass(kind).text(message));
    };

    const renderChoices = function (payload) {
        $panel.removeClass('d-none').empty();

        if (payload.skipped) {
            const noun = payload.skipped === 1 ? 'boundary was' : 'boundaries were';
            $panel.append(
                $('<p class="small text-muted"></p>').text(payload.skipped + ' OpenHistoricalMap ' + noun + ' left out because the dates are not a full day.')
            );
        }

        if (!payload.boundaries || !payload.boundaries.length) {
            $panel.append($('<p class="small mb-0"></p>').text('OpenHistoricalMap has no dated boundary under this place\'s name.'));
            return;
        }

        payload.boundaries.forEach(function (boundary) {
            const $row = $('<label class="d-flex gap-2 align-items-start mb-2"></label>');
            const $check = $('<input type="checkbox" class="form-check-input mt-1 place-geometry-ohm-choice">')
                .val(boundary.relation_id)
                .prop('checked', !!boundary.selected)
                .prop('disabled', !boundary.enabled);
            const $body = $('<div></div>');
            const $period = $('<div class="fw-semibold"></div>').text(boundary.period);
            if (boundary.url && String(boundary.url).indexOf('https://www.openhistoricalmap.org/relation/') === 0) {
                $period.append(
                    $('<a class="small fw-normal ms-2" target="_blank" rel="noopener"></a>')
                        .attr('href', boundary.url)
                        .text('OpenHistoricalMap')
                );
            }
            $body.append($period);
            $body.append($('<div class="small text-muted"></div>').text(boundary.summary));
            $row.append($check, $body);
            $panel.append($row);
        });

        const $confirm = $('<button type="button" class="btn btn-sm btn-primary" id="place-geometry-ohm-import"></button>')
            .text('Import selected');
        $panel.append($confirm);
    };

    $find.on('click', function () {
        setBusy(true, 'Searching...');
        $panel.removeClass('d-none').empty().append($('<p class="small text-muted mb-0"></p>').text('Searching OpenHistoricalMap...'));

        $.ajax({
            url: $find.data('search-url'),
            method: 'GET',
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token() }
        }).done(function (payload) {
            renderChoices(payload);
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.message
                ? xhr.responseJSON.message
                : 'OpenHistoricalMap could not be searched.';
            showMessage(message, 'text-danger');
        }).always(function () {
            setBusy(false, 'Find earlier boundaries');
        });
    });

    $panel.on('click', '#place-geometry-ohm-import', function () {
        const ids = $panel.find('.place-geometry-ohm-choice:checked:not(:disabled)').map(function () {
            return parseInt($(this).val(), 10);
        }).get();

        if (!ids.length) {
            $panel.find('.place-geometry-ohm-error').remove();
            $panel.append($('<p class="small text-danger place-geometry-ohm-error mb-0"></p>').text('Select a boundary to import.'));
            return;
        }

        const $confirm = $(this);
        $confirm.prop('disabled', true).text('Importing...');

        $.ajax({
            url: $find.data('import-url'),
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({ relation_ids: ids }),
            headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': token() }
        }).done(function () {
            window.location.reload();
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.message
                ? xhr.responseJSON.message
                : 'The boundaries could not be imported.';
            $confirm.prop('disabled', false).text('Import selected');
            $panel.find('.place-geometry-ohm-error').remove();
            $panel.append($('<p class="small text-danger place-geometry-ohm-error mb-0 mt-2"></p>').text(message));
        });
    });
});

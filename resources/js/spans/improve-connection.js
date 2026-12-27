$(function () {
    const $page = $('#improve-connection-page');
    if (!$page.length) {
        return;
    }

    const researchUrl = $page.data('research-url');
    const applyUrl = $page.data('apply-url');
    const csrfToken = $('meta[name="csrf-token"]').attr('content');

    const $reading = $('#connection-stage-reading');
    const $error = $('#connection-stage-error');
    const $empty = $('#connection-stage-empty');
    const $preview = $('#connection-stage-preview');
    const $done = $('#connection-stage-done');

    function escapeHtml(value) {
        return $('<div>').text(value == null ? '' : String(value)).html();
    }

    function showStage($stage) {
        $reading.add($error).add($empty).add($preview).add($done).addClass('d-none');
        $stage.removeClass('d-none');
    }

    function groupPassages(passages) {
        const groups = [];
        passages.forEach(function (passage) {
            const label = passage.section || 'Wikipedia';
            const sourceUrl = passage.source_url || '';
            const key = sourceUrl + '\n' + label;
            const last = groups[groups.length - 1];
            if (last && last.key === key) {
                last.texts.push(passage.text);
                return;
            }
            groups.push({
                key: key,
                label: label,
                source_url: sourceUrl,
                texts: [passage.text]
            });
        });
        return groups;
    }

    function renderPreview(data) {
        const article = data.article || {};
        const articleLabel = article.title
            ? article.title + (article.span_name ? ' (' + article.span_name + ')' : '')
            : 'Wikipedia';
        $('#connection-article-link')
            .attr('href', article.url || '#')
            .text(articleLabel);

        if (data.current_description) {
            $('#connection-current-description').removeClass('d-none');
            $('#connection-current-description-text').text(data.current_description);
        } else {
            $('#connection-current-description').addClass('d-none');
        }

        const passages = Array.isArray(data.passages) ? data.passages : [];
        const passageHtml = groupPassages(passages).map(function (group) {
            return group.texts.map(function (text, index) {
                const last = index === group.texts.length - 1;
                const source = last && group.source_url
                    ? '<footer class="blockquote-footer mt-2"><a href="' + escapeHtml(group.source_url) + '" target="_blank" rel="noopener noreferrer">' + escapeHtml(group.label) + '</a></footer>'
                    : '';
                return '<blockquote class="blockquote border-start border-3 ps-3 ' + (last ? 'mb-3' : 'mb-2') + '">' +
                    '<p class="mb-0">' + escapeHtml(text) + '</p>' + source + '</blockquote>';
            }).join('');
        }).join('');
        $('#connection-passages').html(passageHtml);

        const suggestions = Array.isArray(data.suggestions) ? data.suggestions : [];
        if (suggestions.length === 0) {
            $('#connection-suggestions').html('<li class="list-group-item text-muted">No other spans were named in those passages.</li>');
        } else {
            $('#connection-suggestions').html(suggestions.map(function (suggestion) {
                const type = suggestion.span_type
                    ? '<span class="badge bg-secondary ms-2">' + escapeHtml(suggestion.span_type) + '</span>'
                    : '';
                const detail = suggestion.detail
                    ? '<div class="small text-muted mt-1">' + escapeHtml(suggestion.detail) + '</div>'
                    : '';
                return '<li class="list-group-item"><strong>' + escapeHtml(suggestion.name) + '</strong>' + type + detail + '</li>';
            }).join(''));
        }

        $('#connection-save-error').addClass('d-none').text('');
        showStage($preview);
    }

    function renderEmpty(data) {
        const article = data.article || {};
        $('#connection-empty-message').text(data.message || 'The article does not discuss this connection.');
        if (article.url) {
            $('#connection-empty-article')
                .attr('href', article.url)
                .text(article.title || article.url)
                .removeClass('d-none');
        } else {
            $('#connection-empty-article').addClass('d-none');
        }
        showStage($empty);
    }

    function readArticle() {
        showStage($reading);
        $.ajax({
            url: researchUrl,
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrfToken },
            dataType: 'json'
        }).done(function (data) {
            if (!data || data.success === false) {
                $('#connection-error-message').text((data && data.error) || 'The article could not be read.');
                showStage($error);
                return;
            }
            if (data.empty || !data.description) {
                renderEmpty(data);
                return;
            }
            renderPreview(data);
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.error
                ? xhr.responseJSON.error
                : 'The article could not be read.';
            $('#connection-error-message').text(message);
            showStage($error);
        });
    }

    function saveDescription() {
        const $button = $('#connection-save-btn');
        $button.prop('disabled', true);
        $('#connection-save-error').addClass('d-none').text('');
        $.ajax({
            url: applyUrl,
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrfToken },
            dataType: 'json'
        }).done(function (data) {
            if (!data || data.success === false) {
                $('#connection-save-error').removeClass('d-none').text((data && data.error) || 'The description could not be saved.');
                $button.prop('disabled', false);
                return;
            }
            showStage($done);
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.error
                ? xhr.responseJSON.error
                : 'The description could not be saved.';
            $('#connection-save-error').removeClass('d-none').text(message);
            $button.prop('disabled', false);
        });
    }

    $('#connection-retry-btn, #connection-empty-retry-btn, #connection-preview-retry-btn').on('click', readArticle);
    $('#connection-save-btn').on('click', saveDescription);

    readArticle();
});

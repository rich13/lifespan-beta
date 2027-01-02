$(function () {
    const $page = $('#create-span-page');
    if (!$page.length) {
        return;
    }

    const lookupUrl = $page.data('youtube-lookup-url');
    const storeUrl = $page.data('youtube-store-url');
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    let preview = null;

    function showStage(stage, badge) {
        $('.create-stage').removeClass('is-active');
        $('#stage-' + stage).addClass('is-active');
        $('#stage-badge').text(badge);
    }

    function escapeHtml(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function ajaxErrorMessage(xhr, fallback) {
        const json = xhr.responseJSON || {};
        if (json.error) {
            return json.error;
        }
        if (json.errors) {
            const first = Object.values(json.errors)[0];
            if (Array.isArray(first) && first.length) {
                return first[0];
            }
        }
        if (json.message) {
            return json.message;
        }
        return fallback;
    }

    function updateContext(name, summary) {
        $('#context-name').text(name || 'Not chosen yet');
        $('#context-type').text('thing');
        $('#context-hint').text('None');
        $('#context-summary').text(summary || 'Paste a YouTube link to start.');
    }

    function resetLinkForm() {
        preview = null;
        $('#create-link-url').val('').removeClass('is-invalid');
        $('#create-link-error').addClass('d-none').text('');
        $('#create-link-preview-error').addClass('d-none').text('');
        $('#create-link-existing').addClass('d-none').empty();
        $('#create-link-thumb-wrap').addClass('d-none');
        $('#create-link-thumb').attr('src', '');
        $('#create-link-name').val('');
        $('#create-link-channel').text('');
        $('#create-link-id').text('');
        $('#create-link-date').text('');
        $('#create-link-uploaded').text('');
        $('#create-link-store-btn').removeClass('d-none').html('<i class="bi bi-check-circle me-1"></i>Create span');
        $('#create-link-existing-btn').addClass('d-none').attr('href', '#');
    }

    $('#prompt-link-btn').on('click', function () {
        resetLinkForm();
        updateContext('', 'Paste a YouTube link to start.');
        showStage('link', 'Link');
        $('#create-link-url').trigger('focus');
    });

    $('#create-link-back-btn').on('click', function () {
        resetLinkForm();
        updateContext('', 'Enter a name to start.');
        showStage('prompt', 'Start');
    });

    $('#create-link-preview-back-btn').on('click', function () {
        preview = null;
        $('#create-link-preview-error').addClass('d-none').text('');
        updateContext('', 'Paste a YouTube link to start.');
        showStage('link', 'Link');
        $('#create-link-url').trigger('focus');
    });

    $('#create-link-lookup-btn').on('click', function () {
        const $btn = $(this);
        const original = $btn.html();
        const url = $('#create-link-url').val().trim();
        $('#create-link-error').addClass('d-none').text('');
        $('#create-link-url').removeClass('is-invalid');

        if (!url) {
            $('#create-link-url').addClass('is-invalid');
            $('#create-link-error').removeClass('d-none').text('Paste a YouTube video link.');
            return;
        }

        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Looking up…');

        $.ajax({
            url: lookupUrl,
            method: 'POST',
            data: {
                url: url,
                _token: csrfToken
            },
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            success: function (response) {
                $btn.prop('disabled', false).html(original);
                preview = response;
                $('#create-link-name').val(response.title || '');
                $('#create-link-channel').text(response.channel_name || 'Unknown channel');
                $('#create-link-id').text(response.youtube_id || '');
                if (response.guessed_date_label) {
                    const source = response.guessed_date_source_label ? ' (from ' + response.guessed_date_source_label + ')' : '';
                    $('#create-link-date').text(response.guessed_date_label + source);
                } else {
                    $('#create-link-date').text('No capture date found');
                }
                $('#create-link-uploaded').text(response.youtube_uploaded_label || 'Unknown');
                if (response.thumbnail_url) {
                    $('#create-link-thumb').attr('src', response.thumbnail_url).attr('alt', response.title || 'YouTube thumbnail');
                    $('#create-link-thumb-wrap').removeClass('d-none');
                } else {
                    $('#create-link-thumb-wrap').addClass('d-none');
                }

                if (response.existing_span) {
                    $('#create-link-existing')
                        .removeClass('d-none')
                        .html('This video is already a span: <a href="' + escapeHtml(response.existing_span.url) + '">' + escapeHtml(response.existing_span.name) + '</a>.');
                    $('#create-link-existing-btn').removeClass('d-none').attr('href', response.existing_span.url);
                    if (response.existing_span.can_apply_guessed_date) {
                        $('#create-link-store-btn').removeClass('d-none').html('<i class="bi bi-check-circle me-1"></i>Add guessed date');
                        updateContext(response.existing_span.name, 'This YouTube video is already in Lifespan. A guessed capture date can be added.');
                    } else {
                        $('#create-link-store-btn').addClass('d-none');
                        updateContext(response.existing_span.name, 'This YouTube video is already in Lifespan.');
                    }
                } else {
                    $('#create-link-existing').addClass('d-none').empty();
                    $('#create-link-store-btn').removeClass('d-none').html('<i class="bi bi-check-circle me-1"></i>Create span');
                    $('#create-link-existing-btn').addClass('d-none');
                    updateContext(response.title || '', response.guessed_date_label
                        ? 'YouTube video. Guessed date: ' + response.guessed_date_label + '.'
                        : 'YouTube video. No capture date found yet.');
                }

                showStage('link-preview', 'Preview');
            },
            error: function (xhr) {
                $btn.prop('disabled', false).html(original);
                $('#create-link-url').addClass('is-invalid');
                $('#create-link-error').removeClass('d-none').text(ajaxErrorMessage(xhr, 'Could not look up that link.'));
            }
        });
    });

    $('#create-link-store-btn').on('click', function () {
        const $btn = $(this);
        const original = $btn.html();
        const name = $('#create-link-name').val().trim();
        $('#create-link-preview-error').addClass('d-none').text('');

        if (!preview || !preview.youtube_url) {
            $('#create-link-preview-error').removeClass('d-none').text('Look up a YouTube link first.');
            return;
        }

        const applyingGuessedDate = Boolean(preview.existing_span && preview.existing_span.can_apply_guessed_date);
        if (!applyingGuessedDate && !name) {
            $('#create-link-name').addClass('is-invalid');
            $('#create-link-preview-error').removeClass('d-none').text('Enter a name for this video.');
            return;
        }

        $('#create-link-name').removeClass('is-invalid');
        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>' + (applyingGuessedDate ? 'Updating…' : 'Creating…'));

        $.ajax({
            url: storeUrl,
            method: 'POST',
            data: {
                url: preview.youtube_url,
                name: name,
                _token: csrfToken
            },
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json'
            },
            success: function (response) {
                if (response.span_url) {
                    window.location.href = response.span_url;
                    return;
                }
                $btn.prop('disabled', false).html(original);
                $('#create-link-preview-error').removeClass('d-none').text('The video span was not created.');
            },
            error: function (xhr) {
                $btn.prop('disabled', false).html(original);
                $('#create-link-preview-error').removeClass('d-none').text(ajaxErrorMessage(xhr, 'Failed to create the video span.'));
            }
        });
    });
});

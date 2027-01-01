import { bindImprovePreviewNearMisses, renderImprovePreviewHtml } from '../spans/improve-preview';
import { notesHaveFilledTemplateContent } from './notes-template';

$(function () {
    const $pane = $('#magic-spanner-pane');
    if (!$pane.length) {
        return;
    }

    const magicUrl = $pane.data('magic-url');
    const previewUrl = $pane.data('preview-url');
    const applyUrl = $pane.data('apply-url');
    const showUrl = $pane.data('show-url');
    const dateExploreBase = $pane.data('date-explore-base') || '/date';
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    let hasNotes = String($pane.data('has-notes')) === '1';

    const $runBtn = $('#magic-spanner-run-btn');
    const $applyBtn = $('#magic-spanner-apply-btn');
    const $status = $('#magic-spanner-status');
    const $preview = $('#magic-spanner-preview');
    const $error = $('#magic-spanner-error');
    const $applyStatus = $('#magic-spanner-apply-status');
    const $applyError = $('#magic-spanner-apply-error');

    let aiYaml = null;
    let running = false;
    let nearMissAcceptances = [];

    function showError(message) {
        $error.removeClass('d-none').text(message || 'Magic spanner could not read these notes.');
        $status.addClass('d-none').empty();
    }

    function clearError() {
        $error.addClass('d-none').empty();
        $applyError.addClass('d-none').empty();
        $applyStatus.addClass('d-none').empty();
    }

    function applyErrorMessage(xhr, fallback) {
        const payload = xhr && xhr.responseJSON ? xhr.responseJSON : null;
        if (payload && payload.error) {
            return payload.error;
        }
        if (payload && payload.message) {
            return payload.message;
        }
        return fallback;
    }

    function setRunning(isRunning) {
        running = isRunning;
        $runBtn.prop('disabled', isRunning || !hasNotes);
        if (isRunning) {
            $applyBtn.addClass('d-none');
            $preview.empty();
            $status.removeClass('d-none').html(
                '<div class="text-center py-4">' +
                    '<div class="spinner-border text-primary mb-2" role="status"><span class="visually-hidden">Loading...</span></div>' +
                    '<p class="text-muted mb-0">Reading the notes and preparing a preview…</p>' +
                '</div>'
            );
        }
    }

    function showPreview(response) {
        if (response.yaml) {
            aiYaml = response.yaml;
        }
        $preview.html(renderImprovePreviewHtml(response, dateExploreBase));
        bindImprovePreviewNearMisses($preview, {
            onUse: function (acceptance) {
                nearMissAcceptances.push(acceptance);
                setRunning(true);
                loadPreview();
            }
        });
        $applyBtn.removeClass('d-none');
    }

    function loadPreview() {
        $.ajax({
            url: previewUrl,
            method: 'POST',
            data: {
                ai_yaml: aiYaml,
                near_miss_acceptances: nearMissAcceptances,
                _token: csrfToken
            },
            success: function (response) {
                setRunning(false);
                if (response.success) {
                    $status.addClass('d-none').empty();
                    showPreview(response);
                } else {
                    showError(response.error || 'Failed to generate preview.');
                }
            },
            error: function (xhr) {
                setRunning(false);
                const message = (xhr.responseJSON && xhr.responseJSON.error)
                    ? xhr.responseJSON.error
                    : 'Failed to generate preview.';
                showError(message);
            }
        });
    }

    function runMagicSpanner() {
        if (running || !hasNotes) {
            return;
        }

        clearError();
        aiYaml = null;
        nearMissAcceptances = [];
        setRunning(true);

        $.ajax({
            url: magicUrl,
            method: 'POST',
            data: {
                _token: csrfToken
            },
            success: function (response) {
                if (response.success && response.yaml) {
                    aiYaml = response.yaml;
                    loadPreview();
                } else {
                    setRunning(false);
                    showError(response.error || 'Magic spanner returned no usable data.');
                }
            },
            error: function (xhr) {
                setRunning(false);
                const message = (xhr.responseJSON && xhr.responseJSON.error)
                    ? xhr.responseJSON.error
                    : 'Failed to read the notes.';
                showError(message);
            }
        });
    }

    function applyMagicSpanner() {
        if (!aiYaml) {
            return;
        }

        const originalHtml = $applyBtn.html();
        clearError();
        $applyBtn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Applying…');

        $.ajax({
            url: applyUrl,
            method: 'POST',
            timeout: 70000,
            data: {
                ai_yaml: aiYaml,
                near_miss_acceptances: nearMissAcceptances,
                _token: csrfToken
            },
            success: function (response) {
                if (response.success) {
                    $applyStatus.removeClass('d-none').text('The suggested spans and connections have been applied.');
                    window.setTimeout(function () {
                        window.location.href = showUrl;
                    }, 1200);
                } else {
                    $applyBtn.prop('disabled', false).html(originalHtml);
                    $applyError.removeClass('d-none').text(response.error || 'Failed to apply the preview.');
                }
            },
            error: function (xhr) {
                $applyBtn.prop('disabled', false).html(originalHtml);
                const fallback = xhr.statusText === 'timeout'
                    ? 'Applying the preview took too long. Please try again.'
                    : 'Failed to apply the preview.';
                $applyError.removeClass('d-none').text(applyErrorMessage(xhr, fallback));
            }
        });
    }

    $(document).on('research:notes-saved', function (event, notes) {
        hasNotes = notesHaveFilledTemplateContent(notes);
        $pane.attr('data-has-notes', hasNotes ? '1' : '0');
        $runBtn.prop('disabled', running || !hasNotes);
        if (hasNotes) {
            $('#magic-spanner-needs-notes').addClass('d-none');
        } else {
            $('#magic-spanner-needs-notes').removeClass('d-none');
        }
    });

    $runBtn.on('click', function () {
        runMagicSpanner();
    });

    $applyBtn.on('click', function () {
        applyMagicSpanner();
    });
});

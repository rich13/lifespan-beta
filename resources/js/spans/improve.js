$(function () {
    const $page = $('#improve-span-page');
    if (!$page.length) {
        return;
    }

    const spanName = $page.data('span-name');
    const spanType = $page.data('span-type');
    let existingYaml = '';
    try {
        existingYaml = JSON.parse($('#improve-existing-yaml').text() || '""') || '';
    } catch (e) {
        existingYaml = '';
    }
    const aiImproveUrl = $page.data('ai-improve-url');
    const identifyUrl = $page.data('identify-url');
    const wikipediaUrl = $page.data('wikipedia-url');
    const previewUrl = $page.data('preview-url');
    const applyUrl = $page.data('apply-url');
    const showUrl = $page.data('show-url');
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    const dateExploreBase = $page.data('date-explore-base') || '/date';

    let aiYaml = null;
    let disambiguation = '';
    let candidates = [];
    let wikipedia = [];

    const stageLabels = {
        identifying: 'Identifying',
        confirm: 'Confirm',
        researching: 'Researching',
        error: 'Error',
        preview: 'Preview',
        done: 'Done'
    };

    function showStage(stage) {
        $('.improve-stage').removeClass('is-active');
        $('#stage-' + stage).addClass('is-active');
        $('#stage-badge').text(stageLabels[stage] || stage);
        if (stage === 'confirm' || stage === 'preview' || stage === 'error' || stage === 'researching') {
            $('#steer-card').removeClass('d-none');
        }
    }

    function escapeHtml(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function currentHint() {
        if ($('#stage-confirm').hasClass('is-active')) {
            return $('#confirm-hint').val().trim();
        }
        if (!$('#steer-card').hasClass('d-none')) {
            return $('#steer-hint').val().trim();
        }
        return disambiguation;
    }

    function setHint(hint) {
        disambiguation = (hint || '').trim().slice(0, 500);
        $('#confirm-hint').val(disambiguation);
        $('#steer-hint').val(disambiguation);
        $('#context-hint').text(disambiguation || 'None');
    }

    function wikipediaHint(result) {
        const description = ((result && result.description) || '').trim();
        if (description) {
            return description.slice(0, 500);
        }
        const title = ((result && result.title) || '').trim();
        if (title && title.toLowerCase() !== String(spanName).toLowerCase()) {
            return title.slice(0, 500);
        }
        return title.slice(0, 500);
    }

    function iconClass(category, typeId) {
        if (typeof window.lifespanBootstrapIconSuffix === 'function') {
            return 'bi bi-' + window.lifespanBootstrapIconSuffix(category, typeId);
        }
        return 'bi bi-box';
    }

    function spanBtnClass(typeId, state) {
        return state === 'placeholder' ? 'btn-placeholder' : ('btn-' + (typeId || 'person'));
    }

    function actionBadge(action) {
        const isCreate = action === 'create';
        const badgeClass = isCreate ? 'bg-success' : (action === 'update' ? 'bg-primary' : 'bg-info');
        const badgeLabel = isCreate ? 'Create' : (action === 'update' ? 'Update' : 'Link');
        return '<span class="badge ' + badgeClass + ' improve-action-badge">' + badgeLabel + '</span>';
    }

    function dateExploreUrl(link) {
        return dateExploreBase + '/' + encodeURIComponent(link);
    }

    function renderDateButtons(card) {
        if (!card.start) {
            return '';
        }

        const preposition = card.date_preposition || 'from';
        let html = '<button type="button" class="btn inactive">' + escapeHtml(preposition) + '</button>';
        html += '<a href="' + escapeHtml(dateExploreUrl(card.start.link)) + '" class="btn btn-outline-date">';
        html += escapeHtml(card.start.label) + '</a>';

        if (card.end) {
            html += '<button type="button" class="btn inactive">to</button>';
            html += '<a href="' + escapeHtml(dateExploreUrl(card.end.link)) + '" class="btn btn-outline-date">';
            html += escapeHtml(card.end.label) + '</a>';
        }

        return html;
    }

    function renderNotes(notes) {
        if (!notes || !notes.length) {
            return '';
        }
        let html = '<ul class="improve-effect-notes">';
        notes.forEach(function (note) {
            html += '<li>' + escapeHtml(note) + '</li>';
        });
        html += '</ul>';
        return html;
    }

    function renderSubjectCard(item) {
        const card = item.card || {};
        const span = card.span || {
            name: item.name,
            type: item.type,
            state: 'complete',
            url: item.url,
            icon: null
        };
        const icon = span.icon
            ? ('bi bi-' + span.icon)
            : iconClass('span', span.type);
        const nameBtn = span.url
            ? '<a href="' + escapeHtml(span.url) + '" class="btn ' + spanBtnClass(span.type, span.state) + ' text-start">' + escapeHtml(span.name) + '</a>'
            : '<button type="button" class="btn ' + spanBtnClass(span.type, span.state) + ' text-start">' + escapeHtml(span.name) + '</button>';
        const iconBtn = span.url
            ? '<a href="' + escapeHtml(span.url) + '" class="btn btn-outline-' + escapeHtml(span.type || 'person') + ' improve-icon-btn"><i class="' + icon + '"></i></a>'
            : '<button type="button" class="btn btn-outline-' + escapeHtml(span.type || 'person') + ' improve-icon-btn"><i class="' + icon + '"></i></button>';

        let html = '<div class="interactive-card-base mb-2 position-relative">';
        html += actionBadge(item.action || 'update');
        html += '<div class="btn-group btn-group-sm" role="group">';
        html += iconBtn + nameBtn;

        if (card.start) {
            if (span.type === 'person') {
                if (card.end) {
                    html += '<button type="button" class="btn inactive">lived from</button>';
                    html += '<a href="' + escapeHtml(dateExploreUrl(card.start.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.start.label) + '</a>';
                    html += '<button type="button" class="btn inactive">to</button>';
                    html += '<a href="' + escapeHtml(dateExploreUrl(card.end.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.end.label) + '</a>';
                } else {
                    html += '<button type="button" class="btn inactive">was born</button>';
                    html += '<a href="' + escapeHtml(dateExploreUrl(card.start.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.start.label) + '</a>';
                }
            } else {
                html += renderDateButtons(card);
            }
        }

        html += '</div></div>';

        if (item.changes && item.changes.length) {
            html += renderNotes(item.changes);
        } else {
            html += '<p class="small text-muted mb-2">No direct field changes on this span. Connection changes are listed below.</p>';
        }

        return html;
    }

    function renderConnectionCard(item) {
        const card = item.card;
        if (!card || card.kind !== 'connection') {
            return renderLegacyEffectCard(item);
        }

        const subject = card.subject || {};
        const predicate = card.predicate || {};
        const object = card.object || {};
        const connectionIcon = predicate.icon
            ? ('bi bi-' + predicate.icon)
            : iconClass('connection', predicate.type_id);

        let html = '<div class="interactive-card-base mb-2 position-relative">';
        html += actionBadge(card.action || item.action || 'link');
        html += '<div class="btn-group btn-group-sm" role="group">';

        if (predicate.url) {
            html += '<a href="' + escapeHtml(predicate.url) + '" class="btn btn-outline-' + escapeHtml(predicate.type_id || 'connection') + ' improve-icon-btn" title="' + escapeHtml(predicate.label || '') + '">';
            html += '<i class="' + connectionIcon + '"></i></a>';
        } else {
            html += '<button type="button" class="btn btn-outline-' + escapeHtml(predicate.type_id || 'connection') + ' improve-icon-btn">';
            html += '<i class="' + connectionIcon + '"></i></button>';
        }

        html += '<a href="' + escapeHtml(subject.url || '#') + '" class="btn ' + spanBtnClass(subject.type, subject.state) + '">';
        html += escapeHtml(subject.name || '') + '</a>';

        if (predicate.url) {
            html += '<a href="' + escapeHtml(predicate.url) + '" class="btn btn-' + escapeHtml(predicate.type_id || 'connection') + '">';
            html += escapeHtml(predicate.label || '') + '</a>';
        } else {
            html += '<button type="button" class="btn btn-' + escapeHtml(predicate.type_id || 'connection') + '">';
            html += escapeHtml(predicate.label || '') + '</button>';
        }

        if (object.url) {
            html += '<a href="' + escapeHtml(object.url) + '" class="btn ' + spanBtnClass(object.type, object.state) + '">';
            html += escapeHtml(object.name || '') + '</a>';
        } else {
            html += '<button type="button" class="btn ' + spanBtnClass(object.type, object.state || 'placeholder') + '">';
            html += escapeHtml(object.name || '') + '</button>';
        }

        html += renderDateButtons(card);
        html += '</div></div>';
        html += renderNotes(card.notes || []);

        return html;
    }

    function renderLegacyEffectCard(item) {
        const isCreate = item.action === 'create';
        const badgeClass = isCreate ? 'bg-success' : (item.action === 'update' ? 'bg-primary' : 'bg-info');
        const badgeLabel = isCreate ? 'Create' : (item.action === 'update' ? 'Update' : 'Link');
        const title = item.url
            ? '<a href="' + escapeHtml(item.url) + '" class="text-decoration-none">' + escapeHtml(item.name) + '</a>'
            : escapeHtml(item.name);

        let html = '<div class="interactive-card-base mb-2">';
        html += '<div class="d-flex justify-content-between align-items-start gap-2 mb-1">';
        html += '<div><strong>' + title + '</strong></div>';
        html += '<span class="badge ' + badgeClass + '">' + badgeLabel + '</span>';
        html += '</div>';
        if (item.changes && item.changes.length) {
            html += renderNotes(item.changes);
        }
        html += '</div>';
        return html;
    }

    function renderSpanEffectCard(item) {
        if (item.role === 'subject') {
            return renderSubjectCard(item);
        }
        return renderConnectionCard(item);
    }

    function displayPreviewContent(previewData) {
        const effects = previewData.span_effects || { updated: [], created: [] };
        const updated = effects.updated || [];
        const created = effects.created || [];
        let content = '';

        content += '<div class="card mb-3 improve-preview-section">';
        content += '<div class="card-header d-flex justify-content-between align-items-center">';
        content += '<h3 class="h6 mb-0"><i class="bi bi-pencil-square me-2 text-primary"></i>Existing spans</h3>';
        content += '<span class="badge bg-primary">' + updated.length + '</span>';
        content += '</div><div class="card-body">';
        if (updated.length === 0) {
            content += '<p class="text-muted mb-0 small">No existing spans will be updated or linked.</p>';
        } else {
            updated.forEach(function (item) {
                content += renderSpanEffectCard(item);
            });
        }
        content += '</div></div>';

        content += '<div class="card mb-3 improve-preview-section">';
        content += '<div class="card-header d-flex justify-content-between align-items-center">';
        content += '<h3 class="h6 mb-0"><i class="bi bi-plus-circle me-2 text-success"></i>New spans</h3>';
        content += '<span class="badge bg-success">' + created.length + '</span>';
        content += '</div><div class="card-body">';
        if (created.length === 0) {
            content += '<p class="text-muted mb-0 small">No new spans will be created.</p>';
        } else {
            created.forEach(function (item) {
                content += renderSpanEffectCard(item);
            });
        }
        content += '</div></div>';

        $('#preview-content').html(content);
    }

    function showError(message) {
        aiYaml = null;
        $('#ai-error-message').text(message || 'AI could not improve this span.');
        showStage('error');
    }

    function renderCandidates() {
        const $list = $('#candidate-list');
        $list.empty();
        candidates.forEach(function (candidate, index) {
            const selected = index === 0 ? ' selected' : '';
            const summary = candidate.summary
                ? '<p class="small text-muted mb-0">' + escapeHtml(candidate.summary) + '</p>'
                : '';
            const hint = candidate.disambiguation
                ? '<p class="small mb-0 mt-1"><span class="text-muted">Hint:</span> ' + escapeHtml(candidate.disambiguation) + '</p>'
                : '';
            const card = $(
                '<button type="button" class="card improve-candidate w-100 text-start mb-2' + selected + '">' +
                    '<div class="card-body py-2">' +
                        '<div class="d-flex justify-content-between align-items-start gap-2">' +
                            '<strong>' + escapeHtml(candidate.name) + '</strong>' +
                            '<span class="badge bg-secondary">' + escapeHtml(candidate.type) + '</span>' +
                        '</div>' +
                        summary +
                        hint +
                    '</div>' +
                '</button>'
            );
            card.on('click', function () {
                $('.improve-candidate').removeClass('selected');
                card.addClass('selected');
                setHint(candidate.disambiguation || candidate.summary || '');
                $('#confirm-summary').text(candidate.summary || '');
            });
            $list.append(card);
        });
    }

    function renderWikipediaMatches() {
        const $wrap = $('#wikipedia-matches');
        const $list = $('#wikipedia-match-list');
        $list.empty();

        const knownHints = {};
        candidates.forEach(function (candidate) {
            const key = ((candidate.disambiguation || candidate.name || '') + '').toLowerCase();
            if (key) {
                knownHints[key] = true;
            }
        });

        const matches = (wikipedia || []).filter(function (result) {
            const title = (result.title || '').trim();
            return title !== '' && !knownHints[title.toLowerCase()];
        }).slice(0, 5);

        if (!matches.length) {
            $wrap.addClass('d-none');
            return;
        }

        $wrap.removeClass('d-none');
        matches.forEach(function (result) {
            const description = result.description
                ? '<p class="small text-muted mb-0">' + escapeHtml(result.description) + '</p>'
                : '';
            const card = $(
                '<button type="button" class="card improve-candidate w-100 text-start mb-2">' +
                    '<div class="card-body py-2">' +
                        '<div class="d-flex justify-content-between align-items-start gap-2">' +
                            '<strong>' + escapeHtml(result.title) + '</strong>' +
                            '<span class="badge bg-light text-dark border">Wikipedia</span>' +
                        '</div>' +
                        description +
                    '</div>' +
                '</button>'
            );
            card.on('click', function () {
                $('.improve-candidate').removeClass('selected');
                card.addClass('selected');
                setHint(wikipediaHint(result));
                $('#confirm-summary').text(result.description || result.title || '');
            });
            $list.append(card);
        });
    }

    function showIdentification(aiResponse, wikiResults) {
        wikipedia = wikiResults || [];
        const suggestion = aiResponse && aiResponse.success ? aiResponse.suggestion : null;

        if (suggestion) {
            candidates = [suggestion].concat(aiResponse.alternatives || []);
            renderCandidates();
            renderWikipediaMatches();
            setHint(suggestion.disambiguation || suggestion.summary || '');
            $('#confirm-summary').text(suggestion.summary || '');
            showStage('confirm');
            return;
        }

        candidates = [];
        $('#candidate-list').empty();
        renderWikipediaMatches();
        const first = wikipedia.find(function (result) {
            return (result.title || '').trim() !== '';
        });
        if (first) {
            setHint(wikipediaHint(first));
            $('#confirm-summary').text(first.description || first.title || '');
            $('#wikipedia-match-list .improve-candidate').first().addClass('selected');
        } else {
            setHint(currentHint());
            $('#confirm-summary').text((aiResponse && aiResponse.error) || 'Pick a hint, then research.');
        }
        showStage('confirm');
    }

    function identify() {
        const hint = currentHint();
        setHint(hint);
        showStage('identifying');

        const wikiQuery = [spanName, hint].filter(Boolean).join(' ');
        let pending = 2;
        let aiResponse = null;
        let wikiResults = [];

        function finishIdentification() {
            pending -= 1;
            if (pending > 0) {
                return;
            }
            showIdentification(aiResponse, wikiResults);
        }

        $.ajax({
            url: identifyUrl,
            method: 'POST',
            data: {
                query: spanName,
                hint: hint,
                _token: csrfToken
            },
            success: function (response) {
                aiResponse = response;
            },
            error: function (xhr) {
                aiResponse = {
                    success: false,
                    error: (xhr.responseJSON && xhr.responseJSON.error)
                        ? xhr.responseJSON.error
                        : 'Failed to identify this.'
                };
            },
            complete: finishIdentification
        });

        $.ajax({
            url: wikipediaUrl,
            method: 'GET',
            data: { query: wikiQuery, limit: 5 },
            success: function (response) {
                if (response.success && response.results) {
                    wikiResults = response.results;
                }
            },
            complete: finishIdentification
        });
    }

    function loadPreview() {
        if (!aiYaml) {
            return;
        }

        showStage('preview');
        $('#preview-content').empty();
        $('#preview-error').addClass('d-none').text('');
        $('#preview-loading').removeClass('d-none');
        $('#preview-actions').addClass('d-none');

        $.ajax({
            url: previewUrl,
            method: 'POST',
            data: {
                ai_yaml: aiYaml,
                _token: csrfToken
            },
            success: function (response) {
                $('#preview-loading').addClass('d-none');
                $('#preview-actions').removeClass('d-none');
                if (response.success) {
                    displayPreviewContent(response);
                } else {
                    $('#preview-error').removeClass('d-none').text(response.error || 'Failed to generate preview.');
                }
            },
            error: function (xhr) {
                $('#preview-loading').addClass('d-none');
                $('#preview-actions').removeClass('d-none');
                const message = (xhr.responseJSON && xhr.responseJSON.error)
                    ? xhr.responseJSON.error
                    : 'Failed to generate preview.';
                $('#preview-error').removeClass('d-none').text(message);
            }
        });
    }

    function startAiProcess() {
        if (!existingYaml) {
            showError('Could not load the existing YAML for this span.');
            return;
        }

        setHint(currentHint());
        showStage('researching');
        $('#researching-span-name').text(spanName);
        if (disambiguation) {
            $('#researching-hint').removeClass('d-none').text('Hint: ' + disambiguation);
        } else {
            $('#researching-hint').addClass('d-none').text('');
        }

        $.ajax({
            url: aiImproveUrl,
            method: 'POST',
            data: {
                name: spanName,
                span_type: spanType,
                yaml: existingYaml,
                disambiguation: disambiguation,
                _token: csrfToken
            },
            success: function (response) {
                if (response.success && response.yaml) {
                    aiYaml = response.yaml;
                    loadPreview();
                } else {
                    showError(response.error || 'AI returned no usable data.');
                }
            },
            error: function (xhr) {
                const message = (xhr.responseJSON && xhr.responseJSON.error)
                    ? xhr.responseJSON.error
                    : 'Failed to generate AI improvements.';
                showError(message);
            }
        });
    }

    function applyImprovements() {
        if (!aiYaml) {
            return;
        }

        const $btn = $('#apply-improve-btn');
        const originalHtml = $btn.html();
        $btn.prop('disabled', true).html('<span class="spinner-border spinner-border-sm me-1"></span>Applying…');

        $.ajax({
            url: applyUrl,
            method: 'POST',
            data: {
                ai_yaml: aiYaml,
                _token: csrfToken
            },
            success: function (response) {
                if (response.success) {
                    showStage('done');
                    window.setTimeout(function () {
                        window.location.href = showUrl;
                    }, 1200);
                } else {
                    $btn.prop('disabled', false).html(originalHtml);
                    alert(response.error || 'Failed to apply improvements.');
                }
            },
            error: function (xhr) {
                $btn.prop('disabled', false).html(originalHtml);
                const message = (xhr.responseJSON && xhr.responseJSON.error)
                    ? xhr.responseJSON.error
                    : 'Failed to apply improvements.';
                alert(message);
            }
        });
    }

    function showConfirmAgain() {
        setHint(currentHint() || disambiguation);
        showStage('confirm');
    }

    $('#research-span-btn').on('click', function () {
        startAiProcess();
    });

    $('#identify-again-btn').on('click', function () {
        identify();
    });

    $('#retry-ai-btn, #retry-ai-error-btn, #steer-research-btn').on('click', function () {
        startAiProcess();
    });

    $('#preview-choose-again-btn, #error-choose-again-btn').on('click', function () {
        showConfirmAgain();
    });

    $('#confirm-hint').on('input', function () {
        setHint($('#confirm-hint').val());
    });

    $('#steer-hint').on('input', function () {
        setHint($('#steer-hint').val());
    });

    $('#apply-improve-btn').on('click', function () {
        applyImprovements();
    });

    identify();
});

import { bindImprovePreviewNearMisses, renderImprovePreviewHtml } from './improve-preview';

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
    let spanContext = {};
    try {
        spanContext = JSON.parse($('#improve-span-context').text() || '{}') || {};
    } catch (e) {
        spanContext = {};
    }
    const spanSubtype = (spanContext.subtype || '').toString().trim();
    const spanDescription = (spanContext.description || '').toString().trim();
    const spanSources = Array.isArray(spanContext.sources) ? spanContext.sources : [];
    const aiImproveUrl = $page.data('ai-improve-url');
    const identifyUrl = $page.data('identify-url');
    const wikipediaUrl = $page.data('wikipedia-url');
    const previewUrl = $page.data('preview-url');
    const applyUrl = $page.data('apply-url');
    const showUrl = $page.data('show-url');
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    const dateExploreBase = $page.data('date-explore-base') || '/date';

    let aiYaml = null;
    let nearMissAcceptances = [];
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

    function wikipediaTitlesFromSources(sources) {
        const titles = [];
        (sources || []).forEach(function (source) {
            const url = typeof source === 'string'
                ? source
                : ((source && source.url) ? String(source.url) : '');
            const match = url.match(/wikipedia\.org\/wiki\/([^?#]+)/i);
            if (!match) {
                return;
            }
            const title = decodeURIComponent(match[1]).replace(/_/g, ' ').trim();
            if (title) {
                titles.push(title);
            }
        });
        return titles;
    }

    function wikipediaQueries(hint) {
        const queries = [];
        wikipediaTitlesFromSources(spanSources).forEach(function (title) {
            queries.push(title);
        });
        if (spanSubtype) {
            queries.push([spanName, spanSubtype, hint].filter(Boolean).join(' '));
        }
        queries.push([spanName, hint].filter(Boolean).join(' '));

        const seen = {};
        return queries.filter(function (query) {
            const key = query.toLowerCase();
            if (!query || seen[key]) {
                return false;
            }
            seen[key] = true;
            return true;
        });
    }

    function searchWikipedia(hint, done) {
        const queries = wikipediaQueries(hint);

        function tryQuery(index) {
            if (index >= queries.length) {
                done([]);
                return;
            }

            $.ajax({
                url: wikipediaUrl,
                method: 'GET',
                data: { query: queries[index], limit: 5 },
                success: function (response) {
                    const results = (response && response.success && response.results) ? response.results : [];
                    if (results.length) {
                        done(results);
                        return;
                    }
                    tryQuery(index + 1);
                },
                error: function () {
                    tryQuery(index + 1);
                }
            });
        }

        tryQuery(0);
    }

    function displayPreviewContent(previewData) {
        if (previewData.yaml) {
            aiYaml = previewData.yaml;
        }
        const $content = $('#preview-content');
        $content.html(renderImprovePreviewHtml(previewData, dateExploreBase));
        bindImprovePreviewNearMisses($content, {
            onUse: function (acceptance) {
                nearMissAcceptances.push(acceptance);
                loadPreview();
            }
        });
    }

    function showError(message) {
        aiYaml = null;
        nearMissAcceptances = [];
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
            const matching = candidates.filter(function (candidate) {
                return String(candidate.type || '') === String(spanType || '');
            });
            if (matching.length) {
                candidates = matching.concat(candidates.filter(function (candidate) {
                    return String(candidate.type || '') !== String(spanType || '');
                }));
            }
            renderCandidates();
            renderWikipediaMatches();
            const chosen = candidates[0] || suggestion;
            if (String(chosen.type || '') !== String(spanType || '') && wikipedia.length) {
                const firstWiki = wikipedia.find(function (result) {
                    return (result.title || '').trim() !== '';
                });
                if (firstWiki) {
                    setHint(wikipediaHint(firstWiki));
                    $('#confirm-summary').text(firstWiki.description || firstWiki.title || '');
                    $('#wikipedia-match-list .improve-candidate').first().addClass('selected');
                    $('#candidate-list .improve-candidate').removeClass('selected');
                    showStage('confirm');
                    return;
                }
            }
            setHint(chosen.disambiguation || chosen.summary || '');
            $('#confirm-summary').text(chosen.summary || '');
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
                span_type: spanType,
                subtype: spanSubtype,
                description: spanDescription.slice(0, 2000),
                sources: spanSources,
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

        searchWikipedia(hint, function (results) {
            wikiResults = results;
            finishIdentification();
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
                near_miss_acceptances: nearMissAcceptances,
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
        nearMissAcceptances = [];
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
                near_miss_acceptances: nearMissAcceptances,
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

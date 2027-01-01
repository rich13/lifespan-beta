function escapeHtml(text) {
    return $('<div>').text(text == null ? '' : String(text)).html();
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

function dateExploreUrl(dateExploreBase, link) {
    return dateExploreBase + '/' + encodeURIComponent(link);
}

function renderDateButtons(card, dateExploreBase) {
    if (!card.start) {
        return '';
    }

    const preposition = card.date_preposition || 'from';
    let html = '<button type="button" class="btn inactive">' + escapeHtml(preposition) + '</button>';
    html += '<a href="' + escapeHtml(dateExploreUrl(dateExploreBase, card.start.link)) + '" class="btn btn-outline-date">';
    html += escapeHtml(card.start.label) + '</a>';

    if (card.end) {
        html += '<button type="button" class="btn inactive">to</button>';
        html += '<a href="' + escapeHtml(dateExploreUrl(dateExploreBase, card.end.link)) + '" class="btn btn-outline-date">';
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

function renderSubjectCard(item, dateExploreBase) {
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
                html += '<a href="' + escapeHtml(dateExploreUrl(dateExploreBase, card.start.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.start.label) + '</a>';
                html += '<button type="button" class="btn inactive">to</button>';
                html += '<a href="' + escapeHtml(dateExploreUrl(dateExploreBase, card.end.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.end.label) + '</a>';
            } else {
                html += '<button type="button" class="btn inactive">was born</button>';
                html += '<a href="' + escapeHtml(dateExploreUrl(dateExploreBase, card.start.link)) + '" class="btn btn-outline-date">' + escapeHtml(card.start.label) + '</a>';
            }
        } else {
            html += renderDateButtons(card, dateExploreBase);
        }
    }

    html += '</div></div>';

    if (item.changes && item.changes.length) {
        html += renderNotes(item.changes);
    } else {
        html += '<p class="small text-muted mb-2">No direct field changes on this span. Connection changes are listed below.</p>';
    }

    html += renderNearMissPrompt(item);

    return html;
}

function renderConnectionCard(item, dateExploreBase) {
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

    html += renderDateButtons(card, dateExploreBase);
    html += '</div></div>';
    html += renderNotes(card.notes || []);
    html += renderNearMissPrompt(item);

    return html;
}

function renderLegacyEffectCard(item) {
    const isCreate = item.action === 'create';
    const badgeClass = isCreate ? 'bg-success' : (item.action === 'update' ? 'bg-primary' : 'bg-info');
    const badgeLabel = isCreate ? 'Create' : (item.action === 'update' ? 'Update' : 'Link');
    const title = item.url
        ? '<a href="' + escapeHtml(item.url) + '" class="' + (window.lifespanSpanLinkClass ? window.lifespanSpanLinkClass(item.state, 'text-decoration-none') : 'text-decoration-none') + '">' + escapeHtml(item.name) + '</a>'
        : escapeHtml(item.name);

    let html = '<div class="interactive-card-base mb-2">';
    html += '<div class="d-flex justify-content-between align-items-start gap-2 mb-1">';
    html += '<div><strong>' + title + '</strong></div>';
    html += '<span class="badge ' + badgeClass + '">' + badgeLabel + '</span>';
    html += '</div>';
    if (item.changes && item.changes.length) {
        html += renderNotes(item.changes);
    }
    html += renderNearMissPrompt(item);
    html += '</div>';
    return html;
}

function renderNearMissPrompt(item) {
    const misses = item && item.near_misses ? item.near_misses : [];
    if (!misses.length || (item.action && item.action !== 'create')) {
        return '';
    }

    const question = misses.length === 1
        ? ('Do you mean ' + misses[0].name + '?')
        : 'Do you mean one of these?';

    let html = '<div class="improve-near-miss alert alert-warning py-2 px-3 mb-2">';
    html += '<p class="mb-2">' + escapeHtml(question) + '</p>';
    html += '<div class="d-flex flex-wrap gap-2">';
    misses.forEach(function (miss) {
        html += '<button type="button" class="btn btn-sm btn-outline-primary improve-near-miss-use"';
        html += ' data-proposed-name="' + escapeHtml(item.name || '') + '"';
        html += ' data-proposed-type="' + escapeHtml(item.type || '') + '"';
        html += ' data-span-id="' + escapeHtml(miss.id || '') + '">';
        html += 'Use ' + escapeHtml(miss.name || '') + '</button>';
    });
    html += '<button type="button" class="btn btn-sm btn-outline-secondary improve-near-miss-keep">Keep ' + escapeHtml(item.name || '') + '</button>';
    html += '</div></div>';

    return html;
}

export function bindImprovePreviewNearMisses($root, handlers) {
    $root.off('click.improveNearMiss');
    $root.on('click.improveNearMiss', '.improve-near-miss-use', function () {
        const $btn = $(this);
        if (handlers && typeof handlers.onUse === 'function') {
            handlers.onUse({
                name: $btn.attr('data-proposed-name') || '',
                type: $btn.attr('data-proposed-type') || '',
                span_id: $btn.attr('data-span-id') || ''
            });
        }
    });
    $root.on('click.improveNearMiss', '.improve-near-miss-keep', function () {
        $(this).closest('.improve-near-miss').addClass('d-none');
    });
}

function renderSpanEffectCard(item, dateExploreBase) {
    if (item.role === 'subject') {
        return renderSubjectCard(item, dateExploreBase);
    }
    return renderConnectionCard(item, dateExploreBase);
}

export function renderImprovePreviewHtml(previewData, dateExploreBase) {
    const base = dateExploreBase || '/date';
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
            content += renderSpanEffectCard(item, base);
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
            content += renderSpanEffectCard(item, base);
        });
    }
    content += '</div></div>';

    return content;
}

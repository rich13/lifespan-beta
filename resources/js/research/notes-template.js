function templateData() {
    const $data = $('#notes-template-data');
    if (!$data.length) {
        return null;
    }

    try {
        return JSON.parse($data.text());
    } catch (e) {
        return null;
    }
}

function stripComments(text) {
    return String(text || '').replace(/<!--[\s\S]*?-->/g, '');
}

function hasUnfilledPlaceholder(line) {
    return /\[[^\]]+\]/.test(String(line || ''));
}

function isPartiallyFilledBirthLine(line) {
    const value = String(line || '').trim();
    return /^I was born on (?!\[birth date\]).+ in \[birth place\]\.$/.test(value)
        || /^I was born on \[birth date\] in (?!\[birth place\]).+\.$/.test(value);
}

export function notesHaveFilledTemplateContent(notes) {
    const text = stripComments(notes).trim();
    if (!text) {
        return false;
    }

    if (!templateData()) {
        return true;
    }

    const lines = text.split(/\r\n|\n|\r/);
    let sawFriendsHeading = false;
    let sawFilledFriend = false;

    const hasFilledLine = lines.some(function (rawLine) {
        const line = String(rawLine || '').trim();
        if (!line || (hasUnfilledPlaceholder(line) && !isPartiallyFilledBirthLine(line))) {
            return false;
        }
        if (line.toLowerCase() === 'my friends include:') {
            sawFriendsHeading = true;
            return false;
        }
        if (sawFriendsHeading && /^[-*]\s+/.test(line)) {
            sawFilledFriend = true;
        }
        return true;
    });

    return hasFilledLine || sawFilledFriend;
}

function currentNotesText() {
    const $textarea = $('#span-notes');
    const $display = $('#notes-content-display');
    const editVisible = $('#notes-edit-mode').is(':visible');

    if (editVisible && $textarea.length) {
        return String($textarea.val() || '');
    }

    if ($display.length) {
        return String($display.text() || '');
    }

    return $textarea.length ? String($textarea.val() || '') : '';
}

function notesAlreadyIncludeTemplate(notes, template) {
    return String(notes || '').indexOf(String(template || '').trim()) !== -1;
}

function looksLikeTemplate(notes) {
    const text = String(notes || '');
    return text.indexOf('I was born on') !== -1 && text.indexOf('My friends include:') !== -1;
}

function enterNotesEditMode() {
    if ($('#notes-edit-mode').is(':visible')) {
        return;
    }

    $('#toggle-notes-mode-btn').trigger('click');
}

function insertTemplate() {
    const data = templateData();
    const template = data && data.template ? String(data.template).trim() : '';
    if (!template) {
        return;
    }

    const current = currentNotesText().trim();
    const storyDraft = data && data.storyDraft ? String(data.storyDraft).trim() : '';
    let nextNotes = template;

    if (notesAlreadyIncludeTemplate(current, template)) {
        nextNotes = current;
    } else if (current && current !== storyDraft && !looksLikeTemplate(current)) {
        nextNotes = current + '\n\n' + template;
    }

    enterNotesEditMode();
    $('#span-notes').val(nextNotes).trigger('focus');
    $('#save-notes-btn').show();
    $('#notes-story-draft-hint').remove();
}

$(function () {
    const $button = $('#add-notes-template-btn');
    if (!$button.length) {
        return;
    }

    $button.on('click', function () {
        insertTemplate();
    });
});

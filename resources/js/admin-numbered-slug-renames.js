$(function () {
    const $page = $('.admin-numbered-slug-renames-page');
    if (!$page.length) {
        return;
    }

    const $form = $page.find('.admin-numbered-slug-renames-form');
    const $checkboxes = $form.find('.admin-numbered-slug-renames-checkbox');
    const $selectAll = $form.find('.admin-numbered-slug-renames-select-all');
    const $dryRun = $form.find('.admin-numbered-slug-renames-dry-run');
    const $apply = $form.find('.admin-numbered-slug-renames-apply');
    const $count = $form.find('.admin-numbered-slug-renames-count');

    function selectedCount() {
        return $checkboxes.filter(':checked').length;
    }

    function updateSelectionState() {
        const count = selectedCount();
        const total = $checkboxes.length;
        $dryRun.prop('disabled', count === 0);
        $apply.prop('disabled', count === 0);
        $count.text(count === 1 ? '1 selected' : count + ' selected');
        $selectAll.prop('checked', total > 0 && count === total);
    }

    $selectAll.on('change', function () {
        $checkboxes.prop('checked', $(this).is(':checked'));
        updateSelectionState();
    });

    $form.on('change', '.admin-numbered-slug-renames-checkbox', function () {
        updateSelectionState();
    });

    $apply.on('click', function (event) {
        const count = selectedCount();
        if (!window.confirm('Rename slugs in ' + count + ' selected group' + (count === 1 ? '' : 's') + '? Old numbered URLs will stop working.')) {
            event.preventDefault();
        }
    });

    updateSelectionState();
});

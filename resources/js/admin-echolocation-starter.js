$(function () {
    const $page = $('.admin-echolocation-starter-page');
    if (!$page.length) {
        return;
    }

    const $form = $page.find('.admin-echolocation-starter-form');
    const $checkboxes = $form.find('.admin-echolocation-starter-checkbox');
    const $selectAll = $form.find('.admin-echolocation-starter-select-all');
    const $add = $form.find('.admin-echolocation-starter-add');
    const $remove = $form.find('.admin-echolocation-starter-remove');
    const $count = $form.find('.admin-echolocation-starter-count');

    function selectedCount() {
        return $checkboxes.filter(':checked').length;
    }

    function updateSelectionState() {
        const count = selectedCount();
        const total = $checkboxes.length;
        $add.prop('disabled', count === 0);
        $remove.prop('disabled', count === 0);
        $count.text(count === 1 ? '1 selected' : count + ' selected');
        $selectAll.prop('checked', total > 0 && count === total);
    }

    $selectAll.on('change', function () {
        $checkboxes.prop('checked', $(this).is(':checked'));
        updateSelectionState();
    });

    $form.on('change', '.admin-echolocation-starter-checkbox', function () {
        updateSelectionState();
    });

    updateSelectionState();
});

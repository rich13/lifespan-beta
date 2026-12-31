$(function () {
    const $page = $('.explore-echo-page');
    if (!$page.length) {
        return;
    }

    $page.on('change', 'input[name="echo-group"]', function () {
        const group = $(this).val();
        $page.find('[data-echo-group]').addClass('d-none');
        $page.find('[data-echo-group="' + group + '"]').removeClass('d-none');
    });
});

$(function () {
    $('#clear-january-first-dates-form').on('submit', function (event) {
        const count = $(this).attr('data-span-count');
        if (!window.confirm('Clear 1 January down to the year on ' + count + ' spans?')) {
            event.preventDefault();
        }
    });
});

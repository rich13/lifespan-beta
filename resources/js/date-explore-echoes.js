$(function () {
    const $card = $('#date-echoes-card');
    if (!$card.length) {
        return;
    }

    const url = $card.attr('data-date-echoes-url');
    const $content = $('#date-echoes-content');

    $.get(url)
        .done(function (html) {
            const $parsed = $('<div>').html(html);
            if (!$parsed.find('[data-date-echoes-list] li').length) {
                $card.remove();
                return;
            }

            $content.html(html);
        })
        .fail(function () {
            $card.remove();
        });
});

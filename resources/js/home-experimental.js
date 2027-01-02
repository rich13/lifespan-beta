$(function () {
    const $card = $('#home-experimental-echoes');
    if (!$card.length) {
        return;
    }

    const url = $card.attr('data-home-echoes-url');
    const $content = $('#home-experimental-echoes-content');

    $.get(url)
        .done(function (html) {
            $content.html(html);
        })
        .fail(function () {
            $content.html('<p class="text-muted mb-0">Echoes could not be loaded just now.</p>');
        });
});

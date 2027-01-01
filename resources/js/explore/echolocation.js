$(function () {
    const $page = $('.explore-echolocation-page');
    if (!$page.length) {
        return;
    }

    $page.find('[data-landing]').each(function () {
        this.style.setProperty('--echolocation-landing', $(this).attr('data-landing') + '%');
    });

    function hideResults($results) {
        $results.addClass('d-none').empty();
    }

    function hideAllResults() {
        $page.find('.echolocation-place-results').each(function () {
            hideResults($(this));
        });
    }

    $page.on('input', '.echolocation-place-name', function () {
        const $input = $(this);
        const $form = $input.closest('.echolocation-answer-form');
        const $placeId = $form.find('.echolocation-place-id');
        const $results = $form.find('.echolocation-place-results');
        $placeId.val('');
        const query = $.trim($input.val());
        window.clearTimeout($input.data('searchTimer'));

        if (query.length < 2) {
            hideResults($results);
            return;
        }

        const searchTimer = window.setTimeout(function () {
            $.ajax({
                url: '/explore/echolocation/places',
                method: 'GET',
                data: { q: query },
                headers: { Accept: 'application/json' }
            }).done(function (response) {
                const places = response.places || [];
                $results.empty();

                if (!places.length) {
                    hideResults($results);
                    return;
                }

                places.forEach(function (place) {
                    const $item = $('<button type="button" class="list-group-item list-group-item-action"></button>');
                    $item.text(place.name);
                    $item.on('click', function () {
                        $placeId.val(place.id);
                        $input.val(place.name);
                        hideResults($results);
                    });
                    $results.append($item);
                });

                $results.removeClass('d-none');
            }).fail(function () {
                hideResults($results);
            });
        }, 200);

        $input.data('searchTimer', searchTimer);
    });

    $(document).on('click', function (event) {
        if (!$(event.target).closest('.echolocation-answer-form').length) {
            hideAllResults();
        }
    });
});

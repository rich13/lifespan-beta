$(function () {
    const $page = $('.explore-echolocation-page');
    if (!$page.length) {
        return;
    }

    $page.find('[data-landing]').each(function () {
        this.style.setProperty('--echolocation-landing', $(this).attr('data-landing') + '%');
    });

    const $input = $('#echolocationPlaceName');
    const $placeId = $('#echolocationPlaceId');
    const $results = $('#echolocationPlaceResults');
    let searchTimer = null;

    function hideResults() {
        $results.addClass('d-none').empty();
    }

    function choosePlace(id, name) {
        $placeId.val(id);
        $input.val(name);
        hideResults();
    }

    $input.on('input', function () {
        $placeId.val('');
        const query = $.trim($input.val());
        window.clearTimeout(searchTimer);

        if (query.length < 2) {
            hideResults();
            return;
        }

        searchTimer = window.setTimeout(function () {
            $.ajax({
                url: '/explore/echolocation/places',
                method: 'GET',
                data: { q: query },
                headers: { Accept: 'application/json' }
            }).done(function (response) {
                const places = response.places || [];
                $results.empty();

                if (!places.length) {
                    hideResults();
                    return;
                }

                places.forEach(function (place) {
                    const $item = $('<button type="button" class="list-group-item list-group-item-action"></button>');
                    $item.text(place.name);
                    $item.on('click', function () {
                        choosePlace(place.id, place.name);
                    });
                    $results.append($item);
                });

                $results.removeClass('d-none');
            }).fail(function () {
                hideResults();
            });
        }, 200);
    });

    $(document).on('click', function (event) {
        if (!$(event.target).closest('.echolocation-answer-form').length) {
            hideResults();
        }
    });
});

$(function () {
    const $stage = $('[data-celestial-stage]');
    if (!$stage.length) {
        return;
    }

    function highlightCrew(journeyId) {
        $stage.find('[data-celestial-crew]').each(function () {
            const ids = String($(this).attr('data-journey-ids') || '').split(/\s+/).filter(Boolean);
            const match = journeyId !== null && ids.indexOf(journeyId) !== -1;
            $(this).toggleClass('is-highlighted', match);
        });
        $stage.toggleClass('has-crew-highlight', journeyId !== null);
    }

    $stage.on('mouseenter focusin', '[data-celestial-journey]', function () {
        highlightCrew(String($(this).attr('data-journey-id')));
    });

    $stage.on('mouseleave focusout', '[data-celestial-journey]', function (event) {
        const related = event.relatedTarget;
        if (related && $(related).closest('[data-celestial-journey]').length) {
            return;
        }
        highlightCrew(null);
    });
});

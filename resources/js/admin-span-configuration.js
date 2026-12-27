/**
 * Span configuration: selecting a type card shows that type's connections.
 */
$(function () {
    const $root = $('#admin-span-configuration');
    if (!$root.length || $root.data('configurationReady')) {
        return;
    }
    $root.data('configurationReady', 1);

    function selectType(typeId) {
        const $card = $root.find('.span-configuration-card[data-type-id="' + typeId + '"]');
        const $panel = $root.find('.span-configuration-connections[data-type-id="' + typeId + '"]');
        if (!$card.length || !$panel.length) {
            return;
        }

        $root.find('.span-configuration-card')
            .removeClass('is-selected')
            .attr('aria-pressed', 'false');
        $card.addClass('is-selected').attr('aria-pressed', 'true');

        $root.find('.span-configuration-connections').addClass('d-none');
        $panel.removeClass('d-none');
        collapseConnections($root);

        if (window.history && window.history.replaceState) {
            window.history.replaceState(null, '', '#' + typeId);
        }

        if (window.matchMedia('(max-width: 992px)').matches) {
            const panel = $root.find('.span-configuration-panel').get(0);
            if (panel && panel.scrollIntoView) {
                panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    }

    function collapseConnections($scope) {
        $scope.find('.span-configuration-connection').removeClass('is-expanded');
        $scope.find('.span-configuration-connection-toggle').attr('aria-expanded', 'false');
        $scope.find('.span-configuration-connection-details').addClass('d-none');
    }

    function toggleConnection($toggle) {
        const $row = $toggle.closest('.span-configuration-connection');
        const expanded = $row.hasClass('is-expanded');

        $row.toggleClass('is-expanded', !expanded);
        $toggle.attr('aria-expanded', expanded ? 'false' : 'true');
        $row.find('.span-configuration-connection-details').toggleClass('d-none', expanded);
    }

    $root.on('click', '.span-configuration-connection-toggle', function () {
        toggleConnection($(this));
    });

    $root.on('click', '.span-configuration-card', function (event) {
        if ($(event.target).closest('a').length) {
            return;
        }
        selectType($(this).data('type-id'));
    });

    $root.on('keydown', '.span-configuration-card', function (event) {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }
        if ($(event.target).closest('a').length) {
            return;
        }
        event.preventDefault();
        selectType($(this).data('type-id'));
    });

    function selectFromHash() {
        const hash = (window.location.hash || '').replace('#', '');
        if (hash) {
            selectType(hash);
        }
    }

    $(window).on('hashchange', selectFromHash);
    selectFromHash();
});

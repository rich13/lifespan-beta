$(function () {
    const $page = $('.explore-echo-page');
    if (!$page.length) {
        return;
    }

    const sliceBase = $page.attr('data-echo-slice-url');
    const questionsUrl = $page.attr('data-echo-questions-url');
    const concurrentBase = $page.attr('data-echo-concurrent-url');
    const standingAt = String($page.attr('data-echo-standing-at') || '');
    const listen = String($page.attr('data-echo-listen') || 'family');
    const personEchoLimit = 5;
    const echoesByKey = {};
    const people = [];
    let hero = null;
    let loadedCount = 0;

    $page.find('[data-echo-people] li').each(function () {
        const $person = $(this);
        people.push({
            id: String($person.attr('data-echo-person-id') || ''),
            slug: String($person.attr('data-echo-person-slug') || ''),
            name: String($person.attr('data-echo-person-name') || ''),
            url: String($person.attr('data-echo-person-url') || ''),
            isYou: $person.attr('data-echo-person-you') === '1',
            photo: String($person.attr('data-echo-person-photo') || '')
        });
    });

    function echoList() {
        return Object.keys(echoesByKey).map(function (key) {
            return echoesByKey[key];
        });
    }

    function sortEchoes(items, byWeight) {
        return items.slice().sort(function (a, b) {
            if (byWeight) {
                return a.sort < b.sort ? -1 : (a.sort > b.sort ? 1 : 0);
            }
            return a.echo_timestamp - b.echo_timestamp;
        });
    }

    function renderBoard() {
        const echoes = echoList();
        const $personGroup = $page.find('[data-echo-person-board]');
        $personGroup.empty();
        const displayed = echoes.slice();

        const columnPeople = people.slice();
        const seenPeople = {};
        columnPeople.forEach(function (person) {
            seenPeople[person.id] = true;
        });
        displayed.forEach(function (echo) {
            [echo.now, echo.then].forEach(function (person) {
                if (!person || !person.id || seenPeople[person.id]) {
                    return;
                }
                seenPeople[person.id] = true;
                columnPeople.push({
                    id: String(person.id),
                    name: String(person.name || ''),
                    url: String(person.url || ''),
                    isYou: !!person.isYou,
                    photo: String(person.photo || '')
                });
            });
        });

        const personColumns = [];
        columnPeople.forEach(function (person) {
            if (person.isYou || person.id === standingAt) {
                return;
            }
            const items = displayed.filter(function (echo) {
                return echo.now_id === person.id || echo.then_id === person.id;
            });
            if (!items.length) {
                return;
            }
            personColumns.push({
                person: person,
                items: sortEchoes(sortEchoes(items, true).slice(0, personEchoLimit), false)
            });
        });

        personColumns.forEach(function (column) {
            const photo = column.person.photo
                ? '<img src="' + column.person.photo + '" alt="" class="rounded explore-echo-person-thumb" loading="lazy">'
                : '<div class="rounded bg-light d-flex align-items-center justify-content-center explore-echo-person-thumb-placeholder"></div>';
            const $column = $(
                '<div class="col-md-6 col-lg-3">' +
                    '<div class="d-flex align-items-center gap-3 mb-3">' +
                        '<a href="' + column.person.url + '" class="text-decoration-none flex-shrink-0">' + photo + '</a>' +
                        '<h2 class="h5 mb-0"><a href="' + column.person.url + '" class="text-decoration-none">' + $('<div>').text(column.person.name).html() + '</a></h2>' +
                    '</div>' +
                    '<ul class="list-group"></ul>' +
                '</div>'
            );
            column.items.forEach(function (echo) {
                $column.find('ul').append(echo.html);
            });
            $personGroup.append($column);
        });
    }

    function setHero(candidate) {
        if (!candidate) {
            return;
        }
        if (hero && hero.sort <= candidate.sort) {
            return;
        }
        hero = candidate;
        $page.find('[data-echo-hero-slot]').html(hero.html);
        if (hero.short_id) {
            $.get(concurrentBase + '/' + hero.short_id)
                .done(function (html) {
                    $page.find('[data-echo-concurrent-slot]').html(html);
                });
        }
    }

    function finishLoading() {
        renderBoard();
        $page.find('[data-echo-loading]').addClass('d-none');
        $.get(questionsUrl, { listen: listen })
            .done(function (html) {
                $page.find('[data-echo-questions-slot]').html(html);
                $(document).trigger('echo-questions:loaded');
                const hasEchoes = echoList().length > 0;
                const hasQuestions = $.trim(html) !== '';
                $page.find('[data-echo-none]').toggleClass('d-none', hasEchoes || hasQuestions);
            })
            .fail(function () {
                $page.find('[data-echo-none]').toggleClass('d-none', echoList().length > 0);
            });
    }

    function loadNext() {
        if (loadedCount >= people.length) {
            finishLoading();
            return;
        }

        const person = people[loadedCount];
        loadedCount += 1;
        $page.find('[data-echo-loading]').text('Listening for echoes with ' + (person.isYou ? 'you' : person.name) + '…');

        $.getJSON(sliceBase + '/' + encodeURIComponent(person.slug), { listen: listen })
            .done(function (data) {
                (data.echoes || []).forEach(function (echo) {
                    echoesByKey[echo.identity_key] = echo;
                });
                setHero(data.hero);
                renderBoard();
            })
            .always(function () {
                loadNext();
            });
    }

    if (!people.length) {
        finishLoading();
        return;
    }

    loadNext();
});

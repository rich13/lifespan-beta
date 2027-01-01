$(function () {
    const $page = $('.explore-echo-page');
    if (!$page.length) {
        return;
    }

    const sliceBase = $page.attr('data-echo-slice-url');
    const questionsUrl = $page.attr('data-echo-questions-url');
    const concurrentBase = $page.attr('data-echo-concurrent-url');
    const standingAt = String($page.attr('data-echo-standing-at') || '');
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

    $page.on('change', 'input[name="echo-group"]', function () {
        const group = $(this).val();
        $page.find('[data-echo-group]').addClass('d-none');
        $page.find('[data-echo-group="' + group + '"]').removeClass('d-none');
        if (group === 'chronological') {
            $page.find('[data-echo-further]').toggleClass('d-none', !$page.find('[data-echo-further] .list-group-item').length);
        }
    });

    function echoList() {
        return Object.keys(echoesByKey).map(function (key) {
            return echoesByKey[key];
        });
    }

    function sortEchoes(items, chronological) {
        return items.slice().sort(function (a, b) {
            if (chronological) {
                return a.sort < b.sort ? -1 : (a.sort > b.sort ? 1 : 0);
            }
            return a.echo_timestamp - b.echo_timestamp;
        });
    }

    function fillList($list, items, chronological, newestFirst) {
        const $empty = $page.find('[data-echo-empty="' + $list.attr('data-echo-list') + '"]');
        $list.empty();
        const ordered = newestFirst
            ? items.slice().sort(function (a, b) {
                return b.echo_timestamp - a.echo_timestamp;
            })
            : sortEchoes(items, chronological);
        ordered.forEach(function (echo) {
            $list.append(echo.html);
        });
        const hasItems = items.length > 0;
        $list.toggleClass('d-none', !hasItems);
        if ($empty.length) {
            $empty.toggleClass('d-none', hasItems);
        }
    }

    function familyItems(groupMembers, complete) {
        const ids = groupMembers;
        const involving = echoList().filter(function (echo) {
            return ids.indexOf(echo.now_id) !== -1 || ids.indexOf(echo.then_id) !== -1;
        });
        const current = sortEchoes(involving.filter(function (echo) {
            return echo.group === 'now' || echo.group === 'coming_up' || echo.group === 'just_gone';
        }), false);

        if (!complete) {
            return current;
        }

        const covered = {};
        current.forEach(function (echo) {
            covered[echo.now_id] = true;
            covered[echo.then_id] = true;
        });

        const further = [];
        const seen = {};
        ids.forEach(function (memberId) {
            if (covered[memberId]) {
                return;
            }
            const memberEchoes = involving.filter(function (echo) {
                return echo.now_id === memberId || echo.then_id === memberId;
            });
            const later = sortEchoes(memberEchoes.filter(function (echo) {
                return echo.group === 'later';
            }), false)[0];
            const earlier = memberEchoes.filter(function (echo) {
                return echo.group === 'earlier';
            }).sort(function (a, b) {
                return b.echo_timestamp - a.echo_timestamp;
            })[0];
            [earlier, later].forEach(function (echo) {
                if (echo && !seen[echo.identity_key]) {
                    seen[echo.identity_key] = true;
                    further.push(echo);
                }
            });
        });

        return current.concat(further);
    }

    function renderBoard(complete) {
        const echoes = echoList();
        ['now', 'coming_up', 'just_gone'].forEach(function (group) {
            fillList($page.find('[data-echo-list="' + group + '"]'), echoes.filter(function (echo) {
                return echo.group === group;
            }), true);
        });

        const furtherKeys = {};
        const groupedKeys = {};
        $page.find('[data-echo-family-group]').each(function () {
            const $group = $(this);
            const members = String($group.attr('data-echo-family-members') || '').split(',').filter(Boolean);
            const items = members.length ? familyItems(members, complete) : [];
            const $list = $group.find('[data-echo-family-list]');
            $list.empty();
            items.forEach(function (echo) {
                $list.append(echo.html);
                groupedKeys[echo.identity_key] = true;
                if (echo.group === 'later' || echo.group === 'earlier') {
                    furtherKeys[echo.identity_key] = echo;
                }
            });
            $group.toggleClass('d-none', items.length === 0);
        });

        if (complete) {
            const later = Object.keys(furtherKeys).map(function (key) {
                return furtherKeys[key];
            }).filter(function (echo) {
                return echo.group === 'later';
            });
            const earlier = Object.keys(furtherKeys).map(function (key) {
                return furtherKeys[key];
            }).filter(function (echo) {
                return echo.group === 'earlier';
            });
            fillList($page.find('[data-echo-list="later"]'), later, false);
            fillList($page.find('[data-echo-list="earlier"]'), earlier, false, true);
            $page.find('[data-echo-further-group="later"]').toggleClass('d-none', later.length === 0);
            $page.find('[data-echo-further-group="earlier"]').toggleClass('d-none', earlier.length === 0);
            const chronologicalVisible = $page.find('input[name="echo-group"]:checked').val() === 'chronological';
            $page.find('[data-echo-further]').toggleClass('d-none', !chronologicalVisible || (later.length === 0 && earlier.length === 0));
        }

        const $personGroup = $page.find('[data-echo-group="person"]');
        $personGroup.empty();
        const displayed = echoes.filter(function (echo) {
            return echo.group === 'now' || echo.group === 'coming_up' || echo.group === 'just_gone';
        });
        if (complete) {
            Object.keys(furtherKeys).forEach(function (key) {
                displayed.push(furtherKeys[key]);
            });
        }
        const leftover = displayed.filter(function (echo) {
            return !groupedKeys[echo.identity_key];
        });
        const $others = $page.find('[data-echo-family-group="Others"]');
        if ($others.length) {
            const $othersList = $others.find('[data-echo-family-list]');
            $othersList.empty();
            sortEchoes(leftover, false).forEach(function (echo) {
                $othersList.append(echo.html);
            });
            $others.toggleClass('d-none', leftover.length === 0);
        }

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
            const items = displayed.filter(function (echo) {
                return echo.now_id === person.id || echo.then_id === person.id;
            });
            if (!items.length) {
                return;
            }
            personColumns.push({
                person: person,
                items: sortEchoes(items, false)
            });
        });

        personColumns.forEach(function (column) {
            const photo = column.person.photo
                ? '<img src="' + column.person.photo + '" alt="" class="rounded explore-echo-person-thumb" loading="lazy">'
                : '<div class="rounded bg-light d-flex align-items-center justify-content-center explore-echo-person-thumb-placeholder"></div>';
            const label = column.person.isYou ? 'You' : column.person.name;
            const $column = $(
                '<div class="col-md-6 col-lg-4">' +
                    '<div class="d-flex align-items-center gap-3 mb-3">' +
                        '<a href="' + column.person.url + '" class="text-decoration-none flex-shrink-0">' + photo + '</a>' +
                        '<h2 class="h5 mb-0"><a href="' + column.person.url + '" class="text-decoration-none">' + $('<div>').text(label).html() + '</a></h2>' +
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
        renderBoard(true);
        $page.find('[data-echo-loading]').addClass('d-none');
        $.get(questionsUrl)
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

        $.getJSON(sliceBase + '/' + encodeURIComponent(person.slug))
            .done(function (data) {
                (data.echoes || []).forEach(function (echo) {
                    echoesByKey[echo.identity_key] = echo;
                });
                setHero(data.hero);
                renderBoard(false);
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

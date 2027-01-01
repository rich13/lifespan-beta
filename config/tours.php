<?php

$menuItem = function (string $id, string $element, string $title, string $description): array {
    return [
        'id' => $id,
        'path' => '*',
        'element' => $element,
        'skipMissingElement' => true,
        'collapseSidebar' => true,
        'popover' => [
            'title' => $title,
            'description' => $description,
            'side' => 'right',
            'align' => 'center',
        ],
    ];
};

$homeCard = function (string $id, string $element, string $title, string $description, string $side = 'bottom'): array {
    return [
        'id' => $id,
        'path' => '/',
        'element' => $element,
        'skipMissingElement' => true,
        'collapseSidebar' => true,
        'popover' => [
            'title' => $title,
            'description' => $description,
            'side' => $side,
            'align' => 'start',
        ],
    ];
};

return [
    /*
    | Signed-in tour.
    | The intro advert is shown once. After it is dismissed, Tour and
    | "Go on the tour" start the main steps.
    | Paths are matched against the current request path. '*' matches any path.
    */
    'user' => [
        'id' => 'welcome',
        'autoStart' => true,
        'progressUrl' => '/tour/progress',
        'intro' => [
            'id' => 'menu-tour-advert',
            'path' => '*',
            'element' => '[data-tour="main-menu-tour"]',
            'popover' => [
                'title' => 'Take the tour any time',
                'description' => 'The tour lives here in the main menu, so you can try it whenever you like. Dismiss this and come back later, or go on the tour now.',
                'side' => 'right',
                'align' => 'end',
                'nextBtnText' => 'Go on the tour',
                'doneBtnText' => 'Go on the tour',
            ],
        ],
        'steps' => [
            [
                'id' => 'main-menu',
                'path' => '*',
                'element' => '[data-tour="main-menu"]',
                'expandSidebar' => true,
                'popover' => [
                    'title' => 'The main menu',
                    'description' => 'This is the main menu. It lists the main parts of Lifespan. The arrow on the edge minimises it, so the page has more room.',
                    'side' => 'right',
                    'align' => 'start',
                ],
            ],
            [
                'id' => 'main-menu-minimise',
                'path' => '*',
                'element' => '[data-tour="main-menu-toggle"]',
                'skipMissingElement' => true,
                'expandSidebar' => true,
                'popover' => [
                    'title' => 'Minimise the menu',
                    'description' => 'This arrow minimises the menu, and opens it again. Next will minimise it, then we will walk down the main items.',
                    'side' => 'right',
                    'align' => 'center',
                ],
            ],
            $menuItem('main-menu-home', '[data-tour="main-menu-home"]', 'Home', 'Home is your signed-in homepage, with anniversaries, comparisons, and things happening around now.'),
            $menuItem('main-menu-personal', '[data-tour="main-menu-personal"]', 'Your span', 'This is your own span: your life in Lifespan, with the connections that belong to you.'),
            $menuItem('main-menu-plaques', '[data-tour="main-menu-plaques"]', 'Plaques', 'Plaques opens the London blue plaques, on the map and as spans of their own.'),
            $menuItem('main-menu-photos', '[data-tour="main-menu-photos"]', 'Photos', 'Photos gathers the pictures in Lifespan, including the people and places they show.'),
            $menuItem('main-menu-notes', '[data-tour="main-menu-notes"]', 'Notes', 'Notes holds the notes written in Lifespan, including your own.'),
            $menuItem('main-menu-sets', '[data-tour="main-menu-sets"]', 'Sets', 'Sets are groups of spans, such as Starred and Desert Island Discs.'),
            $menuItem('main-menu-collections', '[data-tour="main-menu-collections"]', 'Collections', 'Collections gather related spans so you can look through them together.'),
            $menuItem('main-menu-stories', '[data-tour="main-menu-stories"]', 'Stories', 'Stories holds the stories written in Lifespan.'),
            $menuItem('main-menu-places', '[data-tour="main-menu-places"]', 'Places', 'Places opens the map of places, and the spans connected to them.'),
            $menuItem('main-menu-browse', '[data-tour="main-menu-browse"]', 'Browse', 'Browse lets you look through spans by type and subtype.'),
            $menuItem('main-menu-echoes', '[data-tour="main-menu-echoes"]', 'Echoes', 'Echoes lets you hear moments from one life coming round again in another.'),
            $menuItem('main-menu-explore', '[data-tour="main-menu-explore"]', 'Explore', 'Explore is a set of doorways, such as Desert Island Discs, plaques, family, and journeys.'),
            $menuItem('main-menu-tour', '[data-tour="main-menu-tour"]', 'Tour', 'Tour starts this walkthrough again whenever you like. Next we will look at the top menu.'),
            [
                'id' => 'top-menu',
                'path' => '*',
                'element' => '[data-tour="top-menu"]',
                'collapseSidebar' => true,
                'popover' => [
                    'title' => 'The top menu',
                    'description' => 'This is the top menu. It holds the page title, search, and your user menu.',
                    'side' => 'bottom',
                    'align' => 'end',
                ],
            ],
            [
                'id' => 'user-menu',
                'path' => '*',
                'element' => '[data-tour="user-menu"]',
                'skipMissingElement' => true,
                'collapseSidebar' => true,
                'openUserMenu' => true,
                'popover' => [
                    'title' => 'Your user menu',
                    'description' => 'This is your user menu. Settings, groups, and signing out live here. We will come back to it later.',
                    'side' => 'left',
                    'align' => 'start',
                ],
            ],
            $homeCard('home-cards', '[data-tour="home-cards"]', 'The homepage', 'These cards are examples of the kind of thing that could sit on the homepage. This is not a final version.', 'bottom'),
            $homeCard('home-anniversaries', '[data-tour="home-anniversaries"]', 'Anniversaries', 'Anniversaries shows birthdays, deaths, and other dates coming up, including people and works connected to you.'),
            $homeCard('home-at-your-age', '[data-tour="home-at-your-age"]', 'At Your Age', 'At Your Age finds people who were your age around now, and what they were doing then.'),
            $homeCard('home-featured-person', '[data-tour="home-featured-person"]', 'A person to compare', 'This card picks a person and compares their life with yours: ages, dates, and what was happening around you both.'),
            $homeCard('home-blue-plaque', '[data-tour="home-blue-plaque"]', 'A blue plaque', 'This card shows a London blue plaque, with the person it commemorates and the place they lived or worked.'),
            $homeCard('home-events', '[data-tour="home-events"]', 'Events', 'Events picks a few events and places them against your life, and the lives of people connected to you.'),
            $homeCard('home-right-column', '[data-tour="home-right-column"]', 'Things to look at', 'This column is a collection of things of various kinds to look at, such as bands, museums, books, and films.', 'left'),
        ],
    ],
];

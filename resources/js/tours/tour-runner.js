import { driver } from 'driver.js';
import 'driver.js/dist/driver.css';

const TOUR_ACTIVE_CLASS = 'lifespan-tour-active';
const SIDEBAR_ANIMATION_MS = 320;

function normalisePath(path) {
    if (!path) {
        return '/';
    }

    const trimmed = String(path).replace(/\/+$/, '');

    return trimmed === '' ? '/' : trimmed;
}

function currentPath() {
    return normalisePath(window.location.pathname);
}

function pathMatches(stepPath) {
    return stepPath === '*' || normalisePath(stepPath) === currentPath();
}

function readConfig() {
    const $config = $('#lifespan-user-tour');
    if (!$config.length) {
        return null;
    }

    try {
        return JSON.parse($config.text());
    } catch (error) {
        return null;
    }
}

function isVisible(element) {
    if (!element) {
        return false;
    }

    const style = window.getComputedStyle(element);
    if (style.display === 'none' || style.visibility === 'hidden') {
        return false;
    }

    return !!(element.offsetWidth || element.offsetHeight || element.getClientRects().length);
}

function visibleMatch(selector) {
    const matches = document.querySelectorAll(selector);
    for (let i = 0; i < matches.length; i += 1) {
        if (isVisible(matches[i])) {
            return matches[i];
        }
    }

    return matches[0] || null;
}

function samePage(leftPath, rightPath) {
    if (leftPath === '*' || rightPath === '*') {
        return leftPath === rightPath;
    }

    return normalisePath(leftPath) === normalisePath(rightPath);
}

function pageSlice(steps, index) {
    const path = steps[index].path;
    let start = index;
    let end = index;

    while (start > 0 && samePage(steps[start - 1].path, path)) {
        start -= 1;
    }

    while (end < steps.length - 1 && samePage(steps[end + 1].path, path)) {
        end += 1;
    }

    return {
        start,
        end,
        steps: steps.slice(start, end + 1),
    };
}

function setTourActive(isActive) {
    $('body').toggleClass(TOUR_ACTIVE_CLASS, isActive);
}

function desktopSidebarVisible() {
    return isVisible(document.getElementById('sidebar'));
}

function sidebarIsCollapsed() {
    return $('#sidebar').hasClass('collapsed')
        || document.documentElement.classList.contains('sidebar-collapsed');
}

function setSidebarCollapsed(collapsed, done) {
    if (!desktopSidebarVisible() || sidebarIsCollapsed() === collapsed) {
        done();
        return;
    }

    $('#sidebar-toggle').trigger('click');
    window.setTimeout(done, SIDEBAR_ANIMATION_MS);
}

function desktopUserMenuVisible() {
    return isVisible(document.getElementById('customUserDropdownToggle'));
}

function setUserMenuOpen(open, done) {
    const $menu = $('#customUserDropdownMenu');
    const $mobile = $('#mobileRightNav');

    if (desktopUserMenuVisible() && $menu.length) {
        $menu.toggleClass('d-none', !open);
        $('body').toggleClass('lifespan-tour-user-menu', open);
        done();
        return;
    }

    $('body').removeClass('lifespan-tour-user-menu');

    if ($mobile.length && window.bootstrap && window.bootstrap.Offcanvas) {
        const instance = window.bootstrap.Offcanvas.getOrCreateInstance($mobile[0]);
        const isOpen = $mobile.hasClass('show');

        if (open && !isOpen) {
            $mobile.one('shown.bs.offcanvas', done);
            instance.show();
            return;
        }

        if (!open && isOpen) {
            $mobile.one('hidden.bs.offcanvas', done);
            instance.hide();
            return;
        }
    }

    done();
}

function prepareStep(step, done) {
    const afterSidebar = function () {
        setUserMenuOpen(!!(step && step.openUserMenu), done);
    };

    if (step && step.expandSidebar) {
        setSidebarCollapsed(false, afterSidebar);
        return;
    }

    if (step && step.collapseSidebar) {
        setSidebarCollapsed(true, afterSidebar);
        return;
    }

    afterSidebar();
}

function toDriverStep(step, globalIndex, total, showProgress) {
    const popover = Object.assign({}, step.popover || {});
    if (showProgress) {
        popover.progressText = (globalIndex + 1) + ' of ' + total;
    }

    return {
        element: function () {
            return visibleMatch(step.element);
        },
        waitForElement: step.waitForElement,
        skipMissingElement: step.skipMissingElement,
        advanceOn: step.advanceOn,
        popover,
        data: {
            id: step.id,
            path: step.path,
            nextPath: step.nextPath || null,
            expandConnections: !!step.expandConnections,
            expandSidebar: !!step.expandSidebar,
            collapseSidebar: !!step.collapseSidebar,
            openUserMenu: !!step.openUserMenu,
        },
    };
}

$(function () {
    if ($('body').data('tour-audience') !== 'user') {
        return;
    }

    const tour = readConfig();
    if (!tour || !Array.isArray(tour.steps) || tour.steps.length === 0) {
        return;
    }

    let state = Object.assign({
        introDismissed: false,
        active: false,
        completed: false,
        index: 0,
    }, tour.state || {});
    let activeDriver = null;
    let navigating = false;
    let drivingIntro = false;

    function saveProgress(extra) {
        state = Object.assign({}, state, extra || {});

        if (!tour.progressUrl) {
            return;
        }

        $.ajax({
            url: tour.progressUrl,
            method: 'POST',
            contentType: 'application/json',
            data: JSON.stringify({
                introDismissed: !!state.introDismissed,
                active: !!state.active,
                completed: !!state.completed,
                index: typeof state.index === 'number' ? state.index : 0,
            }),
            headers: {
                'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content'),
                'Accept': 'application/json',
            },
        });
    }

    function goToPath(path) {
        navigating = true;
        window.location.assign(path);
    }

    function destroyDriver() {
        if (activeDriver && activeDriver.isActive()) {
            activeDriver.destroy();
        }
        activeDriver = null;
        setTourActive(false);
    }

    function ensureTargetVisible(selector, done) {
        if (visibleMatch(selector) && isVisible(visibleMatch(selector))) {
            done();
            return;
        }

        const userMenu = document.querySelector('[data-tour="user-menu"]');
        if (selector.indexOf('user-menu') !== -1 && userMenu) {
            setUserMenuOpen(true, done);
            return;
        }

        const offcanvasElement = document.getElementById('mobileNav');
        if (offcanvasElement && window.bootstrap && window.bootstrap.Offcanvas) {
            const instance = window.bootstrap.Offcanvas.getOrCreateInstance(offcanvasElement);
            $(offcanvasElement).one('shown.bs.offcanvas', done);
            instance.show();
            return;
        }

        done();
    }

    function applyPopoverLabels(popover, pageStep, isLastVisibleStep) {
        const popoverConfig = (pageStep && pageStep.popover) || {};

        if (popoverConfig.nextBtnText && popover.nextButton) {
            $(popover.nextButton).text(popoverConfig.nextBtnText);
        }
        if (popoverConfig.doneBtnText && popover.nextButton && isLastVisibleStep) {
            $(popover.nextButton).text(popoverConfig.doneBtnText);
        }
    }

    function driveIntro() {
        const intro = tour.intro;
        if (!intro) {
            return;
        }

        drivingIntro = true;
        destroyDriver();
        setTourActive(true);

        activeDriver = driver({
            steps: [toDriverStep(intro, 0, 1, false)],
            animate: true,
            smoothScroll: true,
            allowClose: true,
            showProgress: false,
            nextBtnText: 'Go on the tour',
            doneBtnText: 'Go on the tour',
            popoverClass: 'lifespan-tour-popover',
            onPopoverRender: function (popover) {
                applyPopoverLabels(popover, intro, true);
            },
            onDoneClick: function (element, driverStep, opts) {
                saveProgress({
                    introDismissed: true,
                    active: true,
                    completed: false,
                    index: 0,
                });
                opts.driver.destroy();
                startMainTour();
            },
            onDestroyed: function (element, driverStep, opts) {
                setTourActive(false);
                activeDriver = null;

                if (navigating) {
                    navigating = false;
                    return;
                }

                if (opts.reason === 'done') {
                    return;
                }

                drivingIntro = false;
                saveProgress({
                    introDismissed: true,
                    active: false,
                });
            },
        });

        ensureTargetVisible(intro.element, function () {
            activeDriver.drive(0);
        });
    }

    function driveFrom(index) {
        const steps = tour.steps;
        drivingIntro = false;

        if (index < 0 || index >= steps.length) {
            saveProgress({
                active: false,
                completed: true,
                introDismissed: true,
                index: steps.length - 1,
            });
            destroyDriver();
            return;
        }

        const step = steps[index];
        if (!pathMatches(step.path)) {
            saveProgress({
                active: true,
                introDismissed: true,
                index,
            });
            goToPath(step.path);
            return;
        }

        prepareStep(step, function () {
            const slice = pageSlice(steps, index);
            const localIndex = index - slice.start;
            const lastPageIndex = slice.steps.length - 1;
            const hasMoreAfterPage = slice.end < steps.length - 1;
            const driverSteps = slice.steps.map(function (pageStep, offset) {
                return toDriverStep(pageStep, slice.start + offset, steps.length, true);
            });

            destroyDriver();
            setTourActive(true);
            saveProgress({
                active: true,
                introDismissed: true,
                index,
            });

            activeDriver = driver({
                steps: driverSteps,
                animate: true,
                smoothScroll: true,
                allowClose: true,
                showProgress: true,
                nextBtnText: 'Next',
                prevBtnText: 'Back',
                doneBtnText: hasMoreAfterPage ? 'Next' : 'Finish',
                popoverClass: 'lifespan-tour-popover',
                onPopoverRender: function (popover, opts) {
                    const local = typeof opts.index === 'number' ? opts.index : 0;
                    applyPopoverLabels(popover, slice.steps[local], local === lastPageIndex && !hasMoreAfterPage);

                    if (slice.start > 0 && local === 0) {
                        $(popover.previousButton)
                            .prop('disabled', false)
                            .removeClass('driver-popover-btn-disabled');
                    }
                },
                onHighlighted: function (element, driverStep, opts) {
                    const local = typeof opts.index === 'number' ? opts.index : 0;
                    saveProgress({
                        active: true,
                        introDismissed: true,
                        index: slice.start + local,
                    });

                    if (driverStep && driverStep.data && driverStep.data.expandConnections) {
                        const $collapse = $('[data-tour="span-connections"] .collapse');
                        if ($collapse.length && !$collapse.hasClass('show')) {
                            $collapse.collapse('show');
                        }
                    }
                },
                onNextClick: function (element, driverStep, opts) {
                    const local = typeof opts.index === 'number' ? opts.index : 0;
                    const globalIndex = slice.start + local;
                    const nextIndex = globalIndex + 1;
                    const nextStep = steps[nextIndex];
                    const current = steps[globalIndex];

                    if (!nextStep) {
                        opts.driver.moveNext();
                        return;
                    }

                    const goNext = function () {
                        if (nextIndex > slice.end || !pathMatches(nextStep.path) || (current.nextPath && local === lastPageIndex)) {
                            saveProgress({
                                active: true,
                                introDismissed: true,
                                index: nextIndex,
                            });
                            navigating = true;
                            opts.driver.destroy();
                            if (!pathMatches(nextStep.path) || (current.nextPath && local === lastPageIndex)) {
                                window.location.assign(current.nextPath || nextStep.path);
                                return;
                            }
                            driveFrom(nextIndex);
                            return;
                        }

                        opts.driver.moveNext();
                    };

                    prepareStep(nextStep, function () {
                        if (activeDriver) {
                            activeDriver.refresh();
                        }
                        goNext();
                    });
                },
                onPrevClick: function (element, driverStep, opts) {
                    const local = typeof opts.index === 'number' ? opts.index : 0;
                    const globalIndex = slice.start + local;
                    const previousIndex = globalIndex - 1;
                    const previousStep = steps[previousIndex];

                    if (!previousStep) {
                        return;
                    }

                    const goPrevious = function () {
                        if (previousIndex < slice.start || !pathMatches(previousStep.path)) {
                            saveProgress({
                                active: true,
                                index: previousIndex,
                            });
                            navigating = true;
                            opts.driver.destroy();
                            if (!pathMatches(previousStep.path)) {
                                window.location.assign(previousStep.path);
                                return;
                            }
                            driveFrom(previousIndex);
                            return;
                        }

                        opts.driver.movePrevious();
                    };

                    prepareStep(previousStep, function () {
                        if (activeDriver) {
                            activeDriver.refresh();
                        }
                        goPrevious();
                    });
                },
                onDoneClick: function (element, driverStep, opts) {
                    if (hasMoreAfterPage) {
                        const nextIndex = slice.end + 1;
                        const nextStep = steps[nextIndex];
                        const current = steps[slice.end];
                        saveProgress({
                            active: true,
                            introDismissed: true,
                            index: nextIndex,
                        });
                        navigating = true;
                        opts.driver.destroy();
                        if (!pathMatches(nextStep.path) || (current && current.nextPath)) {
                            window.location.assign((current && current.nextPath) || nextStep.path);
                            return;
                        }
                        driveFrom(nextIndex);
                        return;
                    }

                    saveProgress({
                        active: false,
                        completed: true,
                        introDismissed: true,
                        index: steps.length - 1,
                    });
                    opts.driver.destroy();
                },
                onDestroyed: function (element, driverStep, opts) {
                    setTourActive(false);
                    activeDriver = null;

                    if (navigating) {
                        navigating = false;
                        return;
                    }

                    setUserMenuOpen(false, function () {});

                    if (opts.reason === 'done') {
                        saveProgress({
                            active: false,
                            completed: true,
                            introDismissed: true,
                            index: steps.length - 1,
                        });
                        return;
                    }

                    saveProgress({
                        active: false,
                        introDismissed: true,
                    });
                },
            });

            ensureTargetVisible(step.element, function () {
                activeDriver.drive(localIndex);
            });
        });
    }

    function startMainTour() {
        navigating = false;
        drivingIntro = false;
        saveProgress({
            active: true,
            introDismissed: true,
            completed: false,
            index: 0,
        });
        driveFrom(0);
    }

    $(document).on('click', '[data-tour-start="' + tour.id + '"]', function (event) {
        event.preventDefault();
        if (drivingIntro && activeDriver) {
            activeDriver.destroy();
        }
        startMainTour();
    });

    $(document).on('click', 'a', function () {
        if (!state.active || drivingIntro || typeof state.index !== 'number') {
            return;
        }

        const step = tour.steps[state.index];
        if (!step || !step.nextPath) {
            return;
        }

        const target = visibleMatch(step.element);
        if (!target || (!target.contains(this) && target !== this)) {
            return;
        }

        navigating = true;
        saveProgress({
            active: true,
            introDismissed: true,
            index: state.index + 1,
        });
    });

    if (state.active && typeof state.index === 'number') {
        driveFrom(state.index);
        return;
    }

    if (tour.autoStart && !state.introDismissed && !state.completed) {
        driveIntro();
    }
});

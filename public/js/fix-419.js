$(function () {
    const attemptKey = 'lifespan419FixAt';
    const now = Date.now();
    let lastAttempt = 0;

    try {
        lastAttempt = parseInt(sessionStorage.getItem(attemptKey) || '0', 10);
    } catch (error) {
        lastAttempt = 0;
    }

    if (lastAttempt && (now - lastAttempt) < 15000) {
        $('#statusText').text('We couldn\'t refresh your session. Use Home to continue.');
        $('#sessionStatus .spinner-border').addClass('d-none');
        return;
    }

    try {
        sessionStorage.setItem(attemptKey, String(now));
    } catch (error) {
        // Session storage can be unavailable; still try the fix once.
    }

    clearSessionCookies();
    $('#statusText').text('Getting a fresh session...');

    $.ajax({
        url: '/sanctum/csrf-cookie',
        method: 'GET',
        xhrFields: {
            withCredentials: true
        }
    }).always(function () {
        $('#statusText').text('Taking you home...');
        window.location.href = '/';
    });
});

function clearSessionCookies() {
    cookieNamesToClear().forEach(function (cookieName) {
        clearCookie(cookieName);
        clearCookie(cookieName, window.location.hostname);

        const domainParts = window.location.hostname.split('.');
        if (domainParts.length > 2) {
            clearCookie(cookieName, domainParts.slice(-2).join('.'));
        }
        if (domainParts.length > 1) {
            clearCookie(cookieName, '.' + domainParts.slice(-2).join('.'));
        }
    });
}

function cookieNamesToClear() {
    const names = [
        'lifespan_session',
        'XSRF-TOKEN',
        'sidebarCollapsed',
        'laravel_session',
        'laravel_token'
    ];

    document.cookie.split(';').forEach(function (part) {
        const name = part.split('=')[0].trim();
        if (name.indexOf('remember_web_') === 0 && names.indexOf(name) === -1) {
            names.push(name);
        }
    });

    return names;
}

function clearCookie(name, domain) {
    const cookieOptions = [
        'expires=Thu, 01 Jan 1970 00:00:00 GMT',
        'path=/',
        'samesite=lax'
    ];

    if (domain) {
        cookieOptions.push('domain=' + domain);
    }

    if (window.location.protocol === 'https:') {
        cookieOptions.push('secure');
    }

    document.cookie = name + '=; ' + cookieOptions.join('; ');
}

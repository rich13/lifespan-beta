/**
 * Uses {@link window.LifespanSpanLinkStates} from layouts/app
 * (JSON from App\Support\SpanLink). Colour lives in CSS.
 */
const COLOUR_CLASSES = [
    'text-placeholder',
    'text-muted',
    'text-body',
    'text-primary',
    'text-secondary',
    'text-success',
    'text-danger',
    'text-warning',
    'text-info',
    'text-dark',
    'text-white',
    'text-person',
    'text-organisation',
    'text-place',
    'text-event',
    'text-band',
    'text-role',
    'text-thing',
    'text-connection',
    'link-primary',
    'link-secondary'
];

function lifespanSpanLinkClass(state, extra) {
    const map = window.LifespanSpanLinkStates || {};
    const stateClass = (state && map[state]) || map._default || 'span-link--complete';
    const parts = ['span-link', stateClass];

    String(extra || '').split(/\s+/).forEach(function (className) {
        if (!className || parts.indexOf(className) !== -1 || COLOUR_CLASSES.indexOf(className) !== -1) {
            return;
        }
        parts.push(className);
    });

    return parts.join(' ');
}

window.lifespanSpanLinkClass = lifespanSpanLinkClass;

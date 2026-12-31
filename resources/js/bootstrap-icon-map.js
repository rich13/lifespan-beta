/**
 * Uses {@link window.LifespanBootstrapIcons} from layouts/app (JSON from App\Support\BootstrapIconMap).
 * Suffix is the Bootstrap Icons name after "bi-".
 * Subtype lookups should pass the span type as the third argument.
 */
function lifespanBootstrapIconSuffix(category, typeId, spanType) {
    const data = window.LifespanBootstrapIcons;
    const type = typeId === null || typeId === undefined || typeId === '' ? null : String(typeId);
    const parentType = spanType === null || spanType === undefined || spanType === '' ? null : String(spanType);
    if (!data || !data.defaults) {
        return 'box';
    }
    if (type === null) {
        return data.defaults[category] || data.defaults.span || 'box';
    }
    if (category === 'subtype') {
        if (parentType && data.subtype && data.subtype[parentType] && Object.prototype.hasOwnProperty.call(data.subtype[parentType], type)) {
            return data.subtype[parentType][type];
        }
        if (data.subtypeFallback && Object.prototype.hasOwnProperty.call(data.subtypeFallback, type)) {
            return data.subtypeFallback[type];
        }
        return data.defaults.subtype || data.defaults.span || 'box';
    }
    const map = data[category];
    if (map && Object.prototype.hasOwnProperty.call(map, type)) {
        return map[type];
    }
    return data.defaults[category] || data.defaults.span || 'box';
}

function lifespanSpanTypeIconSuffix(typeId) {
    return lifespanBootstrapIconSuffix('span', typeId);
}

window.lifespanBootstrapIconSuffix = lifespanBootstrapIconSuffix;
window.lifespanSpanTypeIconSuffix = lifespanSpanTypeIconSuffix;

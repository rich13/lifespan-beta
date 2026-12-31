$(function () {
    const $maps = $('.echo-page-mini-map');
    if (!$maps.length || typeof L === 'undefined') {
        return;
    }

    $maps.each(function () {
        const $map = $(this);
        const lat = parseFloat($map.data('lat'));
        const lng = parseFloat($map.data('lng'));
        if (Number.isNaN(lat) || Number.isNaN(lng)) {
            return;
        }

        const map = L.map(this, {
            zoomControl: false,
            attributionControl: false,
            dragging: false,
            scrollWheelZoom: false,
            doubleClickZoom: false,
            boxZoom: false,
            keyboard: false,
            tap: false,
            touchZoom: false,
        }).setView([lat, lng], 14);

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
        }).addTo(map);

        L.circleMarker([lat, lng], {
            radius: 5,
            color: '#ffffff',
            weight: 2,
            fillColor: '#dc3545',
            fillOpacity: 1,
        }).addTo(map);

        setTimeout(function () {
            map.invalidateSize();
        }, 0);
    });
});

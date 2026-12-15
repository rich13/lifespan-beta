@props(['span'])

@php
    $geojson = $span->metadata['geojson'] ?? null;
    if (is_object($geojson)) {
        $geojson = json_decode(json_encode($geojson), true);
    }
@endphp

@if(is_array($geojson))
    <div class="card mb-4" id="geometry-span-map-card">
        <div class="card-header">
            <h6 class="card-title mb-0">
                <i class="bi bi-map me-2"></i>
                Map
            </h6>
        </div>
        <div class="card-body p-0">
            <div id="geometry-span-map" class="geometry-span-map" data-name="{{ $span->name }}"></div>
        </div>
    </div>
    <script type="application/json" id="geometry-span-geojson">@json($geojson)</script>
    @push('styles')
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    @endpush
    @push('scripts')
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    @endpush
@endif

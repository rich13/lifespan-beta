<article class="card span-configuration-card {{ $type['id'] === $firstTypeId ? 'is-selected' : '' }}"
         data-type-id="{{ $type['id'] }}"
         tabindex="0"
         aria-pressed="{{ $type['id'] === $firstTypeId ? 'true' : 'false' }}">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
            <span class="badge bg-{{ $type['id'] }} text-white">{{ $type['name'] }}</span>
            <span class="text-muted small">{{ number_format($type['spans_count']) }} spans</span>
        </div>
        <p class="span-configuration-card-description">{{ $type['description'] }}</p>

        <div class="d-flex gap-2 mt-auto">
            <a href="{{ $type['show_url'] }}" class="btn btn-sm btn-outline-secondary">View</a>
            <a href="{{ $type['edit_url'] }}" class="btn btn-sm btn-outline-primary">Edit</a>
        </div>
    </div>
</article>

@php
    if ($connection['unrestricted_counterparts']) {
        $counterpartSummary = 'any span type';
    } elseif ($connection['counterpart_types'] === []) {
        $counterpartSummary = 'no listed types';
    } else {
        $counterpartSummary = implode(', ', array_column($connection['counterpart_types'], 'name'));
    }

    $detailsId = 'span-configuration-connection-' . $typeId . '-' . $direction . '-' . $connection['type'];
    $constraintClass = $connection['constraint'] === 'timeless'
        ? 'bg-success'
        : ($connection['constraint'] === 'single' ? 'bg-info' : 'bg-warning text-dark');
@endphp
<div class="span-configuration-connection">
    <button type="button"
            class="span-configuration-connection-toggle"
            aria-expanded="false"
            aria-controls="{{ $detailsId }}">
        <i class="bi bi-chevron-right span-configuration-connection-chevron" aria-hidden="true"></i>
        <span class="span-configuration-connection-predicate">{{ $connection['predicate'] }}</span>
        <span class="span-configuration-connection-counterparts">{{ $counterpartSummary }}</span>
        <span class="badge {{ $constraintClass }}">{{ $connection['constraint_label'] }}</span>
    </button>

    <div id="{{ $detailsId }}" class="span-configuration-connection-details d-none">
        <div class="small text-muted mb-1">
            <code>{{ $connection['type'] }}</code>
            · {{ $connection['forward_predicate'] }} / {{ $connection['inverse_predicate'] }}
        </div>

        @if ($connection['description'])
            <p class="small mb-2">{{ $connection['description'] }}</p>
        @endif

        <div class="small mb-1">
            @if ($direction === 'subject')
                {{ $typeName }} {{ $connection['forward_predicate'] }}
            @else
                {{ $typeName }} {{ $connection['inverse_predicate'] }}
            @endif
            @if ($connection['unrestricted_counterparts'])
                any span type
            @elseif ($connection['counterpart_types'] === [])
                no listed types
            @else
                @foreach ($connection['counterpart_types'] as $counterpart)
                    <span class="badge bg-{{ $counterpart['id'] }} text-white">{{ $counterpart['name'] }}</span>
                @endforeach
            @endif
        </div>

        @foreach ($connection['notes'] as $note)
            <p class="small text-muted mb-1">{{ $note }}</p>
        @endforeach

        <div class="d-flex justify-content-between align-items-center gap-2 mt-2">
            <span class="small text-muted">
                {{ number_format($connection['connections_count']) }}
                {{ $connection['connections_count'] === 1 ? 'connection' : 'connections' }} in use
            </span>
            <a href="{{ $connection['url'] }}" class="btn btn-sm btn-outline-secondary">View</a>
        </div>
    </div>
</div>

@props(['echo', 'dated' => true])

@php
    $echoUrl = !empty($echo['short_id']) ? route('echoes.show', $echo['short_id']) : null;
    $dateLabel = $echo['echo_date_label'] ?? '';
@endphp

<li class="d-flex align-items-start gap-2 mb-2">
    @if($echoUrl)
        <a href="{{ $echoUrl }}"
           class="flex-shrink-0 text-decoration-none"
           aria-label="{{ $dateLabel }}">
            <i class="bi bi-soundwave" aria-hidden="true"></i>
        </a>
    @else
        <i class="bi bi-soundwave flex-shrink-0" aria-hidden="true"></i>
    @endif
    <span>
        <x-spans.echo-sentence :echo="$echo" :dated="$dated" />
    </span>
</li>

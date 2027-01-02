@php
    $groups = [
        'Now' => $now,
        'Coming up' => $comingUp,
        'Just gone' => $justGone,
    ];
    $hasEchoes = $now->isNotEmpty() || $comingUp->isNotEmpty() || $justGone->isNotEmpty();
@endphp

@if($hasEchoes)
    @foreach($groups as $title => $items)
        @if($items->isNotEmpty())
            <p class="text-uppercase text-muted small mb-2">{{ $title }}</p>
            <ul class="list-unstyled mb-3" data-home-echoes-list>
                @foreach($items as $echo)
                    <x-spans.echo-card-item :echo="$echo" />
                @endforeach
            </ul>
        @endif
    @endforeach
@else
    <p class="text-muted mb-0" data-home-echoes-empty>There are no family echoes around now.</p>
@endif

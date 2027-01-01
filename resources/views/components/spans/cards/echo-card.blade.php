@props(['span'])

@php
    $viewer = auth()->user();
    $page = app(\App\Services\EchoService::class)->spanPage(
        $viewer,
        $span,
        \App\Helpers\DateHelper::getCurrentDate()
    );
    $hero = $page['hero'];
    $groups = [
        'Now' => $page['now']->take(3),
        'Coming up' => $page['coming_up']->take(3),
        'Just gone' => $page['just_gone']->take(3),
        'Later' => $page['later']->take(3),
        'Earlier' => $page['earlier']->take(3),
    ];
    if ($hero) {
        foreach ($groups as $title => $items) {
            $groups[$title] = $items->reject(function ($echo) use ($hero) {
                return $echo['sentence'] === $hero['sentence']
                    && $echo['echo_date_label'] === $hero['echo_date_label'];
            })->values();
        }
    }
    $hasGroupedEchoes = $groups['Now']->isNotEmpty()
        || $groups['Coming up']->isNotEmpty()
        || $groups['Just gone']->isNotEmpty()
        || $groups['Later']->isNotEmpty()
        || $groups['Earlier']->isNotEmpty();
    $hasEchoes = $hero || $hasGroupedEchoes;
@endphp

@if($hasEchoes)
    <div class="card mb-4" id="span-echo-card-{{ $span->id }}">
        <div class="card-header">
            <h6 class="card-title mb-0">
                <i class="bi bi-soundwave me-2"></i>
                <a href="{{ route('spans.echoes', $span) }}" class="text-decoration-none">Echoes</a>
            </h6>
        </div>
        <div class="card-body">
            @if($hero)
                <ul class="list-unstyled {{ $hasGroupedEchoes ? 'mb-3' : 'mb-0' }}">
                    <x-spans.echo-card-item :echo="$hero" />
                </ul>
            @endif

            @foreach($groups as $title => $items)
                @if($items->isNotEmpty())
                    <p class="text-uppercase text-muted small mb-2">{{ $title }}</p>
                    <ul class="list-unstyled mb-3">
                        @foreach($items as $echo)
                            <x-spans.echo-card-item :echo="$echo" />
                        @endforeach
                    </ul>
                @endif
            @endforeach
        </div>
    </div>
@endif

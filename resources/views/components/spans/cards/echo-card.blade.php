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
    $questions = $page['questions'];
    $hasEchoes = $hero
        || $groups['Now']->isNotEmpty()
        || $groups['Coming up']->isNotEmpty()
        || $groups['Just gone']->isNotEmpty()
        || $groups['Later']->isNotEmpty()
        || $groups['Earlier']->isNotEmpty();
@endphp

@if($hasEchoes || $questions->isNotEmpty())
    <div class="card mb-4" id="span-echo-card-{{ $span->id }}">
        <div class="card-header">
            <h6 class="card-title mb-0">
                <i class="bi bi-soundwave me-2"></i>Echoes
            </h6>
        </div>
        <div class="card-body">
            @if($hero)
                <p class="mb-3">
                    <x-spans.echo-sentence :parts="$hero['list_sentence_parts']" />
                    @if(!empty($hero['short_id']))
                        <span class="small d-block">
                            <a href="{{ route('echoes.show', $hero['short_id']) }}">{{ $hero['echo_date_label'] }}</a>
                        </span>
                    @endif
                </p>
            @endif

            @foreach($groups as $title => $items)
                @if($items->isNotEmpty())
                    <p class="text-uppercase text-muted small mb-2">{{ $title }}</p>
                    <ul class="list-unstyled mb-3">
                        @foreach($items as $echo)
                            <li class="mb-2">
                                <x-spans.echo-sentence :parts="$echo['list_sentence_parts']" />
                                @if(!empty($echo['short_id']))
                                    <div class="small">
                                        <a href="{{ route('echoes.show', $echo['short_id']) }}">{{ $echo['echo_date_label'] }}</a>
                                    </div>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            @endforeach

            @if($questions->isNotEmpty())
                <p class="text-uppercase text-muted small mb-2">Hear more</p>
                <ul class="list-unstyled mb-0">
                    @foreach($questions as $question)
                        <li class="mb-1">
                            <a href="{{ route('spans.show', $question['span']) }}">{{ $question['question'] }}</a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
@endif

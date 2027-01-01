@extends('layouts.app')

@section('title', $echo['list_sentence'].' - Lifespan')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Echoes',
            'icon' => 'soundwave',
            'icon_category' => 'bootstrap',
            'url' => route('echoes.listen', ['listen' => 'family'])
        ],
        [
            'text' => $echo['echo_date_label'],
            'icon' => 'calendar',
            'icon_category' => 'action'
        ]
    ]" />
@endsection

@section('content')
@php
    $nowName = $echo['now']->id === $personalSpan->id ? 'You' : $echo['now']->name;
    $thenName = $echo['then']->id === $personalSpan->id ? 'You' : $echo['then']->name;
    $nowPhoto = $photoUrls->get($echo['now']->id);
    $thenPhoto = $photoUrls->get($echo['then']->id);
    $eventPhoto = $echo['event_span'] ? $photoUrls->get($echo['event_span']->id) : null;
    $connectionPhoto = $echo['connection_span'] ? $photoUrls->get($echo['connection_span']->id) : null;
    $momentPhoto = $connectionPhoto ?: $eventPhoto;
    $nowExact = ! $echo['approximate'] && $echo['echo_min']->equalTo($echo['echo_max']);
    $thenExact = ! $echo['approximate'] && $echo['event_min']->equalTo($echo['event_max']);
    $hasConnectionCard = ! empty($connectionUrl);
    $cardColumn = $hasConnectionCard ? 'col-md-4' : 'col-md-6';
@endphp
<div class="container-fluid py-3 echo-page">
    <div class="row mb-4">
        <div class="col-12">
            <div class="card shadow-sm">
                <div class="card-body p-4 p-md-5 text-center">
                    <p class="display-6 mb-3">
                        @if(!empty($echo['short_id']))
                            <a href="{{ route('echoes.show', $echo['short_id']) }}"
                               class="text-decoration-none me-2"
                               aria-label="{{ $echo['echo_date_label'] }}">
                                <i class="bi bi-soundwave" aria-hidden="true"></i>
                            </a>
                        @endif
                        <x-spans.echo-sentence :echo="$echo" :dated="true" />
                    </p>
                    @if($echo['age_label'])
                        <p class="text-muted mb-0">{{ $echo['age_label'] }}</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row g-4 mb-4">
        <div class="{{ $cardColumn }}">
            <div class="card h-100 shadow-sm">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <a href="{{ route('spans.show', $echo['then']) }}" class="text-decoration-none flex-shrink-0">
                            @if($thenPhoto)
                                <img src="{{ $thenPhoto }}"
                                     alt="{{ $echo['then']->name }}"
                                     class="rounded echo-page-thumb"
                                     loading="lazy">
                            @else
                                <div class="rounded bg-light d-flex align-items-center justify-content-center echo-page-thumb-placeholder">
                                    <x-icon :span="$echo['then']" />
                                </div>
                            @endif
                        </a>
                        <div>
                            <p class="text-muted small mb-1">
                                <span class="text-uppercase">{{ $echo['event_date_label'] }}</span>
                                @if(!empty($echo['then_age_label']))
                                    · {{ $echo['then_age_label'] }}
                                @endif
                            </p>
                            <h2 class="h5 mb-0">
                                <x-span-link :span="$echo['then']" :label="$thenName" class="text-decoration-none" />
                            </h2>
                        </div>
                    </div>
                    @unless($hasConnectionCard)
                        <p class="mb-3">{{ $echo['event_phrase'] }}</p>
                    @endunless
                    @if($thenExact)
                        <a href="{{ route('spans.at-date', ['span' => $echo['then'], 'date' => $echo['event_min']->format('Y-m-d')]) }}">
                            {{ $thenName }} on {{ $echo['event_date_label'] }}
                        </a>
                    @else
                        <x-span-link :span="$echo['then']" :label="$thenName" />
                    @endif
                </div>
            </div>
        </div>
        @if($hasConnectionCard)
            <div class="{{ $cardColumn }}">
                <div class="card h-100 shadow-sm">
                    <div class="card-body">
                        <div class="d-flex align-items-center gap-3 mb-3">
                            <a href="{{ $connectionUrl }}" class="text-decoration-none flex-shrink-0">
                                @if(!empty($placeMap))
                                    <div class="rounded echo-page-thumb echo-page-mini-map"
                                         data-lat="{{ $placeMap['latitude'] }}"
                                         data-lng="{{ $placeMap['longitude'] }}"
                                         role="img"
                                         aria-label="{{ $placeMap['name'] }}"></div>
                                @elseif($momentPhoto)
                                    <img src="{{ $momentPhoto }}"
                                         alt="{{ $echo['event_span']?->name ?? $echo['event_phrase'] }}"
                                         class="rounded echo-page-thumb"
                                         loading="lazy">
                                @elseif($echo['event_span'])
                                    <div class="rounded bg-light d-flex align-items-center justify-content-center echo-page-thumb-placeholder">
                                        <x-icon :span="$echo['event_span']" />
                                    </div>
                                @endif
                            </a>
                            <div>
                                <p class="text-uppercase text-muted small mb-1">{{ $echo['event_date_label'] }}</p>
                                <h2 class="h5 mb-0">
                                    <a href="{{ $connectionUrl }}" class="text-decoration-none">
                                        {{ \Illuminate\Support\Str::ucfirst($echo['event_phrase']) }}
                                    </a>
                                </h2>
                            </div>
                        </div>
                        <a href="{{ $connectionUrl }}">View connection</a>
                    </div>
                </div>
            </div>
        @endif
        <div class="{{ $cardColumn }}">
            <div class="card h-100 shadow-sm">
                <div class="card-body">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <a href="{{ route('spans.show', $echo['now']) }}" class="text-decoration-none flex-shrink-0">
                            @if($nowPhoto)
                                <img src="{{ $nowPhoto }}"
                                     alt="{{ $echo['now']->name }}"
                                     class="rounded echo-page-thumb"
                                     loading="lazy">
                            @else
                                <div class="rounded bg-light d-flex align-items-center justify-content-center echo-page-thumb-placeholder">
                                    <x-icon :span="$echo['now']" />
                                </div>
                            @endif
                        </a>
                        <div>
                            <p class="text-muted small mb-1">
                                <span class="text-uppercase">{{ $echo['echo_date_label'] }}</span>
                                @if(!empty($echo['now_age_label']))
                                    · {{ $echo['now_age_label'] }}
                                @endif
                            </p>
                            <h2 class="h5 mb-0">
                                <x-span-link :span="$echo['now']" :label="$nowName" class="text-decoration-none" />
                            </h2>
                        </div>
                    </div>
                    @if($nowExact)
                        <a href="{{ route('spans.at-date', ['span' => $echo['now'], 'date' => $echo['echo_min']->format('Y-m-d')]) }}">
                            {{ $nowName }} on {{ $echo['echo_date_label'] }}
                        </a>
                    @else
                        <x-span-link :span="$echo['now']" :label="$nowName" />
                    @endif
                </div>
            </div>
        </div>
    </div>

    @if($concurrent->isNotEmpty())
        <div class="row mb-4">
            <div class="col-12">
                <h2 class="h5 mb-3">What else was going on for {{ $echo['then']->id === $personalSpan->id ? 'you' : $echo['then']->name }} then</h2>
                <ul class="list-group">
                    @foreach($concurrent as $item)
                        <li class="list-group-item">
                            @if($item['answer'] === 'possibly')
                                Possibly
                            @endif
                            @if(!empty($item['url']))
                                <a href="{{ $item['url'] }}">{{ $item['label'] }}</a>
                            @else
                                {{ $item['label'] }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
@endsection

@if(!empty($placeMap))
    @push('styles')
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
    @endpush
    @push('scripts')
        <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    @endpush
@endif

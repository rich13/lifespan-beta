@extends('layouts.app')

@section('title', 'Echoes - Explore Lifespan')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Explore',
            'icon' => 'view',
            'icon_category' => 'action',
            'url' => route('explore.index')
        ],
        [
            'text' => 'Echoes',
            'icon' => 'soundwave',
            'icon_category' => 'bootstrap'
        ]
    ]" />
@endsection

@section('content')
@php
    $echoGroups = [
        'now' => ['title' => 'Now', 'items' => $now, 'empty' => 'No echoes just now.'],
        'coming_up' => ['title' => 'Coming up', 'items' => $comingUp, 'empty' => 'Nothing coming up.'],
        'just_gone' => ['title' => 'Just gone', 'items' => $justGone, 'empty' => 'Nothing just gone.'],
    ];
    $hasGroupedEchoes = $now->isNotEmpty() || $comingUp->isNotEmpty() || $justGone->isNotEmpty();
@endphp
<div class="container-fluid py-3 explore-echo-page">
    @if($hasGroupedEchoes)
        <div class="row">
            <div class="col-12">
                <div class="text-center mb-3">
                    <div class="btn-group" role="group" aria-label="Group echoes">
                        <input type="radio" class="btn-check" name="echo-group" id="echo-group-chronological" value="chronological" autocomplete="off" checked>
                        <label class="btn btn-outline-primary" for="echo-group-chronological">
                            <i class="bi bi-clock-history me-1"></i>Chronological
                        </label>

                        <input type="radio" class="btn-check" name="echo-group" id="echo-group-person" value="person" autocomplete="off">
                        <label class="btn btn-outline-primary" for="echo-group-person">
                            <i class="bi bi-people me-1"></i>By person
                        </label>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($hero)
        <div class="row mb-4">
            <div class="col-12">
                <div class="card shadow-sm">
                    <div class="card-body p-4 p-md-5 text-center">
                        <p class="display-6 mb-3"><x-spans.echo-sentence :parts="$hero['list_sentence_parts']" /></p>
                        <p class="text-muted mb-1">
                            {{ $hero['event_date_label'] }}
                            <span class="mx-2">→</span>
                            @if(!empty($hero['short_id']))
                                <a href="{{ route('echoes.show', $hero['short_id']) }}">{{ $hero['echo_date_label'] }}</a>
                            @else
                                {{ $hero['echo_date_label'] }}
                            @endif
                        </p>
                        @if($hero['age_label'])
                            <p class="text-muted mb-0">{{ $hero['age_label'] }}</p>
                        @endif
                        <p class="mt-3 mb-0">
                            <a href="{{ route('spans.show', $hero['now']) }}">{{ $hero['now']->id === $personalSpan->id ? 'You' : $hero['now']->name }}</a>
                            ·
                            <a href="{{ route('spans.show', $hero['then']) }}">{{ $hero['then']->id === $personalSpan->id ? 'You' : $hero['then']->name }}</a>
                            @if($hero['event_span'])
                                ·
                                <a href="{{ route('spans.show', $hero['event_span']) }}">{{ $hero['event_span']->name }}</a>
                            @endif
                        </p>
                    </div>
                </div>
            </div>
        </div>

        @if($concurrent->isNotEmpty())
            <div class="row mb-4">
                <div class="col-12">
                    <h2 class="h5 mb-3">What else was going on for {{ $hero['then']->id === $personalSpan->id ? 'you' : $hero['then']->name }} then</h2>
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
    @endif

    @if($hasGroupedEchoes)
        <div class="row g-4 mb-4" data-echo-group="chronological">
            @foreach($echoGroups as $group)
                <div class="col-md-6 col-lg-4">
                    <h2 class="h5 text-uppercase text-muted mb-3">{{ $group['title'] }}</h2>
                    @if($group['items']->isNotEmpty())
                        <ul class="list-group">
                            @foreach($group['items'] as $echo)
                                @include('explore.partials.echo-item', ['echo' => $echo])
                            @endforeach
                        </ul>
                    @else
                        <p class="text-muted mb-0">{{ $group['empty'] }}</p>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="row g-4 mb-4 d-none" data-echo-group="person">
            @foreach($byPerson as $group)
                @php
                    $person = $group['person'];
                    $photoUrl = $personPhotoUrls->get($person->id);
                @endphp
                <div class="col-md-6 col-lg-4">
                    <div class="d-flex align-items-center gap-3 mb-3">
                        <a href="{{ route('spans.show', $person) }}" class="text-decoration-none flex-shrink-0">
                            @if($photoUrl)
                                <img src="{{ $photoUrl }}"
                                     alt="{{ $person->name }}"
                                     class="rounded explore-echo-person-thumb"
                                     loading="lazy">
                            @else
                                <div class="rounded bg-light d-flex align-items-center justify-content-center explore-echo-person-thumb-placeholder">
                                    <x-icon :span="$person" />
                                </div>
                            @endif
                        </a>
                        <h2 class="h5 mb-0">
                            <a href="{{ route('spans.show', $person) }}" class="text-decoration-none">
                                {{ $group['is_you'] ? 'You' : $person->name }}
                            </a>
                        </h2>
                    </div>
                    <ul class="list-group">
                        @foreach($group['items'] as $echo)
                            @include('explore.partials.echo-item', ['echo' => $echo])
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    @endif

    @if($questions->isNotEmpty())
        <div class="row mb-4">
            <div class="col-12">
                <h2 class="h5 text-uppercase text-muted mb-3">Hear more</h2>
                <ul class="list-group">
                    @foreach($questions as $question)
                        <li class="list-group-item">
                            <a href="{{ route('spans.show', $question['span']) }}">{{ $question['question'] }}</a>
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif

    @if(!$hero && $now->isEmpty() && $comingUp->isEmpty() && $justGone->isEmpty() && $questions->isEmpty())
        <div class="row">
            <div class="col-12">
                <div class="card shadow-sm">
                    <div class="card-body text-center">
                        <p class="mb-0 text-muted">There are no echoes to hear yet.</p>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection

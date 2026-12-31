@extends('layouts.app')

@section('title', 'Echolocation - Explore Lifespan')

@section('page_title')
    <x-breadcrumb :items="[
        [
            'text' => 'Explore',
            'icon' => 'view',
            'icon_category' => 'action',
            'url' => route('explore.index')
        ],
        [
            'text' => 'Echolocation',
            'icon' => 'broadcast',
            'icon_category' => 'bootstrap'
        ]
    ]" />
@endsection

@section('content')
@php
    $drawing = $bounce ?: ($edge ? [
        'kind' => 'edge',
        'label' => $edge['place_name'],
        'line_percent' => $edge['line_percent'],
        'sentence' => $edge['question'],
        'landing_label' => $edge['known'],
    ] : ($answer ? [
        'kind' => 'answer',
        'label' => $answer['landing_month_label'],
        'line_percent' => $answer['line_percent'],
        'sentence' => $answer['summary'],
        'landing_label' => $answer['landing_label'],
    ] : null));
@endphp
<div class="container py-4 explore-echolocation-page">
    @if($needs_birth_date)
        <div class="card shadow-sm">
            <div class="card-body">
                <p class="mb-0">Echolocation needs a full date of birth, so a moment can land on a real day in your life.</p>
            </div>
        </div>
    @else
        <div class="card shadow-sm mb-4">
            <div class="card-body p-4">
                <div class="echolocation-lines" role="img" aria-label="{{ $bounce ? $bounce['sentence'].' '.$bounce['when_label'] : ($edge['question'] ?? ($answer['summary'] ?? 'Your life from birth to today.')) }}">
                    @if($edge)
                        <div class="echolocation-line echolocation-line-other">
                            <span class="echolocation-line-name">{{ $edge['side'] === 'before' ? 'Start' : 'End' }}</span>
                            <span class="echolocation-line-track"></span>
                        </div>
                        <div class="echolocation-drop" data-landing="{{ number_format($edge['line_percent'], 2, '.', '') }}">
                            <span class="echolocation-drop-label">{{ $edge['place_name'] }}</span>
                        </div>
                    @elseif($bounce && $bounce['kind'] === 'same_age')
                        <div class="echolocation-line echolocation-line-other">
                            <span class="echolocation-line-name">{{ $bounce['person_name'] }}</span>
                            <span class="echolocation-line-track"></span>
                        </div>
                        <div class="echolocation-drop" data-landing="{{ number_format($bounce['line_percent'], 2, '.', '') }}">
                            <span class="echolocation-drop-label">{{ $bounce['label'] }}</span>
                        </div>
                    @elseif($bounce)
                        <div class="echolocation-line echolocation-line-other">
                            <span class="echolocation-line-name">{{ $bounce['event_date_label'] }}</span>
                            <span class="echolocation-line-track"></span>
                        </div>
                        <div class="echolocation-drop" data-landing="{{ number_format($bounce['line_percent'], 2, '.', '') }}">
                            <span class="echolocation-drop-label">{{ $bounce['label'] }}</span>
                        </div>
                    @endif

                    <div class="echolocation-line echolocation-line-you">
                        <span class="echolocation-line-name">You</span>
                        <span class="echolocation-line-track">
                            @if($drawing)
                                <span class="echolocation-landing-mark" data-landing="{{ number_format($drawing['line_percent'], 2, '.', '') }}"></span>
                            @endif
                            @foreach($answers as $saved)
                                <span class="echolocation-stay" data-landing="{{ number_format($saved['line_percent'], 2, '.', '') }}" title="{{ $saved['summary'] }}"></span>
                            @endforeach
                        </span>
                    </div>
                    <div class="echolocation-line-ends">
                        <span>Born {{ $birth->format('j F Y') }}</span>
                        <span>Today</span>
                    </div>
                </div>

                <div class="echolocation-plain-text mt-3">
                    @if($bounce)
                        <p class="mb-1">{{ $bounce['sentence'] }}</p>
                        <p class="mb-0">{{ $bounce['when_label'] }}</p>
                    @elseif($edge)
                        <p class="mb-0">{{ $edge['question'] }}</p>
                    @elseif($answer)
                        <p class="mb-0">{{ $answer['summary'] }}.</p>
                    @else
                        <p class="mb-0">There is no unused moment left to land on your line just now.</p>
                    @endif
                    @if(!empty($deferred) && !$edge && !$bounce)
                        <p class="mb-0 mt-2">
                            <a href="{{ route('explore.echolocation', ['continue' => 1]) }}">Finish {{ $deferred['place_name'] }}</a>
                        </p>
                    @endif
                </div>
            </div>
        </div>

        @if($edge)
            <div class="card shadow-sm mb-4">
                <div class="card-body p-4">
                    <h1 class="h4 mb-2">{{ $edge['question'] }}</h1>
                    @error('edge')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                    @error('day')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                    @error('month')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror
                    @error('year')
                        <div class="invalid-feedback d-block">{{ $message }}</div>
                    @enderror

                    <form method="POST" action="{{ route('explore.echolocation.edge') }}" class="echolocation-date-form mt-3">
                        @csrf
                        <input type="hidden" name="connection_span_id" value="{{ $edge['connection_span_id'] }}">
                        <input type="hidden" name="side" value="{{ $edge['side'] }}">
                        <input type="hidden" name="answer" value="date">

                        <div class="row g-2">
                            <div class="col-4">
                                <label for="echolocationDay" class="form-label">Day</label>
                                <input type="text" class="form-control @error('day') is-invalid @enderror" id="echolocationDay" name="day" placeholder="DD" value="{{ old('day') }}" inputmode="numeric">
                            </div>
                            <div class="col-4">
                                <label for="echolocationMonth" class="form-label">Month</label>
                                <input type="text" class="form-control @error('month') is-invalid @enderror" id="echolocationMonth" name="month" placeholder="MM" value="{{ old('month') }}" inputmode="numeric">
                            </div>
                            <div class="col-4">
                                <label for="echolocationYear" class="form-label">Year</label>
                                <input type="text" class="form-control @error('year') is-invalid @enderror" id="echolocationYear" name="year" placeholder="YYYY" value="{{ old('year') }}" inputmode="numeric">
                            </div>
                        </div>
                        <p class="form-text">Year is enough. Month and day are optional.</p>

                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <button type="submit" class="btn btn-primary">Save this date</button>
                        </div>
                    </form>

                    @if($edge['side'] === 'after')
                        <form method="POST" action="{{ route('explore.echolocation.edge') }}" class="mt-2">
                            @csrf
                            <input type="hidden" name="connection_span_id" value="{{ $edge['connection_span_id'] }}">
                            <input type="hidden" name="side" value="after">
                            <input type="hidden" name="answer" value="still">
                            <button type="submit" class="btn btn-outline-primary">I still live there</button>
                        </form>
                    @endif

                    <form method="POST" action="{{ route('explore.echolocation.edge') }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="connection_span_id" value="{{ $edge['connection_span_id'] }}">
                        <input type="hidden" name="side" value="{{ $edge['side'] }}">
                        <input type="hidden" name="answer" value="leave">
                        <button type="submit" class="btn btn-link px-0">Leave this date for now</button>
                    </form>
                </div>
            </div>
        @endif

        @if($bounce)
            <div class="card shadow-sm">
                <div class="card-body p-4">
                    <h1 class="h4 mb-2">{{ $bounce['question'] }}</h1>
                    <p class="text-muted">{{ $bounce['when_label'] }}</p>

                    <form method="POST" action="{{ route('explore.echolocation.answer') }}" class="echolocation-answer-form">
                        @csrf
                        <input type="hidden" name="moment_key" value="{{ $bounce['key'] }}">
                        <input type="hidden" name="place_id" id="echolocationPlaceId" value="{{ old('place_id') }}">

                        <label for="echolocationPlaceName" class="form-label">Place</label>
                        <div class="position-relative">
                            <input
                                type="text"
                                class="form-control @error('place_name') is-invalid @enderror"
                                id="echolocationPlaceName"
                                name="place_name"
                                value="{{ old('place_name') }}"
                                autocomplete="off"
                                required
                            >
                            <div id="echolocationPlaceResults" class="list-group echolocation-place-results d-none"></div>
                        </div>
                        @error('place_name')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror

                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <button type="submit" class="btn btn-primary">Save this place</button>
                        </div>
                    </form>

                    <form method="POST" action="{{ route('explore.echolocation.skip') }}" class="mt-2">
                        @csrf
                        <input type="hidden" name="moment_key" value="{{ $bounce['key'] }}">
                        <button type="submit" class="btn btn-link px-0">Try another moment</button>
                    </form>
                </div>
            </div>
        @endif

        <div class="mt-4">
            <x-spans.timeline-combined-group-konva :span="$personalSpan" :timelineSeed="$timelineSeed ?? null" />
        </div>
    @endif
</div>
@endsection

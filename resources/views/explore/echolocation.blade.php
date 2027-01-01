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
    $bounces = $bounces ?? collect();
@endphp
<div class="container-fluid py-4 explore-echolocation-page">
    @if($needs_birth_date)
        <div class="card shadow-sm">
            <div class="card-body">
                <p class="mb-0">Echolocation needs a full date of birth, so a moment can land on a real day in your life.</p>
            </div>
        </div>
    @else
        @if($edge)
            <div class="card shadow-sm mb-4 echolocation-edge-card">
                <div class="card-body p-4">
                    <div class="echolocation-lines echolocation-lines-compact mb-3" role="img" aria-label="{{ $edge['question'] }}">
                        <div class="echolocation-compact-caption">{{ $edge['side'] === 'before' ? 'Start' : 'End' }}</div>
                        <div class="echolocation-line-track"></div>
                        <div class="echolocation-drop" data-landing="{{ number_format($edge['line_percent'], 2, '.', '') }}">
                            <span class="echolocation-drop-label">{{ $edge['place_name'] }}</span>
                        </div>
                        <div class="echolocation-compact-caption">You</div>
                        <div class="echolocation-line-track echolocation-line-you-track">
                            <span class="echolocation-landing-mark" data-landing="{{ number_format($edge['line_percent'], 2, '.', '') }}"></span>
                            @foreach($answers as $saved)
                                <span class="echolocation-stay" data-landing="{{ number_format($saved['line_percent'], 2, '.', '') }}" title="{{ $saved['summary'] }}"></span>
                            @endforeach
                        </div>
                        <div class="echolocation-line-ends">
                            <span>Born {{ $birth->format('j F Y') }}</span>
                            <span>Today</span>
                        </div>
                    </div>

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
                            <div class="col-4 col-md-2">
                                <label for="echolocationDay" class="form-label">Day</label>
                                <input type="text" class="form-control @error('day') is-invalid @enderror" id="echolocationDay" name="day" placeholder="DD" value="{{ old('day') }}" inputmode="numeric">
                            </div>
                            <div class="col-4 col-md-2">
                                <label for="echolocationMonth" class="form-label">Month</label>
                                <input type="text" class="form-control @error('month') is-invalid @enderror" id="echolocationMonth" name="month" placeholder="MM" value="{{ old('month') }}" inputmode="numeric">
                            </div>
                            <div class="col-4 col-md-2">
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

        @if($bounces->isNotEmpty())
            <p class="text-muted mb-3">Pick any moment that lands in your life, and say where you were living then.</p>
            <div class="row g-3 echolocation-moments">
                @foreach($bounces as $index => $bounce)
                    <div class="col-12 col-md-6 col-xl-4">
                        @include('explore.partials.echolocation-moment', [
                            'bounce' => $bounce,
                            'birth' => $birth,
                            'index' => $index,
                        ])
                    </div>
                @endforeach
            </div>
        @elseif(!$edge)
            <div class="card shadow-sm mb-4">
                <div class="card-body p-4">
                    <div class="echolocation-lines" role="img" aria-label="{{ $answer['summary'] ?? 'Your life from birth to today.' }}">
                        <div class="echolocation-line echolocation-line-you">
                            <span class="echolocation-line-name">You</span>
                            <span class="echolocation-line-track">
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
                        @if($answer)
                            <p class="mb-0">{{ $answer['summary'] }}.</p>
                        @else
                            <p class="mb-0">There is no unused moment left to land on your line just now.</p>
                        @endif
                        @if(!empty($deferred))
                            <p class="mb-0 mt-2">
                                <a href="{{ route('explore.echolocation', ['continue' => 1]) }}">Finish {{ $deferred['place_name'] }}</a>
                            </p>
                        @endif
                    </div>
                </div>
            </div>
        @endif

        <div class="mt-4">
            <x-spans.timeline-combined-group-konva :span="$personalSpan" :timelineSeed="$timelineSeed ?? null" />
        </div>
    @endif
</div>
@endsection

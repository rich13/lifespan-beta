@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[]">
        @if(request()->cookie('time_travel_date'))
            Time Travel: {{ $currentDate->format('F j, Y') }}
        @else
            Experimental homepage
        @endif
    </x-breadcrumb>
@endsection

@section('content')
<div class="container-fluid">
    <div class="alert alert-secondary d-flex justify-content-between align-items-center">
        <span>This is an experimental homepage built from moments and echoes.</span>
        <a href="{{ route('home') }}" class="btn btn-sm btn-outline-secondary">Current homepage</a>
    </div>

    <div class="row">
        <div class="col-md-4">
            <div class="card mb-4" data-home-calendar-moments>
                <div class="card-header">
                    <h3 class="h6 mb-0">
                        <i class="bi bi-calendar-event me-2"></i>
                        This time of year
                    </h3>
                </div>
                <div class="card-body p-2">
                    @if($calendarStartMoments === [] && $calendarEndMoments === [])
                        <p class="text-muted mb-0 px-2 py-2">No moments around this date.</p>
                    @else
                        <div data-home-calendar-starts>
                            <p class="text-uppercase text-muted small px-2 pt-2 mb-1">Births and starts</p>
                            @if($calendarStartMoments === [])
                                <p class="text-muted mb-0 px-2 py-2">No births or starts around this date.</p>
                            @else
                                <div class="list-group list-group-flush">
                                    @foreach($calendarStartMoments as $moment)
                                        <x-home.experimental-moment-item :moment="$moment" />
                                    @endforeach
                                </div>
                            @endif
                        </div>
                        <div data-home-calendar-ends>
                            <p class="text-uppercase text-muted small px-2 pt-3 mb-1">Deaths and ends</p>
                            @if($calendarEndMoments === [])
                                <p class="text-muted mb-0 px-2 py-2">No deaths or ends around this date.</p>
                            @else
                                <div class="list-group list-group-flush">
                                    @foreach($calendarEndMoments as $moment)
                                        <x-home.experimental-moment-item :moment="$moment" />
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card mb-4"
                 id="home-experimental-echoes"
                 data-home-echoes-url="{{ route('home.experimental.echoes') }}">
                <div class="card-header">
                    <h3 class="h6 mb-0">
                        <i class="bi bi-soundwave me-2"></i>
                        Echoes around now
                    </h3>
                </div>
                <div class="card-body" id="home-experimental-echoes-content">
                    <div class="text-center py-3">
                        <div class="spinner-border spinner-border-sm text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="text-muted small mt-2 mb-0">Listening for echoes...</p>
                    </div>
                </div>
            </div>

            <div class="card mb-4" data-home-at-your-age-moments>
                <div class="card-header">
                    <h3 class="h6 mb-0">
                        <i class="bi bi-hourglass-split me-2"></i>
                        At your age
                    </h3>
                </div>
                <div class="card-body p-2">
                    @if($atYourAgeMoments === [])
                        <p class="text-muted mb-0 px-2 py-2">No moments from around your age.</p>
                    @else
                        <div class="list-group list-group-flush">
                            @foreach($atYourAgeMoments as $moment)
                                <x-home.experimental-moment-item :moment="$moment" />
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <div class="col-md-4">
            <div class="card mb-4" data-home-further-afield>
                <div class="card-header">
                    <h3 class="h6 mb-0">
                        <i class="bi bi-compass me-2"></i>
                        Further afield
                    </h3>
                </div>
                <div class="card-body p-2">
                    @if($furtherAfieldMoments === [])
                        <p class="text-muted mb-0 px-2 py-2">No moments to look at yet.</p>
                    @else
                        <div class="list-group list-group-flush">
                            @foreach($furtherAfieldMoments as $moment)
                                <x-home.experimental-moment-item :moment="$moment" />
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>

            <x-home.random-blue-plaque-card />
        </div>
    </div>
</div>
@endsection

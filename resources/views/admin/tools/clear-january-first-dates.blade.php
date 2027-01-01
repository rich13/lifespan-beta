@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Tools', 'url' => route('admin.tools.index')],
        ['text' => 'Clear 1 January dates'],
    ]" />
@endsection

@section('content')
<div class="py-4">
    <div class="row">
        <div class="col-12 mb-4">
            <a href="{{ route('admin.dashboard') }}#data-quality" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Back to Data quality
            </a>
        </div>
    </div>

    @if (session('status'))
        <div class="alert alert-success">
            <i class="bi bi-check-circle me-2"></i>
            {{ session('status') }}
        </div>
    @endif

    <div class="row mb-4">
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['spans']) }}</h4>
                    <small class="text-muted">Spans with a 1 January date</small>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['start_dates']) }}</h4>
                    <small class="text-muted">Start dates</small>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['end_dates']) }}</h4>
                    <small class="text-muted">End dates</small>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">Clear 1 January back to the year</h5>
        </div>
        <div class="card-body">
            <p class="text-muted">
                Where a span has a year and the month and day are both 1, those parts are cleared and the date is stored as the year only.
                A date that really was 1 January is reduced to the year as well.
                Family connections that copy a person's birth or death follow that change.
                Running this again does nothing once those dates have been cleared.
            </p>

            @if ($counts['spans'] === 0)
                <p class="mb-0">Nothing to clear.</p>
            @else
                <form action="{{ route('admin.tools.clear-january-first-dates-action') }}" method="POST" class="d-inline">
                    @csrf
                    <input type="hidden" name="dry_run" value="1">
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="bi bi-eye me-1"></i>Dry run
                    </button>
                </form>
                <form action="{{ route('admin.tools.clear-january-first-dates-action') }}" method="POST" class="d-inline" id="clear-january-first-dates-form" data-span-count="{{ number_format($counts['spans']) }}">
                    @csrf
                    <input type="hidden" name="dry_run" value="0">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-calendar-x me-1"></i>Clear {{ number_format($counts['spans']) }} spans
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if ($sample->isNotEmpty())
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">Sample</h5>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Type</th>
                            <th>Start</th>
                            <th>End</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sample as $span)
                            <tr>
                                <td>{{ $span->name }}</td>
                                <td>{{ $span->type_id }}</td>
                                <td>
                                    @if ($span->start_year && (int) $span->start_month === 1 && (int) $span->start_day === 1)
                                        {{ $span->start_year }}-01-01
                                        <span class="text-muted">→ {{ $span->start_year }}</span>
                                    @elseif ($span->start_year)
                                        {{ $span->start_year }}{{ $span->start_month ? '-' . str_pad($span->start_month, 2, '0', STR_PAD_LEFT) : '' }}{{ $span->start_day ? '-' . str_pad($span->start_day, 2, '0', STR_PAD_LEFT) : '' }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @if ($span->end_year && (int) $span->end_month === 1 && (int) $span->end_day === 1)
                                        {{ $span->end_year }}-01-01
                                        <span class="text-muted">→ {{ $span->end_year }}</span>
                                    @elseif ($span->end_year)
                                        {{ $span->end_year }}{{ $span->end_month ? '-' . str_pad($span->end_month, 2, '0', STR_PAD_LEFT) : '' }}{{ $span->end_day ? '-' . str_pad($span->end_day, 2, '0', STR_PAD_LEFT) : '' }}
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
@endsection

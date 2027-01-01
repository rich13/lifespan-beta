@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Statistics'],
    ]" />
@endsection

@section('content')
<div class="py-4 admin-info" id="admin-info-statistics">
    @include('admin.info.partials.subnav')

    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
        <p class="text-muted mb-0 admin-info-lead">
            Counts for managing the catalogue. Content spans leave out connection spans, which record each relationship.
            Figures from {{ \Carbon\Carbon::parse($report['generated_at'])->timezone(config('app.timezone'))->format('j M Y, H:i') }},
            kept for 10 minutes.
        </p>
        <a href="{{ route('admin.info.statistics', ['refresh' => 1]) }}" class="btn btn-sm btn-outline-secondary">
            <i class="bi bi-arrow-clockwise me-1"></i> Refresh
        </a>
    </div>

    <div class="row g-3 mb-4">
        @foreach ([
            ['Content spans', number_format($report['summary']['content_spans']), 'Excludes connection spans', route('admin.spans.index')],
            ['Connections', number_format($report['summary']['connections']), 'Relationships between spans', route('admin.connections.index')],
            ['Average connections', number_format($report['summary']['average_connections'], 1), 'Median '.number_format($report['summary']['median_connections'], 1).' per content span', null],
            ['Without relationships', number_format($report['summary']['orphan_spans']), 'Content spans with no connections', null],
            ['Placeholders', number_format($report['summary']['placeholder_spans']), 'Content spans still marked placeholder', route('admin.spans.index', ['state' => 'placeholder'])],
            ['Places to geocode', number_format($report['summary']['places_needing_geocoding']), 'Of '.number_format($report['summary']['place_spans']).' places', route('admin.places.index')],
            ['Added in 30 days', number_format($report['summary']['spans_created_last_30_days']), number_format($report['summary']['connections_created_last_30_days']).' connections', null],
            ['Users', number_format($report['summary']['users']), $report['summary']['span_types'].' span types, '.$report['summary']['connection_types'].' connection types', route('admin.users.index')],
        ] as [$label, $value, $hint, $url] )
            <div class="col-6 col-lg-3">
                <div class="card h-100 admin-info-stat">
                    <div class="card-body">
                        <div class="text-muted small">{{ $label }}</div>
                        <div class="admin-info-stat-value">{{ $value }}</div>
                        <div class="small text-muted">
                            @if ($url)
                                <a href="{{ $url }}">{{ $hint }}</a>
                            @else
                                {{ $hint }}
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        @endforeach
    </div>

    <div class="row g-4 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Spans by type</h2>
                    <div class="admin-info-chart admin-info-chart--tall">
                        <canvas id="admin-info-chart-spans"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">State by type</h2>
                    <div class="admin-info-chart admin-info-chart--tall">
                        <canvas id="admin-info-chart-states"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Access</h2>
                    <p class="small text-muted mb-2">Content spans</p>
                    <div class="admin-info-chart">
                        <canvas id="admin-info-chart-access"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Connections per span</h2>
                    <p class="small text-muted mb-2">How many relationships each content span has</p>
                    <div class="admin-info-chart">
                        <canvas id="admin-info-chart-buckets"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Connection span states</h2>
                    <p class="small text-muted mb-2">{{ number_format($report['summary']['connection_spans']) }} connection spans</p>
                    <div class="admin-info-chart">
                        <canvas id="admin-info-chart-connection-states"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Connections by type</h2>
                    <div class="admin-info-chart admin-info-chart--connections">
                        <canvas id="admin-info-chart-connection-types"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Average connections by type</h2>
                    <div class="admin-info-chart admin-info-chart--tall">
                        <canvas id="admin-info-chart-average"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Spans with no relationships</h2>
                    @if (count($report['charts']['orphans_by_type']['labels']) === 0)
                        <p class="text-muted mb-0">Every content span has at least one relationship.</p>
                    @else
                        <div class="admin-info-chart admin-info-chart--tall">
                            <canvas id="admin-info-chart-orphans"></canvas>
                        </div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Dates by type</h2>
                    <div class="admin-info-chart admin-info-chart--tall">
                        <canvas id="admin-info-chart-dates"></canvas>
                    </div>
                </div>
            </div>
        </div>
        <div class="col-12">
            <div class="card">
                <div class="card-body">
                    <h2 class="h5">Added over the last 18 months</h2>
                    <div class="admin-info-chart">
                        <canvas id="admin-info-chart-created"></canvas>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if (count($report['charts']['subtypes']) > 0)
        <h2 class="h4 mb-3">Subtypes</h2>
        <div class="row g-4 mb-4">
            @foreach ($report['charts']['subtypes'] as $index => $subtypeChart)
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-body">
                            <h3 class="h5">{{ $subtypeChart['name'] }}</h3>
                            <div class="admin-info-chart admin-info-chart--tall">
                                <canvas id="admin-info-chart-subtype-{{ $index }}" data-subtype-index="{{ $index }}"></canvas>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <h2 class="h4 mb-3">By span type</h2>
    <div class="table-responsive mb-4">
        <table class="table table-sm align-middle admin-info-table">
            <thead>
                <tr>
                    <th>Type</th>
                    <th class="text-end">Spans</th>
                    <th class="text-end">Placeholders</th>
                    <th class="text-end">No relationships</th>
                    <th class="text-end">Avg connections</th>
                    <th class="text-end">No start date</th>
                    <th class="text-end">Open-ended</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($report['types'] as $type)
                    <tr>
                        <td>
                            <a href="{{ route('admin.spans.index', ['types' => $type['id']]) }}">{{ $type['name'] }}</a>
                            @unless ($type['defined'])
                                <span class="badge text-bg-warning">Not defined</span>
                            @endunless
                        </td>
                        <td class="text-end">{{ number_format($type['spans']) }}</td>
                        <td class="text-end">{{ number_format($type['placeholders']) }} <span class="text-muted">({{ $type['placeholder_percent'] }}%)</span></td>
                        <td class="text-end">{{ number_format($type['orphans']) }}</td>
                        <td class="text-end">{{ number_format($type['average_connections'], 1) }}</td>
                        <td class="text-end">{{ number_format($type['missing_start']) }}</td>
                        <td class="text-end">{{ number_format($type['open_ended']) }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-muted">No content spans yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="row g-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Connection types with no uses</h2>
                    @if (count($report['attention']['unused_connection_types']) === 0)
                        <p class="text-muted mb-0">Every connection type is in use.</p>
                    @else
                        <ul class="mb-0">
                            @foreach ($report['attention']['unused_connection_types'] as $connectionType)
                                <li>
                                    <a href="{{ route('admin.connection-types.show', $connectionType['id']) }}">{{ $connectionType['predicate'] }}</a>
                                    <span class="text-muted">{{ $connectionType['id'] }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Span types with no spans</h2>
                    @if (count($report['attention']['empty_span_types']) === 0)
                        <p class="text-muted mb-0">Every span type has at least one span.</p>
                    @else
                        <ul class="mb-0">
                            @foreach ($report['attention']['empty_span_types'] as $spanType)
                                <li>
                                    <a href="{{ route('admin.span-types.show', $spanType['id']) }}">{{ $spanType['name'] }}</a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Highest placeholder share</h2>
                    <p class="small text-muted">Types with at least five spans.</p>
                    @if (count($report['attention']['placeholder_leaders']) === 0)
                        <p class="text-muted mb-0">No placeholder spans in types of that size.</p>
                    @else
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th>Type</th>
                                    <th class="text-end">Placeholders</th>
                                    <th class="text-end">Share</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($report['attention']['placeholder_leaders'] as $type)
                                    <tr>
                                        <td><a href="{{ route('admin.spans.index', ['types' => $type['id'], 'state' => 'placeholder']) }}">{{ $type['name'] }}</a></td>
                                        <td class="text-end">{{ number_format($type['placeholders']) }}</td>
                                        <td class="text-end">{{ $type['placeholder_percent'] }}%</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-body">
                    <h2 class="h5">Largest owners</h2>
                    <p class="small text-muted">Content spans only.</p>
                    @if (count($report['attention']['top_owners']) === 0)
                        <p class="text-muted mb-0">No content spans yet.</p>
                    @else
                        <table class="table table-sm mb-0">
                            <thead>
                                <tr>
                                    <th>Owner</th>
                                    <th class="text-end">Spans</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($report['attention']['top_owners'] as $owner)
                                    <tr>
                                        <td>
                                            {{ $owner['name'] }}
                                            <div class="small text-muted">{{ $owner['email'] }}</div>
                                        </td>
                                        <td class="text-end">{{ number_format($owner['spans']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <script type="application/json" id="admin-info-statistics-data">@json($report['charts'])</script>
</div>
@endsection

@section('scripts')
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.6/dist/chart.umd.min.js"></script>
@endsection

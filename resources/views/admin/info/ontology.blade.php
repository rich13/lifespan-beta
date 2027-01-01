@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Ontology'],
    ]" />
@endsection

@section('content')
@php
    $summary = $graph['summary'];
@endphp
<div class="py-4 admin-info" id="admin-info-ontology">
    @include('admin.info.partials.subnav')

    <p class="text-muted admin-info-lead">
        The live ontology: {{ number_format($summary['span_types']) }} span types,
        {{ number_format($summary['connection_types']) }} connection types, and
        {{ number_format($summary['relationships']) }} allowed relationships.
        @if ($summary['unused_relationships'] > 0)
            {{ number_format($summary['unused_relationships']) }} of those relationships have no spans yet.
        @endif
        @if ($summary['unexpected_relationships'] > 0)
            {{ number_format($summary['unexpected_relationships']) }} connections use a pair of types the connection type does not allow.
        @endif
        Select a span type or a connection type to read one part of it. Solid lines are in use; dashed lines are allowed but unused.
    </p>

    <div class="admin-info-ontology-toolbar mb-3">
        <button type="button" class="btn btn-sm admin-info-ontology-type active" data-connection-type="" aria-pressed="true">
            All relationships
        </button>
        @foreach ($graph['groups'] as $group)
            <button type="button"
                    class="btn btn-sm admin-info-ontology-type"
                    data-connection-type="{{ $group['type'] }}"
                    title="{{ $group['type'] }}"
                    aria-pressed="false">
                {{ $group['predicate'] }}
                <span class="badge rounded-pill {{ $group['usage'] > 0 ? 'text-bg-light' : 'text-bg-warning' }}">{{ number_format($group['usage']) }}</span>
            </button>
        @endforeach
    </div>

    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" id="ontology-unused-only">
        <label class="form-check-label" for="ontology-unused-only">Only relationships with no spans yet</label>
    </div>

    <div class="admin-info-ontology-layout">
        <div class="admin-info-diagram" id="admin-info-diagram" aria-hidden="true"></div>
        <aside class="admin-info-ontology-panel">
            <h2 class="h6">Span types</h2>
            <div class="admin-info-node-list" id="admin-info-node-list">
                @foreach ($graph['nodes'] as $node)
                    <button type="button"
                            class="admin-info-node-button"
                            data-node-id="{{ $node['id'] }}"
                            aria-pressed="false">
                        <span class="admin-info-swatch" data-colour="{{ $node['colour'] }}"></span>
                        <span class="admin-info-node-button-name">{{ $node['name'] }}</span>
                        <span class="admin-info-node-button-count">{{ number_format($node['count']) }}</span>
                    </button>
                @endforeach
            </div>
            <div id="admin-info-ontology-detail" class="admin-info-ontology-detail">
                <p class="text-muted mb-0">Select a span type or a connection type. The list names every relationship that touches it.</p>
            </div>
        </aside>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4 mb-2">
        <h2 class="h5 mb-0">All relationships</h2>
        <label class="admin-info-search">
            <span class="visually-hidden">Filter relationships</span>
            <input type="search" id="ontology-search" class="form-control form-control-sm" placeholder="Filter relationships">
        </label>
    </div>

    <div class="table-responsive">
        <table class="table table-sm align-middle" id="ontology-relationships">
            <thead>
                <tr>
                    <th>From</th>
                    <th>Relationship</th>
                    <th>To</th>
                    <th class="text-end">In use</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($graph['groups'] as $group)
                    <tr class="ontology-group-row">
                        <th colspan="4">
                            {{ $group['predicate'] }}
                            <span class="text-muted fw-normal">/ {{ $group['inverse_predicate'] }}</span>
                            <span class="badge text-bg-light">{{ $group['type'] }}</span>
                            @if ($group['constraint'])
                                <span class="badge text-bg-secondary">{{ str_replace('_', ' ', $group['constraint']) }}</span>
                            @endif
                            <span class="fw-normal text-muted">{{ number_format($group['usage']) }} in use</span>
                        </th>
                    </tr>
                    @forelse ($group['edges'] as $edge)
                        <tr class="ontology-edge-row" data-usage="{{ $edge['usage'] }}">
                            <td>{{ $edge['source_name'] }}</td>
                            <td>
                                {{ $edge['predicate'] }}
                                <div class="small text-muted">{{ $edge['target_name'] }} {{ $edge['inverse_predicate'] }} {{ $edge['source_name'] }}</div>
                                @if (! empty($edge['unexpected']))
                                    <span class="badge text-bg-warning">Outside the allowed types</span>
                                @endif
                            </td>
                            <td>{{ $edge['target_name'] }}</td>
                            <td class="text-end {{ $edge['usage'] === 0 ? 'text-warning' : '' }}">
                                {{ $edge['usage'] === 0 ? 'None yet' : number_format($edge['usage']) }}
                            </td>
                        </tr>
                    @empty
                        <tr class="ontology-edge-row" data-usage="0">
                            <td colspan="4" class="text-muted">No span types are allowed for this connection type.</td>
                        </tr>
                    @endforelse
                @empty
                    <tr>
                        <td colspan="4" class="text-muted">No connection types are defined.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <script type="application/json" id="admin-info-ontology-data">@json(['nodes' => $graph['nodes'], 'edges' => $graph['edges']])</script>
</div>
@endsection

@section('scripts')
    <script src="https://d3js.org/d3.v7.min.js"></script>
@endsection

@extends('layouts.app')

@section('page_title')
    @php
        $breadcrumbItems = [
            [
                'text' => 'Settings',
                'url' => route('settings.index'),
                'icon' => 'gear',
                'icon_category' => 'action'
            ],
            [
                'text' => 'Privacy',
                'url' => route('settings.privacy'),
                'icon' => 'shield-lock',
                'icon_category' => 'action'
            ]
        ];
    @endphp

    <x-breadcrumb :items="$breadcrumbItems" />
@endsection

@section('content')
    <div class="container-fluid">
        <div class="row">
            <div class="col-md-3">
                <x-settings-nav active="privacy" />
            </div>

            <div class="col-md-9">
                @if(!$personalSpan)
                    <div class="card">
                        <div class="card-body text-center">
                            <i class="bi bi-person-x text-muted mb-3 privacy-empty-icon"></i>
                            <h5 class="card-title text-muted">No Personal Span</h5>
                            <p class="card-text text-muted">
                                You need a personal span before this page can show who can see your connections.
                            </p>
                            <a href="{{ route('spans.create') }}" class="btn btn-outline-primary">
                                <i class="bi bi-plus-circle me-2"></i>Create Personal Span
                            </a>
                        </div>
                    </div>
                @else
                    <div id="settings-privacy">
                        @php
                            $subtypeKey = function (?string $subtype): string {
                                $subtype = is_string($subtype) ? trim($subtype) : '';

                                return $subtype === '' ? 'no_subtype' : $subtype;
                            };
                            $initialSpanTypeConnections = collect($connections)->filter(function (array $row) use ($defaultSpanType, $defaultSpanSubtype, $subtypeKey) {
                                $matchesSpanType = !$defaultSpanType || ($row['other']['type_id'] ?? null) === $defaultSpanType;
                                $matchesSubtype = !$defaultSpanSubtype || $subtypeKey($row['other']['subtype'] ?? null) === $defaultSpanSubtype;

                                return $matchesSpanType && $matchesSubtype;
                            });
                            $initialConnectionTypeCounts = $initialSpanTypeConnections->countBy('connection_type');
                            $initialSubtypeCounts = collect($connections)
                                ->filter(fn (array $row) => !$defaultSpanType || ($row['other']['type_id'] ?? null) === $defaultSpanType)
                                ->countBy(fn (array $row) => $subtypeKey($row['other']['subtype'] ?? null));
                            $showSubtypeFilters = !empty($defaultSpanSubtype);
                        @endphp
                        <x-settings.privacy-overview :overview="$overview" />
                        <div class="card mb-4" id="privacy-connections">
                            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <h5 class="card-title mb-0">
                                    <i class="bi bi-diagram-3 me-2"></i>Connections
                                </h5>
                                <button type="button" class="btn btn-sm btn-secondary me-auto d-none" id="privacy-overview-clear" title="Show all connections">
                                    Only <span class="privacy-overview-clear-label"></span><i class="bi bi-x-lg ms-2" aria-hidden="true"></i><span class="visually-hidden">, show all</span>
                                </button>
                                <div class="d-flex flex-wrap align-items-center gap-2">
                                    <span class="small text-muted">Viewing as</span>
                                    <div class="btn-group btn-group-sm" role="group" aria-label="Viewing as">
                                        <input type="radio" class="btn-check" name="privacy-audience" id="privacy-audience-you" value="you" checked>
                                        <label class="btn btn-outline-primary" for="privacy-audience-you">You</label>

                                        <input type="radio" class="btn-check" name="privacy-audience" id="privacy-audience-guest" value="guest">
                                        <label class="btn btn-outline-primary" for="privacy-audience-guest">Guest</label>

                                        <input type="radio" class="btn-check" name="privacy-audience" id="privacy-audience-group" value="group" @disabled($groups->isEmpty())>
                                        <label class="btn btn-outline-primary" for="privacy-audience-group">Group</label>
                                    </div>
                                    @if($groups->isNotEmpty())
                                        <div class="btn-group flex-wrap" role="group" aria-label="Group audience">
                                            @foreach($groups as $group)
                                                <input type="radio" class="btn-check" name="privacy-group" id="privacy-group-{{ $group->id }}" value="{{ $group->id }}" @checked($loop->first) disabled>
                                                <label class="btn btn-outline-secondary btn-sm" for="privacy-group-{{ $group->id }}">{{ $group->name }}</label>
                                            @endforeach
                                        </div>
                                    @endif
                                    <input type="search" class="form-control form-control-sm privacy-search" id="privacy-search" placeholder="Search connections">
                                </div>
                            </div>
                            <div class="card-body">
                                @if(!empty($spanTypes) || !empty($connectionTypes))
                                    <div class="privacy-type-filters mb-3">
                                        @if(!empty($spanTypes))
                                            <div class="d-flex flex-wrap gap-1 mb-3" role="group" aria-label="Span types">
                                                @foreach($spanTypes as $spanType)
                                                    <input type="radio" class="btn-check privacy-span-type-toggle" name="privacy-span-type" id="privacy-span-type-{{ $spanType['id'] }}" value="{{ $spanType['id'] }}" @checked($spanType['id'] === $defaultSpanType) autocomplete="off">
                                                    <label class="btn btn-sm btn-outline-{{ $spanType['id'] }}" for="privacy-span-type-{{ $spanType['id'] }}">
                                                        <x-icon type="{{ $spanType['id'] }}" category="span" class="me-1" />{{ $spanType['name'] }}
                                                        <span class="badge bg-secondary ms-1 privacy-span-type-count">{{ $spanType['count'] }}</span>
                                                    </label>
                                                @endforeach
                                            </div>
                                        @endif
                                        @if(!empty($spanSubtypes))
                                            <div class="privacy-subtype-filters d-flex flex-wrap gap-1 mb-3 {{ $showSubtypeFilters ? '' : 'd-none' }}" role="group" aria-label="Subtypes">
                                                <span>
                                                    <input type="radio" class="btn-check privacy-subtype-toggle" name="privacy-subtype" id="privacy-subtype-all" value="all" autocomplete="off">
                                                    <label class="btn btn-sm btn-outline-secondary" for="privacy-subtype-all">
                                                        All
                                                        <span class="badge bg-secondary ms-1 privacy-subtype-all-count">{{ $initialSubtypeCounts->sum() }}</span>
                                                    </label>
                                                </span>
                                                @foreach($spanSubtypes as $spanSubtype)
                                                    @php
                                                        $subtypeCount = (int) ($initialSubtypeCounts[$spanSubtype['id']] ?? 0);
                                                        $subtypeVisible = $spanSubtype['span_type'] === $defaultSpanType;
                                                        $subtypeInputId = 'privacy-subtype-'.$spanSubtype['span_type'].'-'.\Illuminate\Support\Str::slug($spanSubtype['id'], '-');
                                                    @endphp
                                                    <span class="privacy-subtype-filter {{ $subtypeVisible ? '' : 'd-none' }}" data-span-type="{{ $spanSubtype['span_type'] }}">
                                                        <input type="radio" class="btn-check privacy-subtype-toggle" name="privacy-subtype" id="{{ $subtypeInputId }}" value="{{ $spanSubtype['id'] }}" @checked($subtypeVisible && $spanSubtype['id'] === $defaultSpanSubtype) autocomplete="off">
                                                        <label class="btn btn-sm btn-outline-secondary" for="{{ $subtypeInputId }}">
                                                            <x-icon type="{{ $spanSubtype['id'] }}" category="subtype" span-type="{{ $spanSubtype['span_type'] }}" class="me-1" />{{ $spanSubtype['name'] }}
                                                            <span class="badge bg-secondary ms-1 privacy-subtype-count">{{ $subtypeVisible ? $subtypeCount : $spanSubtype['count'] }}</span>
                                                        </label>
                                                    </span>
                                                @endforeach
                                            </div>
                                        @endif
                                        @if(!empty($connectionTypes))
                                            <div class="d-flex flex-wrap gap-1" role="group" aria-label="Connection types">
                                                <span>
                                                    <input type="radio" class="btn-check privacy-connection-type-toggle" name="privacy-connection-type" id="privacy-connection-type-all" value="all" autocomplete="off">
                                                    <label class="btn btn-sm btn-outline-secondary" for="privacy-connection-type-all">
                                                        All
                                                        <span class="badge bg-secondary ms-1 privacy-connection-type-all-count">{{ $initialConnectionTypeCounts->sum() }}</span>
                                                    </label>
                                                </span>
                                                @foreach($connectionTypes as $connectionType)
                                                    @php
                                                        $connectionTypeCount = (int) ($initialConnectionTypeCounts[$connectionType['id']] ?? 0);
                                                    @endphp
                                                    <span class="privacy-connection-type-filter {{ $connectionTypeCount === 0 ? 'd-none' : '' }}">
                                                        <input type="radio" class="btn-check privacy-connection-type-toggle" name="privacy-connection-type" id="privacy-connection-type-{{ $connectionType['id'] }}" value="{{ $connectionType['id'] }}" @checked($connectionType['id'] === $defaultConnectionType) autocomplete="off">
                                                        <label class="btn btn-sm btn-outline-secondary" for="privacy-connection-type-{{ $connectionType['id'] }}">
                                                            <x-icon type="{{ $connectionType['id'] }}" category="connection" class="me-1" />{{ $connectionType['name'] }}
                                                            <span class="badge bg-secondary ms-1 privacy-connection-type-count">{{ $connectionTypeCount }}</span>
                                                        </label>
                                                    </span>
                                                @endforeach
                                            </div>
                                        @endif
                                    </div>
                                @endif
                                <p class="text-muted d-none" id="privacy-no-matches">No connections match these filters.</p>
                                @forelse($groupedConnections as $predicate => $rows)
                                    @php
                                        $visibleRows = array_values(array_filter($rows, function (array $row) use ($defaultSpanType, $defaultSpanSubtype, $defaultConnectionType, $subtypeKey) {
                                            $matchesSpanType = !$defaultSpanType || ($row['other']['type_id'] ?? null) === $defaultSpanType;
                                            $matchesSubtype = !$defaultSpanSubtype || $subtypeKey($row['other']['subtype'] ?? null) === $defaultSpanSubtype;
                                            $matchesConnectionType = !$defaultConnectionType || ($row['connection_type'] ?? null) === $defaultConnectionType;

                                            return $matchesSpanType && $matchesSubtype && $matchesConnectionType;
                                        }));
                                    @endphp
                                    <div class="privacy-group mb-3 {{ count($visibleRows) === 0 ? 'd-none' : '' }}">
                                        <div class="privacy-group-rows">
                                            <div class="privacy-shared-subject d-none"></div>
                                            <div class="privacy-group-connections">
                                                @foreach($rows as $row)
                                                    <div class="card privacy-connection privacy-connection-visible {{ (($defaultSpanType && ($row['other']['type_id'] ?? null) !== $defaultSpanType) || ($defaultSpanSubtype && $subtypeKey($row['other']['subtype'] ?? null) !== $defaultSpanSubtype) || ($defaultConnectionType && ($row['connection_type'] ?? null) !== $defaultConnectionType)) ? 'd-none' : '' }}"
                                                         data-connection-id="{{ $row['id'] }}"
                                                         data-search="{{ $row['search'] }}"
                                                         data-span-type="{{ $row['other']['type_id'] }}"
                                                         data-subtype="{{ $subtypeKey($row['other']['subtype'] ?? null) }}"
                                                         data-connection-type="{{ $row['connection_type'] }}"
                                                         data-subject-id="{{ $row['subject']['id'] }}"
                                                         data-access="{{ $row['reach']['access'] }}"
                                                         data-shared-with="{{ json_encode(array_column($row['reach']['shared_with'], 'key')) }}"
                                                         data-audiences="{{ json_encode($row['audiences']) }}"
                                                         data-labels="{{ json_encode($row['labels']) }}"
                                                         title="{{ $row['labels']['you'] }}">
                                                        <div class="card-body">
                                                            <div class="row g-2">
                                                                <div class="col-md-4 privacy-subject-col">
                                                                    <x-settings.privacy-span-card
                                                                        :title="$row['subject']['name']"
                                                                        :item="$row['subject']"
                                                                        :show-thumbnail="true" />
                                                                </div>
                                                                <div class="col-md-4 privacy-connection-col">
                                                                    <x-settings.privacy-span-card
                                                                        :title="ucfirst($row['predicate'])"
                                                                        :item="$row['connection_span']"
                                                                        :visibility-reasons="$row['connection_span']['visibility_reasons'] ?? $row['missing_connection_reasons']" />
                                                                </div>
                                                                <div class="col-md-4 privacy-object-col">
                                                                    <x-settings.privacy-span-card
                                                                        :title="$row['object']['name']"
                                                                        :item="$row['object']"
                                                                        :show-thumbnail="true" />
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                @empty
                                    <p class="text-muted mb-0">This personal span has no connections yet.</p>
                                @endforelse
                            </div>
                        </div>
                        <div id="privacy-access-popover" class="privacy-access-popover d-none" role="dialog" aria-label="Change access"></div>
                    </div>
                @endif
            </div>
        </div>
    </div>
@endsection

@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Tools', 'url' => route('admin.tools.index')],
        ['text' => 'Numbered slug renames'],
    ]" />
@endsection

@section('content')
<div class="py-4 admin-numbered-slug-renames-page">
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

    @if ($errors->any())
        <div class="alert alert-danger">
            <i class="bi bi-exclamation-triangle me-2"></i>
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row mb-4">
        <div class="col-md-3 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['groups']) }}</h4>
                    <small class="text-muted">Collision groups</small>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['proposed']) }}</h4>
                    <small class="text-muted">Proposed renames</small>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['duplicates']) }}</h4>
                    <small class="text-muted">Likely duplicate people</small>
                </div>
            </div>
        </div>
        <div class="col-md-3 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['left_numbered']) }}</h4>
                    <small class="text-muted">Left numbered</small>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">Preview numbered slug renames</h5>
        </div>
        <div class="card-body">
            <p class="text-muted">
                This tool finds slugs such as <code>america-1</code> where the clean slug already belongs to another span.
                The clean slug stays with whoever currently holds it.
                Numbered spans are offered a subtype or type suffix, such as <code>america-person</code> or <code>john-f-kennedy-photo</code>.
                Same-name tracks and albums use the linked artist, then the year.
                Names that already end in a number, such as <code>thom-yorke-1998</code>, are left alone.
                Connections are excluded. Old numbered URLs are not redirected in this version.
            </p>

            <form method="GET" action="{{ route('admin.tools.numbered-slug-renames') }}" class="row g-2 align-items-end mb-3">
                <div class="col-md-6">
                    <label for="numbered-slug-search" class="form-label">Search</label>
                    <input type="search" class="form-control" id="numbered-slug-search" name="q" value="{{ $filters['q'] }}" placeholder="Name or slug">
                </div>
                <div class="col-md-4">
                    <label for="numbered-slug-type" class="form-label">Type</label>
                    <select class="form-select" id="numbered-slug-type" name="type">
                        <option value="" {{ $filters['type'] === '' ? 'selected' : '' }}>All types</option>
                        @foreach (['person', 'band', 'place', 'organisation', 'thing', 'event', 'set'] as $typeId)
                            <option value="{{ $typeId }}" {{ $filters['type'] === $typeId ? 'selected' : '' }}>{{ ucfirst($typeId) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Filter</button>
                </div>
            </form>
        </div>
    </div>

    @if ($duplicates->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header">
                <h5 class="card-title mb-0">Likely duplicate people</h5>
            </div>
            <div class="card-body">
                <p class="text-muted">
                    These people share a normalised name in the same collision group.
                    They are listed for review and are not renamed here.
                    Use the merge tool if they are the same person.
                </p>
                <div class="table-responsive">
                    <table class="table table-sm mb-0">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Slug</th>
                                <th>Group</th>
                                <th>Access</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($duplicates as $duplicate)
                                <tr>
                                    <td>
                                        <a href="{{ route('spans.show', $duplicate['slug'] ?: $duplicate['id']) }}" class="{{ \App\Support\SpanLink::classes($duplicate) }}">{{ $duplicate['name'] }}</a>
                                    </td>
                                    <td><code>{{ $duplicate['slug'] }}</code></td>
                                    <td><code>{{ $duplicate['group'] }}</code></td>
                                    <td>{{ $duplicate['access_level'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    @endif

    <form method="POST" action="{{ route('admin.tools.numbered-slug-renames-action') }}" class="admin-numbered-slug-renames-form">
        @csrf
        <input type="hidden" name="q" value="{{ $filters['q'] }}">
        <input type="hidden" name="type" value="{{ $filters['type'] }}">

        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <h5 class="card-title mb-0">Collision groups</h5>
                <div class="d-flex flex-wrap gap-2">
                    <button type="submit" name="dry_run" value="1" class="btn btn-outline-primary admin-numbered-slug-renames-dry-run" disabled>Dry run selected</button>
                    <button type="submit" name="dry_run" value="0" class="btn btn-primary admin-numbered-slug-renames-apply" disabled>Apply selected</button>
                    <span class="align-self-center text-muted admin-numbered-slug-renames-count">0 selected</span>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0">
                    <thead>
                        <tr>
                            <th scope="col">
                                <input type="checkbox" class="form-check-input admin-numbered-slug-renames-select-all" aria-label="Select all groups on this page">
                            </th>
                            <th>Group</th>
                            <th>Span</th>
                            <th>Type</th>
                            <th>Access</th>
                            <th>Current slug</th>
                            <th>Proposed slug</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($groups as $group)
                            <tr class="table-light">
                                <td>
                                    @if ($group['can_apply'])
                                        <input type="checkbox"
                                               class="form-check-input admin-numbered-slug-renames-checkbox"
                                               name="groups[]"
                                               value="{{ $group['key'] }}"
                                               aria-label="Select group {{ $group['key'] }}">
                                    @endif
                                </td>
                                <td colspan="7">
                                    <strong><code>{{ $group['key'] }}</code></strong>
                                    keeps the clean slug:
                                    <a href="{{ route('spans.show', $group['canonical']['slug'] ?: $group['canonical']['id']) }}" class="{{ \App\Support\SpanLink::classes($group['canonical']) }}">{{ $group['canonical']['name'] }}</a>
                                    <span class="text-muted">({{ $group['canonical']['type_id'] }}{{ $group['canonical']['subtype'] ? ', '.$group['canonical']['subtype'] : '' }})</span>
                                </td>
                            </tr>
                            @foreach ($group['rows'] as $row)
                                <tr>
                                    <td></td>
                                    <td></td>
                                    <td>
                                        <a href="{{ route('spans.show', $row['current_slug'] ?: $row['id']) }}" class="{{ \App\Support\SpanLink::classes($row) }}">{{ $row['name'] }}</a>
                                    </td>
                                    <td>{{ $row['type_id'] }}{{ $row['subtype'] ? ' / '.$row['subtype'] : '' }}</td>
                                    <td>{{ $row['access_level'] }}</td>
                                    <td><code>{{ $row['current_slug'] }}</code></td>
                                    <td>
                                        @if ($row['proposed_slug'])
                                            <code>{{ $row['proposed_slug'] }}</code>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td>{{ $row['reason'] }}</td>
                                </tr>
                            @endforeach
                        @empty
                            <tr>
                                <td colspan="8" class="text-muted">No numbered slug collisions match these filters.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($groups->hasPages())
                <div class="card-body">
                    {{ $groups->links() }}
                </div>
            @endif
        </div>
    </form>
</div>
@endsection

@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Tools', 'url' => route('admin.tools.index')],
        ['text' => 'Echolocation starter collection'],
    ]" />
@endsection

@section('content')
<div class="py-4 admin-echolocation-starter-page">
    <div class="row">
        <div class="col-12 mb-4">
            <a href="{{ route('admin.dashboard') }}#manage" class="btn btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Back to Manage
            </a>
        </div>
    </div>

    <div class="row mb-4">
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['candidates']) }}</h4>
                    <small class="text-muted">Moments found in this database</small>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['selected']) }}</h4>
                    <small class="text-muted">Moments in the starter collection</small>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['matching']) }}</h4>
                    <small class="text-muted">Moments matching the current filters</small>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h5 class="card-title mb-0">Build the starter collection</h5>
            <a href="{{ route('collections.show', $collection) }}" class="btn btn-sm btn-outline-secondary">View collection</a>
        </div>
        <div class="card-body">
            <p class="text-muted">
                These options come from public dated spans already in this database.
                Pick the ones echolocation should use. The collection can be rebuilt on any server without knowing the catalogue in advance.
            </p>

            <form method="GET" action="{{ route('admin.tools.echolocation-starter') }}" class="row g-2 align-items-end mb-3">
                <div class="col-md-4">
                    <label for="starter-search" class="form-label">Search</label>
                    <input type="search" class="form-control" id="starter-search" name="q" value="{{ $filters['q'] }}" placeholder="Name, person, or sentence">
                </div>
                <div class="col-md-3">
                    <label for="starter-kind" class="form-label">Kind</label>
                    <select class="form-select" id="starter-kind" name="kind">
                        <option value="" {{ $filters['kind'] === '' ? 'selected' : '' }}>All kinds</option>
                        <option value="same_date" {{ $filters['kind'] === 'same_date' ? 'selected' : '' }}>Same date</option>
                        <option value="same_age" {{ $filters['kind'] === 'same_age' ? 'selected' : '' }}>Same age</option>
                        <option value="life" {{ $filters['kind'] === 'life' ? 'selected' : '' }}>Life moments</option>
                    </select>
                </div>
                <div class="col-md-3">
                    <label for="starter-status" class="form-label">Status</label>
                    <select class="form-select" id="starter-status" name="status">
                        <option value="" {{ $filters['status'] === '' ? 'selected' : '' }}>All moments</option>
                        <option value="available" {{ $filters['status'] === 'available' ? 'selected' : '' }}>Not in the collection</option>
                        <option value="selected" {{ $filters['status'] === 'selected' ? 'selected' : '' }}>Already in the collection</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn btn-primary w-100">Filter</button>
                </div>
            </form>

            <form method="POST" action="{{ route('admin.tools.echolocation-starter.update') }}" class="admin-echolocation-starter-form">
                @csrf
                <input type="hidden" name="q" value="{{ $filters['q'] }}">
                <input type="hidden" name="kind" value="{{ $filters['kind'] }}">
                <input type="hidden" name="status" value="{{ $filters['status'] }}">

                <div class="d-flex flex-wrap gap-2 mb-3">
                    <button type="submit" name="action" value="add" class="btn btn-primary admin-echolocation-starter-add" disabled>Add selected</button>
                    <button type="submit" name="action" value="remove" class="btn btn-outline-danger admin-echolocation-starter-remove" disabled>Remove selected</button>
                    <span class="align-self-center text-muted admin-echolocation-starter-count">0 selected</span>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th scope="col">
                                    <input type="checkbox" class="form-check-input admin-echolocation-starter-select-all" aria-label="Select all moments on this page">
                                </th>
                                <th scope="col">Moment</th>
                                <th scope="col">Kind</th>
                                <th scope="col">Date</th>
                                <th scope="col">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($candidates as $candidate)
                                <tr>
                                    <td>
                                        <input type="checkbox"
                                               class="form-check-input admin-echolocation-starter-checkbox"
                                               name="keys[]"
                                               value="{{ $candidate['key'] }}"
                                               aria-label="Select {{ $candidate['label'] }}">
                                    </td>
                                    <td>
                                        <div>{{ $candidate['sentence'] }}</div>
                                        @if($candidate['person_name'])
                                            <small class="text-muted">{{ $candidate['person_name'] }}</small>
                                        @endif
                                    </td>
                                    <td>
                                        @if($candidate['group'] === 'same_date')
                                            Same date
                                        @elseif($candidate['group'] === 'same_age')
                                            Same age
                                        @else
                                            Life moment
                                        @endif
                                    </td>
                                    <td class="text-nowrap">{{ $candidate['date_label'] }}</td>
                                    <td>
                                        @if($candidate['in_collection'])
                                            <span class="badge text-bg-success">In collection</span>
                                        @else
                                            <span class="badge text-bg-secondary">Available</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="5" class="text-muted">No moments match these filters.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </form>

            {{ $candidates->links() }}
        </div>
    </div>
</div>
@endsection

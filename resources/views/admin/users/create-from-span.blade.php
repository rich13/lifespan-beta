@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Users', 'url' => route('admin.users.index')],
        ['text' => 'Create User from Span'],
    ]" />
@endsection

@section('content')
<div class="py-4 admin-create-user-from-span-page"
     data-search-url="/api/spans/search"
     data-span-url-template="/api/spans/__SPAN_ID__"
     data-old-span-id="{{ old('span_id') }}">
    <div class="row">
        <div class="col-12 d-flex justify-content-between align-items-center mb-4">
            <div>
                <a href="{{ route('admin.users.index') }}" class="btn btn-outline-secondary">Back to Users</a>
            </div>
        </div>
    </div>

    @if ($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card">
        <div class="card-header">
            <h5 class="card-title mb-0">Create User from Span</h5>
        </div>
        <div class="card-body">
            <p class="text-muted mb-4">
                Convert an existing person span into a personal span for a new user account.
                The selected span keeps its current access level.
            </p>

            <form action="{{ route('admin.users.store-from-span') }}" method="POST">
                @csrf

                <div class="mb-3">
                    <label for="span_search" class="form-label">Select Person Span</label>
                    <div class="position-relative admin-create-user-from-span-search">
                        <input type="text" class="form-control @error('span_id') is-invalid @enderror"
                               id="span_search" placeholder="Search for a person span..." autocomplete="off">
                        <input type="hidden" id="span_id" name="span_id" value="{{ old('span_id') }}" required>

                        <div id="search_results" class="admin-create-user-from-span-results position-absolute w-100 bg-white border rounded shadow-sm overflow-auto d-none">
                        </div>

                        <div id="selected_span_display" class="mt-2 d-none">
                            <div class="alert alert-info mb-0">
                                <strong>Selected:</strong> <span id="selected_span_name"></span>
                                <button type="button" class="btn btn-sm btn-outline-secondary ms-2" id="clear_span_selection">
                                    Change
                                </button>
                            </div>
                        </div>
                    </div>
                    @error('span_id')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                    <div class="form-text">
                        Search for person spans that are not already personal spans. Only person spans will be shown.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="email" class="form-label">Email Address</label>
                    <input type="email" class="form-control @error('email') is-invalid @enderror"
                           id="email" name="email" value="{{ old('email') }}" required>
                    @error('email')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                </div>

                <div class="mb-3">
                    <label for="password" class="form-label">Password</label>
                    <input type="password" class="form-control @error('password') is-invalid @enderror"
                           id="password" name="password" required minlength="8">
                    @error('password')
                        <div class="invalid-feedback">{{ $message }}</div>
                    @enderror
                    <div class="form-text">
                        Password must be at least 8 characters long.
                    </div>
                </div>

                <div class="mb-3">
                    <label for="password_confirmation" class="form-label">Confirm Password</label>
                    <input type="password" class="form-control"
                           id="password_confirmation" name="password_confirmation" required minlength="8">
                </div>

                <div class="alert alert-warning">
                    <h6 class="alert-heading">Important Notes:</h6>
                    <ul class="mb-0">
                        <li>The selected span will become the user's personal span</li>
                        <li>The span's current access level and sharing will stay the same</li>
                        <li>The span's ownership will be transferred to the new user</li>
                        <li>Default sets (Starred, Desert Island Discs) will be created for the new user</li>
                    </ul>
                </div>

                <div class="d-flex justify-content-between">
                    <a href="{{ route('admin.users.index') }}" class="btn btn-secondary">Cancel</a>
                    <button type="submit" class="btn btn-primary">Create User</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endsection

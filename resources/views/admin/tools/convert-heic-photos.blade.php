@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Tools', 'url' => route('admin.tools.index')],
        ['text' => 'Convert HEIC photos'],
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

    @if ($errors = session('conversion_errors'))
        <div class="alert alert-warning">
            <ul class="mb-0">
                @foreach ($errors as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row mb-4">
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['convert']) }}</h4>
                    <small class="text-muted">Need a JPEG conversion</small>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['relink']) }}</h4>
                    <small class="text-muted">JPEG already stored</small>
                </div>
            </div>
        </div>
        <div class="col-md-4 mb-3">
            <div class="card h-100">
                <div class="card-body text-center">
                    <h4 class="mb-1">{{ number_format($counts['missing']) }}</h4>
                    <small class="text-muted">File missing from storage</small>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">
            <h5 class="card-title mb-0">Convert uploaded HEIC photos</h5>
        </div>
        <div class="card-body">
            <p class="text-muted">
                Photos still recorded as HEIC are listed below.
                A conversion decodes the file and stores JPEG copies.
                Where the JPEG is already in storage, the photo record is pointed at that file and the HEIC object is removed.
                Running this again does nothing once every photo is a JPEG.
            </p>

            @if ($counts['total'] === 0)
                <p class="mb-0">No HEIC photos to convert.</p>
            @else
                <form action="{{ route('admin.tools.convert-heic-photos-action') }}" method="POST" class="d-inline">
                    @csrf
                    <input type="hidden" name="dry_run" value="1">
                    <button type="submit" class="btn btn-outline-primary">
                        <i class="bi bi-eye me-1"></i>Dry run
                    </button>
                </form>
                <form action="{{ route('admin.tools.convert-heic-photos-action') }}" method="POST" class="d-inline" id="convert-heic-photos-form" data-photo-count="{{ number_format($counts['total']) }}">
                    @csrf
                    <input type="hidden" name="dry_run" value="0">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-image me-1"></i>Convert {{ number_format($counts['total']) }} photos
                    </button>
                </form>
            @endif
        </div>
    </div>

    @if ($plan->isNotEmpty())
        <div class="card">
            <div class="card-header">
                <h5 class="card-title mb-0">Photos</h5>
            </div>
            <div class="table-responsive">
                <table class="table table-sm mb-0">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Stored file</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($plan as $row)
                            <tr>
                                <td>{{ $row['span']->name }}</td>
                                <td><code>{{ $row['filename'] ?: '—' }}</code></td>
                                <td>
                                    @if ($row['action'] === 'relink')
                                        Point at {{ $row['jpeg_filename'] }}
                                    @elseif ($row['action'] === 'convert')
                                        Convert to {{ $row['jpeg_filename'] }}
                                    @else
                                        File missing from storage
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

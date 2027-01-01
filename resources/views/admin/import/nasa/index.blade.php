@extends('layouts.app')

@section('page_title')
    <x-breadcrumb :items="[
        ['text' => 'Admin', 'url' => route('admin.dashboard')],
        ['text' => 'Import', 'url' => route('admin.import.index')],
        ['text' => 'Import NASA Crewed Programmes'],
    ]" />
@endsection

@section('content')
<div class="container-fluid admin-nasa-import-page"
     data-programme-url="{{ route('admin.import.nasa.programme') }}"
     data-mission-url="{{ route('admin.import.nasa.mission') }}"
     data-import-mission-url="{{ route('admin.import.nasa.import-mission') }}"
     data-import-programme-url="{{ route('admin.import.nasa.import-programme') }}"
     data-status-url="{{ route('admin.import.nasa.status') }}"
     data-cancel-url="{{ route('admin.import.nasa.cancel') }}">
    <div class="row">
        <div class="col-md-3 mb-4">
            <div class="card h-100">
                <div class="card-header">
                    <h6 class="card-title mb-0">
                        <i class="bi bi-rocket-takeoff me-2"></i>Crewed programmes
                    </h6>
                </div>
                <div class="list-group list-group-flush">
                    @foreach($programmes as $programme)
                        <button type="button"
                                class="list-group-item list-group-item-action nasa-programme-item"
                                data-programme-id="{{ $programme['id'] }}">
                            <div class="d-flex w-100 justify-content-between">
                                <h6 class="mb-1">{{ $programme['name'] }}</h6>
                                @if($programme['imported'])
                                    <span class="badge bg-success">Imported</span>
                                @endif
                            </div>
                            <small class="text-muted">{{ $programme['id'] }}</small>
                        </button>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="col-md-9">
            <div class="card mb-4">
                <div class="card-header">
                    <h5 class="card-title mb-0">
                        <i class="bi bi-rocket-takeoff me-2"></i>Import NASA crewed programmes from Wikidata
                    </h5>
                </div>
                <div class="card-body">
                    <p class="mb-3">
                        Each programme is imported as a project run by NASA. Named flights become spaceflight journeys,
                        with crew, vehicles, launch sites, and destinations where Wikidata has them.
                    </p>
                    <div id="nasaImportAlert" class="alert d-none" role="alert"></div>
                    <div id="nasaImportLoading" class="text-center d-none mb-3">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                    </div>
                    <div id="nasaProgrammePreview" class="d-none">
                        <div class="d-flex justify-content-between align-items-start mb-3">
                            <div>
                                <h4 class="nasa-programme-name mb-1"></h4>
                                <p class="text-muted nasa-programme-description mb-0"></p>
                            </div>
                            <div class="btn-group">
                                <button type="button" class="btn btn-primary" id="nasaImportProgrammeButton">
                                    Import programme
                                </button>
                                <button type="button" class="btn btn-outline-danger d-none" id="nasaCancelImportButton">
                                    Cancel import
                                </button>
                            </div>
                        </div>
                        <div id="nasaImportProgress" class="d-none mb-3">
                            <div class="progress">
                                <div class="progress-bar" id="nasaImportProgressBar" role="progressbar"></div>
                            </div>
                            <small class="text-muted" id="nasaImportProgressText"></small>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle">
                                <thead>
                                    <tr>
                                        <th>Mission</th>
                                        <th>Launch</th>
                                        <th>Status</th>
                                        <th></th>
                                    </tr>
                                </thead>
                                <tbody id="nasaMissionRows"></tbody>
                            </table>
                        </div>
                    </div>
                    <div id="nasaMissionPreview" class="d-none mt-4">
                        <h5 class="nasa-mission-name"></h5>
                        <p class="nasa-mission-description text-muted"></p>
                        <dl class="row small">
                            <dt class="col-sm-2">Crew</dt>
                            <dd class="col-sm-10 nasa-mission-crew"></dd>
                            <dt class="col-sm-2">Vehicles</dt>
                            <dd class="col-sm-10 nasa-mission-vehicles"></dd>
                            <dt class="col-sm-2">Places</dt>
                            <dd class="col-sm-10 nasa-mission-places"></dd>
                        </dl>
                        <button type="button" class="btn btn-success" id="nasaImportMissionButton">
                            Import this mission
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
@endsection

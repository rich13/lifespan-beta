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
                'text' => 'Import Settings',
                'url' => route('settings.import'),
                'icon' => 'upload',
                'icon_category' => 'action'
            ],
            [
                'text' => 'Flickr Import',
                'url' => route('settings.import.flickr.index'),
                'icon' => 'camera',
                'icon_category' => 'connection'
            ]
        ];
    @endphp

    <x-breadcrumb :items="$breadcrumbItems" />
@endsection

@section('content')
    <div class="container-fluid flickr-import-page" id="flickr-import-page"
         data-preview-photos-url="{{ route('settings.import.flickr.preview-photos') }}"
         data-preview-photoset-url="{{ route('settings.import.flickr.preview-photoset') }}"
         data-imported-photos-url="{{ route('settings.import.flickr.get-imported-photos') }}"
         data-photosets-url="{{ route('settings.import.flickr.photosets') }}"
         data-import-photos-url="{{ route('settings.import.flickr.import-photos') }}"
         data-import-photoset-url="{{ route('settings.import.flickr.import-photoset') }}"
         data-test-connection-url="{{ route('settings.import.flickr.test-connection') }}"
         data-has-credentials="{{ $hasFlickrUserId ? '1' : '0' }}">
        <div class="row">
            <div class="col-md-3">
                <x-settings-nav active="import" />
            </div>

            <div class="col-md-9">
                @if(session('success'))
                    <div class="alert alert-success alert-dismissible fade show" role="alert">
                        <i class="bi bi-check-circle me-2"></i>
                        {{ session('success') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                @endif

                @if(session('error'))
                    <div class="alert alert-danger alert-dismissible fade show" role="alert">
                        <i class="bi bi-exclamation-triangle me-2"></i>
                        {{ session('error') }}
                        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                    </div>
                @endif

                <div class="card mb-3 flickr-import-config">
                    <div class="card-body py-2">
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <form action="{{ route('settings.import.flickr.store-credentials') }}" method="POST" class="d-flex flex-wrap align-items-center gap-2 flex-grow-1">
                                @csrf
                                <label for="user_id" class="form-label mb-0 text-nowrap">
                                    <i class="bi bi-camera me-1"></i>Flickr ID
                                </label>
                                <input type="text" class="form-control form-control-sm flickr-import-user-id" id="user_id" name="user_id"
                                       value="{{ $flickrUserId }}" required>
                                <button type="submit" class="btn btn-sm btn-outline-primary">
                                    Save
                                </button>
                            </form>

                            @if($hasOAuth)
                                <span class="badge text-bg-success">
                                    <i class="bi bi-shield-check me-1"></i>OAuth connected
                                </span>
                                <form action="{{ route('settings.import.flickr.disconnect') }}" method="POST" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Disconnect</button>
                                </form>
                            @else
                                <span class="badge text-bg-warning">OAuth not connected</span>
                                <a href="{{ route('settings.import.flickr.authorize') }}" class="btn btn-sm btn-primary">
                                    Connect OAuth
                                </a>
                            @endif

                            <button type="button" class="btn btn-sm btn-outline-secondary" id="testConnectionBtn">
                                Test
                            </button>
                            <button type="button" class="btn btn-sm btn-link px-1" data-bs-toggle="collapse" data-bs-target="#flickrImportConfigHelp" aria-expanded="false" aria-controls="flickrImportConfigHelp">
                                Help
                            </button>
                        </div>

                        <div class="collapse mt-2" id="flickrImportConfigHelp">
                            <p class="text-muted small mb-1">
                                Use your Flickr user ID, not your username. You can look it up in
                                <a href="https://www.flickr.com/services/api/explore/flickr.people.getInfo" target="_blank">Flickr's API explorer</a>.
                            </p>
                            <p class="text-muted small mb-0">
                                OAuth gives access to private photos and detailed metadata, including location.
                            </p>
                        </div>

                        <div id="connectionResult" class="mt-2 d-none">
                            <div class="alert mb-0 py-2" id="connectionAlert">
                                <span id="connectionMessage"></span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="card">
                    <div class="card-header py-2">
                        <ul class="nav nav-tabs card-header-tabs" id="flickrImportTabs" role="tablist">
                            <li class="nav-item" role="presentation">
                                <button class="nav-link active" id="flickr-photos-tab" data-bs-toggle="tab" data-bs-target="#flickr-photos-pane" type="button" role="tab" aria-controls="flickr-photos-pane" aria-selected="true">
                                    <i class="bi bi-images me-1"></i>Photos
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="flickr-albums-tab" data-bs-toggle="tab" data-bs-target="#flickr-albums-pane" type="button" role="tab" aria-controls="flickr-albums-pane" aria-selected="false">
                                    <i class="bi bi-collection me-1"></i>Albums
                                </button>
                            </li>
                            <li class="nav-item" role="presentation">
                                <button class="nav-link" id="flickr-imported-tab" data-bs-toggle="tab" data-bs-target="#flickr-imported-pane" type="button" role="tab" aria-controls="flickr-imported-pane" aria-selected="false">
                                    <i class="bi bi-cloud-check me-1"></i>Imported
                                </button>
                            </li>
                        </ul>
                    </div>
                    <div class="card-body">
                        <div class="tab-content">
                            <div class="tab-pane fade show active" id="flickr-photos-pane" role="tabpanel" aria-labelledby="flickr-photos-tab">
                                <form id="importForm" class="flickr-import-toolbar mb-3">
                                    <div class="d-flex flex-wrap align-items-center gap-3">
                                        <div class="form-check mb-0">
                                            <input class="form-check-input" type="checkbox" id="import_private" name="import_private" value="1">
                                            <label class="form-check-label" for="import_private">Private photos</label>
                                        </div>
                                        <div class="form-check mb-0">
                                            <input class="form-check-input" type="checkbox" id="import_metadata" name="import_metadata" value="1" checked>
                                            <label class="form-check-label" for="import_metadata">Metadata &amp; tags</label>
                                        </div>
                                        <div class="form-check mb-0">
                                            <input class="form-check-input" type="checkbox" id="update_existing" name="update_existing" value="1" checked>
                                            <label class="form-check-label" for="update_existing">Update existing</label>
                                        </div>
                                        <div class="ms-auto d-flex flex-wrap gap-2">
                                            <button type="button" class="btn btn-sm btn-outline-secondary" id="selectPhotosPageBtn">Select page</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" id="clearPhotosSelectionBtn">Clear</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" id="reloadPhotosBtn">
                                                <i class="bi bi-arrow-clockwise me-1"></i>Refresh
                                            </button>
                                            <button type="submit" class="btn btn-sm btn-success" id="importBtn" disabled>
                                                <i class="bi bi-cloud-download me-1"></i>Import selected
                                            </button>
                                        </div>
                                    </div>
                                </form>

                                <div id="flickrPhotosImportProgress" class="flickr-import-progress mb-3 d-none">
                                    <div class="d-flex justify-content-between small mb-1">
                                        <span id="flickrPhotosImportProgressText">Importing…</span>
                                        <span id="flickrPhotosImportProgressCount"></span>
                                    </div>
                                    <div class="progress flickr-import-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                        <div id="flickrPhotosImportProgressBar" class="progress-bar progress-bar-striped progress-bar-animated"></div>
                                    </div>
                                </div>

                                <div id="importResult" class="mb-3 d-none">
                                    <div class="alert mb-2" id="importAlert">
                                        <span id="importMessage"></span>
                                    </div>
                                    <div id="importDetails" class="d-none">
                                        <ul id="importDetailsList" class="mb-0"></ul>
                                    </div>
                                </div>

                                <p class="text-muted small mb-2">
                                    Click photos to select them for import. Already imported photos are hidden here and shown in the Imported tab.
                                </p>
                                <div id="flickrPhotosStatus" class="text-muted small mb-2"></div>
                                <div id="flickrPhotosGrid" class="flickr-import-photo-grid"></div>
                                <div id="flickrPhotosPager" class="d-flex justify-content-between align-items-center mt-3 d-none">
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="flickrPhotosPrevBtn">Previous</button>
                                    <span class="small text-muted" id="flickrPhotosPageLabel"></span>
                                    <button type="button" class="btn btn-sm btn-outline-secondary" id="flickrPhotosNextBtn">Next</button>
                                </div>
                            </div>

                            <div class="tab-pane fade" id="flickr-albums-pane" role="tabpanel" aria-labelledby="flickr-albums-tab">
                                <div id="flickrAlbumsListView">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <p class="text-muted small mb-0">Browse albums, then open one to preview its photos before importing.</p>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="loadPhotosetsBtn">
                                            <i class="bi bi-arrow-clockwise me-1"></i>Refresh albums
                                        </button>
                                    </div>
                                    <div id="photosetsList" class="flickr-import-album-grid"></div>
                                </div>

                                <div id="flickrAlbumDetailView" class="d-none">
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="flickrAlbumBackBtn">
                                            <i class="bi bi-arrow-left me-1"></i>Albums
                                        </button>
                                        <h2 class="h5 mb-0" id="flickrAlbumTitle">Album</h2>
                                    </div>

                                    <form id="photosetImportFormElement" class="flickr-import-toolbar mb-3">
                                        @csrf
                                        <input type="hidden" id="selectedPhotosetId" name="photoset_id">
                                        <div class="d-flex flex-wrap align-items-center gap-3">
                                            <div class="form-check mb-0">
                                                <input class="form-check-input" type="checkbox" id="photoset_import_private" name="import_private" value="1">
                                                <label class="form-check-label" for="photoset_import_private">Private photos</label>
                                            </div>
                                            <div class="form-check mb-0">
                                                <input class="form-check-input" type="checkbox" id="photoset_import_metadata" name="import_metadata" value="1" checked>
                                                <label class="form-check-label" for="photoset_import_metadata">Metadata &amp; tags</label>
                                            </div>
                                            <div class="form-check mb-0">
                                                <input class="form-check-input" type="checkbox" id="photoset_update_existing" name="update_existing" value="1" checked>
                                                <label class="form-check-label" for="photoset_update_existing">Update existing</label>
                                            </div>
                                            <div class="ms-auto d-flex flex-wrap gap-2">
                                                <button type="button" class="btn btn-sm btn-outline-secondary" id="selectAlbumPhotosPageBtn">Select page</button>
                                                <button type="button" class="btn btn-sm btn-outline-secondary" id="clearAlbumPhotosSelectionBtn">Clear</button>
                                                <button type="submit" class="btn btn-sm btn-primary" id="photosetImportBtn" disabled>
                                                    <i class="bi bi-download me-1"></i>Import selected
                                                </button>
                                            </div>
                                        </div>
                                    </form>
                                    <p class="text-muted small mb-2">Click photos to select them for import.</p>

                                    <div id="flickrAlbumImportProgress" class="flickr-import-progress mb-3 d-none">
                                        <div class="d-flex justify-content-between small mb-1">
                                            <span id="flickrAlbumImportProgressText">Importing…</span>
                                            <span id="flickrAlbumImportProgressCount"></span>
                                        </div>
                                        <div class="progress flickr-import-progress-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                            <div id="flickrAlbumImportProgressBar" class="progress-bar progress-bar-striped progress-bar-animated"></div>
                                        </div>
                                    </div>

                                    <div id="photosetImportResult" class="mb-3 d-none">
                                        <div class="alert mb-2" id="photosetImportAlert">
                                            <span id="photosetImportMessage"></span>
                                        </div>
                                        <div id="photosetImportDetails" class="d-none">
                                            <ul id="photosetImportDetailsList" class="mb-0"></ul>
                                        </div>
                                    </div>

                                    <div id="flickrAlbumPhotosStatus" class="text-muted small mb-2"></div>
                                    <div id="flickrAlbumPhotosGrid" class="flickr-import-photo-grid"></div>
                                    <div id="flickrAlbumPhotosPager" class="d-flex justify-content-between align-items-center mt-3 d-none">
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="flickrAlbumPhotosPrevBtn">Previous</button>
                                        <span class="small text-muted" id="flickrAlbumPhotosPageLabel"></span>
                                        <button type="button" class="btn btn-sm btn-outline-secondary" id="flickrAlbumPhotosNextBtn">Next</button>
                                    </div>
                                </div>
                            </div>

                            <div class="tab-pane fade" id="flickr-imported-pane" role="tabpanel" aria-labelledby="flickr-imported-tab">
                                <div id="importedPhotosStatus" class="text-muted small mb-2"></div>
                                <div id="importedPhotosContainer" class="flickr-import-photo-grid">
                                    <p class="text-muted mb-0">No Flickr photos imported yet</p>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="flickrImportPreviewModal" tabindex="-1" aria-labelledby="flickrImportPreviewTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h2 class="modal-title h5" id="flickrImportPreviewTitle">Photo preview</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body text-center">
                    <img src="" alt="" id="flickrImportPreviewImage" class="flickr-import-preview-image img-fluid">
                    <p class="text-muted small mt-2 mb-0" id="flickrImportPreviewMeta"></p>
                </div>
                <div class="modal-footer">
                    <a href="#" target="_blank" class="btn btn-outline-secondary" id="flickrImportPreviewFlickrLink">View on Flickr</a>
                    <a href="#" class="btn btn-primary d-none" id="flickrImportPreviewLifespanLink">View in Lifespan</a>
                </div>
            </div>
        </div>
    </div>
@endsection

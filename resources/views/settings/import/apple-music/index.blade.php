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
                'text' => 'Playlist Import',
                'url' => route('settings.import.apple-music.index'),
                'icon' => 'music-note-beamed',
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
                <x-settings-nav active="import" />
            </div>

            <div class="col-md-9">
                <div class="card mb-4">
                    <div class="card-header">
                        <h5 class="card-title mb-0">
                            <i class="bi bi-music-note-beamed me-2"></i>Playlist Import
                        </h5>
                    </div>
                    <div class="card-body">
                        <p class="text-muted">
                            Paste a public Apple Music or Spotify playlist URL. Spotify album names are read from each track page.
                            Each track is matched on Wikidata where possible, reusing artists, albums, and tracks already in the catalogue.
                            Artists are connected to albums, and albums contain the tracks. You can add the imported tracks to a new or existing set. MusicBrainz can fill in more detail later.
                        </p>

                        <div id="appleMusicAlerts"></div>

                        <form id="appleMusicPreviewForm">
                            <div class="mb-3">
                                <label for="appleMusicUrl" class="form-label">Playlist URL</label>
                                <input
                                    type="url"
                                    class="form-control"
                                    id="appleMusicUrl"
                                    name="url"
                                    placeholder="https://open.spotify.com/playlist/… or an Apple Music playlist URL"
                                    required
                                >
                                <div class="form-text">The playlist needs to be public so the tracks can be read.</div>
                            </div>
                            <button type="submit" class="btn btn-outline-primary" id="appleMusicPreviewBtn">
                                <i class="bi bi-eye me-1"></i>Preview playlist
                            </button>
                        </form>
                    </div>
                </div>

                <div class="card mb-4 d-none" id="appleMusicPreviewCard">
                    <div class="card-header">
                        <h5 class="card-title mb-0" id="appleMusicPlaylistTitle">Playlist preview</h5>
                    </div>
                    <div class="card-body">
                        <p class="text-muted mb-3" id="appleMusicPlaylistMeta"></p>

                        <div class="table-responsive mb-4">
                            <table class="table table-sm align-middle mb-0">
                                <thead>
                                    <tr>
                                        <th scope="col">#</th>
                                        <th scope="col">Track</th>
                                        <th scope="col">Artist</th>
                                        <th scope="col">Album</th>
                                        <th scope="col">Status</th>
                                    </tr>
                                </thead>
                                <tbody id="appleMusicTrackRows"></tbody>
                            </table>
                        </div>

                        <fieldset class="mb-3">
                            <legend class="form-label fs-6">Add tracks to a set</legend>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="set_mode" id="setModeNone" value="none" checked>
                                <label class="form-check-label" for="setModeNone">Do not add to a set</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="set_mode" id="setModeExisting" value="existing" @disabled(count($sets) === 0)>
                                <label class="form-check-label" for="setModeExisting">Add to an existing set</label>
                            </div>
                            <div class="form-check mb-2">
                                <input class="form-check-input" type="radio" name="set_mode" id="setModeNew" value="new">
                                <label class="form-check-label" for="setModeNew">Create a new set</label>
                            </div>
                        </fieldset>

                        <div class="mb-3 d-none" id="existingSetWrap">
                            <label for="existingSetId" class="form-label">Existing set</label>
                            <select class="form-select" id="existingSetId">
                                @foreach($sets as $set)
                                    <option value="{{ $set['id'] }}">{{ $set['name'] }}</option>
                                @endforeach
                            </select>
                        </div>

                        <div class="mb-3 d-none" id="newSetWrap">
                            <label for="newSetName" class="form-label">New set name</label>
                            <input type="text" class="form-control" id="newSetName" maxlength="255">
                        </div>

                        <div class="progress mb-3 d-none" id="appleMusicProgressWrap">
                            <div class="progress-bar" id="appleMusicProgressBar" role="progressbar">0%</div>
                        </div>

                        <button type="button" class="btn btn-primary" id="appleMusicImportBtn">
                            <i class="bi bi-download me-1"></i>Import tracks
                        </button>
                        <a href="#" class="btn btn-outline-success d-none" id="appleMusicSetLink">Open set</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
$(document).ready(function() {
    const previewUrl = '{{ route("settings.import.apple-music.preview") }}';
    const startUrl = '{{ route("settings.import.apple-music.start") }}';
    const importTrackUrl = '{{ route("settings.import.apple-music.import-track") }}';
    const csrfToken = $('meta[name="csrf-token"]').attr('content');
    let playlist = null;
    let importing = false;

    function showAlert(type, message) {
        $('#appleMusicAlerts').html(
            '<div class="alert alert-' + type + ' alert-dismissible fade show" role="alert">' +
                $('<div>').text(message).html() +
                '<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>' +
            '</div>'
        );
    }

    function selectedSetMode() {
        return $('input[name="set_mode"]:checked').val();
    }

    function toggleSetFields() {
        const mode = selectedSetMode();
        $('#existingSetWrap').toggleClass('d-none', mode !== 'existing');
        $('#newSetWrap').toggleClass('d-none', mode !== 'new');
    }

    function renderPlaylist(data) {
        playlist = data;
        $('#appleMusicPlaylistTitle').text(data.name || 'Playlist preview');
        const curator = data.curator ? ' by ' + data.curator : '';
        $('#appleMusicPlaylistMeta').text((data.track_count || 0) + ' tracks' + curator);
        if (!$('#newSetName').val()) {
            $('#newSetName').val(data.name || '');
        }

        const $rows = $('#appleMusicTrackRows').empty();
        (data.tracks || []).forEach(function(track) {
            const $row = $('<tr>').attr('data-position', track.position);
            $row.append($('<td>').text(track.position));
            $row.append($('<td>').text(track.title || ''));
            $row.append($('<td>').text(track.artist_name || ''));
            $row.append($('<td>').addClass('track-album').text(track.album_name || ''));
            $row.append($('<td>').addClass('track-status text-muted').text('Ready'));
            $rows.append($row);
        });

        $('#appleMusicPreviewCard').removeClass('d-none');
        $('#appleMusicSetLink').addClass('d-none');
        $('#appleMusicProgressWrap').addClass('d-none');
        $('#appleMusicProgressBar').css('width', '0%').text('0%');
    }

    function setProgress(done, total) {
        const percent = total > 0 ? Math.round((done / total) * 100) : 0;
        $('#appleMusicProgressWrap').removeClass('d-none');
        $('#appleMusicProgressBar').css('width', percent + '%').text(percent + '%');
    }

    function importNextTrack(url, setId, tracks, index, totals, attempt) {
        attempt = attempt || 0;
        if (index >= tracks.length) {
            importing = false;
            $('#appleMusicImportBtn').prop('disabled', false).html('<i class="bi bi-download me-1"></i>Import tracks');
            const summary = 'Imported ' + totals.imported + ' of ' + tracks.length + ' tracks';
            const extra = totals.failed ? '. ' + totals.failed + ' could not be matched.' : '.';
            showAlert(totals.failed ? 'warning' : 'success', summary + extra);
            return;
        }

        const track = tracks[index];
        const $status = $('#appleMusicTrackRows tr[data-position="' + track.position + '"] .track-status');
        $status.removeClass('text-muted text-success text-danger text-warning').addClass('text-primary')
            .text(attempt ? 'Retrying…' : 'Importing…');

        let retrying = false;
        $.ajax({
            url: importTrackUrl,
            type: 'POST',
            data: {
                url: url,
                position: track.position,
                set_id: setId
            },
            headers: {
                'X-CSRF-TOKEN': csrfToken
            }
        }).done(function(response) {
            totals.imported += 1;
            if (response.album_name) {
                $('#appleMusicTrackRows tr[data-position="' + track.position + '"] .track-album').text(response.album_name);
            }
            let label = 'Imported';
            if (response.track && response.track.url) {
                $status.removeClass('text-primary').addClass('text-success').empty()
                    .append($('<a>').attr('href', response.track.url).text(response.track.name || label));
            } else {
                $status.removeClass('text-primary').addClass('text-success').text(label);
            }
        }).fail(function(xhr) {
            const payload = xhr.responseJSON || {};
            const message = payload.error || payload.message || 'Failed';
            if (payload.retryable && attempt < 3) {
                retrying = true;
                $status.removeClass('text-primary').addClass('text-warning').text('MusicBrainz is busy, retrying…');
                window.setTimeout(function() {
                    importNextTrack(url, setId, tracks, index, totals, attempt + 1);
                }, 3000 * (attempt + 1));
                return;
            }
            totals.failed += 1;
            $status.removeClass('text-primary text-warning').addClass('text-danger').text(message);
        }).always(function() {
            if (retrying) {
                return;
            }
            setProgress(index + 1, tracks.length);
            importNextTrack(url, setId, tracks, index + 1, totals);
        });
    }

    $('input[name="set_mode"]').on('change', toggleSetFields);
    toggleSetFields();
    $('#appleMusicProgressBar').css('width', '0%');

    $('#appleMusicPreviewForm').on('submit', function(event) {
        event.preventDefault();
        const url = $.trim($('#appleMusicUrl').val());
        const $btn = $('#appleMusicPreviewBtn');
        $btn.prop('disabled', true).html('<i class="bi bi-hourglass-split me-1"></i>Loading…');

        $.ajax({
            url: previewUrl,
            type: 'POST',
            data: { url: url },
            headers: { 'X-CSRF-TOKEN': csrfToken }
        }).done(function(response) {
            renderPlaylist(response.playlist);
            showAlert('success', 'Playlist loaded. Choose a set if you want one, then import the tracks.');
        }).fail(function(xhr) {
            const message = (xhr.responseJSON && xhr.responseJSON.message) || 'Could not preview that playlist.';
            showAlert('danger', message);
        }).always(function() {
            $btn.prop('disabled', false).html('<i class="bi bi-eye me-1"></i>Preview playlist');
        });
    });

    $('#appleMusicImportBtn').on('click', function() {
        if (!playlist || importing) {
            return;
        }

        const url = $.trim($('#appleMusicUrl').val());
        const mode = selectedSetMode();
        importing = true;
        $('#appleMusicImportBtn').prop('disabled', true).html('<i class="bi bi-hourglass-split me-1"></i>Importing…');

        $.ajax({
            url: startUrl,
            type: 'POST',
            data: {
                url: url,
                set_mode: mode,
                set_id: mode === 'existing' ? $('#existingSetId').val() : null,
                set_name: mode === 'new' ? $.trim($('#newSetName').val()) : null
            },
            headers: { 'X-CSRF-TOKEN': csrfToken }
        }).done(function(response) {
            if (response.set && response.set.url) {
                $('#appleMusicSetLink').attr('href', response.set.url).removeClass('d-none');
            }
            setProgress(0, (playlist.tracks || []).length);
            importNextTrack(url, response.set ? response.set.id : null, playlist.tracks || [], 0, { imported: 0, failed: 0 });
        }).fail(function(xhr) {
            importing = false;
            $('#appleMusicImportBtn').prop('disabled', false).html('<i class="bi bi-download me-1"></i>Import tracks');
            const message = (xhr.responseJSON && xhr.responseJSON.message) || 'Could not start the import.';
            showAlert('danger', message);
        });
    });
});
</script>
@endpush

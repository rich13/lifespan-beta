$(function () {
    const $page = $('.admin-nasa-import-page');
    if (!$page.length) {
        return;
    }

    const csrf = $('meta[name="csrf-token"]').attr('content');
    const urls = {
        programme: $page.data('programme-url'),
        mission: $page.data('mission-url'),
        importMission: $page.data('import-mission-url'),
        importProgramme: $page.data('import-programme-url'),
        status: $page.data('status-url'),
        cancel: $page.data('cancel-url'),
    };

    let selectedProgrammeId = null;
    let selectedMissionId = null;
    let statusTimer = null;

    function showAlert(type, message) {
        const $alert = $('#nasaImportAlert');
        $alert.removeClass('d-none alert-success alert-danger alert-info')
            .addClass('alert-' + type)
            .text(message);
    }

    function hideAlert() {
        $('#nasaImportAlert').addClass('d-none').text('');
    }

    function setLoading(isLoading) {
        $('#nasaImportLoading').toggleClass('d-none', !isLoading);
    }

    function post(url, data) {
        return $.ajax({
            url: url,
            method: 'POST',
            data: data,
            headers: {
                'X-CSRF-TOKEN': csrf,
                'Accept': 'application/json',
            },
        });
    }

    function renderMissions(missions) {
        const $rows = $('#nasaMissionRows');
        $rows.empty();
        if (!missions.length) {
            $rows.append('<tr><td colspan="4" class="text-muted">No missions found on Wikidata for this programme.</td></tr>');
            return;
        }

        missions.forEach(function (mission) {
            const status = mission.imported
                ? '<span class="badge bg-success">Imported</span>'
                : '<span class="badge bg-secondary">Not imported</span>';
            const view = mission.span_url
                ? ' <a href="' + mission.span_url + '" class="badge bg-info text-decoration-none">View</a>'
                : '';
            const $row = $('<tr>');
            $row.append($('<td>').text(mission.name));
            $row.append($('<td>').text(mission.launch_date || '—'));
            $row.append($('<td>').html(status + view));
            $row.append(
                $('<td>').append(
                    $('<button type="button" class="btn btn-sm btn-outline-primary nasa-preview-mission">Preview</button>')
                        .attr('data-mission-id', mission.id)
                )
            );
            $rows.append($row);
        });
    }

    function names(items) {
        if (!items || !items.length) {
            return 'None listed';
        }
        return items.map(function (item) {
            return item.name;
        }).join(', ');
    }

    function loadProgramme(programmeId) {
        selectedProgrammeId = programmeId;
        selectedMissionId = null;
        hideAlert();
        setLoading(true);
        $('#nasaMissionPreview').addClass('d-none');
        $('.nasa-programme-item').removeClass('active');
        $('.nasa-programme-item[data-programme-id="' + programmeId + '"]').addClass('active');

        post(urls.programme, { programme_id: programmeId })
            .done(function (response) {
                const data = response.data || {};
                const programme = data.programme || {};
                $('.nasa-programme-name').text(programme.name || '');
                $('.nasa-programme-description').text(programme.description || '');
                renderMissions(data.missions || []);
                $('#nasaProgrammePreview').removeClass('d-none');
            })
            .fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message
                    : 'Could not load that programme from Wikidata.';
                showAlert('danger', message);
            })
            .always(function () {
                setLoading(false);
            });
    }

    function pollStatus() {
        $.getJSON(urls.status)
            .done(function (response) {
                const progress = response.job_progress || {};
                const importing = !!response.is_importing;
                $('#nasaCancelImportButton').toggleClass('d-none', !importing);
                $('#nasaImportProgress').toggleClass('d-none', !response.job_status);
                const percentage = progress.progress_percentage || 0;
                $('#nasaImportProgressBar').css('width', percentage + '%');
                const current = progress.current_item ? ' — ' + progress.current_item : '';
                $('#nasaImportProgressText').text(
                    (progress.processed || 0) + ' / ' + (progress.total || 0) + current
                );

                if (importing) {
                    statusTimer = window.setTimeout(pollStatus, 2000);
                    return;
                }

                if (response.job_status === 'completed') {
                    showAlert('success', 'Programme import finished.');
                    if (selectedProgrammeId) {
                        loadProgramme(selectedProgrammeId);
                    }
                } else if (response.job_status === 'failed') {
                    showAlert('danger', progress.error || 'Programme import failed.');
                } else if (response.job_status === 'cancelled') {
                    showAlert('info', 'Programme import cancelled.');
                }
            });
    }

    $page.on('click', '.nasa-programme-item', function () {
        loadProgramme($(this).data('programme-id'));
    });

    $page.on('click', '.nasa-preview-mission', function () {
        const missionId = $(this).data('mission-id');
        selectedMissionId = missionId;
        hideAlert();
        setLoading(true);
        post(urls.mission, { mission_id: missionId })
            .done(function (response) {
                const data = response.data || {};
                const mission = data.mission || {};
                $('.nasa-mission-name').text(mission.name || '');
                $('.nasa-mission-description').text(mission.description || '');
                $('.nasa-mission-crew').text(names(data.crew));
                $('.nasa-mission-vehicles').text(names(data.vessels));
                $('.nasa-mission-places').text(names(data.places));
                $('#nasaMissionPreview').removeClass('d-none');
            })
            .fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message
                    : 'Could not load that mission from Wikidata.';
                showAlert('danger', message);
            })
            .always(function () {
                setLoading(false);
            });
    });

    $('#nasaImportMissionButton').on('click', function () {
        if (!selectedMissionId) {
            return;
        }
        const $button = $(this);
        $button.prop('disabled', true);
        hideAlert();
        post(urls.importMission, {
            mission_id: selectedMissionId,
            programme_id: selectedProgrammeId,
        })
            .done(function (response) {
                showAlert('success', response.message || 'Mission imported.');
                if (selectedProgrammeId) {
                    loadProgramme(selectedProgrammeId);
                }
            })
            .fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message
                    : 'Could not import that mission.';
                showAlert('danger', message);
            })
            .always(function () {
                $button.prop('disabled', false);
            });
    });

    $('#nasaImportProgrammeButton').on('click', function () {
        if (!selectedProgrammeId) {
            return;
        }
        hideAlert();
        post(urls.importProgramme, { programme_id: selectedProgrammeId })
            .done(function (response) {
                showAlert('info', response.message || 'Programme import started.');
                if (statusTimer) {
                    window.clearTimeout(statusTimer);
                }
                pollStatus();
            })
            .fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message
                    ? xhr.responseJSON.message
                    : 'Could not start the programme import.';
                showAlert('danger', message);
            });
    });

    $('#nasaCancelImportButton').on('click', function () {
        post(urls.cancel, {})
            .done(function (response) {
                showAlert('info', response.message || 'Cancel requested.');
            });
    });
});

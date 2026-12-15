$(function () {
    $('#convert-heic-photos-form').on('submit', function (event) {
        const count = $(this).attr('data-photo-count');
        if (!window.confirm('Convert ' + count + ' HEIC photos to JPEG?')) {
            event.preventDefault();
        }
    });
});

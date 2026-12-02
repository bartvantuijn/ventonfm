import './jquery';

$(document).ready(function () {
    const $discovery = $('#discovery-results[data-url]');

    if (! $discovery.length) {
        return;
    }

    // Load suggestions after the page is ready.
    $.get($discovery.data('url'))
        .done(function (html) {
            $discovery.html(html);
        })
        .fail(function () {
            $discovery.find('[data-loading]').prop('hidden', true);
            $discovery.find('[data-error]').prop('hidden', false);
        })
        .always(function () {
            $discovery.removeAttr('aria-busy');
            $('.page-heading button').prop('disabled', false);
        });
});

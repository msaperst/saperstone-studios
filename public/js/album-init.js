$(document).ready(function () {
    const config = $('#album-page-config');
    if (!config.length) {
        return;
    }

    window.albumCanDownload = config.attr('data-can-download') === 'true';
    window.showImageTitle = config.attr('data-show-title') === 'true';
    window.album = new Album(config.attr('data-album-id'), 4, Number.parseInt(config.attr('data-total'), 10) || 0);

    initStickyBreadcrumb(function () {
        window.album.loadImages();
    });
});

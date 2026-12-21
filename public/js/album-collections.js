// The cover endpoint authorizes every request server-side. Render protected
// thumbnails as backgrounds, consistent with the existing album image grid.
function initCollectionCovers() {
    $('.album-collection-cover[data-cover-url]').each(function () {
        const cover = $(this);
        const path = cover.attr('data-cover-url');
        if (path) {
            cover.css('background-image', 'url("' + path + '")');
        }
    });
}
$(document).ready(initCollectionCovers);

function initCollectionStickyBreadcrumb() {
    const view = $(window);
    const breadcrumb = $('.breadcrumb');
    const initialTop = breadcrumb.offset().top;
    const logo1 = $('#nav-logo-link-1');
    const logo2 = $('#nav-logo-link-2');
    view.on('scroll resize', function () {
        const navbarBottom = $('.navbar-fixed-top').outerHeight();
        const top = Math.max(80, navbarBottom);
        if (view.scrollTop() > initialTop - top) {
            breadcrumb.addClass('breadcrumb-fixed').css('top', top + 'px');
            breadcrumb.css('width', $('.page-header').width() + 'px');
            logo1.hide();
            logo2.hide();
        } else {
            breadcrumb.removeClass('breadcrumb-fixed').css('top', '').css('width', '');
            logo1.show();
            logo2.show();
        }
    });
}
$(document).ready(initCollectionStickyBreadcrumb);

function groupCollectionFavorites(images) {
    const groups = [];
    const byAlbum = new Map();
    images.forEach(image => {
        const albumId = Number(image.albumId);
        if (!byAlbum.has(albumId)) {
            const group = {albumId, name: image.albumName, images: []};
            byAlbum.set(albumId, group);
            groups.push(group);
        }
        byAlbum.get(albumId).images.push(image);
    });
    return groups;
}

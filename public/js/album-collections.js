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

/**
 * Collection favorites are a projection of the existing per-album favorites.
 * Cards link to the existing image viewer; never render protected images as src.
 */
function showCollectionFavorites() {
    const collectionId = Number($('#collection-favorites-btn').attr('data-collection-id'));
    let offset = 0;
    let busy = false;
    let visible = 0;

    BootstrapDialog.show({
        title: 'Collection Favorites',
        draggable: true,
        message: function () {
            return $('<div>').addClass('collection-favorites-modal')
                .append($('<p>').attr('id', 'collection-favorites-status').attr('role', 'status'))
                .append($('<div>').attr('id', 'collection-favorites-groups'))
                .append($('<button>').attr({id: 'collection-favorites-more', type: 'button'})
                    .addClass('btn btn-default').text('Load more favorites').hide());
        },
        onshown: function () {
            const loadMore = function () {
                if (busy) return;
                busy = true;
                $('#collection-favorites-status').text('Loading favorites…');
                $('#collection-favorites-more').prop('disabled', true);
                $.get('/api/get-collection-favorites.php', {
                    collection: collectionId, offset: offset
                }, null, 'json').done(function (result) {
                    if (!result || !Array.isArray(result.images)) {
                        $('#collection-favorites-status').text('Unable to read favorites.');
                        return;
                    }
                    const images = result.images;
                    groupCollectionFavorites(images).forEach(group => {
                        const groupSelector = '.collection-favorites-group[data-album-id="' + group.albumId + '"]';
                        let wrapper = $('#collection-favorites-groups').find(groupSelector);
                        if (!wrapper.length) {
                            wrapper = $('<section>').addClass('collection-favorites-group')
                                .attr('data-album-id', group.albumId)
                                .append($('<h4>').text(group.name))
                                .append($('<div>').addClass('collection-favorites-grid'));
                            $('#collection-favorites-groups').append(wrapper);
                        }
                        group.images.forEach(image => {
                            const card = $('<div>').addClass('collection-favorite-card')
                                .attr('data-image-id', image.imageId);
                            const link = $('<a>').attr('href', '/user/album.php?album=' +
                                group.albumId + '#' + encodeURIComponent(image.sequence))
                                .attr('aria-label', 'View photo ' + image.sequence + ' in ' + group.name);
                            const thumb = $('<span>').addClass('collection-favorite-cover')
                                .attr('role', 'img')
                                .attr('aria-label', image.title || 'Favorite photo');
                            if (image.location) {
                                // The normal album viewer uses the protected derivative as a CSS background.
                                const safeUrl = String(image.location).replace(/[\\"\r\n]/g, '');
                                thumb.css('background-image', 'url("' + safeUrl + '")');
                            }
                            link.append(thumb).append($('<span>').text(image.title || ('Photo ' + image.sequence)));
                            const remove = $('<button>').attr('type', 'button')
                                .addClass('btn btn-default btn-xs')
                                .text('Remove favorite')
                                .on('click', function () {
                                    const button = $(this);
                                    button.prop('disabled', true);
                                    $.post('/api/unset-favorite.php', {
                                        album: group.albumId, image: image.imageId
                                    }).done(function () {
                                        card.remove();
                                        visible -= 1;
                                        if (!wrapper.find('.collection-favorite-card').length) wrapper.remove();
                                        $('#collection-favorites-status').text(visible ?
                                            visible + ' favorites shown' : 'No favorites in this collection yet.');
                                    }).fail(function () {
                                        $('#collection-favorites-status').text('Unable to remove favorite.');
                                    }).always(function () {
                                        button.prop('disabled', false);
                                    });
                                });
                            card.append(link).append(remove);
                            wrapper.find('.collection-favorites-grid').append(card);
                        });
                    });
                    offset += images.length;
                    visible += images.length;
                    $('#collection-favorites-status').text(visible ?
                        visible + ' favorites shown' : 'No favorites in this collection yet.');
                    $('#collection-favorites-more').toggle(Boolean(result.hasMore));
                }).fail(function () {
                    $('#collection-favorites-status').text('Unable to load favorites. Try again.');
                }).always(function () {
                    busy = false;
                    $('#collection-favorites-more').prop('disabled', false);
                });
            };
            $('#collection-favorites-more').on('click', loadMore);
            loadMore();
        },
        buttons: [{label: 'Done', action: function (dialog) { dialog.close(); }}]
    });
}
$(document).ready(function () {
    $('#collection-favorites-btn').on('click', showCollectionFavorites);
});

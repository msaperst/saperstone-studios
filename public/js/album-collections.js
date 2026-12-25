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
    initStickyBreadcrumb();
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
        size: BootstrapDialog.SIZE_WIDE,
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
                            // Mirror the existing album photo grid: image fills the
                            // card and the favorite action sits in its overlay.
                            const card = $('<div>').addClass('album-card collection-favorite-card is-loaded')
                                .attr('data-image-id', image.imageId)
                                .attr('data-loaded', '1');
                            const link = $('<a>').addClass('album-card-media')
                                .attr('href', '/user/album.php?album=' +
                                    group.albumId + '#' + encodeURIComponent(image.sequence))
                                .attr('aria-label', 'View photo ' + image.sequence + ' in ' + group.name);
                            if (image.thumbnail || image.location) {
                                // Keep protected originals out of img src.
                                const safeUrl = String(image.thumbnail || image.location).replace(/[\\"\r\n]/g, '');
                                link.css('background-image', 'url("' + safeUrl + '")');
                            }
                            const overlay = $('<div>').addClass('album-card-overlay collection-favorite-overlay');
                            const meta = $('<div>').addClass('album-card-meta')
                                .append($('<strong>').text(group.name))
                                .append($('<span>').text(image.title || ('Photo ' + image.sequence)));
                            const actions = $('<div>').addClass('album-card-actions');
                            const remove = $('<button>').attr('type', 'button')
                                .attr('title', 'Remove favorite')
                                .attr('aria-label', 'Remove favorite from ' + group.name)
                                .addClass('album-card-action collection-favorite-remove')
                                .append($('<em>').addClass('fa fa-heart error').attr('aria-hidden', 'true'))
                                .on('click', function () {
                                    const button = $(this);
                                    button.prop('disabled', true);
                                    $.post('/api/unset-favorite.php', {
                                        album: group.albumId, image: image.imageId
                                    }).done(function () {
                                        card.remove();
                                        visible -= 1;
                                        // Deleting an earlier page entry shifts later SQL offsets.
                                        offset = Math.max(0, offset - 1);
                                        if (!wrapper.find('.collection-favorite-card').length) wrapper.remove();
                                        $('#collection-favorites-status').text(visible ?
                                            visible + ' favorites shown' : 'No favorites in this collection yet.');
                                    }).fail(function () {
                                        $('#collection-favorites-status').text('Unable to remove favorite.');
                                    }).always(function () {
                                        button.prop('disabled', false);
                                    });
                                });
                            actions.append(remove);
                            overlay.append(meta).append(actions);
                            card.append(link).append(overlay);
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

function showCollectionDownloadDialog() {
    const collectionId = Number($('#collection-download-btn').attr('data-collection-id'));
    $.get('/api/get-collection-download-preview.php', {collection: collectionId}, null, 'json')
        .done(function (preview) {
            if (!preview || !Array.isArray(preview.groups)) {
                BootstrapDialog.alert('Unable to check available downloads.');
                return;
            }
            BootstrapDialog.show({
                title: 'Download Collection',
                draggable: true,
                message: function () {
                    const holder = $('<div>').addClass('collection-download-dialog');
                    holder.append($('<p>').text('You may download ' + preview.eligible +
                        ' of ' + preview.total + ' photos in this collection.'));
                    const groups = $('<ul>').addClass('collection-download-list');
                    preview.groups.forEach(group => {
                        groups.append($('<li>').text(group.name + ': ' +
                            group.eligible + ' of ' + group.total + ' photos'));
                    });
                    holder.append(groups);
                    holder.append($('<p>').text('Photos without download rights will not be included.'));
                    if (preview.overLimit) {
                        holder.append($('<p>').addClass('alert alert-info').text(
                            'This collection has more than ' + preview.maxImages +
                            ' downloadable photos. Download individual galleries instead.'
                        ));
                    }
                    holder.append($('<p>').addClass('collection-download-terms-text').html(downloadTermsMessage()));
                    holder.append($('<label>').append($('<input>').attr({
                        id: 'collection-download-terms', type: 'checkbox'
                    })).append($('<span>').text(' I agree to the photography download terms.')));
                    holder.append($('<p>').attr('id', 'collection-download-status')
                        .attr('role', 'status').addClass('help-block'));
                    return holder;
                },
                buttons: [{
                    label: 'Download permitted photos',
                    cssClass: 'btn-success',
                    action: function (dialog) {
                        if (preview.overLimit) {
                            $('#collection-download-status').text('Download individual galleries instead.');
                            return;
                        }
                        if (preview.eligible === 0) {
                            $('#collection-download-status').text('No photographs are available to download.');
                            return;
                        }
                        if (!$('#collection-download-terms').prop('checked')) {
                            $('#collection-download-status').text('Please accept the download terms.');
                            return;
                        }
                        const button = this;
                        button.spin();
                        dialog.enableButtons(false);
                        $('#collection-download-status').text('Preparing your private download…');
                        $.post('/api/prepare-collection-download.php', {collection: collectionId})
                            .done(function (response) {
                                let result = response;
                                if (typeof result === 'string') {
                                    try { result = JSON.parse(result); } catch (error) { result = {}; }
                                }
                                if (!result.url || !/^\/api\/download-collection-file\.php\?token=[a-f0-9]{64}$/.test(result.url)) {
                                    $('#collection-download-status').text('Unexpected download response.');
                                    return;
                                }
                                window.location.assign(result.url);
                                dialog.close();
                            }).fail(function (xhr) {
                                let message = 'Unable to prepare the archive. Try individual galleries.';
                                try {
                                    const response = JSON.parse(xhr.responseText);
                                    if (response.error) message = response.error;
                                } catch (error) { /* Preserve safe fallback. */ }
                                $('#collection-download-status').text(message);
                            }).always(function () {
                                button.stopSpin();
                                dialog.enableButtons(true);
                            });
                    }
                }, {
                    label: 'Cancel', action: function (dialog) { dialog.close(); }
                }],
                onshown: function () {
                    if (preview.eligible === 0) {
                        $('#collection-download-status').text('No photographs are available to download.');
                    }
                }
            });
        }).fail(function () {
            BootstrapDialog.alert('Unable to check available downloads.');
        });
}
$(document).ready(function () {
    $('#collection-download-btn').on('click', showCollectionDownloadDialog);
});

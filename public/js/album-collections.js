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

function collectionDownloadBlocker(preview) {
    if (preview.overLimit) {
        return 'This collection exceeds the ' + preview.maxImages +
            '-photo download limit. Download individual galleries instead.';
    }
    if (preview.overBytes) {
        return 'The eligible originals exceed the ' + preview.maxBytesMiB +
            ' MiB ZIP limit. Download individual galleries instead.';
    }
    if (preview.unavailable) {
        return 'One or more original photos are unavailable. Please contact the photographer.';
    }
    if (preview.eligible === 0) {
        return 'No photographs are available to download.';
    }
    return null;
}

// Show actionable messages using Bootstrap's standard alert banners.
function collectionDownloadAlert(message) {
    return $('<div>').addClass('alert alert-danger')
        .attr('role', 'alert').text(message);
}

function showCollectionDownloadDialog() {
    const collectionId = Number($('#collection-download-btn').attr('data-collection-id'));
    $.get('/api/get-collection-download-preview.php', {collection: collectionId}, null, 'json')
        .done(function (preview) {
            if (!preview || !Array.isArray(preview.groups) ||
                !Number.isInteger(preview.eligible) || !Number.isInteger(preview.total) ||
                preview.eligible < 0 || preview.eligible > preview.total) {
                BootstrapDialog.alert('Unable to check available downloads.');
                return;
            }
            const blocker = collectionDownloadBlocker(preview);
            BootstrapDialog.show({
                title: 'Download Collection',
                draggable: true,
                message: function () {
                    const holder = $('<div>').addClass('collection-download-dialog');
                    holder.append($('<p>').text('You may download ' + preview.eligible +
                        ' of ' + preview.total + ' photos in this collection.'));
                    if (blocker) {
                        // Surface a known blocker before the per-album list so
                        // it is visible even with hundreds of child albums.
                        holder.append(collectionDownloadAlert(blocker));
                    }
                    const groups = $('<ul>').addClass('collection-download-list');
                    preview.groups.forEach(group => {
                        groups.append($('<li>').text(group.name + ': ' +
                            group.eligible + ' of ' + group.total + ' photos'));
                    });
                    holder.append(groups);
                    if (!blocker) {
                        holder.append($('<p>').text('Photos without download rights will not be included.'));
                        holder.append($('<p>').addClass('collection-download-terms-text').html(downloadTermsMessage()));
                        holder.append($('<label>').append($('<input>').attr({
                            id: 'collection-download-terms', type: 'checkbox'
                        })).append($('<span>').text(' I agree to the photography download terms.')));
                    }
                    holder.append($('<div>').attr('id', 'collection-download-status')
                        .attr('role', 'status'));
                    return holder;
                },
                buttons: [{
                    id: 'collection-download-confirm',
                    label: 'Download permitted photos',
                    cssClass: 'btn-success',
                    action: function (dialog) {
                        // Still enforce the preflight rule in the action.
                        if (blocker) {
                            return;
                        }
                        if (!$('#collection-download-terms').prop('checked')) {
                            $('#collection-download-status').empty()
                                .append(collectionDownloadAlert('Please accept the download terms.'));
                            return;
                        }
                        const button = this;
                        button.spin();
                        dialog.enableButtons(false);
                        $('#collection-download-status').empty().append(
                            $('<div>').addClass('alert alert-info')
                                .text('Preparing your private download…')
                        );
                        $.post('/api/prepare-collection-download.php', {collection: collectionId})
                            .done(function (response) {
                                let result = response;
                                if (typeof result === 'string') {
                                    try { result = JSON.parse(result); } catch (error) { result = {}; }
                                }
                                if (!result || typeof result !== 'object' ||
                                    !result.url ||
                                    !/^\\/api\\/download-collection-file\\.php\\?token=[a-f0-9]{64}$/.test(result.url)) {
                                    $('#collection-download-status').empty().append(
                                        collectionDownloadAlert('Unexpected download response.')
                                    );
                                    return;
                                }
                                window.location.assign(result.url);
                                dialog.close();
                            }).fail(function (xhr) {
                                let message = 'Unable to prepare the archive. Try individual galleries.';
                                try {
                                    const response = JSON.parse(xhr.responseText);
                                    if (response && typeof response.error === 'string') {
                                        message = response.error;
                                    }
                                } catch (error) { /* Preserve safe fallback. */ }
                                $('#collection-download-status').empty()
                                    .append(collectionDownloadAlert(message));
                            }).always(function () {
                                button.stopSpin();
                                dialog.enableButtons(true);
                            });
                    }
                }, {
                    label: 'Cancel', action: function (dialog) { dialog.close(); }
                }],
                onshown: function (dialog) {
                    if (blocker) {
                        dialog.getButton('collection-download-confirm').disable();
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

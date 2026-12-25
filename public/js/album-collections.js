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

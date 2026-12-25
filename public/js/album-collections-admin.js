// Shared collection dialogs for administrators and uploaders. Uses the
// existing album metadata fields, BootstrapDialog, and AJAX error patterns.
function collectionCanOrganize(data, role, userId) {
    return role === 'admin' || (role === 'uploader' &&
        Number(data.owner) === Number(userId) && !data.shared);
}

function collectionRole() {
    const role = $('#collection-user-context').attr('data-role');
    if (role) {
        return role;
    }
    return typeof my_role === 'undefined' ? 'admin' : my_role;
}

function collectionActorId() {
    const id = $('#collection-user-context').attr('data-id');
    if (id) {
        return Number(id);
    }
    return typeof my_id === 'undefined' ? null : my_id;
}

function collectionError(modal, xhr, fallback) {
    modal.find('.bootstrap-dialog-body').append(
        $('<div>').addClass('alert alert-danger')
            .text(xhr?.responseText || fallback));
}

function collectionReload() {
    // Membership changes affect the cards, so refresh the collection page
    // when necessary; metadata saves update in place separately below.
    if ($('#albums').length) {
        $('#albums').DataTable().ajax.reload(null, false);
    } else {
        window.location.reload();
    }
}

function updateCollectionPageDetails(fields) {
    if (!$('#collection-page-name').length) {
        collectionReload();
        return;
    }
    $('#collection-page-name').text(fields.name);
    $('#collection-breadcrumb-name').text(fields.name);
    $('#collection-page-description').text(fields.description)
        .toggleClass('hidden', !fields.description);
    $('#collection-page-date').text(fields.date ? String(fields.date).slice(0, 10) : '')
        .toggleClass('hidden', !fields.date);
}

function saveCollectionMemberOrder(id, orderedIds, onSuccess, onError) {
    $.post('/api/reorder-collection.php', {
        collection: id,
        order: JSON.stringify(orderedIds)
    }).done(onSuccess).fail((xhr) => {
        onError(xhr.responseText || 'Unable to save album order.');
    });
}

function currentCollectionMemberIds(list) {
    return list.children('.collection-member-row').map(function () {
        return Number($(this).attr('data-child-id'));
    }).get();
}

function restoreCollectionMemberOrder(list, children) {
    children.forEach(function (child) {
        list.append(list.find('.collection-member-row[data-child-id="' + Number(child.id) + '"]'));
    });
}

function applyCollectionCardOrder(ids) {
    const holder = $('#collection-galleries');
    if (!holder.length) {
        collectionReload();
        return;
    }
    ids.forEach(function (id) {
        holder.append(holder.find('.album-collection-card[data-child-album-id="' + Number(id) + '"]'));
    });
}

function persistCollectionMemberOrder(data, list) {
    const ids = currentCollectionMemberIds(list);
    if (ids.every(function (id, index) { return Number(data.children[index].id) === id; })) {
        return;
    }
    saveCollectionMemberOrder(data.id, ids, function () {
        const byId = new Map(data.children.map(function (child) { return [Number(child.id), child]; }));
        data.children = ids.map(function (id) { return byId.get(id); });
        applyCollectionCardOrder(ids);
    }, function (message) {
        restoreCollectionMemberOrder(list, data.children);
        BootstrapDialog.alert(message);
    });
}


function openCreateCollectionDialog() {
    BootstrapDialog.show({
        draggable: true,
        title: 'Add A New Collection',
        message: function () {
            return albumMetadataInputs('new-collection', 'Collection', {});
        },
        buttons: [{
            label: 'Create Collection',
            cssClass: 'btn-success',
            action: function (dialog) {
                this.spin();
                dialog.enableButtons(false);
                $.post('/api/create-collection.php', {
                    name: $('#new-collection-name').val(),
                    description: $('#new-collection-description').val(),
                    date: $('#new-collection-date').val()
                }).done((id) => {
                    if ($.isNumeric(id) && Number(id) > 0) {
                        dialog.close();
                        editCollection(Number(id), true);
                    } else {
                        collectionError(this.closest('.modal-content'), null, 'Unable to create collection.');
                    }
                }).fail((xhr) => {
                    collectionError(this.closest('.modal-content'), xhr, 'Unable to create collection.');
                }).always(() => {
                    this.stopSpin();
                    dialog.enableButtons(true);
                });
            }
        }, {
            label: 'Cancel',
            action: function (dialog) { dialog.close(); }
        }]
    });
}

function confirmDeleteCollection(data, editDialog) {
    const count = data.children.length;
    BootstrapDialog.show({
        draggable: true,
        title: 'Delete Collection?',
        message: 'Delete "' + escapeAlbumListHtml(data.name) + '"? ' +
            count + ' child albums and any other collection memberships will be preserved. ' +
            'All photos and individual album codes will be preserved, but inherited access ' +
            'will end; some albums may become difficult for clients to find.',
        buttons: [{
            label: 'Delete Collection',
            cssClass: 'btn-danger',
            action: function (dialog) {
                this.spin();
                dialog.enableButtons(false);
                $.post('/api/delete-collection.php', {id: data.id}).done(() => {
                    dialog.close();
                    if (editDialog) editDialog.close();
                    if ($('#albums').length) {
                        collectionReload();
                    } else {
                        // The current URL is no longer valid after deletion.
                        window.location.assign('/user/index.php');
                    }
                }).fail((xhr) => {
                    collectionError(this.closest('.modal-content'), xhr, 'Unable to delete collection.');
                }).always(() => {
                    this.stopSpin();
                    dialog.enableButtons(true);
                });
            }
        }, {
            label: 'Cancel',
            action: function (dialog) { dialog.close(); }
        }]
    });
}

function openAttachAlbumDialog(collection) {
    // The My Albums table intentionally hides child rows. Fetch candidates
    // independently so albums in OTHER collections remain selectable here.
    $.get('/api/get-attachable-albums.php', {collection: collection.id}, function (result) {
        showAttachableAlbums(collection, result.data);
    }, 'json').fail((xhr) => {
        BootstrapDialog.alert(xhr.responseText || 'Unable to load available albums.');
    });
}

// Search client-side within the albums the server already authorized. Keep
// the search field intact after each successful attachment so admins can add
// several matching albums without reopening a 1,500-item picker.
function filterAttachableAlbums(albums, query) {
    const normalized = String(query || '').trim().toLocaleLowerCase();
    return albums.filter(row => String(row.name).toLocaleLowerCase().includes(normalized));
}

function renderAttachableAlbumOptions(rows, query) {
    const select = $('#collection-attach-album').empty();
    const matches = filterAttachableAlbums(rows, query);
    select.append($('<option>').val('').text(matches.length
        ? 'Select an album' : 'No matching albums'));
    matches.slice(0, 100).forEach(row => {
        select.append($('<option>').val(String(row.id)).text(row.name));
    });
    select.prop('disabled', !matches.length);
    $('#collection-attach-count').text(matches.length > 100
        ? 'Showing first 100 of ' + matches.length + ' matches — type to narrow the results.'
        : matches.length + ' matching albums');
}

function showAttachableAlbums(collection, albums) {
    // This API has already applied collection membership and ownership filters.
    const rows = albums.filter(row => !row.isCollection);
    let attached = false;
    BootstrapDialog.show({
        draggable: true,
        title: 'Attach Existing Album',
        message: function () {
            const holder = $('<div>');
            holder.append($('<label>').attr('for', 'collection-attach-filter').text('Filter albums'));
            holder.append($('<input>').attr({
                id: 'collection-attach-filter',
                type: 'search',
                autocomplete: 'off',
                placeholder: 'Search by album name'
            }).addClass('form-control'));
            holder.append($('<label>').attr('for', 'collection-attach-album').text('Choose an album'));
            holder.append($('<select>').attr('id', 'collection-attach-album').addClass('form-control'));
            holder.append($('<p>').attr('id', 'collection-attach-count')
                .addClass('help-block').attr('aria-live', 'polite'));
            holder.append($('<p>').attr('id', 'collection-attach-status')
                .addClass('help-block').attr('role', 'status'));
            return holder;
        },
        onshown: function () {
            $('#collection-attach-filter').on('input', function () {
                renderAttachableAlbumOptions(rows, $(this).val());
            });
            renderAttachableAlbumOptions(rows, '');
            $('#collection-attach-filter').trigger('focus');
        },
        onhidden: function () {
            if (attached) collectionReload();
        },
        buttons: [{
            label: 'Attach Album',
            cssClass: 'btn-success',
            action: function (dialog) {
                const selectedId = Number($('#collection-attach-album').val());
                if (!selectedId || !rows.some(row => Number(row.id) === selectedId)) {
                    $('#collection-attach-status').text('Choose an available album first.');
                    return;
                }
                this.spin();
                dialog.enableButtons(false);
                $.post('/api/set-album-parent.php', {
                    album: selectedId,
                    parent: collection.id
                }).done(() => {
                    const index = rows.findIndex(row => Number(row.id) === selectedId);
                    rows.splice(index, 1);
                    attached = true;
                    $('#collection-attach-status').text('Album added. You can add another or close this dialog.');
                    renderAttachableAlbumOptions(rows, $('#collection-attach-filter').val());
                }).fail((xhr) => {
                    collectionError(this.closest('.modal-content'), xhr, 'Unable to attach album.');
                }).always(() => {
                    this.stopSpin();
                    dialog.enableButtons(true);
                });
            }
        }, {
            label: 'Done',
            action: function (dialog) { dialog.close(); }
        }]
    });
}


// Use the same collection payload and escaping everywhere. Detaching only
// clears album membership; it must never call the album deletion endpoint.
function collectionMembersMarkup(data, canOrganize) {
    const children = data.children || [];
    const rows = children.map(function (child) {
        const id = Number(child.id);
        const name = escapeAlbumListHtml(child.name);
        const count = Number(child.imageCount);
        const reorder = canOrganize
            ? '<span class="collection-member-drag-handle" title="Drag to reorder" aria-hidden="true">☷</span>' +
              '<button type="button" class="btn btn-xs btn-default collection-member-move-up" ' +
              'aria-label="Move ' + name + ' up">↑</button>' +
              '<button type="button" class="btn btn-xs btn-default collection-member-move-down" ' +
              'aria-label="Move ' + name + ' down">↓</button>'
            : '';
        const remove = canOrganize
            ? '<button type="button" class="btn btn-xs btn-default collection-member-remove" ' +
              'data-child-id="' + id + '" aria-label="Remove ' + name +
              ' from collection">Remove from collection</button>'
            : '';
        return '<div class="list-group-item collection-member-row" data-child-id="' + id + '">' +
            reorder + '<a href="/user/album.php?album=' + id + '">' + name + '</a>' +
            '<span class="text-muted"> — ' + count + ' photos</span>' + remove + '</div>';
    }).join('');
    return '<div class="collection-editor-members">' +
        '<h4>Albums in this collection (' + children.length + ')</h4>' +
        '<div id="collection-members" class="list-group">' +
        (rows || '<p class="text-muted">No albums in this collection yet.</p>') +
        '</div></div>';
}

function confirmRemoveFromCollection(collection, child, onSuccess) {
    BootstrapDialog.show({
        draggable: true,
        title: 'Remove Album from Collection?',
        message: 'Remove "' + escapeAlbumListHtml(child.name) + '" from "' +
            escapeAlbumListHtml(collection.name) + '"? The album and all of its photos, ' +
            'favorites and individual code will remain available. ' +
            'Any inherited access through this collection will end unless another accessible collection still grants it.',
        buttons: [{
            label: 'Remove from Collection',
            cssClass: 'btn-warning',
            action: function (dialog) {
                this.spin();
                dialog.enableButtons(false);
                $.post('/api/set-album-parent.php', {
                    album: child.id, collection: collection.id, parent: ''
                }).done(() => {
                    dialog.close();
                    onSuccess();
                }).fail((xhr) => {
                    collectionError(this.closest('.modal-content'), xhr, 'Unable to remove album from collection.');
                }).always(() => {
                    this.stopSpin();
                    dialog.enableButtons(true);
                });
            }
        }, {
            label: 'Cancel',
            action: function (dialog) { dialog.close(); }
        }]
    });
}

function showEditCollectionDialog(data, role, refreshAfterClose = false) {
    const currentRole = role || collectionRole();
    const canOrganize = collectionCanOrganize(data, currentRole, collectionActorId());
    const actions = [];
    if (canOrganize) {
        actions.push({
            label: 'Add New Album',
            cssClass: 'btn-info',
            action: function () { openCreateAlbumDialog(data.id); }
        }, {
            label: 'Attach Existing Album',
            cssClass: 'btn-info',
            action: function () { openAttachAlbumDialog(data); }
        }, {
            label: 'Delete Collection',
            cssClass: 'btn-danger',
            action: function (dialog) { confirmDeleteCollection(data, dialog); }
        });
    }
    actions.push({
        label: 'Save Details',
        cssClass: 'btn-success',
        action: function (dialog) {
            this.spin();
            dialog.enableButtons(false);
            const activeModal = dialog.getModal();
            const fields = {
                id: data.id,
                name: activeModal.find('#edit-collection-name').val(),
                description: activeModal.find('#edit-collection-description').val(),
                date: activeModal.find('#edit-collection-date').val()
            };
            if (currentRole === 'admin') {
                fields.code = activeModal.find('#collection-code').val();
            }
            $.post('/api/update-collection.php', fields).done(() => {
                // Newly created collections refresh after the editor closes.
                if (!refreshAfterClose) updateCollectionPageDetails(fields);
                dialog.close();
            }).fail((xhr) => {
                collectionError(this.closest('.modal-content'), xhr, 'Unable to save collection.');
            }).always(() => {
                this.stopSpin();
                dialog.enableButtons(true);
            });
        }
    }, {
        label: 'Close',
        action: function (dialog) { dialog.close(); }
    });
    // Register delegated handlers before rendering the modal. BootstrapDialog
    // moves its message elements during construction, so binding inside
    // onshown is not reliable for dynamically inserted member controls.
    const memberActions = $(document);
    const moveSelector = '#collection-members .collection-member-move-up, #collection-members .collection-member-move-down';
    const removeSelector = '#collection-members .collection-member-remove';
    memberActions.off('click.collectionMembers', moveSelector);
    memberActions.off('click.collectionMembers', removeSelector);
    if (canOrganize) {
        memberActions.on('click.collectionMembers', moveSelector, function () {
            const member = $(this).closest('.collection-member-row');
            if ($(this).hasClass('collection-member-move-up')) {
                const previous = member.prev('.collection-member-row');
                if (!previous.length) return;
                member.insertBefore(previous);
            } else {
                const next = member.next('.collection-member-row');
                if (!next.length) return;
                member.insertAfter(next);
            }
            persistCollectionMemberOrder(data, $('#collection-members'));
        });
        memberActions.on('click.collectionMembers', removeSelector, function () {
            const childId = Number($(this).attr('data-child-id'));
            const child = (data.children || []).find(entry => Number(entry.id) === childId);
            if (!child) return;
            confirmRemoveFromCollection(data, child, function () {
                collectionReload();
                editorDialog.close();
            });
        });
    }
    const editorDialog = BootstrapDialog.show({
        draggable: true,
        size: BootstrapDialog.SIZE_WIDE,
        cssClass: 'album-management-dialog',
        title: 'Edit Collection',
        message: function () {
            let fields = albumMetadataInputs('edit-collection', 'Collection', data);
            if (currentRole === 'admin') {
                fields += '<input id="collection-code" aria-label="Access Code" ' +
                    'placeholder="Access Code" class="form-control" type="text" value="' +
                    escapeAlbumListHtml(data.code || '') + '"/>';
            }
            if (data.shared && currentRole !== 'admin') {
                fields += '<p class="text-muted">Only administrators may reorganize a shared collection.</p>';
            }
            return fields + collectionMembersMarkup(data, canOrganize);
        },
        buttons: actions,
        onhidden: function () {
            if (refreshAfterClose) collectionReload();
        },
        onshown: function (dialog) {
            if (!canOrganize) {
                return;
            }
            const list = dialog.getModal().find('#collection-members');
            if ((data.children || []).length > 1) {
                list.sortable({
                    axis: 'y',
                    handle: '.collection-member-drag-handle',
                    update: function () { persistCollectionMemberOrder(data, list); }
                });
            }

        }
    });
}

function editCollection(id, refreshAfterClose = false) {
    $.get('/api/get-collection.php', {id: id}, function (data) {
        showEditCollectionDialog(data, undefined, refreshAfterClose);
    }, 'json').fail((xhr) => {
        BootstrapDialog.alert(xhr.responseText || 'Unable to load collection.');
        if (refreshAfterClose) collectionReload();
    });
}

$(document).ready(function () {
    $('#add-collection-btn').click(openCreateCollectionDialog);
    $('#edit-collection-btn').click(function () {
        editCollection(Number($(this).attr('data-collection-id')));
    });
    $(document).on('click', '.collection-edit-album-btn', function () {
        editAlbum(Number($(this).attr('data-album-id')));
    });
    $(document).on('click', '.collection-detach-album-btn', function () {
        const albumId = Number($(this).attr('data-album-id'));
        const collectionId = Number($(this).attr('data-collection-id'));
        $.get('/api/get-collection.php', {id: collectionId}, function (collection) {
            const child = (collection.children || []).find(
                entry => Number(entry.id) === albumId
            );
            if (!child || !collectionCanOrganize(collection, collectionRole(), collectionActorId())) {
                BootstrapDialog.alert('This album can no longer be removed from this collection.');
                return;
            }
            confirmRemoveFromCollection(collection, child, collectionReload);
        }, 'json').fail(function (xhr) {
            BootstrapDialog.alert(xhr.responseText || 'Unable to load collection.');
        });
    });
});

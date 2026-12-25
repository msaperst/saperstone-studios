const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumContext} = require('./helpers/album-test-utils');

const scriptPath = 'public/js/album-collections-admin.js';

test('collection management opens the shared Bootstrap create dialog', () => {
    const {environment} = createAlbumContext(scriptPath);
    environment.element('#add-collection-btn').trigger('click');
    assert.equal(environment.dialogs.at(-1).title, 'Add A New Collection');
});

test('collection creation calls the API and refreshes the existing album list', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queuePost('/api/create-collection.php', {type: 'success', data: '27'});
    environment.queueGet('/api/get-collection.php', {
        type: 'success', data: {id: 27, name: 'Family Mitzvah', owner: 5, shared: false, children: []}
    });
    environment.element('#new-collection-name').val('Family Mitzvah');
    environment.element('#new-collection-description').val('Celebration');
    environment.element('#new-collection-date').val('2026-10-28');
    context.openCreateCollectionDialog();
    const config = environment.dialogs.at(-1);
    const button = environment.createButton('__create_collection__');
    button.closestResult = environment.element('__create_collection_modal__');
    config.buttons[0].action.call(button, environment.createDialog());
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/create-collection.php',
        data: {
            name: 'Family Mitzvah',
            description: 'Celebration',
            date: '2026-10-28'
        }
    });
    assert.equal(environment.calls.reload.length, 0);
    assert.equal(environment.calls.get.at(-1).url, '/api/get-collection.php');
    const editConfig = environment.dialogs.at(-1);
    assert.equal(editConfig.title, 'Edit Collection');
    assert.equal(editConfig.message().includes('collection-code'), true);
    editConfig.onhidden();
    assert.equal(environment.calls.reload.length, 1);
});

test('only administrators can change membership of a shared collection', () => {
    const {context} = createAlbumContext(scriptPath);
    assert.equal(context.collectionCanOrganize({owner: 4, shared: false}, 'uploader', 4), true);
    assert.equal(context.collectionCanOrganize({owner: 4, shared: true}, 'uploader', 4), false);
    assert.equal(context.collectionCanOrganize({owner: 5, shared: false}, 'uploader', 4), false);
    assert.equal(context.collectionCanOrganize({owner: 5, shared: true}, 'admin', 1), true);
    assert.equal(context.collectionCanOrganize({owner: 4, shared: false}, 'downloader', 4), false);
});

test('deletion confirmation explicitly preserves child albums and warns about access', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.confirmDeleteCollection({
        id: 27,
        name: 'Family Event',
        children: [{id: 1}, {id: 2}, {id: 3}]
    });
    const config = environment.dialogs.at(-1);
    assert.match(config.message, /3 child albums/);
    assert.match(config.message, /any other collection memberships will be preserved/);
    assert.match(config.message, /inherited access/);
    assert.deepEqual(Array.from(config.buttons, button => button.label), ['Delete Collection', 'Cancel']);
});

test('collection editor has no collection-level cover picker for either management role', () => {
    const {context, environment} = createAlbumContext(scriptPath, {myId: 4});
    const data = {
        id: 27, name: 'Family Event', description: '', date: '2026-10-28',
        children: [], owner: 4, shared: false
    };
    for (const role of ['admin', 'uploader']) {
        context.showEditCollectionDialog(data, role);
        const actions = Array.from(environment.dialogs.at(-1).buttons, item => item.label.trim());
        assert.equal(actions.includes('Choose Cover'), false);
        assert.deepEqual(actions, ['Add New Album', 'Attach Existing Album', 'Delete Collection', 'Save Details', 'Close']);
    }
});

test('an uploader collection edit cannot contain access-code controls', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showEditCollectionDialog({
        id: 27,
        name: 'Family Event',
        description: '',
        date: '2026-10-28',
        children: [],
        owner: 4,
        shared: false
    }, 'uploader');
    assert.equal(environment.dialogs.at(-1).cssClass, 'album-management-dialog');
    const message = environment.dialogs.at(-1).message();
    assert.doesNotMatch(message, /collection-code|Access Code/);
});

test('collection page edit control invokes the same editor as the albums table', () => {
    const {environment} = createAlbumContext(scriptPath, {lengths: {'#albums': 0}});
    environment.element('#edit-collection-btn').attr('data-collection-id', '27');
    environment.queueGet('/api/get-collection.php', {
        type: 'success',
        data: {id: 27, name: 'Family Event', description: 'Before',
            date: '', code: 'EVENT', owner: 1, shared: true, children: []}
    });
    environment.element('#edit-collection-btn').trigger('click');
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.get.at(-1))), {
        url: '/api/get-collection.php',
        data: {id: 27}
    });
    const dialog = environment.dialogs.at(-1);
    assert.equal(dialog.title, 'Edit Collection');
    assert.equal(dialog.message().includes('collection-code'), true);
});

test('saving collection metadata on its page updates in place without requiring DataTables', () => {
    const {context, environment, window} = createAlbumContext(scriptPath, {lengths: {'#albums': 0}});
    let refreshes = 0;
    window.location = {reload: () => { refreshes++; }};
    context.showEditCollectionDialog({
        id: 27, name: 'Family Event', description: 'Before',
        date: '', code: 'EVENT', owner: 1, shared: true, children: []
    }, 'admin');
    const activeModal = '__dialog_modal_1__';
    environment.element(activeModal + ' #edit-collection-name').val('Family Event');
    environment.element(activeModal + ' #edit-collection-description').val('After');
    environment.element(activeModal + ' #edit-collection-date').val('');
    environment.element(activeModal + ' #collection-code').val('EVENT');
    environment.queuePost('/api/update-collection.php', {type: 'success', data: ''});
    const config = environment.dialogs.at(-1);
    const save = config.buttons.find(button => button.label === 'Save Details');
    const button = environment.createButton('__save_collection_page__');
    button.closestResult = environment.element('__collection_page_modal__');
    save.action.call(button, environment.createDialog());
    assert.equal(environment.calls.post.at(-1).url, '/api/update-collection.php');
    assert.equal(environment.calls.post.at(-1).data.description, 'After');
    assert.equal(environment.calls.reload.length, 0);
    assert.equal(refreshes, 0);
});

test('collection saves use the active modal fields, not stale hidden copies', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showEditCollectionDialog({
        id: 27, name: 'Family Event', description: '', date: '',
        code: '', owner: 1, shared: false, children: []
    }, 'admin');
    const config = environment.dialogs.at(-1);
    const modal = '__dialog_modal_1__';
    environment.element('#collection-code').val('STALECODE');
    environment.element(modal + ' #edit-collection-name').val('Family Event');
    environment.element(modal + ' #edit-collection-description').val('Updated');
    environment.element(modal + ' #edit-collection-date').val('');
    environment.element(modal + ' #collection-code').val('CURRENTCODE');
    environment.queuePost('/api/update-collection.php', {type: 'success', data: ''});
    const save = config.buttons.find(button => button.label === 'Save Details');
    save.action.call(environment.createButton(), environment.createDialog());
    assert.equal(environment.calls.post.at(-1).data.code, 'CURRENTCODE');
    assert.equal(environment.calls.post.at(-1).data.description, 'Updated');
});

test('deleting a collection from its page navigates back to albums, never to a deleted URL', () => {
    const {context, environment, window} = createAlbumContext(scriptPath, {lengths: {'#albums': 0}});
    const visited = [];
    window.location = {assign: path => visited.push(path)};
    context.confirmDeleteCollection({id: 27, name: 'Family Event', children: []});
    environment.queuePost('/api/delete-collection.php', {type: 'success', data: ''});
    const button = environment.createButton('__delete_collection__');
    button.closestResult = environment.element('__collection_delete_modal__');
    environment.dialogs.at(-1).buttons[0].action.call(button, environment.createDialog());
    assert.deepEqual(visited, ['/user/index.php']);
});



test('new child album from collection page attaches and refreshes without a DataTable', () => {
    const {context, environment, window} = createAlbumContext(scriptPath, {lengths: {'#albums': 0}});
    let reloads = 0;
    window.location = {reload: () => { reloads++; }};
    environment.queuePost('/api/create-album.php', {type: 'success', data: '31'});
    environment.queuePost('/api/set-album-parent.php', {type: 'success', data: ''});
    context.openCreateAlbumDialog(27);
    const config = environment.dialogs.at(-1);
    const button = environment.createButton('__create_child_on_collection_page__');
    button.closestResult = environment.element('__new_child_modal__');
    config.buttons[0].action.call(button, environment.createDialog());
    assert.deepEqual(environment.calls.post.map(call => call.url),
        ['/api/create-album.php', '/api/set-album-parent.php']);
    assert.equal(environment.calls.reload.length, 0);
    assert.equal(reloads, 1);
});

test('album attachment list API failure is shown without opening an empty picker', () => {
    const {context, environment} = createAlbumContext(scriptPath, {
        lengths: {'#albums': 0}
    });
    environment.queueGet('/api/get-attachable-albums.php', {
        type: 'failure', xhr: {responseText: 'Could not load albums'}
    });
    context.openAttachAlbumDialog({id: 27});
    assert.equal(environment.alerts.at(-1), 'Could not load albums');
    assert.equal(environment.dialogs.length, 0);
});

test('attaching an existing album uses cross-collection candidate API', () => {
    const {context, environment} = createAlbumContext(scriptPath, {lengths: {'#albums': 0}});
    environment.queueGet('/api/get-attachable-albums.php', {
        type: 'success',
        data: {data: [
            {id: 30, name: 'Standalone album'},
            {id: 31, name: 'Another collection', isCollection: true}
        ]}
    });
    context.openAttachAlbumDialog({id: 27, name: 'Family Event'});
    assert.equal(environment.calls.get.at(-1).url, '/api/get-attachable-albums.php');
    assert.equal(environment.dialogs.at(-1).title, 'Attach Existing Album');
});


test('collection editor lists children and shows a clear non-destructive remove action', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showEditCollectionDialog({
        id: 27, name: 'Family Event', description: '', date: '',
        owner: 1, shared: true, children: [
            {id: 41, name: 'Bimah <Session>', imageCount: 7},
            {id: 42, name: 'Celebration', imageCount: 18}
        ]
    }, 'admin');
    const markup = environment.dialogs.at(-1).message();
    assert.match(markup, /Albums in this collection/);
    assert.match(markup, /Bimah &lt;Session&gt;/);
    assert.doesNotMatch(markup, /Bimah <Session>/);
    assert.match(markup, /data-child-id="41"/);
    assert.match(markup, /data-child-id="42"/);
    assert.match(markup, /Remove from collection/);
    assert.doesNotMatch(markup, /Delete Album/);
});

test('shared collection shows its children but no remove controls to an uploader', () => {
    const {context, environment} = createAlbumContext(scriptPath, {myId: 4});
    context.showEditCollectionDialog({
        id: 27, name: 'Shared Event', description: '', date: '',
        owner: 4, shared: true, children: [{id: 41, name: 'Bimah', imageCount: 7}]
    }, 'uploader');
    const markup = environment.dialogs.at(-1).message();
    assert.match(markup, /Bimah/);
    assert.doesNotMatch(markup, /collection-member-remove/);
});

test('collection removal confirmation explains lost inherited access and preserves children', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.confirmRemoveFromCollection({id: 27, name: 'Family Event'}, {
        id: 41, name: 'Bimah'
    }, () => {});
    const dialog = environment.dialogs.at(-1);
    assert.equal(dialog.title, 'Remove Album from Collection?');
    assert.match(dialog.message, /Bimah/);
    assert.match(dialog.message, /album and all of its photos/);
    assert.match(dialog.message, /inherited access/);
    assert.deepEqual(Array.from(dialog.buttons, b => b.label), ['Remove from Collection', 'Cancel']);
});

test('confirmed collection removal reuses the membership API and reloads children', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    let refreshes = 0;
    context.confirmRemoveFromCollection({id: 27, name: 'Family Event'}, {
        id: 41, name: 'Bimah'
    }, () => { refreshes++; });
    environment.queuePost('/api/set-album-parent.php', {type: 'success', data: ''});
    const dialog = environment.createDialog();
    const button = environment.createButton('__confirm_detach__');
    button.closestResult = environment.element('__detach_dialog__');
    environment.dialogs.at(-1).buttons[0].action.call(button, dialog);
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/set-album-parent.php',
        data: {album: 41, collection: 27, parent: ''}
    });
    assert.equal(refreshes, 1);
});

test('failed collection removal leaves the child in place and shows an error', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    let refreshes = 0;
    context.confirmRemoveFromCollection({id: 27, name: 'Family Event'}, {
        id: 41, name: 'Bimah'
    }, () => { refreshes++; });
    environment.queuePost('/api/set-album-parent.php', {
        type: 'failure', xhr: {responseText: 'You cannot modify a shared collection'}
    });
    const button = environment.createButton('__failed_detach__');
    button.closestResult = environment.element('__detach_dialog__');
    environment.dialogs.at(-1).buttons[0].action.call(button, environment.createDialog());
    assert.equal(refreshes, 0);
    assert.equal(environment.calls.post.length, 1);
});

test('removing a member is wired from the shared editor dialog, not just a standalone helper', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const calls = [];
    context.confirmRemoveFromCollection = (collection, child, callback) => {
        calls.push({collection: collection.id, child: child.id, hasCallback: typeof callback === 'function'});
    };
    context.showEditCollectionDialog({
        id: 27, name: 'Family Event', description: '', date: '',
        owner: 1, shared: false, children: [{id: 41, name: 'Bimah', imageCount: 7}]
    }, 'admin');
    const config = environment.dialogs.at(-1);
    const dialog = environment.createDialog();
    config.onshown(dialog);
    const handler = environment.element('__document__').delegatedHandlers
        .get('click.collectionMembers #collection-members .collection-member-remove');
    assert.equal(typeof handler, 'function');
    const button = environment.createButton('__member_remove__');
    button.attr('data-child-id', '41');
    handler.call(button);
    assert.deepEqual(calls, [{collection: 27, child: 41, hasCallback: true}]);
});

test('collection editor names its creation action Add New Album', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showEditCollectionDialog({
        id: 27, name: 'Mitzvah', description: '', date: '', owner: 1,
        shared: false, children: []
    }, 'admin');
    const labels = environment.dialogs.at(-1).buttons.map(b => b.label);
    assert.ok(labels.includes('Add New Album'));
    assert.ok(!labels.includes('Add New Child'));
});

test('collection save updates visible collection details without reloading page', () => {
    const {context, environment, window} = createAlbumContext(scriptPath, {lengths: {'#albums': 0, '#collection-page-name': 1}});
    let reloads = 0;
    window.location = {reload: () => { reloads++; }};
    environment.element('#collection-page-name').text('Before');
    context.showEditCollectionDialog({
        id: 27, name: 'Before', description: 'Old', date: '2026-01-01',
        owner: 1, shared: false, code: '', children: []
    }, 'admin');
    const activeModal = '__dialog_modal_1__';
    environment.element(activeModal + ' #edit-collection-name').val('After');
    environment.element(activeModal + ' #edit-collection-description').val('Updated description');
    environment.element(activeModal + ' #edit-collection-date').val('2026-10-30');
    environment.element(activeModal + ' #collection-code').val('');
    environment.queuePost('/api/update-collection.php', {type: 'success', data: ''});
    const config = environment.dialogs.at(-1);
    const button = environment.createButton('__save__');
    button.closestResult = environment.element('__save-modal__');
    config.buttons.find(b => b.label === 'Save Details').action.call(button, environment.createDialog());
    assert.equal(environment.element('#collection-page-name').text(), 'After');
    assert.equal(environment.element('#collection-page-description').text(), 'Updated description');
    assert.equal(environment.element('#collection-breadcrumb-name').text(), 'After');
    assert.equal(environment.element('#collection-page-date').text(), '2026-10-30');
    assert.equal(reloads, 0);
    assert.equal(environment.calls.reload.length, 0);
});

test('collection editor renders drag and keyboard controls only when user may organize it', () => {
    const {context, environment} = createAlbumContext(scriptPath, {myId: 4});
    const data = {id: 27, name: 'Mitzvah', owner: 4, shared: false,
        children: [{id: 41, name: 'Ceremony', imageCount: 1}, {id: 42, name: 'Party', imageCount: 1}]};
    context.showEditCollectionDialog(data, 'uploader');
    let markup = environment.dialogs.at(-1).message();
    assert.match(markup, /collection-member-drag-handle/);
    assert.match(markup, /collection-member-move-up/);
    assert.match(markup, /collection-member-move-down/);
    data.shared = true;
    context.showEditCollectionDialog(data, 'uploader');
    markup = environment.dialogs.at(-1).message();
    assert.doesNotMatch(markup, /collection-member-drag-handle/);
    assert.doesNotMatch(markup, /collection-member-move-up/);
});

test('reordering albums from edit collection uses existing API and reports failures', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queuePost('/api/reorder-collection.php', {type: 'success', data: ''});
    let completed = 0;
    context.saveCollectionMemberOrder(27, [42, 41], () => { completed++; }, () => {});
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/reorder-collection.php',
        data: {collection: 27, order: '[42,41]'}
    });
    assert.equal(completed, 1);
    environment.queuePost('/api/reorder-collection.php', {
        type: 'failure', xhr: {responseText: 'Reordering forbidden'}
    });
    let errors = [];
    context.saveCollectionMemberOrder(27, [41, 42], () => {}, (message) => { errors.push(message); });
    assert.deepEqual(errors, ['Reordering forbidden']);
});

test('collection page edit album action delegates to the existing admin editor', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const calls = [];
    context.editAlbum = id => calls.push(id);
    const button = environment.element('.collection-edit-album-btn').attr('data-album-id', '41');
    environment.element('__document__').delegatedHandlers
        .get('click .collection-edit-album-btn').call(button);
    assert.deepEqual(calls, [41]);
});

test('collection card remove action reuses authorized detach confirmation', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const confirmations = [];
    context.confirmRemoveFromCollection = (collection, child, onSuccess) => {
        confirmations.push({collection: collection.id, child: child.id, callback: typeof onSuccess});
    };
    environment.queueGet('/api/get-collection.php', {
        type: 'success',
        data: {id: 27, name: 'Family Event', owner: 1, shared: true,
            children: [{id: 41, name: 'Celebration'}]}
    });
    const button = environment.element('.collection-detach-album-btn')
        .attr('data-album-id', '41').attr('data-collection-id', '27');
    environment.element('__document__').delegatedHandlers
        .get('click .collection-detach-album-btn').call(button);
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.get.at(-1))), {
        url: '/api/get-collection.php', data: {id: 27}
    });
    assert.deepEqual(confirmations, [{collection: 27, child: 41, callback: 'function'}]);
    assert.equal(environment.calls.post.length, 0);
});

test('collection card removal handles missing membership and loading errors without mutation', () => {
    const {environment} = createAlbumContext(scriptPath);
    const button = environment.element('.collection-detach-album-btn')
        .attr('data-album-id', '41').attr('data-collection-id', '27');
    const handler = environment.element('__document__').delegatedHandlers
        .get('click .collection-detach-album-btn');
    environment.queueGet('/api/get-collection.php', {
        type: 'success', data: {id: 27, owner: 1, shared: false, children: []}
    });
    handler.call(button);
    assert.match(environment.alerts.at(-1), /can no longer be removed/);
    environment.queueGet('/api/get-collection.php', {
        type: 'failure', xhr: {responseText: 'Access denied'}
    });
    handler.call(button);
    assert.equal(environment.alerts.at(-1), 'Access denied');
    assert.equal(environment.calls.post.length, 0);
});

test('collection actor context reads role and ID from the page', () => {
    const {context, environment} = createAlbumContext(scriptPath, {myId: 3});
    environment.element('#collection-user-context').attr({
        'data-role': 'uploader', 'data-id': '4'
    });
    assert.equal(context.collectionRole(), 'uploader');
    assert.equal(context.collectionActorId(), 4);
});

test('collection mutation errors are escaped and remain inside the dialog', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const modal = environment.element('__edit_modal__');
    context.collectionError(modal, {responseText: '<script>alert(1)</script>'}, 'Fallback');
    const message = environment.element('__edit_modal__ .bootstrap-dialog-body').appended.at(-1);
    assert.equal(message.text(), '<script>alert(1)</script>');
    assert.equal(message.hasClass('alert-danger'), true);
    context.collectionError(modal, null, 'Fallback');
    assert.equal(environment.element('__edit_modal__ .bootstrap-dialog-body').appended.at(-1).text(), 'Fallback');
});

test('reordering a collection reports server failures and leaves its cards alone', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const errors = [];
    environment.queuePost('/api/reorder-collection.php', {
        type: 'failure', xhr: {responseText: 'Order not allowed'}
    });
    context.saveCollectionMemberOrder(27, [42, 41], () => {
        assert.fail('Rejected order must not be applied');
    }, error => errors.push(error));
    assert.equal(errors[0], 'Order not allowed');
    assert.equal(environment.calls.post.at(-1).data.order, '[42,41]');
});

test('collection cards are reordered without reloading the album table', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const holder = environment.element('#collection-galleries');
    context.applyCollectionCardOrder([42, 41]);
    assert.equal(holder.appended.length, 2);
    assert.equal(environment.calls.reload.length, 0);
    assert.ok(holder.appended[0].selector.includes('42'));
    assert.ok(holder.appended[1].selector.includes('41'));
});

test('failed create-collection response keeps the dialog open and restores controls', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.openCreateCollectionDialog();
    environment.queuePost('/api/create-collection.php', {type: 'success', data: 'not-an-id'});
    const button = environment.createButton('__create_failed__');
    button.closestResult = environment.element('__create_modal__');
    const dialog = environment.createDialog();
    environment.dialogs.at(-1).buttons[0].action.call(button, dialog);
    assert.equal(dialog.closed, false);
    assert.equal(button.stopSpinCount, 1);
    assert.equal(dialog.buttonsEnabled, true);
    assert.equal(environment.calls.reload.length, 0);
    assert.equal(environment.element('__create_modal__ .bootstrap-dialog-body').appended.at(-1).text(),
        'Unable to create collection.');
});

test('attaching an album reports server errors instead of refreshing the page', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showAttachableAlbums({id: 27}, [{id: 41, name: 'Photo Booth'}]);
    environment.dialogs.at(-1).onshown();
    environment.element('#collection-attach-album').val('41');
    environment.queuePost('/api/set-album-parent.php', {
        type: 'failure', xhr: {responseText: 'Album belongs to another collection'}
    });
    const dialog = environment.createDialog();
    const button = environment.createButton('__attach_failed__');
    button.closestResult = environment.element('__attach_modal__');
    environment.dialogs.at(-1).buttons[0].action.call(button, dialog);
    assert.equal(dialog.closed, false);
    assert.equal(button.stopSpinCount, 1);
    assert.equal(environment.calls.reload.length, 0);
    assert.equal(environment.element('__attach_modal__ .bootstrap-dialog-body').appended.at(-1).text(),
        'Album belongs to another collection');
});

test('loading an inaccessible collection shows an error without opening its editor', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queueGet('/api/get-collection.php', {
        type: 'failure', xhr: {responseText: 'Collection not found'}
    });
    context.editCollection(9999);
    assert.equal(environment.alerts.at(-1), 'Collection not found');
    assert.equal(environment.dialogs.length, 0);
});

test('delete collection failures preserve the collection and both dialogs', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const editDialog = environment.createDialog();
    context.confirmDeleteCollection({id: 27, name: 'Party', children: []}, editDialog);
    environment.queuePost('/api/delete-collection.php', {
        type: 'failure', xhr: {responseText: 'Deletion denied'}
    });
    const confirmDialog = environment.createDialog();
    const button = environment.createButton('__delete_failed__');
    button.closestResult = environment.element('__delete_modal__');
    environment.dialogs.at(-1).buttons[0].action.call(button, confirmDialog);
    assert.equal(editDialog.closed, false);
    assert.equal(confirmDialog.closed, false);
    assert.equal(environment.calls.reload.length, 0);
    assert.equal(environment.element('__delete_modal__ .bootstrap-dialog-body').appended.at(-1).text(),
        'Deletion denied');
});

test('unchanged member order does not send a redundant request', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const list = environment.element('__same_order__');
    const rows = [
        environment.element('__same_41__').attr('data-child-id', '41'),
        environment.element('__same_42__').attr('data-child-id', '42')
    ];
    list.children = () => ({map: callback => ({get: () => rows.map(row => callback.call(row))})});
    context.persistCollectionMemberOrder({
        id: 27, children: [{id: 41}, {id: 42}]
    }, list);
    assert.equal(environment.calls.post.length, 0);
});

test('successful member reorder updates the collection cards and persisted order', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const list = environment.element('__reordered_members__');
    const rows = [
        environment.element('__reordered_42__').attr('data-child-id', '42'),
        environment.element('__reordered_41__').attr('data-child-id', '41')
    ];
    list.children = () => ({map: callback => ({get: () => rows.map(row => callback.call(row))})});
    const data = {id: 27, children: [{id: 41, name: 'Bimah'}, {id: 42, name: 'Party'}]};
    environment.queuePost('/api/reorder-collection.php', {type: 'success', data: ''});
    context.persistCollectionMemberOrder(data, list);
    assert.equal(environment.calls.post.at(-1).data.order, '[42,41]');
    assert.deepEqual(data.children.map(child => child.id), [42, 41]);
    assert.equal(environment.element('#collection-galleries').appended.length, 2);
});

test('failed member reorder restores old order and reports the error', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const list = environment.element('__failed_member_order__');
    const rows = [
        environment.element('__failed_42__').attr('data-child-id', '42'),
        environment.element('__failed_41__').attr('data-child-id', '41')
    ];
    list.children = () => ({map: callback => ({get: () => rows.map(row => callback.call(row))})});
    const data = {id: 27, children: [{id: 41}, {id: 42}]};
    environment.queuePost('/api/reorder-collection.php', {
        type: 'failure', xhr: {responseText: 'Order conflict'}
    });
    context.persistCollectionMemberOrder(data, list);
    assert.equal(environment.alerts.at(-1), 'Order conflict');
    assert.deepEqual(data.children.map(child => child.id), [41, 42]);
    assert.equal(list.appended.length, 2);
    assert.ok(list.appended[0].selector.includes('41'));
});

test('collection picker displays all albums returned by the authorized candidate API', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.collectionRole = () => 'uploader';
    context.collectionActorId = () => 4;
    context.showAttachableAlbums({id: 27}, [
        {id: 41, name: 'Owned', owner: 4},
        {id: 42, name: 'Also in a different collection', owner: 4},
        {id: 44, name: 'Collection', owner: 4, isCollection: true}
    ]);
    const config = environment.dialogs.at(-1);
    const content = config.message();
    assert.ok(content.appended.find(node => node.tagName === 'input'));
    const select = content.appended.find(node => node.tagName === 'select');
    assert.ok(select);
    config.onshown();
    assert.deepEqual(environment.element('#collection-attach-album').appended.map(option => option.val()), ['', '41', '42']);
});

test('collection attachment uses candidate API even when My Albums has a DataTable', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queueGet('/api/get-attachable-albums.php', {
        type: 'success', data: {data: [
            {id: 41, name: 'Already in another collection', owner: 4}
        ]}
    });
    context.openAttachAlbumDialog({id: 27});
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.get.at(-1))), {
        url: '/api/get-attachable-albums.php', data: {collection: 27}
    });
    assert.equal(environment.dialogs.at(-1).title, 'Attach Existing Album');
});

test('collection member reorder buttons execute their direct click handlers', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const movements = [];
    context.persistCollectionMemberOrder = (data, list) => {
        movements.push({id: data.id, list: list.selector});
    };
    const data = {
        id: 27, name: 'Family Event', description: '', date: '', owner: 1,
        shared: false, children: [{id: 41, name: 'First'}, {id: 42, name: 'Second'}]
    };
    context.showEditCollectionDialog(data, 'admin');
    const dialog = environment.createDialog();
    environment.dialogs.at(-1).onshown(dialog);
    const list = dialog.getModal().find('#collection-members');
    const handler = environment.element('__document__').delegatedHandlers
        .get('click.collectionMembers #collection-members .collection-member-move-up, #collection-members .collection-member-move-down');
    assert.equal(typeof handler, 'function');

    const button = environment.createButton('__member_up__');
    button.addClass('collection-member-move-up');
    const member = environment.element('__member_row__');
    const previous = environment.element('__previous_row__');
    let moved = false;
    member.prev = () => previous;
    member.insertBefore = target => { moved = target === previous; };
    button.closestResult = member;
    handler.call(button);
    assert.equal(moved, true);
    assert.deepEqual(movements, [{id: 27, list: '#collection-members'}]);
});

test('collection member direct remove handler opens a confirmation, not album deletion', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showEditCollectionDialog({
        id: 27, name: 'Family Event', description: '', date: '', owner: 1,
        shared: false, children: [{id: 41, name: 'First', imageCount: 7}]
    }, 'admin');
    const dialog = environment.createDialog();
    environment.dialogs.at(-1).onshown(dialog);
    const list = dialog.getModal().find('#collection-members');
    const handler = environment.element('__document__').delegatedHandlers
        .get('click.collectionMembers #collection-members .collection-member-remove');
    assert.equal(typeof handler, 'function');
    const button = environment.createButton('__remove_child__').attr('data-child-id', '41');
    handler.call(button);
    const confirmation = environment.dialogs.at(-1);
    assert.equal(confirmation.title, 'Remove Album from Collection?');
    assert.match(confirmation.message, /inherited access/);
    assert.doesNotMatch(confirmation.message, /DELETE FROM|delete-album\.php/);
});

test('member controls are registered before modal shown and refreshed for new collection', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const actions = environment.element('__document__');
    const member = (id, canOrganize) => ({
        id, name: 'Collection', owner: 1, shared: !canOrganize,
        children: [{id: 41, name: 'First'}, {id: 42, name: 'Second'}]
    });
    context.showEditCollectionDialog(member(27, true), 'admin');
    const remove = 'click.collectionMembers #collection-members .collection-member-remove';
    assert.equal(typeof actions.delegatedHandlers.get(remove), 'function');
    const first = actions.delegatedHandlers.get(remove);
    context.showEditCollectionDialog(member(28, true), 'admin');
    assert.notEqual(actions.delegatedHandlers.get(remove), first);
    context.showEditCollectionDialog(member(29, false), 'uploader');
    assert.equal(actions.delegatedHandlers.has(remove), false);
});


test('album picker filters by name, preserves search while attaching several albums, and refreshes on close', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showAttachableAlbums({id: 27}, [
        {id: 41, name: 'Mitzvah Saturday'},
        {id: 42, name: 'Mitzvah Sunday'},
        {id: 43, name: 'Family Portrait'}
    ]);
    const config = environment.dialogs.at(-1);
    const holder = config.message();
    assert.ok(holder.appended.find(node => node.tagName === 'input'));
    config.onshown();
    const filter = environment.element('#collection-attach-filter').val('MITZVAH');
    filter.trigger('input');
    assert.deepEqual(environment.element('#collection-attach-album').appended.map(x => x.val()),
        ['', '41', '42']);
    assert.equal(environment.element('#collection-attach-count').text(), '2 matching albums');

    const button = environment.createButton('__attach_success__');
    button.closestResult = environment.element('__attach_success_modal__');
    const dialog = environment.createDialog();
    environment.element('#collection-attach-album').val('41');
    environment.queuePost('/api/set-album-parent.php', {type: 'success', data: ''});
    config.buttons[0].action.call(button, dialog);
    assert.equal(filter.val(), 'MITZVAH');
    assert.deepEqual(environment.element('#collection-attach-album').appended.map(x => x.val()),
        ['', '42']);
    assert.equal(dialog.closed, false);
    assert.equal(environment.calls.reload.length, 0);

    environment.element('#collection-attach-album').val('42');
    environment.queuePost('/api/set-album-parent.php', {type: 'success', data: ''});
    config.buttons[0].action.call(button, dialog);
    assert.deepEqual(environment.calls.post.map(x => x.data.album), [41, 42]);
    assert.deepEqual(environment.element('#collection-attach-album').appended.map(x => x.val()), ['']);
    assert.equal(environment.element('#collection-attach-count').text(), '0 matching albums');
    assert.equal(filter.val(), 'MITZVAH');

    config.buttons[1].action(dialog);
    assert.equal(dialog.closed, true);
    config.onhidden();
    assert.equal(environment.calls.reload.length, 1);
});

test('album picker supports changing filter, no matches, and invalid selections', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.showAttachableAlbums({id: 27}, [
        {id: 41, name: 'Bimah Ceremony'},
        {id: 42, name: 'Reception'}
    ]);
    const config = environment.dialogs.at(-1);
    config.message();
    config.onshown();
    const filter = environment.element('#collection-attach-filter');
    filter.val('unknown').trigger('input');
    assert.equal(environment.element('#collection-attach-count').text(), '0 matching albums');
    assert.equal(environment.element('#collection-attach-album').prop('disabled'), true);
    const dialog = environment.createDialog();
    const button = environment.createButton('__no_selection__');
    config.buttons[0].action.call(button, dialog);
    assert.equal(environment.calls.post.length, 0);
    assert.equal(environment.element('#collection-attach-status').text(),
        'Choose an available album first.');

    filter.val('recept').trigger('input');
    assert.deepEqual(environment.element('#collection-attach-album').appended.map(x => x.val()),
        ['', '42']);
    assert.equal(environment.element('#collection-attach-album').prop('disabled'), false);
    environment.element('#collection-attach-album').val('9999');
    config.buttons[0].action.call(button, dialog);
    assert.equal(environment.calls.post.length, 0);
    config.onhidden();
    assert.equal(environment.calls.reload.length, 0);
});

test('album picker caps broad searches and permits narrowing to late entries', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const albums = Array.from({length: 1500}, (_, i) => ({
        id: i + 1, name: 'Event ' + String(i + 1).padStart(4, '0')
    }));
    context.showAttachableAlbums({id: 27}, albums);
    const config = environment.dialogs.at(-1);
    config.message();
    config.onshown();
    assert.equal(environment.element('#collection-attach-album').appended.length, 101);
    assert.match(environment.element('#collection-attach-count').text(), /1500 matches/);
    environment.element('#collection-attach-filter').val('1499').trigger('input');
    assert.deepEqual(environment.element('#collection-attach-album').appended.map(x => x.val()), ['', '1499']);
});

test('new collection still appears in list if editor loading fails', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queuePost('/api/create-collection.php', {type: 'success', data: '27'});
    environment.queueGet('/api/get-collection.php', {
        type: 'failure', xhr: {responseText: 'Unable to load'}
    });
    context.openCreateCollectionDialog();
    const button = environment.createButton('__new_collection_failed_edit__');
    const dialog = environment.createDialog();
    environment.dialogs.at(-1).buttons[0].action.call(button, dialog);
    assert.equal(dialog.closed, true);
    assert.equal(environment.calls.reload.length, 1);
    assert.equal(environment.alerts.at(-1), 'Unable to load');
});

test('saving newly created collection details refreshes once when editor closes', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queuePost('/api/create-collection.php', {type: 'success', data: '27'});
    environment.queueGet('/api/get-collection.php', {
        type: 'success', data: {id: 27, name: 'Family Event', owner: 5, shared: false, children: []}
    });
    context.openCreateCollectionDialog();
    environment.dialogs.at(-1).buttons[0].action.call(
        environment.createButton('__create__'), environment.createDialog());
    const config = environment.dialogs.at(-1);
    const save = config.buttons.find(x => x.label === 'Save Details');
    environment.queuePost('/api/update-collection.php', {type: 'success', data: ''});
    const dialog = environment.createDialog();
    save.action.call(environment.createButton('__save__'), dialog);
    assert.equal(dialog.closed, true);
    assert.equal(environment.calls.reload.length, 0);
    config.onhidden();
    assert.equal(environment.calls.reload.length, 1);
});

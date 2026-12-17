const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumContext} = require('./helpers/album-test-utils');

const scriptPath = 'public/js/album-collections-list.js';

test('child rows keep names as text and do not expose organization controls to clients', () => {
    const {context} = createAlbumContext(scriptPath);
    const item = context.collectionChildItem({
        id: 88, name: '<img src=x onerror=alert(1)>', imageCount: 12
    }, false);
    assert.equal(item.attr('data-child-id'), '88');
    const link = item.appended.flatMap(cell => cell.appended).find(entry => entry.tagName === 'a');
    assert.equal(link.attr('href'), '/user/album.php?album=88');
    assert.equal(link.text(), '<img src=x onerror=alert(1)>');
    assert.equal(item.appended.flatMap(cell => cell.appended).some(entry => entry.tagName === 'button'), false);
});

test('authorized child rows have drag handles and accessible keyboard controls', () => {
    const {context} = createAlbumContext(scriptPath);
    const item = context.collectionChildItem({
        id: 88, name: 'Reception', imageCount: 12
    }, true);
    const buttons = item.appended.flatMap(cell => cell.appended).filter(entry => entry.tagName === 'button');
    assert.equal(buttons.length, 3);
    assert.ok(buttons.some(entry => entry.attr('aria-label') === 'Move Reception up'));
    assert.ok(buttons.some(entry => entry.attr('aria-label') === 'Move Reception down'));
    assert.ok(!buttons.some(entry => /Detach Reception/.test(entry.attr('aria-label') || '')));
});

test('failed order persistence surfaces an error and reloads the authoritative order', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    let reloaded = false;
    context.collectionOrderIds = () => [23, 21];
    context.renderCollectionChildren = () => { reloaded = true; };
    environment.queuePost('/api/reorder-collection.php', {
        type: 'failure', xhr: {responseText: 'Order is invalid'}
    });
    context.saveCollectionOrder(42, environment.element('__ordered_list__'), environment.element('__holder__'));
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post[0])), {
        url: '/api/reorder-collection.php',
        data: {collection: 42, order: '[23,21]'}
    });
    assert.equal(environment.alerts.at(-1), 'Order is invalid');
    assert.equal(reloaded, true);
});

test('expanded child rows show the same Ready, Missing and N/A thumbnail statuses as standalone albums', () => {
    const {context} = createAlbumContext(scriptPath);
    for (const [count, complete, expected] of [
        [7, true, 'Ready'],
        [131, false, 'Missing'],
        [0, false, 'N/A']
    ]) {
        const item = context.collectionChildItem({
            id: 88, name: 'Reception', imageCount: count, thumbsCreated: complete
        }, true);
        const status = item.appended.flatMap(cell => cell.appended).find(entry =>
            entry && entry.hasClass && entry.hasClass('collection-thumbnail-status'));
        assert.ok(status, 'Child row is missing thumbnail status');
        assert.equal(status.text(), expected);
    }
});

test('child thumbnail status is informational and does not replace per-album upload actions', () => {
    const {context} = createAlbumContext(scriptPath);
    const item = context.collectionChildItem({
        id: 88, name: 'Reception', imageCount: 7, thumbsCreated: false
    }, true);
    const link = item.appended.flatMap(cell => cell.appended).find(entry => entry.tagName === 'a');
    assert.equal(link.attr('href'), '/user/album.php?album=88');
    assert.equal(item.appended.flatMap(cell => cell.appended).filter(entry => entry.tagName === 'button').length, 3);
});

test('compact child details show photos, thumbnail state, last access and code in separate cells', () => {
    const {context} = createAlbumContext(scriptPath);
    const row = context.collectionChildItem({
        id: 88, name: 'Reception', description: 'The evening',
        date: '2026-10-12', imageCount: 12,
        thumbsCreated: true, lastAccessed: '2026-10-15 12:34:56', code: 'RECEPTION88'
    }, true);
    assert.equal(row.tagName, 'tr');
    assert.equal(row.attr('data-child-id'), '88');
    const cells = row.appended.filter(item => item.tagName === 'td');
    assert.equal(cells.length, 8);
    assert.ok(cells.some(item => item.text().includes('RECEPTION88')));
    assert.ok(cells.some(item => item.text().includes('2026-10-15')));
    assert.ok(cells.some(item => item.text().includes('2026-10-12')));
});

test('admin child rows provide a direct edit control; non-admin rows do not', () => {
    const {context} = createAlbumContext(scriptPath);
    const child = {id: 88, name: 'Reception', imageCount: 12};
    const adminRow = context.collectionChildItem(child, true);
    const controls = adminRow.appended.flatMap(cell => cell.appended);
    assert.ok(controls.some(item => item.hasClass && item.hasClass('collection-child-edit-album')));
    const nonAdmin = context.collectionChildItem(child, false);
    assert.ok(!nonAdmin.appended.flatMap(cell => cell.appended)
        .some(item => item.hasClass && item.hasClass('collection-child-edit-album')));
});


test('child row ordering posts the IDs from the rendered order', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const list = environment.element('__collection_order__');
    list.children = () => ({
        map: callback => ({
            get: () => [
                callback.call(environment.element('__first__').attr('data-child-id', '44')),
                callback.call(environment.element('__second__').attr('data-child-id', '43'))
            ]
        })
    });
    assert.deepEqual(Array.from(context.collectionOrderIds(list)), [44, 43]);
    environment.queuePost('/api/reorder-collection.php', {type: 'success', data: ''});
    context.saveCollectionOrder(12, list, environment.element('__holder__'));
    assert.equal(environment.calls.post.at(-1).data.order, '[44,43]');
});

test('collection child loads display an error rather than exposing a blank table', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const holder = environment.element('__holder__');
    environment.queueGet('/api/get-collection.php', {
        type: 'failure', xhr: {responseText: 'Collection unavailable'}
    });
    context.renderCollectionChildren(12, holder);
    assert.equal(environment.calls.get.at(-1).url, '/api/get-collection.php');
    assert.equal(holder.appended.length, 1);
    assert.equal(holder.appended[0].text(), 'Collection unavailable');
});

test('collection child list renders authorized rows and sortable controls', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const holder = environment.element('__holder__');
    context.collectionRole = () => 'admin';
    context.collectionActorId = () => 5;
    context.collectionCanOrganize = () => true;
    environment.queueGet('/api/get-collection.php', {
        type: 'success',
        data: {id: 12, owner: 5, shared: false, children: [
            {id: 44, name: 'Bimah', imageCount: 2, thumbsCreated: true}
        ]}
    });
    context.renderCollectionChildren(12, holder);
    assert.equal(holder.appended.length, 1);
    const table = holder.appended[0].appended[0];
    const tbody = table.appended.find(item => item.tagName === 'tbody');
    assert.ok(tbody);
    assert.equal(tbody.appended.length, 1);
    assert.equal(tbody.sortableOptions.axis, 'y');
    assert.equal(typeof tbody.sortableOptions.update, 'function');
    assert.equal(typeof tbody.delegatedHandlers.get('click .collection-move-up, .collection-move-down'), 'function');
});

const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumContext} = require('./helpers/album-test-utils');

const scriptPath = 'public/js/album-cover-picker.js';

test('cover picker loads existing images through a manager-only API', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.openAlbumCoverPicker(27);
    const config = environment.dialogs.at(-1);
    assert.equal(config.title, 'Choose Album Cover');
    environment.queueGet('/api/get-cover-candidates.php', {
        type: 'success',
        data: {candidates: [], nextStart: null}
    });
    config.onshown(environment.createDialog());
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.get.at(-1))), {
        url: '/api/get-cover-candidates.php',
        data: {album: 27, start: 0, count: 36}
    });
});

test('cover picker previews only authorized derivative endpoints and saves photo identity', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.openAlbumCoverPicker(27);
    const config = environment.dialogs.at(-1);
    const dialog = environment.createDialog();
    environment.queueGet('/api/get-cover-candidates.php', {
        type: 'success',
        data: {
            candidates: [{
                id: 211,
                album: 27,
                galleryName: 'Bimah',
                previewAvailable: true,
                preview: '/api/get-album-cover.php?album=27&candidate=211'
            }],
            nextStart: null
        }
    });
    config.onshown(dialog);
    const buttons = environment.element('#album-cover-options').appended;
    assert.equal(buttons.length, 1);
    assert.ok(buttons[0].css('background-image').includes('/api/get-album-cover.php'));
    assert.ok(!buttons[0].css('background-image').includes('/albums/'));
    environment.queuePost('/api/set-album-cover.php', {type: 'success', data: ''});
    buttons[0].trigger('click');
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/set-album-cover.php',
        data: {album: 27, image: 211}
    });
    assert.equal(dialog.closed, true);
});

test('cover picker can restore automatic cover selection without deleting any image', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.openAlbumCoverPicker(27);
    const config = environment.dialogs.at(-1);
    environment.queuePost('/api/set-album-cover.php', {type: 'success', data: ''});
    config.buttons[0].action(environment.createDialog());
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/set-album-cover.php',
        data: {album: 27, image: ''}
    });
});

test('missing protected thumbnails display a clear non-selectable fallback instead of a blank button', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.openAlbumCoverPicker(27);
    const config = environment.dialogs.at(-1);
    environment.queueGet('/api/get-cover-candidates.php', {
        type: 'success',
        data: {
            candidates: [{
                id: 211, album: 27, galleryName: 'Album',
                preview: '/api/get-album-cover.php?album=27&candidate=211',
                previewAvailable: false
            }],
            nextStart: null
        }
    });
    config.onshown(environment.createDialog());
    const choices = environment.element('#album-cover-options').appended;
    assert.equal(choices.length, 1);
    assert.equal(choices[0].tagName, 'span');
    assert.match(choices[0].text(), /Generate thumbnails/i);
    assert.equal(choices[0].handlers.has('click'), false);
});


test('cover picker presents API failures without closing the dialog', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    context.openAlbumCoverPicker(27);
    const dialog = environment.createDialog();
    environment.queueGet('/api/get-cover-candidates.php', {
        type: 'failure', xhr: {responseText: 'Preview unavailable'}
    });
    environment.dialogs.at(-1).onshown(dialog);
    assert.equal(environment.element('#album-cover-error').text(), 'Preview unavailable');
    assert.equal(dialog.closed, false);
    environment.queuePost('/api/set-album-cover.php', {
        type: 'failure', xhr: {responseText: 'Access denied'}
    });
    context.saveAlbumCoverChoice(27, 211, dialog);
    assert.equal(environment.element('#album-cover-error').text(), 'Access denied');
    assert.equal(dialog.closed, false);
});

test('successful cover choice refreshes the existing album table', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.queuePost('/api/set-album-cover.php', {type: 'success', data: ''});
    const dialog = environment.createDialog();
    context.saveAlbumCoverChoice(27, 211, dialog);
    assert.equal(environment.calls.reload.length, 1);
    assert.equal(dialog.closed, true);
});

test('cover picker paginates and disables repeated load-more clicks', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const dialog = environment.createDialog();
    environment.queueGet('/api/get-cover-candidates.php', {
        type: 'success', data: {candidates: [], nextStart: 36}
    });
    context.loadCoverCandidatePage(27, 0, dialog);
    const more = environment.element('#album-cover-options').appended.at(-1);
    assert.equal(more.text(), 'Load More Photos');
    environment.queueGet('/api/get-cover-candidates.php', {
        type: 'success', data: {candidates: [], nextStart: null}
    });
    more.trigger('click');
    assert.equal(more.prop('disabled'), true);
    assert.equal(environment.calls.get.at(-1).data.start, 36);
});

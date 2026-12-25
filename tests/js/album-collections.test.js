const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumContext} = require('./helpers/album-test-utils');

const scriptPath = 'public/js/album-collections.js';

test('collection cards use protected cover URLs as CSS backgrounds, never image src', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const cover = environment.element('.album-collection-cover[data-cover-url]');
    cover.attr('data-cover-url', '/api/get-album-cover.php?album=42');
    context.initCollectionCovers();
    assert.equal(cover.css('background-image'), 'url("/api/get-album-cover.php?album=42")');
    assert.equal(cover.attr('src'), undefined);
});

test('collection cards with missing cover URLs retain the neutral background', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    const cover = environment.element('.album-collection-cover[data-cover-url]');
    context.initCollectionCovers();
    assert.equal(cover.css('background-image'), undefined);
});

test('collection download preview shows only eligible photos, requires terms', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {total: 3, eligible: 2, groups: [
            {albumId: 1, name: 'Ceremony', total: 2, eligible: 2},
            {albumId: 2, name: 'Reception', total: 1, eligible: 0}
        ]}
    });
    context.showCollectionDownloadDialog();
    assert.equal(environment.calls.get.at(-1).url, '/api/get-collection-download-preview.php');
    const modal = environment.dialogs.at(-1);
    const body = modal.message();
    assert.match(body.appended[0].text(), /2 of 3 photos/);
    const dialog = environment.createDialog();
    const button = environment.createButton();
    modal.buttons[0].action.call(button, dialog);
    assert.equal(environment.calls.post.length, 0);
    assert.equal(environment.element('#collection-download-status').text(),
        'Please accept the download terms.');
});

test('collection download starts private token download after accepting terms', () => {
    const {context, environment, window} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {total: 1, eligible: 1, groups: []}
    });
    const navigations = [];
    window.location = {assign: href => navigations.push(href)};
    context.showCollectionDownloadDialog();
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#collection-download-terms').prop('checked', true);
    const token = 'a'.repeat(64);
    environment.queuePost('/api/prepare-collection-download.php', {
        type: 'success', data: JSON.stringify({
            url: '/api/download-collection-file.php?token=' + token
        })
    });
    const dialog = environment.createDialog();
    config.buttons[0].action.call(environment.createButton(), dialog);
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/prepare-collection-download.php', data: {collection: 27}
    });
    assert.deepEqual(navigations, ['/api/download-collection-file.php?token=' + token]);
    assert.equal(dialog.closed, true);
});

test('collection download failures never navigate to an untrusted URL', () => {
    const {context, environment, window} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {total: 1, eligible: 1, groups: []}
    });
    let navigations = 0;
    window.location = {assign: () => { navigations++; }};
    context.showCollectionDownloadDialog();
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#collection-download-terms').prop('checked', true);
    environment.queuePost('/api/prepare-collection-download.php', {
        type: 'success', data: JSON.stringify({url: 'https://example.com/unsafe.zip'})
    });
    config.buttons[0].action.call(environment.createButton(), environment.createDialog());
    assert.equal(navigations, 0);
    assert.match(environment.element('#collection-download-status').text(),
        /Unexpected download response/);
});

test('large collection preview remains available but never attempts an oversized ZIP', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {
            total: 10500, eligible: 3800, overLimit: true, maxImages: 1000,
            groups: [{albumId: 1, name: 'Ceremony', total: 10500, eligible: 3800}]
        }
    });
    context.showCollectionDownloadDialog();
    const modal = environment.dialogs.at(-1);
    const holder = modal.message();
    assert.equal(holder.appended[0].text(), 'You may download 3800 of 10500 photos in this collection.');
    environment.element('#collection-download-terms').prop('checked', true);
    modal.buttons[0].action.call(environment.createButton(), environment.createDialog());
    assert.equal(environment.calls.post.length, 0);
    assert.match(environment.element('#collection-download-status').text(), /individual galleries/);
});

test('collection download preview rejects malformed and failed responses without preparing archive', () => {
    for (const payload of [{type: 'success', data: {eligible: 4}},
        {type: 'failure', xhr: {responseText: 'Server unavailable'}}]) {
        const {context, environment} = createAlbumContext(scriptPath);
        environment.element('#collection-download-btn').attr('data-collection-id', 27);
        environment.queueGet('/api/get-collection-download-preview.php', payload);
        context.showCollectionDownloadDialog();
        assert.match(environment.alerts.at(-1), /Unable to check available downloads/);
        assert.equal(environment.calls.post.length, 0);
    }
});

test('collection download failure shows server error, reenables buttons, and never navigates', () => {
    const {context, environment, window} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {total: 2, eligible: 1, groups: []}
    });
    let navigations = 0;
    window.location = {assign: () => { navigations++; }};
    context.showCollectionDownloadDialog();
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#collection-download-terms').prop('checked', true);
    environment.queuePost('/api/prepare-collection-download.php', {
        type: 'failure', xhr: {responseText: JSON.stringify({error: 'Storage is busy'})}
    });
    const button = environment.createButton();
    const dialog = environment.createDialog();
    config.buttons[0].action.call(button, dialog);
    assert.equal(environment.element('#collection-download-status').text(), 'Storage is busy');
    assert.equal(button.spinCount, 1);
    assert.equal(button.stopSpinCount, 1);
    assert.equal(dialog.buttonsEnabled, true);
    assert.equal(navigations, 0);
});

test('collection download with no eligible photos does not submit even with accepted terms', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {total: 55, eligible: 0, groups: []}
    });
    context.showCollectionDownloadDialog();
    const dialog = environment.dialogs.at(-1);
    dialog.message();
    environment.element('#collection-download-terms').prop('checked', true);
    dialog.buttons[0].action.call(environment.createButton(), environment.createDialog());
    assert.equal(environment.calls.post.length, 0);
    assert.match(environment.element('#collection-download-status').text(), /No photographs/);
});

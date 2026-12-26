const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumContext} = require('./helpers/album-test-utils');

const scriptPath = 'public/js/album-collections.js';

function assertDownloadButtonDisabled(config) {
    const button = {disabled: false, disable() { this.disabled = true; }};
    config.onshown({
        getButton(id) {
            assert.equal(id, 'collection-download-confirm');
            return button;
        }
    });
    assert.equal(button.disabled, true);
}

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
    const consent = environment.element('#collection-download-status').appended[0];
    assert.equal(consent.hasClass('alert-danger'), true);
    assert.equal(consent.attr('role'), 'alert');
    assert.equal(consent.text(), 'Please accept the download terms.');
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
    const alert = environment.element('#collection-download-status').appended[0];
    assert.equal(alert.hasClass('alert-danger'), true);
    assert.match(alert.text(), /Unexpected download response/);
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
    assertDownloadButtonDisabled(modal);
    const alert = holder.appended.find(item => item.hasClass && item.hasClass('alert-danger'));
    assert.match(alert.text(), /individual galleries/);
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
    const alert = environment.element('#collection-download-status').appended[0];
    assert.equal(alert.hasClass('alert-danger'), true);
    assert.equal(alert.attr('role'), 'alert');
    assert.equal(alert.text(), 'Storage is busy');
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
    const blocker = environment.dialogs.at(-1).message().appended.find(
        item => item.hasClass && item.hasClass('alert-danger')
    );
    assert.match(blocker.text(), /No photographs/);
    assertDownloadButtonDisabled(dialog);
});

test('collection over the 512 MiB originals limit cannot submit a ZIP', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {
            total: 297, eligible: 297, overLimit: false, overBytes: true,
            unavailable: false, maxBytesMiB: 512,
            groups: [{albumId: 1, name: 'Gallery', total: 297, eligible: 297}]
        }
    });
    context.showCollectionDownloadDialog();
    const dialog = environment.dialogs.at(-1);
    const content = dialog.message();
    const alert = content.appended.find(item => item.hasClass && item.hasClass('alert-danger'));
    assertDownloadButtonDisabled(dialog);
    assert.equal(alert.attr('role'), 'alert');
    assert.equal(content.appended[1], alert, 'Size warning appears before album breakdown');
    assert.match(alert.text(), /512 MiB ZIP limit/);
    assert.equal(content.appended.some(item => item.hasClass &&
        item.hasClass('collection-download-terms-text')), false);
    environment.element('#collection-download-terms').prop('checked', true);
    dialog.buttons[0].action.call(environment.createButton(), environment.createDialog());
    assert.equal(environment.calls.post.length, 0);
});

test('collection with missing protected originals cannot start an incomplete ZIP', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {
            total: 2, eligible: 2, overBytes: false, unavailable: true,
            groups: [{albumId: 1, name: 'Gallery', total: 2, eligible: 2}]
        }
    });
    context.showCollectionDownloadDialog();
    const dialog = environment.dialogs.at(-1);
    const alert = dialog.message().appended.find(item => item.hasClass && item.hasClass('alert-danger'));
    assertDownloadButtonDisabled(dialog);
    assert.match(alert.text(), /original photos are unavailable/);
    assert.equal(environment.calls.post.length, 0);
});

test('collection preparation HTTP errors use prominent, text-only Bootstrap banners', () => {
    const {context, environment, window} = createAlbumContext(scriptPath);
    environment.element('#collection-download-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-download-preview.php', {
        type: 'success', data: {total: 1, eligible: 1, groups: []}
    });
    let navigations = 0;
    window.location = {assign: () => { navigations += 1; }};
    context.showCollectionDownloadDialog();
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#collection-download-terms').prop('checked', true);
    const malicious = '<img src=x onerror=alert(1)>';
    environment.queuePost('/api/prepare-collection-download.php', {
        type: 'failure', xhr: {status: 503, responseText: JSON.stringify({error: malicious})}
    });
    config.buttons[0].action.call(environment.createButton(), environment.createDialog());
    const alert = environment.element('#collection-download-status').appended[0];
    assert.equal(alert.attr('role'), 'alert');
    assert.equal(alert.hasClass('alert-danger'), true);
    assert.equal(alert.text(), malicious);
    assert.equal(alert.html(), '');
    assert.equal(navigations, 0);
});

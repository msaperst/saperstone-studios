const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumDetailContext} = require('./helpers/album-detail-test-utils');

function previewDownload(data = {total: 3, eligible: 2}, what = 'all') {
    const setup = createAlbumDetailContext();
    setup.environment.queueGet('/api/get-album-download-preview.php', {type: 'success', data});
    setup.context.downloadImages(42, what);
    return setup;
}

test('individual album download previews its actual rights using the shared license terms', () => {
    const {context, environment} = previewDownload();
    const dialog = environment.dialogs.at(-1);
    assert.equal(dialog.title, 'Download Photos');
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.get[0])), {
        url: '/api/get-album-download-preview.php', data: {album: 42, what: 'all'}
    });
    const content = dialog.message();
    assert.equal(content.appended[0].text(),
        'You may download 2 of 3 photos in this album.');
    assert.equal(content.appended[2].html(), context.downloadTermsMessage());
    assert.equal(content.appended[3].appended[0].attr('type'), 'checkbox');
});

test('individual album and collection previews use the same text contract', () => {
    const {context} = createAlbumDetailContext();
    assert.equal(context.downloadPermissionSummary({total: 1, eligible: 1}, 'album'),
        'You may download 1 of 1 photo in this album.');
    assert.equal(context.downloadPermissionSummary({total: 1, eligible: 0}, 'collection'),
        'You may download 0 of 1 photo in this collection.');
    assert.equal(context.downloadPermissionSummary({total: 8, eligible: 3}, 'selected'),
        'You may download 3 of 8 photos in your selection.');
});

test('album download refuses before consent or when no images are eligible', () => {
    for (const eligible of [0, 1]) {
        const {environment} = previewDownload({total: 1, eligible});
        const dialog = environment.dialogs.at(-1);
        dialog.message();
        dialog.buttons[0].action.call(environment.createButton(), environment.createDialog());
        assert.equal(environment.calls.post.length, 0);
        assert.equal(environment.element('#album-download-status').text(),
            eligible === 0 ? 'No photographs are available to download.' :
                'Please accept the download terms.');
    }
});

test('album download maintains existing POST contract after consent', () => {
    const {environment, window} = previewDownload({total: 1, eligible: 1}, 'favorites');
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#album-download-terms').prop('checked', true);
    environment.queuePost('/api/download-selected-images.php', {
        type: 'success', data: JSON.stringify({file: '/tmp/album.zip'})
    });
    const dialog = environment.createDialog();
    const button = environment.createButton('__album_download_btn__');
    button.closestResult = environment.element('__album_download_modal__');
    config.buttons[0].action.call(button, dialog);
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post[0])), {
        url: '/api/download-selected-images.php', data: {album: 42, what: 'favorites'}
    });
    assert.equal(window.location, '/tmp/album.zip');
    assert.equal(dialog.closed, true);
});

test('malformed or inaccessible album previews never open a download dialog', () => {
    for (const response of [
        {type: 'success', data: {total: 2, eligible: 4}},
        {type: 'success', data: {total: '2', eligible: 1}},
        {type: 'failure', xhr: {responseText: 'Forbidden'}}
    ]) {
        const {context, environment} = createAlbumDetailContext();
        environment.queueGet('/api/get-album-download-preview.php', response);
        context.downloadImages(42, 'all');
        assert.equal(environment.dialogs.length, 0);
        assert.equal(environment.alerts.at(-1), 'Unable to check available downloads.');
        assert.equal(environment.calls.post.length, 0);
    }
});

test('download API errors are displayed as text rather than executable HTML', () => {
    const {environment} = previewDownload({total: 1, eligible: 1});
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#album-download-terms').prop('checked', true);
    const dangerous = '<img src=x onerror=alert(1)>';
    environment.queuePost('/api/download-selected-images.php', {
        type: 'success', data: JSON.stringify({error: dangerous})
    });
    const button = environment.createButton('__download_error_button__');
    button.closestResult = environment.element('__download_error_modal__');
    config.buttons[0].action.call(button, environment.createDialog());
    const body = button.closestResult.find('.bootstrap-dialog-body');
    const alert = body.appended.at(-1);
    assert.equal(alert.hasClass('alert-danger'), true);
    assert.equal(alert.appended.at(-1).text(), dangerous);
    assert.equal(alert.html(), '');
});

test('download HTTP failures show safe error messages without injecting raw server markup', () => {
    for (const responseText of [
        JSON.stringify({error: '<svg onload=alert(1)>'}),
        '<html><script>alert(1)</script></html>'
    ]) {
        const {environment} = previewDownload({total: 1, eligible: 1});
        const config = environment.dialogs.at(-1);
        config.message();
        environment.element('#album-download-terms').prop('checked', true);
        environment.queuePost('/api/download-selected-images.php', {
            type: 'failure', xhr: {responseText}
        });
        const button = environment.createButton('__download_failure_button__');
        button.closestResult = environment.element('__download_failure_modal__');
        config.buttons[0].action.call(button, environment.createDialog());
        const alert = button.closestResult.find('.bootstrap-dialog-body').appended.at(-1);
        assert.equal(alert.hasClass('alert-danger'), true);
        assert.equal(alert.html(), '');
        assert.equal(alert.appended.at(-1).text().includes('<script>'), false);
    }
});

test('large album downloads retain the legacy email-link workflow', () => {
    const {environment} = previewDownload({total: 101, eligible: 101});
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#album-download-terms').prop('checked', true);
    environment.queuePost('/api/download-selected-images.php', {
        type: 'success', data: JSON.stringify({
            message: 'Large download: enter email for a link',
            file: '/tmp/private-ready-later.zip'
        })
    });
    const button = environment.createButton('__album_email_button__');
    button.closestResult = environment.element('__album_email_modal__');
    config.buttons[0].action.call(button, environment.createDialog());
    const alert = button.closestResult.find('.bootstrap-dialog-body').appended.at(-1);
    assert.equal(alert.attr('id'), 'download-email-address-alert');
    assert.equal(alert.appended[1].text(), 'Large download: enter email for a link');
    assert.equal(alert.appended[3].attr('id'), 'download-email-address');
    assert.equal(button.removed, true);
});

test('unexpected album download JSON payloads show an error without throwing', () => {
    const {environment} = previewDownload({total: 1, eligible: 1});
    const config = environment.dialogs.at(-1);
    config.message();
    environment.element('#album-download-terms').prop('checked', true);
    environment.queuePost('/api/download-selected-images.php', {
        type: 'success', data: 'null'
    });
    const button = environment.createButton('__album_null_button__');
    button.closestResult = environment.element('__album_null_modal__');
    config.buttons[0].action.call(button, environment.createDialog());
    const error = button.closestResult.find('.bootstrap-dialog-body').appended.at(-1);
    assert.equal(error.hasClass('alert-danger'), true);
});

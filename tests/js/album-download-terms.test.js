const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createAlbumDetailContext} = require('./helpers/album-detail-test-utils');

test('individual album download uses unchanged shared license terms', () => {
    const {context, environment} = createAlbumDetailContext();
    context.downloadImages(42, 'all');
    const dialog = environment.dialogs.at(-1);
    assert.equal(dialog.title, 'Terms Of Service');
    assert.equal(dialog.message, context.downloadTermsMessage());
    assert.match(dialog.message, /all other rights are expressly reserved/);
    assert.match(dialog.message, /only images you have expressly purchased rights to/);
});

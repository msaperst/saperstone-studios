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

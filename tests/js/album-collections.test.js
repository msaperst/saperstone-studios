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

test('collection favorites group by album without duplicating albums or images', () => {
    const {context} = createAlbumContext(scriptPath);
    const groups = context.groupCollectionFavorites([
        {albumId: 9, albumName: 'Ceremony', imageId: 101, sequence: 1},
        {albumId: 9, albumName: 'Ceremony', imageId: 102, sequence: 2},
        {albumId: 10, albumName: 'Reception', imageId: 201, sequence: 3}
    ]);
    assert.deepEqual(JSON.parse(JSON.stringify(groups.map(group => ({
        albumId: group.albumId,
        name: group.name,
        imageIds: group.images.map(image => image.imageId)
    })))), [
        {albumId: 9, name: 'Ceremony', imageIds: [101, 102]},
        {albumId: 10, name: 'Reception', imageIds: [201]}
    ]);
});

test('collection favorites grouping handles no favorites', () => {
    const {context} = createAlbumContext(scriptPath);
    assert.deepEqual(JSON.parse(JSON.stringify(context.groupCollectionFavorites([]))), []);
});

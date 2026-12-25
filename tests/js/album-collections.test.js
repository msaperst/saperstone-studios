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

test('collection favorites load only current collection and expose empty state', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    context.showCollectionFavorites();
    const modal = environment.dialogs.at(-1);
    modal.message();
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success', data: {images: [], hasMore: false}
    });
    modal.onshown();
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.get.at(-1))), {
        url: '/api/get-collection-favorites.php', data: {collection: 27, offset: 0}
    });
    assert.equal(environment.element('#collection-favorites-status').text(),
        'No favorites in this collection yet.');
    assert.equal(environment.element('#collection-favorites-more').visible, false);
});

test('collection favorites report API errors and allow retry', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    context.showCollectionFavorites();
    const modal = environment.dialogs.at(-1);
    modal.message();
    environment.queueGet('/api/get-collection-favorites.php', {type: 'failure'});
    modal.onshown();
    assert.match(environment.element('#collection-favorites-status').text(), /Unable to load favorites/);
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

test('favorites malformed response reports a recoverable error', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    context.showCollectionFavorites();
    const modal = environment.dialogs.at(-1);
    modal.message();
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success', data: {unexpected: true}
    });
    modal.onshown();
    assert.equal(environment.element('#collection-favorites-status').text(),
        'Unable to read favorites.');
    assert.equal(environment.element('#collection-favorites-more').prop('disabled'), false);
});

test('favorites use protected background cards, not public image src, and paginate', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    context.showCollectionFavorites();
    const modal = environment.dialogs.at(-1);
    modal.message();
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success', data: {hasMore: true, images: [{
            albumId: 12, albumName: 'Party', imageId: 451, sequence: 4,
            title: 'A favorite', thumbnail: '/albums/party/thumbs/400/451.jpg'
        }]}
    });
    modal.onshown();
    assert.equal(environment.element('#collection-favorites-status').text(), '1 favorites shown');
    assert.equal(environment.element('#collection-favorites-more').visible, true);
    assert.equal(environment.calls.get[0].data.offset, 0);
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success', data: {hasMore: false, images: []}
    });
    environment.element('#collection-favorites-more').trigger('click');
    assert.equal(environment.calls.get[1].data.offset, 1);
    assert.equal(environment.element('#collection-favorites-more').visible, false);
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

test('removing a collection favorite updates its page and paginated offset', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success',
        data: {hasMore: true, images: [{
            albumId: 12, albumName: 'Reception', imageId: 91, sequence: 3,
            title: 'A favorite', thumbnail: '/albums/reception/thumbs/400/photo.jpg'
        }]}
    });
    context.showCollectionFavorites();
    const dialog = environment.dialogs.at(-1);
    dialog.message();
    dialog.onshown();

    const grid = environment.element(
        '#collection-favorites-groups .collection-favorites-group[data-album-id="12"] .collection-favorites-grid'
    );
    const card = grid.appended[0];
    assert.ok(card);
    const remove = card.appended[1].appended[1].appended[0];
    assert.equal(remove.attr('title'), 'Remove favorite');
    assert.equal(remove.hasClass('album-card-action'), true);
    assert.equal(remove.appended[0].hasClass('fa-heart'), true);
    environment.queuePost('/api/unset-favorite.php', {type: 'success', data: ''});
    remove.trigger('click');
    assert.deepEqual(JSON.parse(JSON.stringify(environment.calls.post.at(-1))), {
        url: '/api/unset-favorite.php', data: {album: 12, image: 91}
    });
    assert.equal(card.removed, true);
    assert.equal(remove.prop('disabled'), false);
    assert.equal(environment.element('#collection-favorites-status').text(),
        'No favorites in this collection yet.');

    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success', data: {images: [], hasMore: false}
    });
    environment.element('#collection-favorites-more').trigger('click');
    assert.equal(environment.calls.get.at(-1).data.offset, 0);
});

test('collection favorite cards reuse the album image, overlay and protected backgrounds', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success', data: {hasMore: false, images: [{
            albumId: 12, albumName: 'Reception', imageId: 91, sequence: 3,
            title: 'First dance', thumbnail: '/albums/reception/thumbs/400/photo.jpg'
        }]}
    });
    context.showCollectionFavorites();
    const dialog = environment.dialogs.at(-1);
    dialog.message();
    dialog.onshown();

    const grid = environment.element(
        '#collection-favorites-groups .collection-favorites-group[data-album-id="12"] .collection-favorites-grid'
    );
    const card = grid.appended[0];
    assert.equal(card.hasClass('album-card'), true);
    assert.equal(card.attr('data-loaded'), '1');
    const link = card.appended[0];
    const overlay = card.appended[1];
    assert.equal(link.hasClass('album-card-media'), true);
    assert.equal(link.attr('href'), '/user/album.php?album=12#3');
    assert.equal(link.css('background-image'), 'url("/albums/reception/thumbs/400/photo.jpg")');
    assert.equal(link.attr('src'), undefined);
    assert.equal(overlay.hasClass('album-card-overlay'), true);
    assert.equal(overlay.appended[0].hasClass('album-card-meta'), true);
    assert.equal(overlay.appended[0].appended[1].text(), 'First dance');
    assert.equal(overlay.appended[1].appended[0].attr('aria-label'),
        'Remove favorite from Reception');
});

test('failed collection favorite removal preserves card and reports failure', () => {
    const {context, environment} = createAlbumContext(scriptPath);
    environment.element('#collection-favorites-btn').attr('data-collection-id', 27);
    environment.queueGet('/api/get-collection-favorites.php', {
        type: 'success',
        data: {images: [{albumId: 12, albumName: 'Reception', imageId: 91, sequence: 3}],
            hasMore: false}
    });
    context.showCollectionFavorites();
    const dialog = environment.dialogs.at(-1);
    dialog.message();
    dialog.onshown();
    const grid = environment.element(
        '#collection-favorites-groups .collection-favorites-group[data-album-id="12"] .collection-favorites-grid'
    );
    const card = grid.appended[0];
    const remove = card.appended[1].appended[1].appended[0];
    environment.queuePost('/api/unset-favorite.php', {type: 'failure'});
    remove.trigger('click');
    assert.equal(card.removed, false);
    assert.equal(remove.prop('disabled'), false);
    assert.equal(environment.element('#collection-favorites-status').text(),
        'Unable to remove favorite.');
});

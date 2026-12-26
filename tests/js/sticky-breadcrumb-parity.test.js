const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createJQueryEnvironment} = require('./helpers/jquery-mock');
const {loadBrowserScripts} = require('./helpers/load-browser-script');

function simulatePage(kind) {
    const env = createJQueryEnvironment({autoReady: false});
    const breadcrumb = env.element('.breadcrumb');
    breadcrumb.offsetValue = {top: 160, left: 0};
    breadcrumb.heightValue = 64;
    env.element('.navbar-fixed-top').outerHeight = () => 60;
    env.element('.page-header').widthValue = 700;
    const viewport = env.element('[object Object]');
    let scroll = 0;
    viewport.scrollTop = () => scroll;
    const window = {};
    let imageLoads = 0;
    let scripts;
    let context;

    if (kind === 'album') {
        env.element('#album-page-config').attr({
            'data-album-id': '15', 'data-can-download': 'true',
            'data-show-title': 'false', 'data-total': '10'
        });
        class Album {
            loadImages() { imageLoads += 1; }
        }
        scripts = ['public/js/sticky-breadcrumb.js', 'public/js/album-init.js'];
        context = { $: env.$, document: env.document, window, Album, Math };
    } else {
        scripts = ['public/js/sticky-breadcrumb.js', 'public/js/album-collections.js'];
        context = {$: env.$, document: env.document, window, Math};
    }
    loadBrowserScripts(scripts, context);
    env.runReady();

    function state() {
        return {
            fixed: breadcrumb.hasClass('breadcrumb-fixed'),
            top: breadcrumb.styles.top || '',
            width: breadcrumb.styles.width || '',
            placeholderHeight: breadcrumb.afterValues[0].height(),
            placeholderVisible: breadcrumb.afterValues[0].visible,
            largeLogoVisible: env.element('#nav-logo-link-1').visible,
            secondLogoVisible: env.element('#nav-logo-link-2').visible
        };
    }
    function moveTo(y) {
        scroll = y;
        viewport.trigger('scroll');
        return state();
    }
    return {state, moveTo, resize: () => viewport.trigger('resize'),
        get imageLoads() {return imageLoads;}};
}

test('album and collection share identical sticky breadcrumb and logo transitions', () => {
    const album = simulatePage('album');
    const collection = simulatePage('collection');

    for (const y of [0, 5, 30, 81, 140, 0]) {
        assert.deepEqual(collection.moveTo(y), album.moveTo(y),
            'Sticky behavior differs between album and collection at scrollY=' + y);
    }
    assert.equal(collection.state().fixed, false);
    assert.equal(collection.state().largeLogoVisible, true);
    assert.equal(album.imageLoads > 0, true,
        'Only the album callback should trigger lazy image loading');
    assert.equal(collection.moveTo(140).fixed, true);
    assert.equal(album.moveTo(140).fixed, true);
    collection.resize();
    album.resize();
    assert.deepEqual(collection.state(), album.state(),
        'Viewport resize should not change shared breadcrumb behavior');
});

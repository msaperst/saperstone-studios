const assert = require('node:assert/strict');
const {test} = require('node:test');
const {createJQueryEnvironment} = require('./helpers/jquery-mock');
const {loadBrowserScripts} = require('./helpers/load-browser-script');

test('collection breadcrumb sticks below navbar and restores on scroll up', () => {
    const env = createJQueryEnvironment({autoReady: false});
    const breadcrumb = env.element('.breadcrumb');
    breadcrumb.offsetValue = {top: 120, left: 0};
    env.element('.navbar-fixed-top').outerHeight = () => 60;
    env.element('.page-header').widthValue = 900;
    const window = {};
    const scroll = env.element('[object Object]');
    scroll.scrollTop = () => 100;
    loadBrowserScripts(['public/js/sticky-breadcrumb.js', 'public/js/download-terms.js', 'public/js/album-collections.js'], {
        $: env.$, document: env.document, window, Math
    });
    env.runReady();
    scroll.trigger('scroll resize');
    assert.equal(breadcrumb.hasClass('breadcrumb-fixed'), true);
    assert.equal(breadcrumb.styles.top, '80px');
    assert.equal(breadcrumb.styles.width, '900px');
    scroll.scrollTop = () => 0;
    scroll.trigger('scroll resize');
    assert.equal(breadcrumb.hasClass('breadcrumb-fixed'), false);
    assert.equal(breadcrumb.styles.top, '');
});

test('sticky collection breadcrumb tracks taller navbar and viewport resize', () => {
    const env = createJQueryEnvironment({autoReady: false});
    const breadcrumb = env.element('.breadcrumb');
    breadcrumb.offsetValue = {top: 200, left: 0};
    env.element('.navbar-fixed-top').outerHeight = () => 110;
    env.element('.page-header').widthValue = 480;
    const win = {};
    const scroll = env.element('[object Object]');
    scroll.scrollTop = () => 150;
    loadBrowserScripts(['public/js/sticky-breadcrumb.js', 'public/js/album-collections.js'], {
        $: env.$, document: env.document, window: win, Math
    });
    env.runReady();
    scroll.trigger('scroll resize');
    assert.equal(breadcrumb.styles.top, '110px');
    assert.equal(breadcrumb.styles.width, '480px');
});

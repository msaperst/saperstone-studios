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

test('sticky breadcrumb preserves page height and never reinserts a second spacer', () => {
    const env = createJQueryEnvironment({autoReady: false});
    const breadcrumb = env.element('.breadcrumb');
    breadcrumb.offsetValue = {top: 120, left: 0};
    breadcrumb.heightValue = 64;
    env.element('.navbar-fixed-top').outerHeight = () => 60;
    env.element('.page-header').widthValue = 900;
    const window = {};
    const scroll = env.element('[object Object]');
    let currentScroll = 0;
    scroll.scrollTop = () => currentScroll;
    loadBrowserScripts(['public/js/sticky-breadcrumb.js', 'public/js/album-collections.js'], {
        $: env.$, document: env.document, window, Math
    });
    env.runReady();
    const placeholder = breadcrumb.afterValues[0];
    assert.equal(breadcrumb.afterValues.length, 1);
    assert.equal(placeholder.visible, false);
    assert.equal(env.element('#nav-logo-link-1').visible, true);

    currentScroll = 50;
    scroll.trigger('scroll');
    assert.equal(breadcrumb.hasClass('breadcrumb-fixed'), true);
    assert.equal(placeholder.height(), 64);
    assert.equal(placeholder.visible, true);
    assert.equal(env.element('#nav-logo-link-1').visible, false);
    assert.equal(env.element('#nav-logo-link-2').visible, false);

    scroll.trigger('scroll');
    scroll.trigger('resize');
    assert.equal(breadcrumb.afterValues.length, 1);
    assert.equal(placeholder.height(), 64);

    currentScroll = 0;
    scroll.trigger('scroll');
    assert.equal(breadcrumb.hasClass('breadcrumb-fixed'), false);
    assert.equal(placeholder.visible, false);
    assert.equal(env.element('#nav-logo-link-1').visible, true);
    assert.equal(env.element('#nav-logo-link-2').visible, true);
});

test('short collections retract oversized logo before sticky threshold', () => {
    const env = createJQueryEnvironment({autoReady: false});
    const breadcrumb = env.element('.breadcrumb');
    breadcrumb.offsetValue = {top: 170, left: 0};
    env.element('.navbar-fixed-top').outerHeight = () => 60;
    const window = {};
    const scroll = env.element('[object Object]');
    scroll.scrollTop = () => 5;
    loadBrowserScripts(['public/js/sticky-breadcrumb.js', 'public/js/album-collections.js'], {
        $: env.$, document: env.document, window, Math
    });
    env.runReady();
    assert.equal(breadcrumb.hasClass('breadcrumb-fixed'), false);
    assert.equal(env.element('#nav-logo-link-1').visible, false);
    assert.equal(env.element('#nav-logo-link-2').visible, false);
});

test('sticky handler safely ignores pages without a breadcrumb', () => {
    const env = createJQueryEnvironment({lengths: {'.breadcrumb': 0}});
    const window = {};
    const context = loadBrowserScripts(['public/js/sticky-breadcrumb.js'], {
        $: env.$, document: env.document, window
    });
    assert.doesNotThrow(() => context.initStickyBreadcrumb());
});

/**
 * Shared sticky breadcrumb behavior for individual albums and collections.
 * The optional callback preserves album-specific lazy loading on scroll.
 */
function initStickyBreadcrumb(onScroll) {
    const viewport = $(window);
    const breadcrumb = $('.breadcrumb');
    const firstLogo = $('#nav-logo-link-1');
    const secondLogo = $('#nav-logo-link-2');
    const initialTop = breadcrumb.offset().top;

    viewport.on('scroll resize', function () {
        if (typeof onScroll === 'function') onScroll();
        const navbarBottom = $('.navbar-fixed-top').outerHeight();
        const fixedTop = Math.max(80, navbarBottom);
        if (viewport.scrollTop() > initialTop - fixedTop) {
            breadcrumb.addClass('breadcrumb-fixed')
                .css('top', fixedTop + 'px')
                .css('width', $('.page-header').width() + 'px');
            firstLogo.hide();
            secondLogo.hide();
        } else {
            breadcrumb.removeClass('breadcrumb-fixed')
                .css('top', '')
                .css('width', '');
            firstLogo.show();
            secondLogo.show();
        }
    });
}

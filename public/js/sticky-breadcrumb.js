/**
 * Shared sticky breadcrumb behavior for individual albums and collections.
 * Keep the breadcrumb's layout space while fixed: otherwise short collection
 * pages lose scroll height and can oscillate at the sticky threshold.
 * The optional callback preserves album-specific lazy loading on scroll.
 */
function initStickyBreadcrumb(onScroll) {
    const viewport = $(window);
    const breadcrumb = $('.breadcrumb');
    if (!breadcrumb.length) return;

    const firstLogo = $('#nav-logo-link-1');
    const secondLogo = $('#nav-logo-link-2');
    const placeholder = $('<div>').addClass('breadcrumb-sticky-placeholder')
        .attr('aria-hidden', 'true').hide();
    breadcrumb.after(placeholder);
    const initialTop = breadcrumb.offset().top;

    function updateStickyBreadcrumb() {
        const scrollTop = viewport.scrollTop();
        const navbarBottom = $('.navbar-fixed-top').outerHeight();
        const fixedTop = Math.max(80, navbarBottom);
        const shouldStick = scrollTop > initialTop - fixedTop;

        if (shouldStick) {
            // Preserve the element's original footprint, including margins.
            // Never recalculate this from an already fixed breadcrumb.
            if (!breadcrumb.hasClass('breadcrumb-fixed')) {
                placeholder.height(breadcrumb.outerHeight(true)).show();
                breadcrumb.addClass('breadcrumb-fixed');
            }
            breadcrumb.css('top', fixedTop + 'px')
                .css('width', $('.page-header').width() + 'px');
        } else if (breadcrumb.hasClass('breadcrumb-fixed')) {
            breadcrumb.removeClass('breadcrumb-fixed')
                .css('top', '').css('width', '');
            placeholder.hide();
        }

        // The large banner is taller than the navbar. On short collection
        // pages it must retract even if the page cannot reach the sticky
        // threshold. The small navbar logo remains available.
        if (scrollTop > 0) {
            firstLogo.hide();
            secondLogo.hide();
        } else {
            firstLogo.show();
            secondLogo.show();
        }
    }

    viewport.on('scroll resize', function () {
        updateStickyBreadcrumb();
        if (typeof onScroll === 'function') onScroll();
    });
    updateStickyBreadcrumb();
}

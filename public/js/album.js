$.fn.isOnScreen = function () {
    var element = this.get(0);
    var bounds = element.getBoundingClientRect();
    return bounds.top < window.innerHeight && bounds.bottom > 0;
};

function getCurrentAlbumCard() {
    if (window.album && typeof window.album.getCurrentCard === "function") {
        return window.album.getCurrentCard();
    }
    return $('#album-grid .album-card.is-active');
}

function getCurrentAlbumImage() {
    return getCurrentAlbumCard();
}

function getCurrentAlbumImageId() {
    return getCurrentAlbumImage().attr('image-id');
}

function getAlbumImageCard(imageId) {
    return $('#album-grid .album-card[data-image-id="' + imageId + '"]');
}

function toggleFavoriteForImage(imageId) {
    var card = getAlbumImageCard(imageId);
    if (!card.length) {
        return;
    }
    var isFavorite = card.attr('data-favorite') === '1';
    var request = isFavorite ? $.post("/api/unset-favorite.php", {
        album: card.attr('album-id'),
        image: card.attr('image-id')
    }) : $.post("/api/set-favorite.php", {
        album: card.attr('album-id'),
        image: card.attr('image-id')
    });

    request.done(function (count) {
        updateFavoriteCount(count);
        card.attr('data-favorite', isFavorite ? '0' : '1');
        card.toggleClass('is-favorite', !isFavorite);
        card.find('.album-card-action[data-action="favorite"] em').removeClass('fa-heart error').addClass(!isFavorite ? 'fa-heart error' : 'fa-heart');
        if (String(getCurrentAlbumImageId()) === String(imageId)) {
            if (!isFavorite) {
                setFavorite();
            } else {
                unsetFavorite();
            }
        }

        if (window.album && window.album.showFavoritesOnly) {
            window.album.applyFilter();
        }
    });
}

function downloadImageFor(imageId) {
    var card = getAlbumImageCard(imageId);
    if (!card.length) {
        return;
    }
    $.get("/api/is-downloadable.php", {
        album: card.attr('album-id'),
        image: card.attr('image-id')
    }).done(function (data) {
        if (data === '1') {
            downloadImages(card.attr('album-id'), card.attr('image-id'));
        }
    });
}

function submitImageFor(imageId) {
    var card = getAlbumImageCard(imageId);
    if (!card.length) {
        return;
    }
    $('#submit').attr('what', card.attr('image-id')).modal();
}

function createIconButton(action, icon, title, handler, extraClass) {
    var button = $('<button>');
    button.attr('type', 'button');
    button.attr('data-action', action);
    button.attr('title', title);
    button.attr('aria-label', title);
    button.addClass('btn btn-default album-card-action');
    if (extraClass) {
        button.addClass(extraClass);
    }
    button.append($('<em>').addClass('fa ' + icon));
    button.click(function (event) {
        event.preventDefault();
        event.stopPropagation();
        handler.call(this, event);
    });
    return button;
}

function updateViewerMeta(image) {
    if (!image || image.length === 0) {
        $('#album-viewer-image').attr('src', '/img/image.png').attr('alt', '');
        $('#album-viewer-title').text('');
        $('#album-viewer-caption').text('');
        $('#album-viewer-overlay').removeAttr('image-id');
        return;
    }
    $('#album-viewer-overlay').attr('album-id', image.attr('album-id'));
    $('#album-viewer-overlay').attr('image-id', image.attr('image-id'));
    var imageLocation = image.attr('data-thumbnail-1600') || image.attr('data-location') || image.attr('data-src');
    $('#album-viewer-image').css('background-image', 'url("' + imageLocation + '")');
    $('#album-viewer-image').attr('src', '/img/image.png');
    if (window.showImageTitle) {
        $('#album-viewer-title').text(image.attr('data-title') || image.attr('title') || '');
    }
    if (image.attr('data-downloadable') === "1") {
        $('#downloadable-image-btn').removeClass('hidden').show();
    } else {
        $('#downloadable-image-btn').addClass('hidden').hide();
    }
    $('#album-viewer-caption').text(image.attr('data-caption') || '');
}

function getResponsiveThumbnailLocation(card) {
    var bounds = card.get(0)?.getBoundingClientRect();
    var width = bounds?.width || 400;
    // Thumbnail sizes cap the longest image edge, not just its width.
    // Cards retain the image aspect ratio, including very tall portraits.
    var height = bounds?.height || width * (Number.parseFloat(card.attr('data-height')) || 1) /
        (Number.parseFloat(card.attr('data-width')) || 1);
    var requiredSize = Math.max(width, height) * (window.devicePixelRatio || 1);

    if (requiredSize <= 400 && card.attr('data-thumbnail-400')) {
        return card.attr('data-thumbnail-400');
    }
    if (requiredSize <= 800 && card.attr('data-thumbnail-800')) {
        return card.attr('data-thumbnail-800');
    }
    if (requiredSize <= 1200 && card.attr('data-thumbnail-1200')) {
        return card.attr('data-thumbnail-1200');
    }
    return card.attr('data-thumbnail-1600') || card.attr('data-location');
}

function refreshAlbumThumbnailImages() {
    var version = Date.now();

    $('#album-grid .album-card').each(function () {
        var card = $(this);
        ['data-location', 'data-thumbnail-400', 'data-thumbnail-800', 'data-thumbnail-1200', 'data-thumbnail-1600'].forEach(function (attribute) {
            var location = card.attr(attribute);
            if (location) {
                card.attr(attribute, location.split('?')[0] + '?v=' + version);
            }
        });
        var location = getResponsiveThumbnailLocation(card);
        if (location) {
            card.find('.album-card-media').css('background-image', 'url("' + location + '")');
        }
    });

    if (window.album?.images) {
        $.each(window.album.images, function (index, image) {
            if (image.location) {
                image.location = image.location.split('?')[0] + '?v=' + version;
            }
        });
    }

    var activeCard = $('#album-grid .album-card.is-active');
    if (activeCard.length) {
        updateViewerMeta(activeCard);
    }
}

function setAlbumLoadingState(state) {
    var status = $('#album-load-status');
    if (!status.length) {
        return;
    }

    status.toggleClass('hidden', state === 'ready');
    status.toggleClass('is-error', state === 'error');
    $('#album-load-spinner').toggleClass('hidden', state !== 'loading');
    $('#album-retry-btn').toggleClass('hidden', state !== 'error');

    if (state === 'loading') {
        $('#album-load-message').text('Loading album photos…');
    } else if (state === 'error') {
        $('#album-load-message').text('Unable to load album photos. Please try again.');
    }
}

function updateFavoriteCount(count) {
    var total = parseInt(count, 10);
    if (isNaN(total) || total < 0) {
        total = 0;
    }
    if (total > 0) {
        $('#favorite-count').text(total).addClass('album-favorite-count-present');
    } else {
        $('#favorite-count').text("").removeClass('album-favorite-count-present');
    }
}

function updateAlbumCardSpan(card) {
    if (!card || !card.length) {
        return;
    }
    var element = card.get(0);
    if (!element || typeof element.getBoundingClientRect !== "function") {
        return;
    }
    var rowHeight = parseFloat($('#album-grid').css('grid-auto-rows')) || 10;
    var rowGap = parseFloat($('#album-grid').css('gap')) || parseFloat($('#album-grid').css('grid-row-gap')) || 12;
    var height = parseFloat(card.attr('data-height')) || 1;
    var width = parseFloat(card.attr('data-width')) || 1;
    var cardWidth = element.getBoundingClientRect().width;
    if (!cardWidth) {
        return;
    }
    var renderedHeight = cardWidth * (height / width);
    var span = Math.round((renderedHeight + rowGap) / (rowHeight + rowGap));
    card.css({
        'height': renderedHeight + 'px',
        'grid-row-end': 'span ' + span
    });
}

function updateAllAlbumCardSpans() {
    $('#album-grid .album-card').each(function () {
        updateAlbumCardSpan($(this));
    });
}

function markAlbumCardLoaded(card) {
    if (!card || !card.length) {
        return;
    }
    card.attr('data-loading', '0');
    card.attr('data-loaded', '1');
    card.addClass('is-loaded');
}

function openViewer() {
    $('#album-viewer-overlay').removeClass('hidden').attr('aria-hidden', 'false');
    $('body').addClass('album-viewer-open');
}

function closeViewer() {
    $('#album-viewer-overlay').addClass('hidden').attr('aria-hidden', 'true');
    $('body').removeClass('album-viewer-open');
}

function Album(albumId, columns, totalImages) {
    var Album = this;

    Album.loaded = 0;
    Album.loading = false;
    Album.albumId = albumId;
    Album.columns = columns;
    Album.totalImages = totalImages;
    Album.images = [];
    Album.currentImageId = null;
    Album.pendingImageId = null;
    Album.initialized = false;
    Album.showFavoritesOnly = false;
    Album.loadFailed = false;
    Album.pendingAdvance = false;
    Album.pendingWrapPrevious = false;

    Album.loadImages();

    if (window.location.hash && window.location.hash.length > 1) {
        Album.setImage(window.location.hash.substr(1), {
            scroll: false,
            updateHash: false,
            force: true
        });
    }

    window.onhashchange = function () {
        if (window.location.hash.length > 1) {
            Album.setImage(window.location.hash.substr(1), {
                scroll: false,
                updateHash: false,
                force: true
            });
        } else {
            Album.currentImageId = null;
            updateViewerMeta($());
            closeViewer();
        }
    };
}

Album.prototype.getCurrentCard = function () {
    if (this.currentImageId === null) {
        return $();
    }
    return $('#album-grid .album-card[data-image-id="' + this.currentImageId + '"]');
};

Album.prototype.getImageCard = function (img) {
    return $('#album-grid .album-card[data-image-id="' + img + '"]');
};

Album.prototype.selectImage = function (img, options) {
    var Album = this;
    options = options || {};
    var card = Album.getImageCard(img);
    if (!card.length) {
        Album.pendingImageId = img;
        // A hash can identify an image beyond the first metadata page.
        if (Album.initialized) {
            Album.loadRemainingImages();
        }
        return false;
    }
    if (!options.force && String(Album.currentImageId) === String(img)) {
        updateViewerMeta(card);
        if (card.attr('data-favorite') === '1') {
            setFavorite();
        } else {
            unsetFavorite();
        }
        openViewer();
        return true;
    }
    Album.currentImageId = img;
    Album.pendingImageId = null;
    $('#album-grid .album-card').removeClass('is-active');
    card.addClass('is-active');
    updateViewerMeta(card);
    if (card.attr('data-favorite') === '1') {
        setFavorite();
    } else {
        unsetFavorite();
    }
    openViewer();
    if (options.updateHash !== false) {
        var currentHash = window.location.hash.replace('#', '');
        if (String(currentHash) !== String(img)) {
            history.replaceState("", document.title, window.location.pathname + window.location.search + '#' + img);
        }
    }
    return true;
};

Album.prototype.setImage = function (img, options) {
    return this.selectImage(img, options);
};

Album.prototype.prev = function () {
    var Album = this;
    if (Album.currentImageId === null) {
        return;
    }

    var index = -1;
    $.each(Album.images, function (i, image) {
        if (String(image.sequence) === String(Album.currentImageId)) {
            index = i;
            return false;
        }
    });

    if (index === -1) {
        return;
    }

    if (index === 0 && Album.images.length < Album.totalImages) {
        Album.pendingWrapPrevious = true;
        Album.loadRemainingImages();
        return;
    }

    var steps = 0;
    var maxSteps = Album.images.length;

    do {
        index--;
        if (index < 0) {
            index = Album.images.length - 1;
        }
        steps++;

        if (Album.showFavoritesOnly) {
            var targetCard = $('#album-grid .album-card[data-image-id="' + Album.images[index].sequence + '"]');
            if (targetCard.attr('data-favorite') !== '1') {
                continue;
            }
        }

        break;
    } while (steps < maxSteps);

    if (Album.images[index]) {
        Album.selectImage(Album.images[index].sequence, {
            scroll: true,
            updateHash: true
        });
    }
};

Album.prototype.next = function () {
    var Album = this;
    if (Album.currentImageId === null) {
        return;
    }

    var index = -1;
    $.each(Album.images, function (i, image) {
        if (String(image.sequence) === String(Album.currentImageId)) {
            index = i;
            return false;
        }
    });

    if (index === -1) {
        return;
    }

    if (index === Album.images.length - 1 && Album.images.length < Album.totalImages) {
        Album.pendingAdvance = true;
        Album.loadMoreImages();
        return;
    }

    var steps = 0;
    var maxSteps = Album.images.length;

    do {
        index++;
        if (index >= Album.images.length) {
            index = 0;
        }
        steps++;

        if (Album.showFavoritesOnly) {
            var targetCard = $('#album-grid .album-card[data-image-id="' + Album.images[index].sequence + '"]');
            if (targetCard.attr('data-favorite') !== '1') {
                continue;
            }
        }

        break;
    } while (steps < maxSteps);

    if (Album.images[index]) {
        Album.selectImage(Album.images[index].sequence, {
            scroll: true,
            updateHash: true
        });
    }
};

Album.prototype.removeImage = function (img) {
    var Album = this;
    var index = -1;
    $.each(Album.images, function (i, image) {
        if (String(image.sequence) === String(img)) {
            index = i;
            return false;
        }
    });
    $('#album-grid .album-card[data-image-id="' + img + '"]').remove();
    if (index !== -1) {
        Album.images.splice(index, 1);
    }
    Album.totalImages = Math.max(0, Album.totalImages - 1);
    if (String(Album.currentImageId) === String(img)) {
        Album.currentImageId = null;
        if (Album.images.length > 0) {
            var next = Album.images[index] || Album.images[index - 1] || Album.images[0];
            if (next) {
                Album.selectImage(next.sequence, {
                    scroll: false,
                    updateHash: true,
                    force: true
                });
                return;
            }
        }
        updateViewerMeta($());
        closeViewer();
    }
};

Album.prototype.syncPendingImage = function () {
    var Album = this;
    if (Album.pendingImageId !== null && Album.getImageCard(Album.pendingImageId).length) {
        Album.selectImage(Album.pendingImageId, {
            scroll: false,
            updateHash: false,
            force: true
        });
        return true;
    }
    return false;
};

Album.prototype.refreshImages = function (totalImages) {
    var Album = this;
    Album.totalImages = totalImages;

    if (Album.images.length >= Album.totalImages) {
        Album.loadImages();
        return Album.images.length;
    }

    Album.loadFailed = false;
    Album.loadMoreImages();
    return Album.images.length;
};

function rebuildAlbumBreadcrumbs() {
    // Always strip out any existing trailing filter items to reset the base
    $('.breadcrumb > li.filter-crumb').remove();

    if (!window.album || !window.album.showFavoritesOnly) {
        // If no filter is active, restore the base album node to a clean, non-clickable active text view
        var baseCrumb = $('.breadcrumb > li').last();
        var albumName = $('#album-title').text();
        baseCrumb.addClass('active').html(albumName).off("click").css('cursor', 'unset');
        return;
    }

    // If filtering is active, make the base album text a clickable anchor link to clear the filter
    var baseCrumb = $('.breadcrumb > li').last();
    baseCrumb.removeClass('active');

    var albumName = $('#album-title').text();
    var anchor = $('<a href="#"></a>').text(albumName);

    baseCrumb.html(anchor).css('cursor', 'pointer').off("click").click(function (e) {
        e.preventDefault();
        if (window.album && window.album.showFavoritesOnly) {
            toggleFavorites(); // This safely untoggles everything
        }
    });

    // Determine custom text label based on whether an admin is viewing a target guest user
    var label = 'Favorites';
    if (window.album.viewingAdminUserFavorites) {
        label = 'Favorites (' + window.album.viewingAdminUserFavorites + ')';
    }

    // Construct and inject the fresh dynamic path element marked with a distinct class selector
    var filterCrumb = $('<li class="active filter-crumb"></li>').text(label);

    // Inject it neatly right before your toolbar actions placeholder dropdown array wrapper
    $('#actions').before(filterCrumb);
}

function setFavoriteActionAvailability(hasFavorites) {
    $('#downloadable-favorites-btn').prop('disabled', !hasFavorites);
    $('#submit-favorites-btn').prop('disabled', !hasFavorites);
}

Album.prototype.applyFilter = function () {
    var Album = this;

    // Apply the controls immediately, even while fetching additional favorites.
    // Waiting until every page arrives leaves stale buttons and an unfiltered grid.
    var fetchingFavorites = Album.showFavoritesOnly && Album.images.length < Album.totalImages;

    $('#album-grid .album-card').each(function () {
        var card = $(this);

        if (!Album.showFavoritesOnly) {
            card.show();
        } else {
            card.toggle(card.attr('data-favorite') === '1');
        }
    });

    var favoriteButton = $('#favorite-btn');
    if (!Album.showFavoritesOnly) {
        // Resetting the buttons
        favoriteButton
            .attr('title', 'View favorite images from this album')
            .attr('data-original-title', 'View favorite images from this album');
        $('#favorite-btn em').addClass('error');
        $('#favorite-count').show();
        $('#downloadable-favorites-btn').hide();
        $('#downloadable-all-btn').show();
        $('#submit-favorites-btn').hide();

        // --- RESTORE ORIGINAL FAVORITES ---
        if (Album.originalFavoritesBackup) {
            $('#album-grid .album-card').each(function () {
                var card = $(this);
                var origFav = Album.originalFavoritesBackup[card.attr('data-image-id')] || '0';
                card.attr('data-favorite', origFav);
                card.toggleClass('is-favorite', origFav === '1');

                // Restore card favorite heart icons to correct state
                var isFav = (origFav === '1');
                card.find('.album-card-action[data-action="favorite"] em')
                    .removeClass('fa-heart error')
                    .addClass(isFav ? 'fa-heart error' : 'fa-heart');
            });
            // Wipe backup and state
            Album.originalFavoritesBackup = null;
            Album.viewingAdminUserFavorites = null;
        }
    } else {
        // Setting the buttons
        favoriteButton
            .attr('title', 'View all images from this album')
            .attr('data-original-title', 'View all images from this album');
        $('#favorite-btn em').removeClass('error');
        $('#favorite-count').hide();
        $('#downloadable-all-btn').hide();
        $('#downloadable-favorites-btn').show();
        $('#submit-favorites-btn').show();
        setFavoriteActionAvailability(
            !fetchingFavorites && $('#album-grid .album-card[data-favorite="1"]').length > 0
        );
    }
    rebuildAlbumBreadcrumbs();

    var tooltip = favoriteButton.attr('aria-describedby');
    $('#' + tooltip).remove();
    favoriteButton.remove('aria-describedby');

    updateAllAlbumCardSpans();
    Album.loadImages();     // lazy-load any newly visible images
    if (fetchingFavorites) {
        Album.loadRemainingImages();
    }
};

Album.prototype.isNearLoadTrigger = function () {
    var trigger = $('#album-load-trigger');
    if (!trigger.length) {
        return false;
    }
    var rect = trigger.get(0).getBoundingClientRect();
    return rect.top < window.innerHeight * 1.5;
};

// Metadata is paged independently of the protected, viewport-lazy thumbnail requests.
Album.prototype.loadMoreImages = function (count) {
    var Album = this;
    if (Album.loading || Album.loadFailed || (Album.initialized && Album.images.length >= Album.totalImages)) {
        return Album.images.length;
    }

    var start = Album.images.length;
    var remaining = Math.max(0, Album.totalImages - start);
    var howMany = Math.min(count === undefined ? 4 : count, remaining);
    Album.loading = true;
    setAlbumLoadingState(Album.totalImages > 0 ? 'loading' : 'ready');

    $.get("/api/get-album-images.php", {
        albumId: Album.albumId,
        start: start,
        howMany: howMany
    }, function (data) {
        if (!data || !Array.isArray(data.images)) {
            Album.loading = false;
            Album.loadFailed = true;
            setAlbumLoadingState('error');
            return;
        }
        if (data.images.length > 0) {
            $('#album-empty-state').remove();
        }
        if (typeof data.favoriteCount !== "undefined") {
            updateFavoriteCount(data.favoriteCount);
        }
        $.each(data.images, function (k, v) {
            var isFavorite = parseInt(v.favorite, 10) === 1;
            var isDownloadable = (parseInt(v.downloadable, 10) === 1);
            var card = $('<article>');
            card.addClass('album-card');
            card.attr('album-id', Album.albumId);
            card.attr('image-id', v.sequence);
            card.attr('data-image-id', v.sequence);
            card.attr('data-favorite', isFavorite ? '1' : '0');
            card.toggleClass('is-favorite', isFavorite);
            card.attr('data-downloadable', isDownloadable ? '1' : '0')
            card.attr('data-loading', '0');
            card.attr('data-loaded', '0');
            card.attr('data-title', v.title);
            card.attr('data-caption', v.caption || '');
            card.attr('data-location', v.location);
            card.attr('data-thumbnail-400', v.thumbnail400 || v.location);
            card.attr('data-thumbnail-800', v.thumbnail800 || v.location);
            card.attr('data-thumbnail-1200', v.thumbnail1200 || v.location);
            card.attr('data-thumbnail-1600', v.thumbnail1600 || v.location);
            card.attr('data-height', v.height || 1);
            card.attr('data-width', v.width || 1);
            card.attr('data-index', Album.images.length);

            var media = $('<button>');
            media.attr('type', 'button');
            media.addClass('album-card-media');
            media.attr('aria-label', 'Open image ' + (v.title || v.sequence));

            var img = $('<img>');
            img.addClass('album-card-image');
            img.attr('src', 'data:image/gif;base64,R0lGODlhAQABAAAAACw=');
            img.attr('data-src', '/img/image.png');
            img.one('load', function () {
                markAlbumCardLoaded(card);
            });

            var overlay = $('<div>');
            overlay.addClass('album-card-overlay');
            overlay.click(function (event) {
                event.preventDefault();
                event.stopPropagation();
                Album.selectImage(v.sequence, {
                    scroll: true,
                    updateHash: true,
                    force: true
                });
            });

            var meta = $('<div>');
            meta.addClass('album-card-meta');
            if (window.showImageTitle) {
                meta.append($('<strong>').text(v.title || ('Image ' + v.sequence)));
            }
            if (v.caption) {
                meta.append($('<span>').text(v.caption));
            }
            overlay.append(meta);

            var actions = $('<div>');
            actions.addClass('album-card-actions');

            if (isDownloadable) {
                actions.append(createIconButton('download', 'fa-download', 'Download image', function () {
                    downloadImageFor(v.sequence);
                }));
            }

            actions.append(createIconButton('submit', 'fa-paper-plane', 'Submit image', function () {
                submitImageFor(v.sequence);
            }));

            actions.append(createIconButton('favorite', isFavorite ? 'fa-heart error' : 'fa-heart', 'Toggle favorite', function () {
                toggleFavoriteForImage(v.sequence);
            }));

            if (window.showImageTitle) { // True if user is admin[cite: 4]
                actions.append(createIconButton('access', 'fa-picture-o', 'Access permissions', function () {
                    // Make sure the thumbnail card is marked active so setupImageAccess finds it
                    $('#album-grid .album-card').removeClass('is-active');
                    card.addClass('is-active');
                    setupImageAccess();
                }));

                actions.append(createIconButton('delete', 'fa-trash', 'Delete image', function () {
                    // Make sure the thumbnail card is marked active so deleteImage finds it
                    $('#album-grid .album-card').removeClass('is-active');
                    card.addClass('is-active');
                    deleteImage();
                }));
            }

            overlay.append(actions);
            media.append(img);
            card.append(media);
            card.append(overlay);
            $('#album-grid').append(card);
            updateAlbumCardSpan(card);
            Album.images.push({
                sequence: v.sequence,
                location: v.location,
                thumbnail400: v.thumbnail400 || v.location,
                thumbnail800: v.thumbnail800 || v.location,
                thumbnail1200: v.thumbnail1200 || v.location,
                thumbnail1600: v.thumbnail1600 || v.location,
                title: v.title,
                caption: v.caption || '',
                favorite: isFavorite,
                downloadable: isDownloadable
            });
        });

        // Deletions during loading can make the page's original count stale.
        if (data.images.length < howMany && start + data.images.length < Album.totalImages) {
            Album.totalImages = Album.images.length;
        }
        Album.initialized = true;
        Album.loading = false;
        Album.loadFailed = false;
        setAlbumLoadingState('ready');
        updateAllAlbumCardSpans();
        Album.syncPendingImage();

        if (Album.pendingWrapPrevious && Album.images.length >= Album.totalImages) {
            Album.pendingWrapPrevious = false;
            Album.prev();
        } else if (Album.pendingImageId !== null ||
                (Album.showFavoritesOnly && Album.images.length < Album.totalImages) ||
                Album.pendingWrapPrevious) {
            Album.loadRemainingImages();
        } else if (Album.pendingAdvance) {
            Album.pendingAdvance = false;
            Album.next();
        }
        if (Album.showFavoritesOnly && Album.images.length >= Album.totalImages) {
            Album.applyFilter();
        }
        Album.loadImages();
    }, "json").fail(function () {
        Album.loading = false;
        Album.loadFailed = true;
        setAlbumLoadingState('error');
    });
    return Album.images.length;
};

Album.prototype.loadRemainingImages = function () {
    if (!this.loading && !this.loadFailed && this.images.length < this.totalImages) {
        this.loadMoreImages(this.totalImages - this.images.length);
    }
};

Album.prototype.loadImages = function () {
    var Album = this;
    if (!Album.initialized) {
        return Album.loadMoreImages();
    }

    var loadedNow = 0;
    $('#album-grid .album-card img[data-src]').each(function () {
        var img = $(this);
        var card = img.closest('.album-card');
        if (!card.length || card.attr('data-loaded') === '1' || card.attr('data-loading') === '1') {
            return;
        }
        var rect = card.get(0).getBoundingClientRect();
        var threshold = window.innerHeight * 1.5;
        if (rect.top < threshold && rect.bottom > -threshold * 0.25) {
            card.attr('data-loading', '1');
            var media = card.find('.album-card-media');
            media.css('background-image', 'url("' + getResponsiveThumbnailLocation(card) + '")');
            img.one('load', function () {
                markAlbumCardLoaded(card);
            });
            // Keep the actual img blank; protected thumbnails are rendered as CSS backgrounds.
            img.attr('src', '/img/image.png');
            if (img.get(0).complete && img.get(0).naturalWidth > 0) {
                markAlbumCardLoaded(card);
            }
            loadedNow++;
        }
    });
    Album.loaded += loadedNow;

    if (!Album.loading && !Album.loadFailed &&
            Album.images.length < Album.totalImages && Album.isNearLoadTrigger()) {
        Album.loadMoreImages();
    }
    return Album.loaded;
};

$(document).ready(function () {
    var albumResizeTimer = null;
    const urlParams = new URLSearchParams(window.location.search);
    const albumId = urlParams.get('album');

    $('#album-retry-btn').click(function () {
        if (window.album) {
            window.album.loadFailed = false;
            // Retry the failed metadata request regardless of the current scroll position.
            window.album.loadMoreImages();
        }
    });

    $('#album-grid').on('click', '.album-card-media', function (event) {
        event.preventDefault();
        var card = $(this).closest('.album-card');
        var imageId = card.attr('data-image-id');
        if (window.album && imageId) {
            window.album.selectImage(imageId, {
                scroll: true,
                updateHash: true,
                force: true
            });
        }
    });

    $('#album-grid').on('click', '.album-card-action', function (event) {
        event.preventDefault();
        event.stopPropagation();
        var card = $(this).closest('.album-card');
        var imageId = card.attr('data-image-id');
        var action = $(this).attr('data-action');
        if (!imageId) {
            return;
        }
        if (action === 'view') {
            if (window.album) {
                window.album.selectImage(imageId, {
                    scroll: true,
                    updateHash: true,
                    force: true
                });
            }
        } else if (action === 'download') {
            downloadImageFor(imageId);
        } else if (action === 'submit') {
            submitImageFor(imageId);
        } else if (action === 'favorite') {
            toggleFavoriteForImage(imageId);
        } else if (action === 'access') {
            $('#album-grid .album-card').removeClass('is-active');
            card.addClass('is-active');
            setupImageAccess();
        } else if (action === 'delete') {
            $('#album-grid .album-card').removeClass('is-active');
            card.addClass('is-active');
            deleteImage();
        }
    });

    $('#album-viewer-close').click(function () {
        history.replaceState("", document.title, window.location.pathname + window.location.search);
        closeViewer();
        $('#album-grid .album-card').removeClass('is-active');
        if (window.album) {
            window.album.currentImageId = null;
        }
    });

    $('#album-viewer-overlay').click(function (event) {
        if ($(event.target).is('#album-viewer-overlay')) {
            $('#album-viewer-close').click();
        }
    });

    $(document).on('keydown', function (event) {
        if ($('#album-viewer-overlay').hasClass('hidden')) {
            return;
        }
        if (event.key === 'Escape') {
            $('#album-viewer-close').click();
        } else if (event.key === 'ArrowLeft') {
            if (window.album) {
                window.album.prev();
            }
        } else if (event.key === 'ArrowRight') {
            if (window.album) {
                window.album.next();
            }
        }
    });

    $('#album-prev-btn').click(function () {
        if (window.album) {
            window.album.prev();
        }
    });
    $('#album-next-btn').click(function () {
        if (window.album) {
            window.album.next();
        }
    });

    $('#downloadable-image-btn').click(function () {
        downloadSelectedImage();
    });
    $('#submit-image-btn').click(function () {
        submitSelectedImage();
    });

    $('#downloadable-favorites-btn').click(function () {
        downloadImages(albumId, 'favorites');
    });
    $('#submit-favorites-btn').click(function () {
        $('#submit').attr('what', 'favorites').modal();
    });

    $('#downloadable-all-btn').click(function () {
        downloadImages(albumId, 'all');
    });

    $('#submit-send').click(function () {
        submitImages();
    });

    $('#set-favorite-image-btn').click(function () {
        setFavoriteImage();
    });
    $('#unset-favorite-image-btn').click(function () {
        unsetFavoriteImage();
    });

    $('#favorite-btn').click(function () {
        toggleFavorites();
    });

    $(".nav-tabs a").click(function () {
        $(this).tab('show');
    });

    $('#notify-submit').click(function () {
        submitNotifyEmail();
    });

    $(window).on('resize', function () {
        clearTimeout(albumResizeTimer);
        albumResizeTimer = setTimeout(function () {
            updateAllAlbumCardSpans();
            if (window.album) {
                window.album.loadImages();
            }
        }, 50);
    });
});

function setFavoriteImage() {
    var img = getCurrentAlbumImage();
    if (img.length === 0) return;
    var imageId = img.attr('image-id');

    toggleFavoriteForImage(imageId);
}

function unsetFavoriteImage() {
    var img = getCurrentAlbumImage();
    if (img.length === 0) return;
    var imageId = img.attr('image-id');

    // Reuse the exact same robust toggle logic used by thumbnails
    toggleFavoriteForImage(imageId);

    // If we are filtering by favorites, advance to the next valid favorite automatically
    if (window.album && window.album.showFavoritesOnly) {
        window.album.next();
    }
}

function syncCardFavoriteState(imageId, isFavorite) {
    var card = getAlbumImageCard(imageId);
    if (!card.length) return;

    var favStr = isFavorite ? '1' : '0';
    card.attr('data-favorite', favStr);
    card.toggleClass('is-favorite', isFavorite);

    // Sync the small grid action heart icon inside the thumbnail overlay
    card.find('.album-card-action[data-action="favorite"] em')
        .removeClass('fa-heart error')
        .addClass(isFavorite ? 'fa-heart error' : 'fa-heart');
}

function toggleFavorites() {
    if (!window.album) {
        return;
    }

    window.album.showFavoritesOnly = !window.album.showFavoritesOnly;
    $(this).toggleClass('active', window.album.showFavoritesOnly);
    window.album.applyFilter();
}

function downloadSelectedImage() {
    var img = getCurrentAlbumImage();
    if (img.length === 0) {
        return;
    }
    $.get("/api/is-downloadable.php", {
        album: img.attr('album-id'),
        image: img.attr('image-id')
    }).done(function (data) {
        if (data === '1') {
            downloadImages(img.attr('album-id'), img.attr('image-id'));
        }
    });
}

function submitSelectedImage() {
    var img = getCurrentAlbumImage();
    if (img.length === 0) {
        return;
    }
    $('#submit').attr('what', img.attr('image-id')).modal();
}

function showFavorites() {
    $('#favorites-list').empty();
    $('#favorites').modal();
    var albumId = $('#album-viewer-overlay').attr('album-id');
    if (!albumId && window.album) {
        albumId = window.album.albumId;
    }
    $.get("/api/get-favorites.php", {
        album: albumId,
    }, function (data) {
        $.each(data, function (i) {
            var li = $('<li image-id="' + data[i].sequence + '" class="img-favorite">');
            li.css('background-image', 'url("' + data[i].location + '")');
            li.click(function () {
                $.post("/api/unset-favorite.php", {
                    album: albumId,
                    image: $(this).attr('image-id')
                }).done(function (data) {
                    updateFavoriteCount(data);
                    if (parseInt(data, 10) <= 0) {
                        $("#downloadable-favorites-btn").prop("disabled", true);
                        $("#submit-favorites-btn").prop("disabled", true);
                    }
                });
                $(this).remove();
            });
            $('#favorites-list').append(li);
        });
        $("#downloadable-favorites-btn").prop("disabled", false);
        $("#submit-favorites-btn").prop("disabled", false);
        if (!$("#favorites-list").has("li").length) {
            $("#downloadable-favorites-btn").prop("disabled", true);
            $("#submit-favorites-btn").prop("disabled", true);
        }
    }, "json");
}

function setFavorite() {
    $('#set-favorite-image-btn').addClass('hidden');
    $('#unset-favorite-image-btn').removeClass('hidden');
    $('#album-grid .album-card.is-active .album-card-action[data-action="favorite"] em').removeClass('fa-heart').addClass('fa-heart error');
}

function unsetFavorite() {
    $('#set-favorite-image-btn').removeClass('hidden');
    $('#unset-favorite-image-btn').addClass('hidden');
    $('#album-grid .album-card.is-active .album-card-action[data-action="favorite"] em').removeClass('fa-heart error').addClass('fa-heart');
}

// Server error responses are untrusted: never pass them into .html() or
// interpolate them into markup. The album ZIP endpoint still returns JSON
// errors and can occasionally return an ordinary HTTP failure.
function appendAlbumDownloadError(modal, message) {
    const alert = $('<div>').addClass('alert alert-danger');
    alert.append($('<button>').attr('type', 'button')
        .addClass('close').attr('data-dismiss', 'alert')
        .attr('aria-label', 'close').text('×'));
    alert.append($('<span>').text(String(message)));
    modal.find('.bootstrap-dialog-body').append(alert);
}

function albumDownloadErrorFromResponse(responseText) {
    const fallback = 'Unable to download your files. Please try again.';
    if (typeof responseText !== 'string' || responseText.trim() === '') {
        return fallback;
    }
    try {
        const response = JSON.parse(responseText);
        if (response && typeof response.error === 'string') {
            return response.error;
        }
    } catch (error) {
        // Do not expose stack traces, full HTML documents, or arbitrary markup.
    }
    return fallback;
}

function downloadImages(album, what) {
    $.get('/api/get-album-download-preview.php', {album: album, what: what}, null, 'json')
        .done(function (preview) {
            if (!preview || !Number.isInteger(preview.total) ||
                !Number.isInteger(preview.eligible) || preview.eligible > preview.total ||
                preview.total < 0 || preview.eligible < 0) {
                BootstrapDialog.alert('Unable to check available downloads.');
                return;
            }
            BootstrapDialog.show({
        draggable: true,
        title: 'Download Photos',
        message: function () {
            return $('<div>').addClass('album-download-dialog')
                .append($('<p>').text(downloadPermissionSummary(preview,
                    what === 'all' ? 'album' : 'selected')))
                .append($('<p>').text('Photos without download rights will not be included.'))
                .append($('<p>').addClass('album-download-terms-text').html(downloadTermsMessage()))
                .append($('<label>').append($('<input>').attr({
                    id: 'album-download-terms', type: 'checkbox'
                })).append($('<span>').text(' I agree to the photography download terms.')))
                .append($('<p>').attr('id', 'album-download-status')
                    .attr('role', 'status').addClass('help-block'));
        },
        buttons: [{
            icon: 'glyphicon glyphicon-download-alt',
            label: ' Download',
            cssClass: 'btn-success',
            action: function (dialogInItself) {
                if (preview.eligible === 0) {
                    $('#album-download-status').text('No photographs are available to download.');
                    return;
                }
                if (!$('#album-download-terms').prop('checked')) {
                    $('#album-download-status').text('Please accept the download terms.');
                    return;
                }
                let $button = this; // 'this' here is a jQuery object that wrapping the <button> DOM element.
                let modal = $button.closest('.modal-content');
                modal.find('.bootstrap-dialog-body').append('<div id="compressing-download" class="alert alert-info"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>We are compressing your images for download. They should automatically start downloading shortly.</div>');
                $button.spin();
                dialogInItself.enableButtons(false);
                dialogInItself.setClosable(false);
                // send our update
                $.post("/api/download-selected-images.php", {
                    album: album,
                    what: what
                }, "json").done(function (data) {
                    try {
                        data = typeof data === 'string' ? JSON.parse(data) : data;
                    } catch (error) {
                        data = {};
                    }
                    if (!data || typeof data !== 'object') {
                        data = {};
                    }
                    if (Object.prototype.hasOwnProperty.call(data, 'message')) {
                        var emailAlert = $('<div>').attr('id', 'download-email-address-alert').addClass('alert alert-info');
                        var closeLink = $('<a>').attr('href', '#').attr('data-dismiss', 'alert')
                            .attr('aria-label', 'close').attr('title', 'close').addClass('close').text('×');
                        var emailMessage = $('<span>').text(data.message);
                        var emailInput = $('<input>').attr('placeholder', 'Email').attr('type', 'email')
                            .attr('id', 'download-email-address').addClass('form-control download-email-input');
                        var emailSubmit = $('<button>').addClass('btn btn-info').text('Submit').click(function () {
                            submitDownloadEmail(data.file);
                        });
                        emailAlert.append(closeLink).append(emailMessage).append('<br/><br/>')
                            .append(emailInput).append(emailSubmit);
                        modal.find('.bootstrap-dialog-body').append(emailAlert);
                        $button.remove();
                    } else if (Object.prototype.hasOwnProperty.call(data, 'file')) {
                        window.location = data.file;
                        dialogInItself.close();
                    } else if (Object.prototype.hasOwnProperty.call(data, 'error')) {
                        appendAlbumDownloadError(modal, data.error);
                    } else {
                        appendAlbumDownloadError(modal,
                            'Some unexpected error occurred while downloading your files. Please try again in a bit');
                    }
                }).fail(function (xhr, status, error) {
                    if (error === 'Unauthorized' || xhr.status === 401) {
                        appendAlbumDownloadError(modal,
                            'Your session has timed out, and you have been logged out. Please login again, and repeat your action.');
                    } else {
                        appendAlbumDownloadError(modal,
                            albumDownloadErrorFromResponse(xhr.responseText));
                    }
                }).always(function () {
                    $('#compressing-download').remove();
                    $button.stopSpin();
                    dialogInItself.enableButtons(true);
                    dialogInItself.setClosable(true);
                });
            }
        }, {
            label: 'Cancel',
            action: function (dialogInItself) {
                dialogInItself.close();
            }
        }],
        onshown: function () {
            if (preview.eligible === 0) {
                $('#album-download-status').text('No photographs are available to download.');
            }
        }
            });
        }).fail(function () {
            BootstrapDialog.alert('Unable to check available downloads.');
        });
}

function submitDownloadEmail(file) {
    $.post("/api/download-send-email.php", {
        email: $('#download-email-address').val(),
        file: file,
    }).done(function (data) {
        if (data !== "") {
            $('.bootstrap-dialog-body').append('<div class="alert alert-info"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>' + data + '</div>');
        } else {
            BootstrapDialog.closeAll();
        }
    }).fail(function (xhr, status, error) {
        if (xhr.responseText !== "") {
            $('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
        } else if (error === "Unauthorized") {
            $('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
        } else {
            $('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Some unexpected error occurred while searching for your album.<br/>Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>Contact our System Administrators</a> for more details, or try resubmitting.</div>");
        }
    }).always(function () {
        $('#download-email-address-alert').remove();
    });
}

function submitImages() {
    $("#submit-send").prop("disabled", true);
    $("#submit-send").next().prop("disabled", true);
    $("#submit-send em").removeClass('fa fa-paper-plane').addClass('glyphicon glyphicon-asterisk icon-spin');
    $.post("/api/send-selected-images.php", {
        album: $('#submit').attr('album-id'),
        what: $('#submit').attr('what'),
        name: $('#submit-name').val(),
        email: $('#submit-email').val(),
        comment: $('#submit-comment').val()
    }).done(function (data) {
        if (data !== "") {
            $("#submit .modal-body").append('<div class="alert alert-danger"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>' + data + '</div>');
        } else {
            $("#submit").modal('hide')
        }
    }).fail(function (xhr, status, error) {
        if (xhr.responseText !== "") {
            $('#submit .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
        } else if (error === "Unauthorized") {
            $('#submit .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
        } else {
            $("#submit .modal-body").append('<div class="alert alert-danger"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>Some unexpected error occurred while downloading your files. Please try again in a bit</div>');
        }
    }).always(function () {
        $('#submit-send').prop("disabled", false);
        $('#submit-send').next().prop("disabled", false);
        $('#submit-send em').addClass('fa fa-paper-plane').removeClass('glyphicon glyphicon-asterisk icon-spin');
    });
}

function submitNotifyEmail() {
    $("#notify-submit").prop("disabled", true);
    $("#notify-submit").next().prop("disabled", true);
    $("#notify-submit em").removeClass('fa fa-paper-plane').addClass('glyphicon glyphicon-asterisk icon-spin');
    $.post("/api/add-notification-email.php", {
        album: $('#submit').attr('album-id'),
        email: $('#notify-email').val()
    }).done(function (data) {
        if (data !== "") {
            $("#album-thumbs").after('<div class="alert alert-danger"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>' + data + '</div>');
        } else {
            $("#album-thumbs").empty().after('<div class="alert alert-success"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>Your email address was successfully recorded. You will be notified once the images have been uploaded.</div>');
        }
    }).fail(function (xhr, status, error) {
        if (xhr.responseText !== "") {
            $('#album-thumbs').after("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
        } else if (error === "Unauthorized") {
            $('#album-thumbs').after("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
        } else {
            $("#album-thumbs").after('<div class="alert alert-danger"><a href="#" class="close" data-dismiss="alert" aria-label="close" title="close">×</a>Some unexpected error occurred while downloading your files. Please try again in a bit</div>');
        }
    }).always(function () {
        $('#notify-submit').prop("disabled", false);
        $('#notify-submit').next().prop("disabled", false);
        $('#notify-submit em').addClass('fa fa-paper-plane').removeClass('glyphicon glyphicon-asterisk icon-spin');
    });
}

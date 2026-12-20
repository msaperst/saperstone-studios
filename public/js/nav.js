var my_role;
var my_id;

$(function () {
    // Replace stale validation/API errors when a visitor retries an action.
    $(document).ajaxSend(function (event, xhr, settings) {
        addCsrfHeader(xhr, settings);
        if ((settings.type || 'GET').toUpperCase() !== 'GET') {
            $('.alert-danger').remove();
        }
    });
    $(document).on('submit', 'form', function () {
        $('.alert-danger').remove();
    });

    //setup our cookie consent policy, unless we're on the privacy policy page
    if (top.location.pathname !== '/Privacy-Policy.php' && typeof $('body').bsgdprcookies === "function") {
        $('body').bsgdprcookies();
    }

    var cookies = getCookiePreferences();
    var analyticsEnabledOnLoad = cookies.includes('analytics');
    var socialEnabledOnLoad = cookies.includes('social');
    var preferencesEnabledOnLoad = cookies.includes('preferences');

    my_role = $('#my-user-role').val();
    my_id = $('#my-user-id').val();

    var navbar = $('.navbar-inverse');
    var borderTopWidth = Number.parseInt(navbar.attr('data-border-top-width'), 10);
    if (!Number.isNaN(borderTopWidth)) {
        navbar.css('border-top-width', borderTopWidth + 'px');
    }

    $(document).on('cookiePreferencesChanged', function (event, preferences) {
        var analyticsEnabled = preferences.includes('analytics');
        var socialEnabled = preferences.includes('social');

        if (!analyticsEnabled) {
            clearAnalyticsCookies();
        }
        if (!socialEnabled) {
            clearSocialCookies();
        }

        // A code may have been entered before the visitor selected cookie preferences.
        // Preserve that already-validated session access before any consent-triggered reload.
        var reloadIntegrations = analyticsEnabled !== analyticsEnabledOnLoad
            || socialEnabled !== socialEnabledOnLoad;
        function finishConsentChange() {
            if (reloadIntegrations) {
                setTimeout(function () {
                    location.reload();
                }, 0);
            }
        }
        if (preferences.includes('preferences') && !preferencesEnabledOnLoad) {
            $.post('/api/persist-album-access.php').always(finishConsentChange);
        } else {
            finishConsentChange();
        }
        preferencesEnabledOnLoad = preferences.includes('preferences');
    });

    $('#edit-cookies').click(function (event) {
        event.preventDefault();
        $('body').bsgdprcookies('reinit');
    });

    $('#nav-search-icon').click(function () {
        searchBlog();
    });

    $('#nav-search-input').keypress(function (e) {
        if (e.which === 13) {
            searchBlog();
        }
    });

    $('#login-form').submit(function (event) {
        event.preventDefault();
        submitLogin();
    });

    $('#logout-button').click(function (event) {
        event.preventDefault();
        logout();
    });

    $("#login-forgot-password").click(function (event) {
        event.preventDefault();
        forgotPassword();
    });

    $("#forgot-password-submit").click(function () {
        forgotPasswordSubmit();
    });

    $("#forgot-password-prev-code").click(function (event) {
        event.preventDefault();
        $('#forgot-password-modal .modal-body').append("<div class='alert alert-info'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Enter your email address above, with your previous reset code and a new password below</div>");
        resetPasswordForm();
    });
    $("#forgot-password-reset-password").click(function () {
        forgotPasswordReset();
    });

    var code = getAlbumCodeFromHash();
    if ((window.location.hash || "").toLowerCase().startsWith("#album")) {
        findAlbum(code); // pass code (may be null)
    }

    // Until a visitor makes a choice, keep login fully functional. Once they
    // explicitly reject preference cookies, do not offer persistent login.
    if (!cookies.includes("preferences")) {
        $('#profile-remember-span').hide();
        $('#forgot-password-remember-span').hide();
        $("#profile-remember").prop("checked", false);
        $('#forgot-password-remember').prop("checked", false);
    }
    if (readCookie('CookiePreferences') !== null && !cookies.includes("preferences")) {
        $('#login-remember-span').hide();
        $('#login-remember').prop('checked', false);
    }

    $('#displayed-alerts .close').click(function () {
        var id = $(this).attr('id');
        createCookie(id, 'dismissed');
        // fix the heading size
        var heading = $('.navbar-inverse').css('border-top-width');
        $('.navbar-inverse').css('border-top-width', parseInt(heading) - 60 + "px");
    });
});

window.onhashchange = function () {
    var code = getAlbumCodeFromHash();
    if ((window.location.hash || "").toLowerCase().startsWith("#album")) {
        findAlbum(code);
    }
}

function addCsrfHeader(xhr, settings) {
    var method = (settings.type || 'GET').toUpperCase();
    if (method === 'GET' || method === 'HEAD' || method === 'OPTIONS') {
        return;
    }
    var token = $('#csrf-token').val();
    if (token) {
        xhr.setRequestHeader('X-CSRF-Token', token);
    }
}

function getCookiePreferences() {
    var cookie = readCookie('CookiePreferences');
    if (cookie === null) {
        return [];
    }
    try {
        var preferences = JSON.parse(cookie);
        return Array.isArray(preferences) ? preferences : [];
    } catch (error) {
        // Recover from a corrupt preference cookie and fail closed until the
        // visitor makes a new consent choice.
        expireCookie('CookiePreferences', '');
        return [];
    }
}

function hasCookiePreference(preference) {
    return getCookiePreferences().includes(preference);
}

function clearAnalyticsCookies() {
    clearMatchingCookies(function (name) {
        return name === '_ga' || name.indexOf('_ga_') === 0 || name === '_gid'
            || name === '_gat' || name === '_fbp' || name === '_fbc';
    });
}

function clearSocialCookies() {
    clearMatchingCookies(function (name) {
        return name === '__atuvc' || name === '__atuvs';
    });
}

function clearMatchingCookies(matches) {
    document.cookie.split(';').forEach(function (cookie) {
        var name = cookie.split('=')[0].trim();
        if (!matches(name)) {
            return;
        }
        expireCookie(name, '');
        expireCookie(name, location.hostname);
        expireCookie(name, '.' + location.hostname);
    });
}

function submitLogin() {
    $.post("/api/login.php", {
        csrf_token: $('#csrf-token').val(),
        username: $('#login-user').val(),
        password: $('#login-pass').val(),
        rememberMe: $('#login-remember').is(':checked') ? 1 : 0,
        submit: "Login"
    }).done(function (data) {
        if (data === "") {
            $('#login-modal .modal-body').append("<div class='alert alert-info'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Successfully Logged In. Please wait as you are redirected.</div>");
            location.reload();
        } else {
            $('#login-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + data + "</div>");
        }
    }).fail(function (xhr, status, error) {
        if (xhr.responseText !== "") {
            $('#login-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
        } else if (error === "Unauthorized") {
            $('#login-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
        } else {
            $('#login-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Some unexpected error occurred while searching for your album.<br/>Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>Contact our System Administrators</a> for more details, or try resubmitting.</div>");
        }
    });
}

function logout() {
    $.post("/api/login.php", {
        csrf_token: $('#csrf-token').val(),
        submit: "Logout"
    }).done(function () {
        if (window.location.pathname.lastIndexOf('/user/', 0) === 0) {
            window.location = "/";
        } else {
            location.reload();
        }
    });
}

function forgotPassword() {
    $('#login-modal').modal('hide');
    $('#forgot-password-instructions').show();
    $('#forgot-password-error').empty();
    $('#forgot-password-message').empty();
    $('#forgot-password-submit').show();
    $('#forgot-password-code').hide();
    $('#forgot-password-new-password').hide();
    $('#forgot-password-new-password-confirm').hide();
    $('#forgot-password-remember-span').hide();
    $('#forgot-password-reset-password').hide();
    $('#forgot-password-modal').modal('show');
}

function forgotPasswordSubmit() {
    var button = $('#forgot-password-submit');
    button.prop("disabled", true);
    $.post("/api/send-reset-code.php", {
        email: $('#forgot-password-email').val(),
    }).done(function (data) {
        $('#forgot-password-error').html(data);
        if (data === "") {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-info'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Reset code has been sent, please enter it below, along with a new password</div>");
            resetPasswordForm();
        } else {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + data + "</div>");
        }
    }).fail(function (xhr, status, error) {
        if (xhr.responseText !== "") {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
        } else if (error === "Unauthorized") {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
        } else {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Some unexpected error occurred while searching for your album.<br/>Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>Contact our System Administrators</a> for more details, or try resubmitting.</div>");
        }
    }).always(function () {
        button.prop("disabled", false);
    });
}

function forgotPasswordReset() {
    var button = $('#forgot-password-reset-password');
    button.prop("disabled", true);
    $.post("/api/reset-password.php", {
        email: $('#forgot-password-email').val(),
        code: $('#forgot-password-code').val(),
        password: $('#forgot-password-new-password').val(),
        passwordConfirm: $('#forgot-password-new-password-confirm').val(),
        rememberMe: $('#forgot-password-remember').is(':checked') ? 1 : 0,
    }).done(function (data) {
        if (data === "") {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-info'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your password has been successfully reset. Logging you in now.</div>");
            setTimeout(function () {
                location.reload();
            }, 5000);
        } else {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + data + "</div>");
        }
    }).fail(function (xhr, status, error) {
        if (xhr.responseText !== "") {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
        } else if (error === "Unauthorized") {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
        } else {
            $('#forgot-password-modal .modal-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Some unexpected error occurred while searching for your album.<br/>Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>Contact our System Administrators</a> for more details, or try resubmitting.</div>");
        }
    }).always(function () {
        button.prop("disabled", false);
    });
}

function resetPasswordForm() {
    $('#forgot-password-instructions').hide();
    $('#forgot-password-submit').hide();
    $('#forgot-password-code').show();
    $('#forgot-password-new-password').show();
    $('#forgot-password-new-password-confirm').show();
    var cookies = getCookiePreferences();
    if (cookies.includes("preferences")) {
        $('#forgot-password-remember-span').show();
    }
    $('#forgot-password-reset-password').show();
}

function getAlbumCodeFromHash() {
    // supports: #album=CODE  (URL encoded ok)
    var h = window.location.hash || "";
    var m = h.match(/^#album(?:=([^&]+))?/i);
    return m && m[1] ? decodeURIComponent(m[1]) : null;
}


function findAlbum(prefillCode) {
    BootstrapDialog.show({
        draggable: true,
        title: 'Find An Album',
        message: function () {
            var inputs = '<input placeholder="Album Code" id="find-album-code" type="text" class="form-control"/>';
            if (my_role === 'downloader' || my_role === 'uploader') {
                inputs += '<div class="checkbox"><label><input id="find-album-add" type="checkbox" value="" checked>Add to my albums</label></div>';
            }
            return inputs;
        },
        onshown: function (dialogRef) {
            if (!prefillCode) return;
            $('#find-album-code').val(prefillCode);
            if (prefillCode.length < 5) return;
            var $modal = dialogRef.getModal();
            $modal.find('button.btn-success').trigger('click');
        },
        buttons: [{
            icon: 'glyphicon glyphicon-search',
            label: ' Find Album',
            hotkey: 13,
            cssClass: 'btn-success',
            action: function (dialogItself) {
                var $button = this; // 'this' here is a jQuery object that
                // wrapping the <button> DOM element.
                var modal = $button.closest('.modal-content');
                modal.find('.alert-danger').remove();
                $button.spin();
                dialogItself.enableButtons(false);
                dialogItself.setClosable(false);
                // lookup-only requests are safe GETs; adding the album changes state and must POST.
                var code = $('#find-album-code').val();
                var addToAlbums = $('#find-album-add').is(':checked');
                var request;
                if (addToAlbums) {
                    request = $.post("/api/add-album.php", {
                        code: code,
                    });
                } else {
                    request = $.get("/api/find-album.php", {
                        code: code,
                    });
                }
                request.done(function (data) {
                    var albumId = addToAlbums && data ? data.id : data;
                    // goto album url if it exists
                    if ($.isNumeric(albumId) && String(albumId) !== '0') {
                        modal.find('.bootstrap-dialog-body').append("<div class='alert alert-info'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Navigating to album</div>");
                        window.location.href = '/user/album.php?album=' + albumId;
                    } else {
                        modal.find('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Some unexpected error occurred while searching for your album.<br/>Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>Contact our System Administrators</a> for more details, or try resubmitting.</div>");
                    }
                }).fail(function (xhr, status, error) {
                    if (xhr.responseText !== "") {
                        modal.find('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>" + xhr.responseText + "</div>");
                    } else if (error === "Unauthorized") {
                        modal.find('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Your session has timed out, and you have been logged out. Please login again, and repeat your action.</div>");
                    } else {
                        modal.find('.bootstrap-dialog-body').append("<div class='alert alert-danger'><a href='#' class='close' data-dismiss='alert' aria-label='close' title='close'>×</a>Some unexpected error occurred while searching for your album.<br/>Please <a class='gen' target='_blank' href='mailto:admin@saperstonestudios.com'>Contact our System Administrators</a> for more details, or try resubmitting.</div>");
                    }
                }).always(function () {
                    $button.stopSpin();
                    dialogItself.enableButtons(true);
                    dialogItself.setClosable(true);
                });
            }
        }, {
            label: 'Close',
            action: function (dialogItself) {
                window.location.hash = "";
                dialogItself.close();
            }
        }],
    });
}

function searchBlog() {
    window.location = "/blog/search.php?s=" + $('#nav-search-input').val();
}

function getQueryVariable(variable) {
    var query = window.location.search.substring(1);
    var vars = query.split("&");
    for (var i = 0; i < vars.length; i++) {
        var pair = vars[i].split("=");
        if (pair[0] === variable) {
            return pair[1];
        }
    }
    return (false);
}

if (typeof String.prototype.endsWith !== 'function') {
    String.prototype.endsWith = function (suffix) {
        return this.indexOf(suffix, this.length - suffix.length) !== -1;
    };
}

(function () {
    'use strict';

    var LS_KEY = 'mac_app_dl_dismiss_rev';

    function showBar(bar) {
        bar.removeAttribute('hidden');
        document.documentElement.classList.add('mac-app-dl-visible');
    }

    function hideBar(bar) {
        bar.setAttribute('hidden', '');
        bar.classList.add('mac-app-dl-bar--dismissed');
        document.documentElement.classList.remove('mac-app-dl-visible');
    }

    function detectPlatform() {
        var ua = '';
        try {
            ua = (window.navigator && window.navigator.userAgent) ? String(window.navigator.userAgent) : '';
        } catch (e0) {}
        return {
            ios: /iPhone|iPad|iPod/i.test(ua),
            android: /Android/i.test(ua)
        };
    }

    function init() {
        var bar = document.getElementById('macAppDlBar');
        if (!bar) {
            return;
        }
        var btnLink = bar.querySelector('.mac-app-dl-bar__btn');
        var androidUrl = String(bar.getAttribute('data-app-android-url') || '').trim();
        var iosUrl = String(bar.getAttribute('data-app-ios-url') || '').trim();
        if (btnLink) {
            var pf = detectPlatform();
            var preferred = pf.ios ? iosUrl : androidUrl;
            var fallback = androidUrl || iosUrl;
            var finalUrl = preferred || fallback;
            if (finalUrl) {
                btnLink.setAttribute('href', finalUrl);
            } else {
                hideBar(bar);
                return;
            }
        }
        var rev = String(bar.getAttribute('data-rev') || '').trim();
        if (!rev) {
            return;
        }
        try {
            if (window.localStorage && window.localStorage.getItem(LS_KEY) === rev) {
                hideBar(bar);
                return;
            }
        } catch (e0) {  }
        showBar(bar);
        var btn = bar.querySelector('.js-mac-app-dl-close');
        if (!btn) {
            return;
        }
        btn.addEventListener('click', function () {
            hideBar(bar);
            try {
                if (window.localStorage) {
                    window.localStorage.setItem(LS_KEY, rev);
                }
            } catch (e1) {  }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

(function (window, document) {
    'use strict';

    function sitePath() {
        if (typeof window.maccms !== 'undefined' && window.maccms.path) {
            return String(window.maccms.path).replace(/\/+$/, '');
        }
        return '';
    }

    

    function normalizePicUrl(raw) {
        var url = String(raw == null ? '' : raw).trim();
        if (!url) {
            return '';
        }
        if (url.indexOf('mac:') === 0) {
            var proto = 'http';
            if (window.location && window.location.protocol) {
                proto = window.location.protocol.replace(/:$/, '');
            }
            return url.replace(/^mac:/, proto + ':');
        }
        if (/^https?:\/\//i.test(url) || url.substr(0, 2) === '//') {
            return url;
        }
        if (url.charAt(0) === '/') {
            var root = sitePath();
            // ：已带安装目录的（如 maccms.lazyImg）不再重复加。
            return root && url !== root && url.indexOf(root + '/') !== 0 ? root + url : url;
        }
        var relBase = sitePath();
        return relBase + '/' + url.replace(/^\/*/, '');
    }

    
    function getLazyPlaceholderUrl() {
        var raw = '';
        if (typeof window.maccms !== 'undefined' && window.maccms.lazyImg) {
            raw = String(window.maccms.lazyImg).trim();
        }
        if (!raw) {
            var pt = (window.maccms && window.maccms.path_tpl) ? String(window.maccms.path_tpl).replace(/\/+$/, '') : '';
            if (!pt && window.maccms && window.maccms.path) {
                pt = String(window.maccms.path).replace(/\/+$/, '') + '/template/default';
            }
            raw = pt ? pt + '/images/load.gif' : '';
        }
        if (!raw) {
            return '';
        }
        return normalizePicUrl(raw);
    }

    function resolveLazyScopeRoot(container) {
        if (!container || container === document) {
            return document.documentElement;
        }
        if (container.nodeType === 9) {
            return document.documentElement;
        }
        if (container.nodeType === 1) {
            return container;
        }
        return document.documentElement;
    }

    

    function requeueLazyElement(el) {
        if (!el || el.nodeType !== 1) {
            return;
        }
        if (typeof window.LazyLoad !== 'undefined' && typeof window.LazyLoad.resetStatus === 'function') {
            try {
                window.LazyLoad.resetStatus(el);
            } catch (e0) {  }
        }
        el.classList.remove('lazyloaded', 'entered', 'exited', 'applied', 'loading', 'error');
        
        el.removeAttribute('data-mac-bg-lazy-done');
        try { delete el._macThumbVpObs; } catch (e1) { el._macThumbVpObs = false; }
        try { delete el._macThumbBoxObs; } catch (e2) { el._macThumbBoxObs = false; }
    }

    

    function triggerLazyload(container) {
        if (typeof window.macVanillaLazyUpdate === 'function') {
            window.macVanillaLazyUpdate();
        }
        if (typeof window.requestAnimationFrame === 'function') {
            window.requestAnimationFrame(function () {
                if (typeof window.macVanillaLazyUpdate === 'function') {
                    window.macVanillaLazyUpdate();
                }
            });
        }
        var $ = window.jQuery || window.$;
        if ($) {
            try {
                $(window).trigger('scroll');
            } catch (e1) {  }
        }
        if (typeof window.macVanillaLazyUpdate === 'undefined' && $ && $.fn && typeof $.fn.lazyload === 'function') {
            var scopeEl = resolveLazyScopeRoot(container);
            var $scope = container ? $(container) : $(document);
            var $imgTargets = $scope.find('img.lazyload');
            if ($imgTargets.length) {
                $imgTargets.lazyload({
                    effect: 'fadeIn',
                    threshold: 200,
                    failurelimit: 20,
                    placeholder: getLazyPlaceholderUrl() || ''
                });
            }
            if (window.tplconfig && window.tplconfig.images && typeof window.tplconfig.images.lazyload === 'function') {
                window.tplconfig.images.lazyload();
            }
        }
    }

    window.MacCatalogMedia = {
        normalizePicUrl: normalizePicUrl,
        requeueLazyElement: requeueLazyElement,
        triggerLazyload: triggerLazyload
    };
})(window, document);

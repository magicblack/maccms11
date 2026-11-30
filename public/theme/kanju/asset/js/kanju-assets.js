/**
 * kanju 首屏按需资源（方案 2A）。
 * 按路径 ensure CSS/JS；与整页硬开、htmx:after:swap 同一套
 * （app.js 在 swap 后先 await ensureForLocation）。
 */
(function (global) {
    'use strict';

    var CSS = {
        player: [
            '/theme/kanju/asset/css/player.css?v=1797248700',
            '/theme/kanju/asset/css/player-art.css?v=1795300000'
        ],
        // 评论弹层 .k-talk .k-cm__* 写在 player.css；短剧/任意页开评论都要能拿到
        talk: ['/theme/kanju/asset/css/player.css?v=1797248700'],
        short: [
            '/theme/kanju/asset/css/short.css?v=1797500000',
            '/theme/kanju/asset/css/player.css?v=1797248700'
        ],
        'ai-chat': ['/theme/kanju/asset/css/ai-chat.css?v=1797248900']
    };

    var JS = {
        player: ['/theme/kanju/asset/js/player.js?v=1797500000'],
        short: ['/theme/kanju/asset/js/short.js?v=1797600000'],
        midnight: ['/theme/kanju/asset/js/midnight-feed.js?v=1795483100'],
        'ai-chat': [
            '/theme/kanju/asset/js/ai-chat-i18n.js?v=1793100000',
            '/theme/kanju/asset/js/ai-chat.js?v=1797600000'
        ],
        share: [
            '/theme/kanju/asset/js/vendor/qrcode.js',
            '/theme/kanju/asset/js/share.js?v=1794499500'
        ],
        reader: ['/theme/kanju/asset/js/reader.js?v=1797252600'],
        playlist: ['/theme/kanju/asset/js/playlist-detail.js?v=1796200035']
    };

    var cssPending = {};
    var jsPending = {};
    var cssDone = {};
    var jsDone = {};

    function loadCss(href) {
        var existing = document.querySelector('link[data-k-asset="' + href + '"],link[href="' + href + '"]');
        if (existing) return Promise.resolve();
        return new Promise(function (resolve, reject) {
            var link = document.createElement('link');
            link.rel = 'stylesheet';
            link.href = href;
            link.setAttribute('data-k-asset', href);
            link.onload = function () { resolve(); };
            link.onerror = function () { reject(new Error('css ' + href)); };
            document.head.appendChild(link);
        });
    }

    function loadJs(src) {
        var existing = document.querySelector('script[data-k-asset="' + src + '"],script[src="' + src + '"]');
        if (existing) return Promise.resolve();
        return new Promise(function (resolve, reject) {
            var s = document.createElement('script');
            s.src = src;
            s.async = false;
            s.setAttribute('data-k-asset', src);
            s.onload = function () { resolve(); };
            s.onerror = function () { reject(new Error('js ' + src)); };
            (document.body || document.documentElement).appendChild(s);
        });
    }

    function ensureGroup(map, pending, done, loader, name) {
        if (done[name]) return Promise.resolve();
        if (pending[name]) return pending[name];
        var list = map[name] || [];
        if (!list.length) {
            done[name] = true;
            return Promise.resolve();
        }
        pending[name] = list.reduce(function (p, url) {
            return p.then(function () { return loader(url); });
        }, Promise.resolve()).then(function () {
            done[name] = true;
            delete pending[name];
        }).catch(function (err) {
            delete pending[name];
            throw err;
        });
        return pending[name];
    }

    function ensureCss(name) {
        return ensureGroup(CSS, cssPending, cssDone, loadCss, name);
    }

    function ensureJs(name) {
        return ensureGroup(JS, jsPending, jsDone, loadJs, name);
    }

    function ensure(name) {
        var tasks = [];
        if (CSS[name]) tasks.push(ensureCss(name));
        if (JS[name]) tasks.push(ensureJs(name));
        return Promise.all(tasks);
    }

    function pathGroups(pathname) {
        var p = pathname || '/';
        var groups = [];
        if (/\/play\//.test(p) || /\/vod\/play/.test(p) || /\/vod\/\d+/.test(p) || /\/404/.test(p)) groups.push('player', 'reader');
        if (/\/short/.test(p)) groups.push('short');
        if (/\/midnight/.test(p)) groups.push('midnight');
        if (/\/ai-chat/.test(p) || /\/ai-search/.test(p)) groups.push('ai-chat');
        if (/\/user\/plays|\/manga\/read|\/art\/read|\/read\//.test(p)) groups.push('reader');
        if (/\/playlist/.test(p)) groups.push('playlist');
        return groups;
    }

    function ensureForLocation() {
        var groups = pathGroups(location.pathname || '/');
        return groups.reduce(function (p, g) {
            return p.then(function () { return ensure(g); });
        }, Promise.resolve());
    }

    function onReady(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    onReady(function () {
        ensureForLocation();
        document.addEventListener('click', function (e) {
            if (!e.target || !e.target.closest) return;
            if (e.target.closest(
                '[data-k-open="share"],[data-k-share],.k-share,[data-k-open="invite"],' +
                '[data-k-action="share"],[data-k-quick-act="share"],.k-tabbar__share'
            )) {
                ensure('share');
            }
        }, true);
    });

    global.KanjuAssets = {
        ensure: ensure,
        ensureCss: ensureCss,
        ensureJs: ensureJs,
        ensureForLocation: ensureForLocation,
        pathGroups: pathGroups
    };
})(window);

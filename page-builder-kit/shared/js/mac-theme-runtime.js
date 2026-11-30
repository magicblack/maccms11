/*! maccms Theme Contract v1 — behavior runtime (see docs/theme-contract-v1.md) */
(function (win, doc) {
    'use strict';

    if (win.MacTheme) { return; }

    function each(list, fn) {
        if (!list) { return; }
        for (var i = 0; i < list.length; i++) { fn(list[i], i); }
    }

    function $all(sel, root) {
        return (root || doc).querySelectorAll(sel);
    }

    function closest(el, sel) {
        while (el && el.nodeType === 1) {
            if (el.matches ? el.matches(sel) : el.msMatchesSelector && el.msMatchesSelector(sel)) {
                return el;
            }
            el = el.parentNode;
        }
        return null;
    }

    function cookie(name) {
        var m = doc.cookie.match(new RegExp('(?:^|; )' + name.replace(/([.$?*|{}()\[\]\\\/+^])/g, '\\$1') + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : '';
    }

    function setCookie(name, val, days) {
        var expires = '';
        if (days) {
            var d = new Date();
            d.setTime(d.getTime() + days * 86400000);
            expires = '; expires=' + d.toUTCString();
        }
        doc.cookie = name + '=' + encodeURIComponent(val) + '; path=/' + expires;
    }

    function selfConfig() {
        var s = doc.currentScript;
        if (!s) {
            var all = doc.getElementsByTagName('script');
            s = all[all.length - 1];
        }
        var src = (s && s.getAttribute('src')) || '';
        return {

            coverFallback: (s && s.getAttribute('data-cover-fallback')) ||
                (/\/js\/mac-theme-runtime\.js(?:[?#].*)?$/.test(src) ? src.replace(/\/js\/mac-theme-runtime\.js(?:[?#].*)?$/, '/img/cover-fallback.svg') : ''),
            base: (s && s.getAttribute('data-base')) || (win.maccms && win.maccms.path) || '/',
            langPath: (s && s.getAttribute('data-lang-path')) ||
                ((win.maccms && win.maccms.path_tpl) ? String(win.maccms.path_tpl).replace(/\/+$/, '') + '/../asset/language/' : ''),

            baseLangPath: (s && s.getAttribute('data-base-lang-path')) || '/theme/default/asset/language/'
        };
    }

    var CFG = selfConfig();

    function url(path) {
        return String(CFG.base).replace(/\/+$/, '') + '/index.php/' + String(path).replace(/^\/+/, '');
    }

    function apiUrl(path) {
        var base = String(CFG.base).replace(/\/+$/, '');
        return (base ? base + '/' : '/') + 'api.php/' + String(path).replace(/^\/+/, '');
    }

    var LOGIN_URL_RE = /\/user\/login(\.|\/|$|\?)/;

    function isAuthPostPath(path) {
        return /^user\/(login|reg|findpass_msg|findpass_reset)\b/i.test(String(path).replace(/^\/+/, ''));
    }

    function userId() {
        var m = win.maccms || {};
        var id = m.userId != null ? m.userId : m.user_id;
        return parseInt(id, 10) || 0;
    }

    function isLoggedIn() {
        return userId() > 0;
    }

    function promptLogin(detail) {
        if (win.MacTheme && typeof win.MacTheme.emit === 'function') {
            win.MacTheme.emit('login:required', detail || {});
        }
        notify(tr('login_req'));
    }

    function requireLogin(fn, detail) {
        if (isLoggedIn()) {
            if (fn) { fn(); }
            return true;
        }
        promptLogin(detail);
        return false;
    }

    function isLoginRedirectUrl(urlStr) {
        return LOGIN_URL_RE.test(String(urlStr || ''));
    }

    function getLoginReturnUrl() {
        var m = String(win.location.search || '').match(/[?&]url=([^&]+)/);
        if (!m || !m[1]) { return ''; }
        try {
            var raw = decodeURIComponent(m[1]);
            if (!raw) { return ''; }
            var a = doc.createElement('a');
            a.href = raw;
            if (a.protocol !== 'http:' && a.protocol !== 'https:') { return ''; }
            if (a.hostname && a.hostname !== win.location.hostname) { return ''; }
            if (isLoginRedirectUrl(a.href)) { return ''; }
            return a.href;
        } catch (e) {
            return '';
        }
    }

    function gotoAfterLogin() {
        var back = getLoginReturnUrl();
        if (back) {
            win.location.href = back;
            return;
        }
        win.location.reload();
    }

    var captcha = {
        apiUrl: function () {
            var base = String(CFG.base || '/').replace(/\/+$/, '');
            return (base ? base : '') + '/api/captcha';
        },

        formRoot: function (img) {
            if (!img) { return null; }
            return closest(img, 'form') || closest(img, '[data-mac-findpass-msg]') || img.parentElement;
        },

        clearCode: function (root) {
            if (!root) { return; }
            var input = root.querySelector('input[name="captcha_code"], input[name="verify"]');
            if (input) { input.value = ''; }
        },

        applyPayload: function (root, payload) {
            if (!root || !payload) { return; }
            var idInput = root.querySelector('input[name="captcha_id"]');
            var img = root.querySelector('[data-mac-captcha-img]');
            if (idInput) { idInput.value = payload.captcha_id || ''; }
            if (img && payload.image) { img.src = payload.image; }
        },

        isVisible: function (el) {
            var node = el;
            while (node && node !== doc.documentElement) {
                if (node.hidden) { return false; }
                if (node.getAttribute && node.getAttribute('aria-hidden') === 'true') { return false; }
                node = node.parentElement;
            }
            return true;
        },

        loadOne: function (img, force) {
            if (!img || !img.getAttribute) { return; }
            if (!force && !captcha.isVisible(img)) { return; }
            if (!force && img.getAttribute('data-mac-captcha-pending') === '1') { return; }
            img.setAttribute('data-mac-captcha-pending', '1');
            var root = captcha.formRoot(img);
            captcha.clearCode(root);
            var xhr = new XMLHttpRequest();
            xhr.open('GET', captcha.apiUrl(), true);
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.onreadystatechange = function () {
                if (xhr.readyState !== 4) { return; }
                img.removeAttribute('data-mac-captcha-pending');
                var body = null;
                try { body = JSON.parse(xhr.responseText); } catch (e) { body = null; }
                var data = body && body.status === 'ok' ? body.data : null;
                if (!data || !data.image) {
                    if (img) { img.removeAttribute('src'); }
                    if (root) {
                        var idInput = root.querySelector('input[name="captcha_id"]');
                        if (idInput) { idInput.value = ''; }
                    }
                    return;
                }
                captcha.applyPayload(root, data);
            };
            xhr.send();
        },

        load: function (root, opts) {
            var scope = root || doc;
            if (!scope.querySelectorAll) { return; }
            var force = opts && opts.force;
            each(scope.querySelectorAll('[data-mac-captcha-img]'), function (img) {
                captcha.loadOne(img, force);
            });
        },

        refresh: function (target) {
            if (!target) {
                captcha.load(doc);
                return;
            }
            if (target.getAttribute && target.getAttribute('data-mac-captcha-img')) {
                captcha.loadOne(target, true);
                return;
            }
            if (target.querySelector) {
                var img = target.querySelector('[data-mac-captcha-img]');
                if (img) {
                    captcha.loadOne(img, true);
                    return;
                }
            }
            captcha.load(target, { force: true });
        },

        bind: function () {
            doc.addEventListener('click', function (ev) {
                var img = ev.target.closest ? ev.target.closest('[data-mac-captcha-img]') : null;
                if (!img) { return; }
                ev.preventDefault();
                captcha.loadOne(img, true);
            });
        },

        normalizePayload: function (data) {
            if (!data) { return; }
            var code = data.captcha_code != null ? String(data.captcha_code) : '';
            var legacy = data.verify != null ? String(data.verify) : '';
            if (code === '' && legacy !== '') {
                data.captcha_code = legacy;
            }
            if (code !== '' && legacy === '') {
                data.verify = code;
            }
        }
    };

    function isLoginRequiredResponse(res) {
        if (!res) { return false; }
        var code = Number(res.code);
        return code === 1003;
    }

    function postTo(requestUrl, pathHint, data, cb) {
        captcha.normalizePayload(data);
        var xhr = new XMLHttpRequest();
        xhr.open('POST', requestUrl, true);
        xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        var token = cookie('csrf_token');
        if (token) { xhr.setRequestHeader('X-CSRF-Token', token); }

        var body = [];
        for (var k in data) {
            if (Object.prototype.hasOwnProperty.call(data, k)) {
                body.push(encodeURIComponent(k) + '=' + encodeURIComponent(data[k] == null ? '' : data[k]));
            }
        }
        if (token) { body.push('__token__=' + encodeURIComponent(token)); }

        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) { return; }
            var res = null;
            try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
            var finalUrl = xhr.responseURL || '';
            var authPost = pathHint && isAuthPostPath(pathHint);



            if (xhr.status >= 200 && xhr.status < 300 && res && (authPost || !isLoginRedirectUrl(finalUrl))) {
                cb(null, res);
                return;
            }
            if (xhr.status >= 200 && xhr.status < 300 && res && isLoginRedirectUrl(finalUrl)) {
                var loginErr = new Error('login required');
                loginErr.status = xhr.status;
                loginErr.finalUrl = finalUrl;
                loginErr.loginRequired = true;
                cb(loginErr, res);
                return;
            }




            var err = new Error('request failed: ' + xhr.status);
            err.status = xhr.status;
            err.finalUrl = finalUrl;
            err.loginRequired = isLoginRedirectUrl(finalUrl);
            cb(err, res);
        };
        xhr.send(body.join('&'));
    }

    function post(path, data, cb) {
        var p = String(path || '').replace(/^\/+/, '');
        if (p === 'user/ajax_ulog' && data && String(data.ac || 'set') === 'set') {
            legacyUserPost('add_ulog', {
                mid: data.mid,
                rid: data.id != null ? data.id : data.rid,
                type: data.type,
                sid: data.sid != null ? data.sid : '0',
                nid: data.nid != null ? data.nid : '0'
            }, cb || function () {});
            return;
        }

        if (p === 'comment/saveData') {
            legacyCommentPost(data, cb);
            return;
        }
        if (p === 'gbook/saveData') {
            legacyGbookPost(data, cb);
            return;
        }
        postTo(url(path), path, data, cb);
    }

    function legacyCommentPost(data, cb) {
        postTo(apiUrl('comment/submit'), 'comment/submit', data || {}, cb || function () {});
    }

    function legacyGbookPost(data, cb) {
        postTo(apiUrl('gbook/submit'), 'gbook/submit', data || {}, cb || function () {});
    }

    function legacyUserPost(action, data, cb) {
        var act = String(action).replace(/^\/+/, '');
        postTo(apiUrl('user/' + act), 'user/' + act.split('/')[0], data, cb);
    }

    function legacyUserGet(action, query, cb) {
        query = query || {};
        var act = String(action).replace(/^\/+/, '');
        var qs = [];
        for (var k in query) {
            if (Object.prototype.hasOwnProperty.call(query, k)) {
                qs.push(encodeURIComponent(k) + '=' + encodeURIComponent(query[k] == null ? '' : query[k]));
            }
        }
        var requestUrl = apiUrl('user/' + act) + (qs.length ? '?' + qs.join('&') : '');
        var xhr = new XMLHttpRequest();
        xhr.open('GET', requestUrl, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.onreadystatechange = function () {
            if (xhr.readyState !== 4) { return; }
            var res = null;
            try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
            var finalUrl = xhr.responseURL || '';
            if (xhr.status >= 200 && xhr.status < 300 && res && !isLoginRedirectUrl(finalUrl)) {
                cb(null, res);
                return;
            }
            var err = new Error('request failed: ' + xhr.status);
            err.status = xhr.status;
            err.loginRequired = isLoginRedirectUrl(finalUrl);
            cb(err, res);
        };
        xhr.send();
    }

    var BUILTIN = {
        net_err:   ['string_network_err', '网络错误，请稍后重试', 'Network error, please try again'],
        login_req: ['user_please_login', '请先登录', 'Please log in first'],
        op_fail:   ['string_operation_failed', '操作失败', 'Operation failed']
    };

    function tr(key) {
        var row = BUILTIN[key];
        if (!row) { return ''; }
        var v = i18n.map[row[0]];
        return v ? v : row[i18n.lang ? 2 : 1];
    }

    function reportError(err, res) {
        if (err && err.loginRequired || isLoginRequiredResponse(res)) {
            MacTheme.emit('login:required', { error: err, res: res });
            notify((res && res.msg) || tr('login_req'));
            return;
        }
        notify((res && res.msg) || tr('net_err'));
    }

    function notify(msg) {
        if (!msg) { return; }
        var box = doc.getElementById('mac-toast');
        if (!box) {
            box = doc.createElement('div');
            box.id = 'mac-toast';
            box.className = 'mac-toast';
            box.setAttribute('role', 'status');
            box.setAttribute('aria-live', 'polite');

            box.style.cssText = 'position:fixed;left:50%;top:12%;transform:translateX(-50%);' +
                'z-index:99999;padding:10px 18px;border-radius:6px;background:rgba(0,0,0,.82);' +
                'color:#fff;font-size:14px;max-width:80%;text-align:center;pointer-events:none;';
            (doc.body || doc.documentElement).appendChild(box);
        }
        box.textContent = String(msg);
        box.style.display = '';
        if (box._macTimer) { win.clearTimeout(box._macTimer); }
        box._macTimer = win.setTimeout(function () { box.style.display = 'none'; }, 2600);
    }

    var LANG_PACK = { 'zh-Hans': 'zh', 'zh-Hant': 'zh_TW', en: 'en', ja: 'ja', ko: 'ko', de: 'de', es: 'es', fr: 'fr', pt: 'pt' };
    var UI_LANG_KEY = 'mac_ui_lang';
    var DEFAULT_LANG = 'zh-Hans';

    function isRouted() {
        return doc.documentElement.getAttribute('data-lang-routed') === '1';
    }

    function langCode(v) {
        if (v === 0 || v === '0' || v === 'zh') { return DEFAULT_LANG; }
        if (v === 1 || v === '1') { return 'en'; }
        v = String(v == null ? '' : v);
        return Object.prototype.hasOwnProperty.call(LANG_PACK, v) ? v : '';
    }

    function fillLang(s, vars) {
        return String(s).replace(/\{(\w+)\}/g, function (m, k) {
            return vars && Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : m;
        });
    }

    var i18n = {
        map: {},
        code: DEFAULT_LANG,
        lang: 0,

        parse: function (text) {
            var map = {};
            var lines = String(text).split(/\r?\n/);
            for (var i = 0; i < lines.length; i++) {
                var line = lines[i];
                if (!line || line.charAt(0) === '#' || line.charAt(0) === '!') { continue; }
                var p = line.indexOf('=');
                if (p < 1) { continue; }
                map[line.substring(0, p).trim()] = line.substring(p + 1).trim();
            }
            return map;
        },

        enabled: function () {
            var raw = doc.documentElement.getAttribute('data-lang-enabled') || '';
            var out = [];
            var parts = raw.split(',');
            for (var i = 0; i < parts.length; i++) {
                var code = langCode(parts[i].replace(/^\s+|\s+$/g, ''));
                if (code && out.indexOf(code) < 0) { out.push(code); }
            }
            return out;
        },

        browser: function () {
            var enabled = i18n.enabled();
            if (!enabled.length) { return ''; }
            try {
                var nav = win.navigator || {};
                var list = nav.languages && nav.languages.length
                    ? nav.languages
                    : [nav.language || nav.userLanguage || ''];
                for (var i = 0; i < list.length; i++) {
                    var tag = String(list[i] || '').replace(/^\s+|\s+$/g, '');
                    if (!tag) { continue; }
                    var mapped = langCode(tag);
                    if (!mapped) {
                        var lower = tag.toLowerCase().replace(/_/g, '-');
                        if (/^zh-(hant|tw|hk|mo)(-|$)/.test(lower)) {
                            mapped = 'zh-Hant';
                        } else if (/^zh(-|$)/.test(lower)) {
                            mapped = DEFAULT_LANG;
                        } else {
                            mapped = langCode(lower.split('-')[0]);
                        }
                    }
                    if (mapped && enabled.indexOf(mapped) >= 0) { return mapped; }
                }
            } catch (e) {}
            return '';
        },

        current: function () {
            if (!isRouted()) {
                var saved = '';
                try { saved = langCode(win.localStorage.getItem(UI_LANG_KEY)); } catch (e) {}
                if (saved) { return saved; }
                var fromBrowser = i18n.browser();
                if (fromBrowser) { return fromBrowser; }
            }
            return langCode(doc.documentElement.getAttribute('lang')) || DEFAULT_LANG;
        },

        files: function (code) {
            var pack = LANG_PACK[langCode(code) || DEFAULT_LANG];
            var out = [];
            each([CFG.baseLangPath, CFG.langPath], function (dir) {
                if (!dir) { return; }
                var f = String(dir).replace(/\/+$/, '') + '/strings_' + pack + '.properties';
                if (out.indexOf(f) < 0) { out.push(f); }
            });
            return out;
        },

        apply: function (root) {
            root = root || doc;
            var map = i18n.map;
            var pairs = [
                ['data-lang', function (el, v) {
                    var arg = el.getAttribute('data-lang-arg');
                    el.textContent = arg === null ? v : v.replace('%s', arg);
                }],
                ['data-title', function (el, v) { el.setAttribute('title', v); }],
                ['data-lang-title', function (el, v) { el.setAttribute('title', v); }],
                ['data-aria-label', function (el, v) { el.setAttribute('aria-label', v); }],
                ['data-lang-aria-label', function (el, v) { el.setAttribute('aria-label', v); }],
                ['data-placeholder', function (el, v) { el.setAttribute('placeholder', v); }],
                ['data-lang-placeholder', function (el, v) { el.setAttribute('placeholder', v); }],
                ['data-alt', function (el, v) { el.setAttribute('alt', v); }],
                ['data-value', function (el, v) { el.setAttribute('value', v); }]
            ];
            each(pairs, function (pair) {
                each($all('[' + pair[0] + ']', root), function (el) {
                    var key = el.getAttribute(pair[0]);
                    if (!key || !Object.prototype.hasOwnProperty.call(map, key)) { return; }
                    var v = map[key];
                    var raw = el.getAttribute('data-lang-vars');
                    if (raw) {
                        try { v = fillLang(v, JSON.parse(raw)); } catch (e) {}
                    }
                    pair[1](el, v);
                });
            });
        },

        load: function (code, done) {
            var files = i18n.files(code);
            var merged = {};
            var i = 0;
            function next() {
                if (i >= files.length) {
                    i18n.map = merged;
                    i18n.apply(doc);
                    if (done) { done(); }
                    return;
                }
                var xhr = new XMLHttpRequest();
                xhr.open('GET', files[i++], true);
                xhr.onreadystatechange = function () {
                    if (xhr.readyState !== 4) { return; }
                    if (xhr.status >= 200 && xhr.status < 300) {
                        var part = i18n.parse(xhr.responseText);
                        for (var k in part) {
                            if (Object.prototype.hasOwnProperty.call(part, k)) { merged[k] = part[k]; }
                        }
                    }
                    next();
                };
                xhr.send();
            }
            next();
        },

        sync: function (code) {
            var legacy = code === 'zh-Hans' || code === 'zh-Hant' ? 0 : 1;
            i18n.code = code;
            i18n.lang = legacy;
            try {
                win.localStorage.setItem(UI_LANG_KEY, code);
                win.localStorage.setItem('lang', String(legacy));
            } catch (e) {}
            setCookie('langType', String(legacy));
            win.lang = legacy;
            doc.body && doc.body.classList.remove(legacy ? 'zh' : 'en');
            doc.body && doc.body.classList.add(legacy ? 'en' : 'zh');
        },

        set: function (lang, done, isUserAction) {
            var code = langCode(lang) || DEFAULT_LANG;
            if (isUserAction) {
                var back = win.location.pathname + win.location.search;
                if (isRouted()) {
                    win.location.href = '/lang/switch?to=' + encodeURIComponent(code) + '&back=' + encodeURIComponent(back);
                    return;
                }
                try {
                    win.fetch('/lang/switch?to=' + encodeURIComponent(code) + '&back=%2F', { credentials: 'same-origin', redirect: 'manual' }).catch(function () {});
                } catch (e) {}
            }
            i18n.sync(code);
            i18n.load(code, done);
        },

        init: function () {
            i18n.set(i18n.current());
        }
    };

    doc.addEventListener('click', function (ev) {
        var el = closest(ev.target, '[data-mac-lang]');
        if (!el) { return; }
        ev.preventDefault();
        i18n.set(String(el.getAttribute('data-mac-lang')), null, true);
    });

    win.addEventListener('storage', function (ev) {
        if (ev.key !== UI_LANG_KEY || isRouted()) { return; }
        var code = langCode(ev.newValue);
        if (!code || code === i18n.code) { return; }
        i18n.sync(code);
        i18n.load(code);
    });

    var cover = {
        CLS: 'mac-cover-fallback',

        isCandidate: function (img) {
            if (!img || img.tagName !== 'IMG' || !CFG.coverFallback) { return false; }
            if (!img.hasAttribute('data-original') && !img.hasAttribute('data-cover')) { return false; }
            if (img.hasAttribute('onerror') || img.hasAttribute('data-no-cover-fallback')) { return false; }
            return !closest(img, '[class*="avatar"]');
        },

        apply: function (img) {
            if (!cover.isCandidate(img) || img.classList.contains(cover.CLS)) { return; }
            if (closest(img, '[hidden]')) { return; }
            cover.style();
            img.classList.add(cover.CLS);
            img.removeAttribute('srcset');
            img.src = CFG.coverFallback;
            var host = closest(img, '[data-cover-auto]');
            if (host) {
                host.removeAttribute('data-cover-natural');
                host.removeAttribute('data-cover-fit');
            }
        },

        style: function () {
            if (cover.styled || !doc.head) { return; }
            cover.styled = true;
            var st = doc.createElement('style');
            st.setAttribute('data-mac-cover-fallback', '');
            st.textContent = 'img.' + cover.CLS + '{object-fit:contain!important;padding:8%;box-sizing:border-box;' +
                'background:var(--c-surface-2,#f4f5f7);opacity:.85}';
            doc.head.appendChild(st);
        },

        scan: function (root) {
            each($all('img[data-cover], img[data-original]', root || doc), function (img) {
                if (img.classList.contains(cover.CLS)) { return; }
                if (img.getAttribute('data-original') === '') {
                    cover.apply(img);
                    return;
                }
                if (img.complete && !img.naturalWidth) {
                    var src = img.getAttribute('src');
                    if (src === null || src.indexOf('data:') !== 0) { cover.apply(img); }
                    return;
                }
                if (img.complete) { cover.orient(img); }
            });
        },

        orientOf: function (r) {
            return r < 0.87 ? 'v' : (r > 1.15 ? 'h' : 's');
        },

        isCarouselHost: function (host) {
            if (!host) { return false; }
            if (host.getAttribute('data-cover-auto') === 'full') { return true; }
            return !!closest(host, '[data-pb-vc-root]');
        },

        applyCarouselContain: function (host, img, src) {
            host.setAttribute('data-cover-fit', 'contain');
            var frame = img.parentNode;
            var bd = frame && frame.querySelector('[data-cover-backdrop]');
            if (bd && src) {
                bd.style.backgroundImage = 'url("' + src.replace(/"/g, '\\"') + '")';
            }
        },

        orient: function (img) {
            if (!img || img.tagName !== 'IMG') { return; }
            if (!img.hasAttribute('data-original') && !img.hasAttribute('data-cover')) { return; }
            var host = closest(img, '[data-cover-auto]');
            if (!host) { return; }
            if (img.classList.contains(cover.CLS)) {
                host.removeAttribute('data-cover-natural');
                host.removeAttribute('data-cover-fit');
                return;
            }
            var src = img.currentSrc || img.getAttribute('src') || '';
            var w = img.naturalWidth;
            var h = img.naturalHeight;
            if (!w || !h || !src || src.indexOf('data:') === 0) { return; }
            var r = w / h;
            var o = cover.orientOf(r);
            host.setAttribute('data-cover-natural', o);
            host.style.setProperty('--mac-cover-ar', String(Math.round(Math.min(Math.max(r, 9 / 16), 16 / 9) * 1e4) / 1e4));
            if (cover.isCarouselHost(host)) {
                cover.applyCarouselContain(host, img, src);
                return;
            }
            var autoMode = host.getAttribute('data-cover-auto');
            if (autoMode !== 'fit') { return; }
            var frame = img.parentNode;
            var fw = frame && frame.clientWidth;
            var fh = frame && frame.clientHeight;
            if (!fw || !fh) { return; }
            var fo = cover.orientOf(fw / fh);
            var fit = (o !== 's' && fo !== 's' && o !== fo) ? 'contain' : 'cover';
            host.setAttribute('data-cover-fit', fit);
            if (fit === 'contain') {
                var bd = frame.querySelector('[data-cover-backdrop]');
                if (bd && !bd.style.backgroundImage) {
                    bd.style.backgroundImage = 'url("' + src.replace(/"/g, '\\"') + '")';
                }
            }
        },

        bind: function () {
            doc.addEventListener('error', function (e) {
                cover.apply(e.target);
            }, true);

            doc.addEventListener('load', function (e) {
                var img = e.target;
                if (img && img.tagName === 'IMG' && img.classList.contains(cover.CLS) &&
                    img.getAttribute('src') !== CFG.coverFallback) {
                    img.classList.remove(cover.CLS);
                }
                cover.orient(img);
            }, true);
        }
    };

    cover.bind();

    var lazy = {
        io: null,

        show: function (el) {
            var src = el.getAttribute('data-original');
            if (!src) {

                if (el.tagName === 'IMG') { cover.apply(el); }
                return;
            }
            if (el.tagName === 'IMG') {
                el.src = src;
            } else {
                el.style.backgroundImage = 'url("' + src.replace(/"/g, '\\"') + '")';
            }
            el.classList.add('lazyloaded');
        },

        scan: function (root) {
            var els = $all('[data-original]:not(.lazyloaded)', root || doc);
            if (!win.IntersectionObserver) {
                each(els, lazy.show);
                return;
            }
            if (!lazy.io) {
                lazy.io = new win.IntersectionObserver(function (entries) {
                    each(entries, function (e) {
                        if (e.isIntersecting) {
                            lazy.io.unobserve(e.target);
                            lazy.show(e.target);
                        }
                    });
                }, { rootMargin: '220px 0px', threshold: 0 });
            }
            each(els, function (el) {
                if (el._macLazyObserved) { return; }
                el._macLazyObserved = true;
                lazy.io.observe(el);
            });
        }
    };

    var ULOG_TYPE_COLLECT = '2';
    var ULOG_TYPE_DIGG_UP = '6';
    var MID_TO_DIGG_API = {
        '1': 'vods', '2': 'arts', '3': 'topics', '8': 'actors', '9': 'roles', '11': 'websites', '12': 'mangas'
    };

    function siteApiPrefix() {
        var base = String(CFG.base || '/').replace(/\/+$/, '');
        return base || '';
    }

    function hasBearerToken() {
        try {
            if (win.MacUserAuth && typeof win.MacUserAuth.getToken === 'function' && win.MacUserAuth.getToken()) {
                return true;
            }
        } catch (e) {  }
        return false;
    }

    function v11Api(path, opts, cb) {
        opts = opts || {};
        var headers = Object.assign({
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest'
        }, opts.headers || {});
        try {
            if (win.MacUserAuth && typeof win.MacUserAuth.getToken === 'function') {
                var token = win.MacUserAuth.getToken();
                if (token && !headers.Authorization && !headers.authorization) {
                    headers.Authorization = 'Bearer ' + token;
                }
            }
        } catch (e) {  }
        if (typeof win.fetch !== 'function') {
            cb(new Error('fetch unavailable'));
            return;
        }
        win.fetch(siteApiPrefix() + path, {
            method: opts.method || 'GET',
            credentials: 'same-origin',
            headers: headers,
            body: opts.body != null ? opts.body : undefined
        }).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (body) {
                cb(null, { ok: res.ok, status: res.status, body: body });
            });
        }).catch(function (err) {
            cb(err);
        });
    }

    function v11ApiMessage(res, fallback) {
        if (res && res.body) {
            if (res.body.message) { return String(res.body.message); }
            if (res.body.error) { return String(res.body.error); }
        }
        return fallback;
    }

    function syncUlogLabel(el, isFav) {
        var onKey = el.getAttribute('data-lang-on') || 'string_isfav';
        var offKey = el.getAttribute('data-lang-off') || 'string_fav';
        var label = el.querySelector('[data-lang="' + onKey + '"], [data-lang="' + offKey + '"]');
        if (label) {
            label.setAttribute('data-lang', isFav ? onKey : offKey);
            i18n.apply(el);
            return;
        }
        el.textContent = isFav ? '已收藏' : '收藏';
    }

    function bumpUlogCount(el, delta) {
        var num = el.querySelector('.mac_ulog_count');
        if (!num) { return; }
        var cur = parseInt(num.textContent, 10);
        if (isNaN(cur)) { cur = 0; }
        num.textContent = String(Math.max(0, cur + delta));
    }

    function ulogTarget(el) {
        return {
            mid: el.getAttribute('data-mid') || '1',
            id: el.getAttribute('data-id') || '',
            type: el.getAttribute('data-type') || '2',
            sid: el.getAttribute('data-sid') || '0',
            nid: el.getAttribute('data-nid') || '0'
        };
    }

    function resolveUlogId(el, cb) {
        var known = el.getAttribute('data-uid') || '';
        if (known) { cb(known); return; }
        var q = ulogTarget(el);
        legacyUserGet('get_ulog', { mid: q.mid, type: q.type, page: 1, limit: 50 },
            function (err, res) {
                if (err || !res || res.code !== 1) { cb(''); return; }
                var info = res.info || res;
                var list = info.list || info.rows || [];
                var rid = String(q.id || '');
                for (var i = 0; i < list.length; i++) {
                    var row = list[i] || {};
                    if (String(row.ulog_rid || '') === rid) {
                        cb(String(row.ulog_id || ''));
                        return;
                    }
                }
                cb('');
            });
    }

    function bindUlog() {
        doc.addEventListener('click', function (ev) {
            var el = closest(ev.target, '.mac_ulog');
            if (!el || el._macBusy) { return; }
            ev.preventDefault();

            var ulogType = String(el.getAttribute('data-type') || ULOG_TYPE_COLLECT);
            var isFav = el.classList.contains('is_fav') || !!(el.getAttribute('data-uid') || '');

            if (ulogType === ULOG_TYPE_DIGG_UP) {
                el._macBusy = true;
                toggleContentDigg(el, isFav);
                return;
            }

            if (ulogType !== ULOG_TYPE_COLLECT) {
                if (!requireLogin(null, { source: 'ulog', el: el })) { return; }
                el._macBusy = true;
                if (isFav) { removeFavLegacy(el); } else { addFavLegacy(el); }
                return;
            }

            if (!hasBearerToken() && !isLoggedIn()) {
                promptLogin({ source: 'ulog', el: el });
                return;
            }

            el._macBusy = true;
            if (hasBearerToken()) {
                if (isFav) {
                    removeCollectV11(el);
                } else {
                    addCollectV11(el);
                }
            } else if (isFav) {
                removeFavLegacy(el);
            } else {
                addFavLegacy(el);
            }
        });
    }

    function addCollectV11(el) {
        var q = ulogTarget(el);
        var mid = parseInt(q.mid, 10) || 0;
        var rid = parseInt(q.id, 10) || 0;
        if (mid < 1 || rid < 1) {
            el._macBusy = false;
            return;
        }
        v11Api('/api/user/records', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ mid: mid, type: 2, rid: rid })
        }, function (err, res) {
            el._macBusy = false;
            if (err || !res) { reportError(err, res); return; }
            if (res.status === 401) {
                promptLogin({ source: 'ulog', el: el });
                return;
            }
            if (!res.ok) {
                notify(v11ApiMessage(res, tr('op_fail')));
                return;
            }
            var recordId = res.body && res.body.data ? parseInt(res.body.data.id, 10) || 0 : 0;
            el.classList.add('is_fav');
            syncUlogLabel(el, true);
            if (recordId > 0) {
                el.setAttribute('data-uid', String(recordId));
            }
            bumpUlogCount(el, 1);
            MacTheme.emit('ulog:changed', { el: el, added: true, res: res });
        });
    }

    function removeCollectV11(el) {
        var q = ulogTarget(el);
        var mid = parseInt(q.mid, 10) || 0;
        var rid = parseInt(q.id, 10) || 0;
        var uid = parseInt(el.getAttribute('data-uid'), 10) || 0;

        function doDelete(id) {
            if (!id) {
                el.setAttribute('data-uid', '');
                el.classList.remove('is_fav');
                syncUlogLabel(el, false);
                el._macBusy = false;
                return;
            }
            v11Api('/api/user/records/' + encodeURIComponent(String(id)), { method: 'DELETE' }, function (err, res) {
                el._macBusy = false;
                if (err || !res) { reportError(err, res); return; }
                if (res.status === 401) {
                    promptLogin({ source: 'ulog', el: el });
                    return;
                }
                if (!res.ok && res.status !== 204 && res.status !== 404) {
                    notify(v11ApiMessage(res, tr('op_fail')));
                    return;
                }
                el.setAttribute('data-uid', '');
                el.classList.remove('is_fav');
                syncUlogLabel(el, false);
                bumpUlogCount(el, -1);
                MacTheme.emit('ulog:changed', { el: el, added: false, res: res });
            });
        }

        if (uid > 0) {
            doDelete(uid);
            return;
        }
        v11Api('/api/user/records?type=2&mid=' + encodeURIComponent(String(mid)) +
            '&per_page=50&page=1', { method: 'GET' }, function (err, res) {
            if (err || !res || !res.ok || !res.body || !res.body.data) {
                el._macBusy = false;
                doDelete(0);
                return;
            }
            var items = res.body.data.items || [];
            var found = 0;
            for (var i = 0; i < items.length; i++) {
                var it = items[i] || {};
                if (parseInt(it.mid, 10) === mid && parseInt(it.rid, 10) === rid && parseInt(it.type, 10) === 2) {
                    found = parseInt(it.id, 10) || 0;
                    break;
                }
            }
            doDelete(found);
        });
    }

    function refreshContentLikeCount(el) {
        var q = ulogTarget(el);
        var mid = String(q.mid || '1');
        var apiKind = MID_TO_DIGG_API[mid];
        var rid = q.id;
        if (!apiKind || !rid) { return; }
        v11Api('/api/' + apiKind + '/' + encodeURIComponent(rid), { method: 'GET' }, function (err, res) {
            if (err || !res || !res.ok || !res.body || !res.body.data) { return; }
            var data = res.body.data;
            var up = data.up;
            if (up == null && data.vod_up != null) { up = data.vod_up; }
            if (up == null && data.art_up != null) { up = data.art_up; }
            if (up == null && data.manga_up != null) { up = data.manga_up; }
            up = parseInt(up, 10);
            if (isNaN(up)) { return; }
            var num = el.querySelector('.mac_ulog_count');
            if (num) { num.textContent = String(Math.max(0, up)); }
        });
    }

    function toggleContentDigg(el, isFav) {
        var q = ulogTarget(el);
        var mid = String(q.mid || '1');
        var apiKind = MID_TO_DIGG_API[mid];
        var rid = q.id;
        if (!apiKind || !rid) {
            el._macBusy = false;
            return;
        }
        var direction = isFav ? 'down' : 'up';
        v11Api('/api/' + apiKind + '/' + encodeURIComponent(rid) + '/digg', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ direction: direction })
        }, function (err, res) {
            el._macBusy = false;
            if (err || !res) { reportError(err, res); return; }
            if (!res.ok && res.status !== 204) {
                notify(v11ApiMessage(res, tr('op_fail')));
                return;
            }
            if (isFav) {
                el.classList.remove('is_fav');
                el.setAttribute('data-uid', '');
                syncUlogLabel(el, false);
            } else {
                el.classList.add('is_fav');
                el.setAttribute('data-uid', String(rid));
                syncUlogLabel(el, true);
            }
            refreshContentLikeCount(el);
            MacTheme.emit('ulog:changed', { el: el, added: !isFav, res: res });
        });
    }

    function syncCollectLegacy() {
        if (hasBearerToken() || !isLoggedIn()) { return; }
        var nodes = $all('.mac_ulog[data-type="' + ULOG_TYPE_COLLECT + '"]');
        if (!nodes || !nodes.length) { return; }
        var byMid = {};
        each(nodes, function (el) {
            var mid = parseInt(el.getAttribute('data-mid'), 10) || 0;
            var rid = parseInt(el.getAttribute('data-id'), 10) || 0;
            if (mid < 1 || rid < 1) { return; }
            if (!byMid[mid]) { byMid[mid] = []; }
            byMid[mid].push(el);
        });
        for (var midKey in byMid) {
            if (!Object.prototype.hasOwnProperty.call(byMid, midKey)) { continue; }
            (function (mid, list) {
                legacyUserGet('get_ulog', { type: 2, mid: mid, page: 1, limit: 100 },
                    function (err, res) {
                        if (err || !res || res.code !== 1) { return; }
                        var info = res.info || res;
                        var items = info.list || info.rows || [];
                        var map = {};
                        for (var j = 0; j < items.length; j++) {
                            var it = items[j] || {};
                            map[String(it.ulog_rid)] = parseInt(it.ulog_id, 10) || 0;
                        }
                        for (var k = 0; k < list.length; k++) {
                            var node = list[k];
                            var ridKey = String(parseInt(node.getAttribute('data-id'), 10) || 0);
                            if (map[ridKey]) {
                                node.classList.add('is_fav');
                                node.setAttribute('data-uid', String(map[ridKey]));
                                syncUlogLabel(node, true);
                            }
                        }
                    });
            })(parseInt(midKey, 10), byMid[midKey]);
        }
    }

    function syncCollectV11() {
        if (!hasBearerToken()) { return; }
        var nodes = $all('.mac_ulog[data-type="' + ULOG_TYPE_COLLECT + '"]');
        if (!nodes || !nodes.length) { return; }
        var byMid = {};
        each(nodes, function (el) {
            var mid = parseInt(el.getAttribute('data-mid'), 10) || 0;
            var rid = parseInt(el.getAttribute('data-id'), 10) || 0;
            if (mid < 1 || rid < 1) { return; }
            if (!byMid[mid]) { byMid[mid] = []; }
            byMid[mid].push(el);
        });
        for (var midKey in byMid) {
            if (!Object.prototype.hasOwnProperty.call(byMid, midKey)) { continue; }
            (function (mid, list) {
                v11Api('/api/user/records?type=2&mid=' + encodeURIComponent(String(mid)) +
                    '&per_page=100&page=1', { method: 'GET' }, function (err, res) {
                    if (err || !res || !res.ok || !res.body || !res.body.data) { return; }
                    var items = res.body.data.items || [];
                    var map = {};
                    for (var j = 0; j < items.length; j++) {
                        var it = items[j] || {};
                        if (parseInt(it.type, 10) === 2) {
                            map[String(it.rid)] = parseInt(it.id, 10) || 0;
                        }
                    }
                    for (var k = 0; k < list.length; k++) {
                        var node = list[k];
                        var ridKey = String(parseInt(node.getAttribute('data-id'), 10) || 0);
                        if (map[ridKey]) {
                            node.classList.add('is_fav');
                            node.setAttribute('data-uid', String(map[ridKey]));
                            syncUlogLabel(node, true);
                        }
                    }
                });
            })(parseInt(midKey, 10), byMid[midKey]);
        }
    }

    function addFavLegacy(el) {
        var q = ulogTarget(el);
        legacyUserPost('add_ulog', {
            mid: q.mid,
            rid: q.id,
            type: q.type,
            sid: q.sid || '0',
            nid: q.nid || '0'
        }, function (err, res) {
            if (err || !res) { el._macBusy = false; reportError(err, res); return; }
            if (res.code !== 1) { el._macBusy = false; notify(res.msg); return; }
            el.classList.add('is_fav');
            syncUlogLabel(el, true);
            bumpUlogCount(el, 1);
            var info = res.info || res;
            if (info.ulog_id) {
                el.setAttribute('data-uid', String(info.ulog_id));
            }
            el._macBusy = false;
            MacTheme.emit('ulog:changed', { el: el, added: true, res: res });
        });
    }

    function removeFavLegacy(el) {
        resolveUlogId(el, function (id) {
            if (!id) {
                el.setAttribute('data-uid', '');
                el.classList.remove('is_fav');
                syncUlogLabel(el, false);
                el._macBusy = false;
                return;
            }
            legacyUserPost('del_ulog', { ids: id, type: el.getAttribute('data-type') || '2' },
                function (err, res) {
                    el._macBusy = false;
                    if (err || !res) { reportError(err, res); return; }
                    if (res.code !== 1) { notify(res.msg); return; }
                    el.setAttribute('data-uid', '');
                    el.classList.remove('is_fav');
                    syncUlogLabel(el, false);
                    bumpUlogCount(el, -1);
                    MacTheme.emit('ulog:changed', { el: el, added: false, res: res });
                });
        });
    }

    function bindDigg() {
        doc.addEventListener('click', function (ev) {
            var el = closest(ev.target, '.digg_link');
            if (!el || el._macBusy) { return; }
            ev.preventDefault();
            var mid = String(el.getAttribute('data-mid') || '1');
            var id = el.getAttribute('data-id') || '';
            var direction = el.getAttribute('data-type') === 'down' ? 'down' : 'up';
            if (!id) { return; }

            if (mid === '4') {
                el._macBusy = true;
                v11Api('/api/comments/' + encodeURIComponent(id) + '/vote', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ direction: direction })
                }, function (err, res) {
                    el._macBusy = false;
                    if (err || !res) { reportError(err, res); return; }
                    if (!res.ok && res.status !== 204) {
                        notify(v11ApiMessage(res, tr('op_fail')));
                        return;
                    }
                    var num = el.querySelector('.digg_num');
                    if (num) {
                        var cur = parseInt(num.textContent, 10);
                        if (isNaN(cur)) { cur = 0; }
                        num.textContent = String(cur + 1);
                    }
                    MacTheme.emit('digg:changed', { el: el, res: res });
                });
                return;
            }

            var apiKind = MID_TO_DIGG_API[mid];
            if (!apiKind) { return; }

            el._macBusy = true;
            var num = el.querySelector('.digg_num');
            var before = num ? parseInt(num.textContent, 10) : null;
            if (num && isNaN(before)) { before = 0; }

            v11Api('/api/' + apiKind + '/' + encodeURIComponent(id) + '/digg', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ direction: direction })
            }, function (err, res) {
                el._macBusy = false;
                if (err || !res) { reportError(err, res); return; }
                if (!res.ok && res.status !== 204) {
                    notify(v11ApiMessage(res, tr('op_fail')));
                    return;
                }
                if (num && before !== null) {
                    num.textContent = String(before + 1);
                }
                MacTheme.emit('digg:changed', { el: el, res: res });
            });
        });
    }

    function bindAuthGate() {
        doc.addEventListener('click', function (ev) {
            var el = closest(ev.target, '[data-mac-auth]');
            if (!el || isLoggedIn()) { return; }
            ev.preventDefault();
            ev.stopPropagation();
            var modal = el.getAttribute('data-mac-auth-modal') || 'login';
            MacTheme.emit('login:required', { source: 'auth-gate', el: el, modal: modal });
            notify(tr('login_req'));
        }, true);
    }

    var SUBMIT_GUARD_OWNED = [
        '[data-mac-comment-form]', '[data-mac-gbook-form]', '[data-mac-pwd-form]',
        '[data-auth-unified-form]', '[data-mac-login-form]', '[data-mac-reg-form]',
        '[data-mac-findpass-form]', '[data-mac-findpass-send-form]', '[data-mac-findpass-reset-form]'
    ].join(',');
    var SUBMIT_GUARD_DEDUPE_MS = 1000;

    function submitGuardOwned(form) {
        try {
            return !!(form.matches && form.matches(SUBMIT_GUARD_OWNED));
        } catch (e) {
            return false;
        }
    }

    function formSubmitBtn(form) {
        return form.querySelector(
            '[type="submit"], [data-auth-unified-submit], button:not([type]), .gbook_submit, [data-k-gbook-submit], [data-k-profile-save], #btn_submit'
        );
    }

    function endFormSubmit(form) {
        if (!form) { return; }
        form.removeAttribute('data-mac-submitting');
        var btn = formSubmitBtn(form);
        if (btn) {
            btn.disabled = false;
            btn.removeAttribute('data-loading');

            var html = btn.getAttribute('data-mac-label-html');
            if (html != null) {
                if ('innerHTML' in btn) { btn.innerHTML = html; } else { btn.textContent = html; }
            }
        }
    }

    function bindSubmitGuard() {
        doc.addEventListener('submit', function (ev) {
            var form = ev.target;
            if (!form || !form.tagName || String(form.tagName).toUpperCase() !== 'FORM') {
                return;
            }
            if (form.getAttribute('data-mac-no-submit-guard') != null) {
                return;
            }
            var owned = submitGuardOwned(form);
            if (!owned) {
                var now = (new Date()).getTime();
                var last = parseInt(form.getAttribute('data-mac-submit-at') || '0', 10) || 0;
                form.setAttribute('data-mac-submit-at', String(now));
                if (last > 0 && now - last < SUBMIT_GUARD_DEDUPE_MS) {
                    ev.preventDefault();
                    ev.stopImmediatePropagation();
                }
                return;
            }
            if (form.getAttribute('data-mac-submitting') === '1') {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                return;
            }
            form.setAttribute('data-mac-submitting', '1');
            var btn = formSubmitBtn(form);
            if (btn) {
                if (btn.getAttribute('data-mac-label-html') == null) {
                    var html = 'innerHTML' in btn ? btn.innerHTML : (btn.textContent || '');
                    btn.setAttribute('data-mac-label-html', html == null ? '' : String(html));
                }
                btn.disabled = true;
                btn.setAttribute('data-loading', '1');
            }
            win.setTimeout(function () {
                if (form.getAttribute('data-mac-submitting') === '1') {
                    endFormSubmit(form);
                }
            }, 10000);
        }, true);
    }

    function refreshCommentCaptcha(form) {
        if (win.MacCommentBlock && typeof win.MacCommentBlock.refreshCaptcha === 'function') {
            win.MacCommentBlock.refreshCaptcha(form);
            return;
        }
        captcha.refresh(form);
    }

    function bindComment() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-mac-comment-form]');
            if (!form) { return; }
            ev.preventDefault();

            if (!requireLogin(null, { source: 'comment', form: form })) {
                endFormSubmit(form);
                return;
            }

            var data = {};
            each(form.querySelectorAll('input[name], textarea[name], select[name]'), function (f) {
                data[f.name] = f.value;
            });

            post('comment/saveData', data, function (err, res) {
                endFormSubmit(form);
                if (err || !res) {
                    refreshCommentCaptcha(form);
                    reportError(err, res);
                    return;
                }
                notify(res.msg);
                if (res.code === 1) {
                    var box = form.querySelector('[name="comment_content"], textarea');
                    if (box) { box.value = ''; }
                    form.classList.remove('is-active');
                    MacTheme.emit('comment:saved', { form: form, res: res });
                } else {
                    refreshCommentCaptcha(form);
                }
            });
        });
    }

    function bindGbook() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-mac-gbook-form]');
            if (!form) { return; }
            ev.preventDefault();

            if (form.getAttribute('data-gbook-login') === '1' && !requireLogin(null, { source: 'gbook', form: form })) {
                endFormSubmit(form);
                return;
            }

            var content = form.querySelector('[name="gbook_content"]');
            if (!content || !String(content.value || '').trim()) {
                notify(tr('validate_require_content') || '请输入留言内容');
                if (content) { content.focus(); }
                endFormSubmit(form);
                return;
            }

            var data = {};
            each(form.querySelectorAll('input[name], textarea[name], select[name]'), function (f) {
                data[f.name] = f.value;
            });

            post('gbook/saveData', data, function (err, res) {
                endFormSubmit(form);
                if (err || !res) { reportError(err, res); return; }
                notify(res.msg);
                captcha.refresh(form);
                if (res.code === 1) {
                    each(form.querySelectorAll('[name="gbook_content"], [name="verify"]'), function (f) {
                        f.value = '';
                    });
                    if (Number(res.audit) !== 1) {
                        win.setTimeout(function () { win.location.reload(); }, 2600);
                    }
                }
            });
        });
    }

    function bindPwd() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-mac-pwd-form]');
            if (!form) { return; }
            ev.preventDefault();

            var input = form.querySelector('[name="pwd"]');
            var pwd = input ? String(input.value || '').trim() : '';
            if (!pwd) {
                notify(tr('password_here') || '请输入访问密码');
                if (input) { input.focus(); }
                endFormSubmit(form);
                return;
            }

            post('ajax/pwd', {
                mid: form.getAttribute('data-mid') || '1',
                id: form.getAttribute('data-id') || '',
                type: form.getAttribute('data-type') || '1',
                pwd: pwd
            }, function (err, res) {
                if (err || !res) {
                    endFormSubmit(form);
                    reportError(err, res);
                    return;
                }

                if (res.code === 1 || res.code === 1002) {
                    win.location.reload();
                    return;
                }
                endFormSubmit(form);
                notify(res.msg);
            });
        });
    }

    function bindUnifiedAuth() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-auth-unified-form]');
            if (!form) { return; }
            ev.preventDefault();

            var data = {};
            each(form.querySelectorAll('input[name], select[name]'), function (f) {
                data[f.name] = f.value;
            });
            captcha.normalizePayload(data);

            var errBox = form.querySelector('[data-auth-unified-error]');
            var btn = form.querySelector('[data-auth-unified-submit]');
            if (errBox) {
                errBox.hidden = true;
                errBox.textContent = '';
            }
            if (btn) {
                btn.textContent = '加载中...';
            }

            var xhr = new XMLHttpRequest();
            xhr.open('POST', apiUrl('user/login_or_register'), true);
            xhr.withCredentials = true;
            xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
            xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
            var token = cookie('csrf_token');
            if (token) { xhr.setRequestHeader('X-CSRF-Token', token); }

            var body = [];
            for (var k in data) {
                if (Object.prototype.hasOwnProperty.call(data, k)) {
                    body.push(encodeURIComponent(k) + '=' + encodeURIComponent(data[k] == null ? '' : data[k]));
                }
            }
            if (token) { body.push('__token__=' + encodeURIComponent(token)); }

            xhr.onreadystatechange = function () {
                if (xhr.readyState !== 4) { return; }
                var res = null;
                try { res = JSON.parse(xhr.responseText); } catch (e) { res = null; }
                if (!res) {
                    endFormSubmit(form);
                    notify('网络异常，请稍后重试');
                    return;
                }
                if (res.code === 1) {
                    if (win.MacUserAuth && typeof win.MacUserAuth.getToken === 'function' && win.MacUserAuth.getToken()) {

                        if (typeof win.MacUserAuth.setToken === 'function') {
                            win.MacUserAuth.setToken(win.MacUserAuth.getToken());
                        }
                    }
                    MacTheme.emit('login:ok', { form: form, res: res, unified: true });
                    gotoAfterLogin();
                    return;
                }
                endFormSubmit(form);
                if (errBox) {
                    errBox.textContent = res.msg || '登录失败';
                    errBox.hidden = false;
                } else {
                    notify(res.msg);
                }
            };
            xhr.send(body.join('&'));
        });
    }

    function bindLogin() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-mac-login-form]');
            if (!form) { return; }
            ev.preventDefault();

            var data = {};
            each(form.querySelectorAll('input[name], select[name]'), function (f) {
                data[f.name] = f.value;
            });

            post('user/login', data, function (err, res) {
                if (err || !res) {
                    endFormSubmit(form);
                    reportError(err, res);
                    return;
                }
                if (res.code === 1) {
                    MacTheme.emit('login:ok', { form: form, res: res });
                    gotoAfterLogin();
                } else {
                    endFormSubmit(form);
                    notify(res.msg);
                }
            });
        });
    }

    function bindReg() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-mac-reg-form]');
            if (!form) { return; }
            ev.preventDefault();

            var data = {};
            each(form.querySelectorAll('input[name], select[name]'), function (f) {
                data[f.name] = f.value;
            });

            post('user/reg', data, function (err, res) {
                if (err || !res) {
                    endFormSubmit(form);
                    reportError(err, res);
                    return;
                }
                if (res.code === 1) {
                    MacTheme.emit('reg:ok', { form: form, res: res });
                    gotoAfterLogin();
                } else {
                    endFormSubmit(form);
                    notify(res.msg);
                }
            });
        });
    }

    function refreshFindpassCaptcha(root) {
        captcha.refresh(root);
    }

    function refreshFindpassMsgCaptcha(root) {
        captcha.refresh(root);
    }

    function showFindpassMsgStep2(wrap, toValue) {
        var sendForm = wrap.querySelector('[data-mac-findpass-send-form]');
        var resetForm = wrap.querySelector('[data-mac-findpass-reset-form]');
        var toHidden = wrap.querySelector('[data-findpass-to-hidden]');
        if (toHidden) toHidden.value = toValue || '';
        if (sendForm) {
            sendForm.hidden = true;
            sendForm.setAttribute('hidden', 'hidden');
        }
        if (resetForm) {
            resetForm.hidden = false;
            resetForm.removeAttribute('hidden');
        }
        each(wrap.querySelectorAll('[data-findpass-step-dot]'), function (dot) {
            var on = dot.getAttribute('data-findpass-step-dot') === '2';
            if (on) dot.classList.add('is-on');
            else dot.classList.remove('is-on');
        });
        var codeInput = resetForm && resetForm.querySelector('input[name="code"]');
        if (codeInput) codeInput.focus();
    }

    function bindFindpass() {
        doc.addEventListener('submit', function (ev) {
            var form = closest(ev.target, '[data-mac-findpass-form]');
            if (!form) { return; }
            ev.preventDefault();

            var data = {};
            each(form.querySelectorAll('input[name], select[name]'), function (f) {
                data[f.name] = f.value;
            });

            post('user/findpass', data, function (err, res) {
                endFormSubmit(form);
                refreshFindpassCaptcha(form);
                if (err || !res) { reportError(err, res); return; }
                if (res.code === 1) {
                    notify(res.msg || '密码已重置，请登录');
                    MacTheme.emit('findpass:ok', { form: form, res: res });
                    if (doc.querySelector('[data-auth-page]')) {
                        return;
                    }
                    if (doc.body.classList.contains('page-auth')) {
                        win.location.href = String(CFG.base).replace(/\/+$/, '') + '/index.php/user/login.html';
                    }
                } else {
                    notify(res.msg);
                }
            });
        });
    }

    function bindFindpassMsg() {
        doc.addEventListener('submit', function (ev) {
            var sendForm = closest(ev.target, '[data-mac-findpass-send-form]');
            if (sendForm) {
                ev.preventDefault();
                var wrap = closest(sendForm, '[data-mac-findpass-msg]');
                var data = {};
                each(sendForm.querySelectorAll('input[name], select[name]'), function (f) {
                    data[f.name] = f.value;
                });

                post('user/findpass_msg', data, function (err, res) {
                    endFormSubmit(sendForm);
                    refreshFindpassMsgCaptcha(wrap || sendForm);
                    if (err || !res) { reportError(err, res); return; }
                    if (res.code === 1) {
                        notify(res.msg || '验证码已发送');
                        showFindpassMsgStep2(wrap || sendForm, data.to);
                    } else {
                        notify(res.msg);
                    }
                });
                return;
            }

            var resetForm = closest(ev.target, '[data-mac-findpass-reset-form]');
            if (!resetForm) { return; }
            ev.preventDefault();

            var wrap2 = closest(resetForm, '[data-mac-findpass-msg]');
            var toInput = wrap2 && wrap2.querySelector('[data-findpass-to-input]');
            var toHidden = resetForm.querySelector('[data-findpass-to-hidden]');
            if (toHidden && toInput && !toHidden.value) {
                toHidden.value = toInput.value;
            }

            var payload = {};
            each(resetForm.querySelectorAll('input[name], select[name]'), function (f) {
                payload[f.name] = f.value;
            });

            post('user/findpass_reset', payload, function (err, res) {
                if (err || !res) {
                    endFormSubmit(resetForm);
                    reportError(err, res);
                    return;
                }
                if (res.code === 1) {
                    notify(res.msg || '密码已重置，请登录');
                    MacTheme.emit('findpass:ok', { form: resetForm, res: res });
                    if (doc.body.classList.contains('page-auth')) {
                        win.location.href = String(CFG.base).replace(/\/+$/, '') + '/index.php/user/login.html';
                    }
                } else {
                    endFormSubmit(resetForm);
                    notify(res.msg);
                }
            });
        });
    }

    function initRecoveryTabs() {
        function setRecoveryTab(root, tab) {
            if (!root) return;
            tab = tab === 'phone' ? 'phone' : (tab === 'email' ? 'email' : 'security');
            root.setAttribute('data-active-tab', tab);
            each(root.querySelectorAll('[data-auth-recovery-tab]'), function (btn) {
                var on = btn.getAttribute('data-auth-recovery-tab') === tab;
                if (on) btn.classList.add('is-on');
                else btn.classList.remove('is-on');
                btn.setAttribute('aria-selected', on ? 'true' : 'false');
            });
            each(root.querySelectorAll('[data-auth-recovery-panel]'), function (panel) {
                var on = panel.getAttribute('data-auth-recovery-panel') === tab;
                panel.hidden = !on;
                if (on) panel.classList.add('is-on');
                else panel.classList.remove('is-on');
                if (on) { captcha.load(panel); }
            });
        }

        each(doc.querySelectorAll('[data-auth-recovery]'), function (root) {
            if (root.getAttribute('data-recovery-bound') === '1') return;
            root.setAttribute('data-recovery-bound', '1');
            each(root.querySelectorAll('[data-auth-recovery-tab]'), function (btn) {
                btn.addEventListener('click', function () {
                    setRecoveryTab(root, btn.getAttribute('data-auth-recovery-tab'));
                });
            });
        });

        MacTheme.setRecoveryTab = setRecoveryTab;
    }

    var confirmState = null;

    function closeConfirm(ok) {
        var root = doc.getElementById('mac-confirm');
        if (!root || !confirmState) { return; }
        var st = confirmState;
        confirmState = null;
        root.classList.remove('is-open');
        doc.body.classList.remove('has-mac-confirm');
        var reduce = win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches;
        function done() {
            root.hidden = true;
            root.setAttribute('aria-hidden', 'true');
            if (st.cb) { st.cb(!!ok); }
        }
        if (reduce) {
            done();
            return;
        }
        win.setTimeout(done, 220);
    }

    function openConfirm(options, callback) {
        if (typeof options === 'string') {
            options = { message: options };
        }
        options = options || {};
        var cb = typeof callback === 'function' ? callback : null;
        var root = doc.getElementById('mac-confirm');
        if (!root) {
            if (win.MemberDialog && typeof win.MemberDialog.confirm === 'function') {
                win.MemberDialog.confirm(options, cb);
                return;
            }
            toast(tr('net_err'));
            if (cb) { cb(false); }
            return;
        }
        if (confirmState && confirmState.cb) {
            confirmState.cb(false);
        }
        var titleEl = root.querySelector('[data-mac-confirm-title]');
        var msgEl = root.querySelector('[data-mac-confirm-message]');
        var okBtn = root.querySelector('[data-mac-confirm-ok]');
        var cancelBtn = root.querySelector('[data-mac-confirm-cancel]');
        var iconWrap = root.querySelector('[data-mac-confirm-icon]');
        var title = options.title || '';
        var message = options.message || '';
        var confirmText = options.confirmText || options.okText || i18n.map.string_confirm_ok || '确定';
        var cancelText = options.cancelText || options.cancel || i18n.map.string_cancel || '取消';
        var tone = options.tone || options.variant || 'default';
        if (titleEl) {
            titleEl.textContent = title;
            titleEl.hidden = !title;
        }
        if (msgEl) { msgEl.textContent = message; }
        if (okBtn) { okBtn.textContent = confirmText; }
        if (cancelBtn) { cancelBtn.textContent = cancelText; }
        root.classList.remove('mac-confirm--danger', 'mac-confirm--default');
        root.classList.add(tone === 'danger' ? 'mac-confirm--danger' : 'mac-confirm--default');
        if (iconWrap) {
            iconWrap.hidden = tone !== 'danger';
            iconWrap.setAttribute('aria-hidden', tone === 'danger' ? 'false' : 'true');
        }
        confirmState = { cb: cb };
        root.hidden = false;
        root.setAttribute('aria-hidden', 'false');
        doc.body.classList.add('has-mac-confirm');
        win.requestAnimationFrame(function () {
            win.requestAnimationFrame(function () {
                root.classList.add('is-open');
                var focusEl = tone === 'danger' ? cancelBtn : okBtn;
                if (focusEl && focusEl.focus) { focusEl.focus(); }
            });
        });
    }

    function bindConfirm() {
        var root = doc.getElementById('mac-confirm');
        if (!root || root.getAttribute('data-mac-confirm-bound') === '1') { return; }
        root.setAttribute('data-mac-confirm-bound', '1');
        root.addEventListener('click', function (ev) {
            if (ev.target.closest('[data-mac-confirm-cancel]')) {
                ev.preventDefault();
                closeConfirm(false);
                return;
            }
            if (ev.target.closest('[data-mac-confirm-ok]')) {
                ev.preventDefault();
                closeConfirm(true);
            }
        });
        doc.addEventListener('keydown', function (ev) {
            if (!confirmState || root.hidden) { return; }
            if (ev.key === 'Escape') {
                ev.preventDefault();
                closeConfirm(false);
            }
        });
    }

    var listeners = {};

    var MacTheme = {
        version: '1.0.0',
        config: CFG,
        post: post,
        captcha: captcha,
        i18n: i18n,
        lazy: lazy,
        cover: cover,
        notify: notify,
        confirm: openConfirm,
        isLoggedIn: isLoggedIn,
        requireLogin: requireLogin,
        openLogin: function () {
            MacTheme.emit('login:required', { source: 'api', modal: 'login' });
            notify(tr('login_req'));
        },

        refresh: function (root) {
            lazy.scan(root);
            cover.scan(root);
            i18n.apply(root);
            captcha.load(root);
        },

        on: function (name, fn) {
            (listeners[name] = listeners[name] || []).push(fn);
        },

        emit: function (name, detail) {
            each(listeners[name] || [], function (fn) {
                try { fn(detail); } catch (e) {}
            });
        },

        init: function () {
            bindSubmitGuard();
            bindAuthGate();
            bindUlog();
            bindDigg();
            bindComment();
            bindGbook();
            bindPwd();
            bindUnifiedAuth();
            bindLogin();
            bindReg();
            bindFindpass();
            bindFindpassMsg();
            initRecoveryTabs();
            bindConfirm();
            captcha.bind();
            lazy.scan(doc);
            cover.scan(doc);
            captcha.load(doc);
            i18n.init();
            syncCollectV11();
            syncCollectLegacy();
        }
    };

    win.MacTheme = MacTheme;

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', MacTheme.init);
    } else {
        MacTheme.init();
    }
})(window, document);

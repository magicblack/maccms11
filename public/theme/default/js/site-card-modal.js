// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
    var $ = window.jQuery;
    if (!$) return;

    var COOKIE_SEEN = 'mac_site_card_seen';
    var autoOnceScheduled = false;
    var pwaInstallDeferred = null;

    if (typeof window !== 'undefined' && window.addEventListener) {
        window.addEventListener('beforeinstallprompt', function (e) {
            e.preventDefault();
            pwaInstallDeferred = e;
            try {
                if (window.jQuery) {
                    var $hint = window.jQuery('#mac_site_card_layer .mac-site-card-pwa-hint');
                    if ($hint.length && !$hint.prop('hidden')) {
                        syncPwaInstallHint(window.jQuery('#mac_site_card_layer'));
                    }
                }
            } catch (ePwa) {}
        });
        window.addEventListener('appinstalled', function () {
            pwaInstallDeferred = null;
            try {
                if (window.jQuery) {
                    syncPwaInstallHint(window.jQuery('#mac_site_card_layer'));
                }
            } catch (eAi) {}
            try {
                schedulePushInstallPrompt();
            } catch (ePush) {}
        });
    }

    function schedulePushInstallPrompt() {
        setTimeout(function () {
            showPushInstallPrompt();
        }, 600);
    }

    function showPushInstallPrompt() {
        var MacPush = window.MacPushSubscribe;
        if (!MacPush || !MacPush.isSupported) return;
        if (!MacPush.isSupported()) return;
        if (typeof MacPush.isPromptDismissed === 'function' && MacPush.isPromptDismissed()) return;
        if (typeof MAC !== 'undefined' && MAC.User && Number(MAC.User.IsLogin) !== 1) return;

        MacPush.isSubscribed().then(function (yes) {
            if (yes) return;
            if (document.getElementById('macPushInstallPrompt')) return;
            var bar = document.createElement('div');
            bar.id = 'macPushInstallPrompt';
            bar.setAttribute('role', 'dialog');
            bar.style.cssText =
                'position:fixed;left:12px;right:12px;bottom:16px;z-index:10060;background:#111;color:#fff;border-radius:12px;padding:14px 16px;display:flex;gap:10px;align-items:center;justify-content:space-between;box-shadow:0 10px 30px rgba(0,0,0,.35);font-size:14px;';
            var text = document.createElement('span');
            text.textContent = i18nKey('notify_push_prompt', '开启新剧提醒？');
            var actions = document.createElement('div');
            actions.style.cssText = 'display:flex;gap:8px;flex-shrink:0;';
            var later = document.createElement('button');
            later.type = 'button';
            later.textContent = i18nKey('notify_push_prompt_later', '以后再说');
            later.style.cssText =
                'appearance:none;border:0;background:transparent;color:#bbb;padding:8px 10px;cursor:pointer;';
            var enable = document.createElement('button');
            enable.type = 'button';
            enable.textContent = i18nKey('notify_push_on', '开启推送通知');
            enable.style.cssText =
                'appearance:none;border:0;background:#40cc92;color:#fff;border-radius:20px;padding:8px 14px;cursor:pointer;';
            later.onclick = function () {
                if (MacPush.dismissPrompt) MacPush.dismissPrompt();
                if (bar.parentNode) bar.parentNode.removeChild(bar);
            };
            enable.onclick = function () {
                enable.disabled = true;
                MacPush.subscribe()
                    .catch(function (err) {
                        if (typeof console !== 'undefined' && console.warn) {
                            console.warn('[push-prompt]', err);
                        }
                    })
                    .then(function () {
                        if (MacPush.dismissPrompt) MacPush.dismissPrompt();
                        if (bar.parentNode) bar.parentNode.removeChild(bar);
                    });
            };
            actions.appendChild(later);
            actions.appendChild(enable);
            bar.appendChild(text);
            bar.appendChild(actions);
            document.body.appendChild(bar);
        });
    }

    function isStandalonePwa() {
        try {
            if (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches) {
                return true;
            }
        } catch (e0) {}
        try {
            if (window.navigator && window.navigator.standalone === true) {
                return true;
            }
        } catch (e1) {}
        return false;
    }

    function isInAppBrowser() {
        var ua = '';
        try {
            ua = (window.navigator && window.navigator.userAgent) ? String(window.navigator.userAgent) : '';
        } catch (e0) {}
        return /MicroMessenger|QQ\//i.test(ua);
    }

    function canUsePwaHint() {
        if (isStandalonePwa() || isInAppBrowser()) return false;
        if (!('serviceWorker' in navigator)) return false;
        var proto = '';
        try {
            proto = window.location.protocol || '';
        } catch (e1) {}
        if (proto !== 'https:' && window.location.hostname !== 'localhost' && window.location.hostname !== '127.0.0.1') {
            return false;
        }
        var platform = detectMobilePlatform();
        return platform.isIOS || platform.isAndroid;
    }

    function syncPwaInstallHint($layer) {
        if (!$layer || !$layer.length) return;
        var $hint = $layer.find('.mac-site-card-pwa-hint');
        var $desc = $layer.find('.mac-site-card-pwa-hint__desc');
        var $btn = $layer.find('[data-site-card-act="pwa-install"]');
        if (!$hint.length) return;

        if (!canUsePwaHint()) {
            $hint.prop('hidden', true);
            $btn.prop('hidden', true);
            return;
        }

        var platform = detectMobilePlatform();
        var descKey = platform.isIOS ? 'string_site_card_pwa_ios' : 'string_site_card_pwa_android';
        var descFallback = platform.isIOS
            ? _L('string_site_card_pwa_ios', 'Safari 点「分享」→「添加到主屏幕」，像 App 一样打开')
            : _L('string_site_card_pwa_android', 'Chrome 菜单 →「安装应用」或「添加到主屏幕」');
        $desc.text(i18nKey(descKey, descFallback));

        if (platform.isAndroid && pwaInstallDeferred) {
            $btn.prop('hidden', false);
        } else {
            $btn.prop('hidden', true);
        }

        $hint.prop('hidden', false);
    }

    function i18nKey(key, fallback) {
        try {
            if ($ && $.i18n && $.i18n.map && $.i18n.map[key]) {
                return $.i18n.map[key];
            }
        } catch (e0) {}
        return fallback;
    }

    function userSiteCardOpts() {
        try {
            if (window.MAC_SITE_CARD_OPTS && typeof window.MAC_SITE_CARD_OPTS === 'object') {
                return window.MAC_SITE_CARD_OPTS;
            }
        } catch (e) {}
        return {};
    }

    function trimStr(s) {
        return s == null ? '' : String(s).replace(/^\s+|\s+$/g, '');
    }

    function detectMobilePlatform() {
        var ua = '';
        try {
            ua = (window.navigator && window.navigator.userAgent) ? String(window.navigator.userAgent) : '';
        } catch (e0) {}
        var isIOS = /iPhone|iPad|iPod/i.test(ua);
        var isAndroid = /Android/i.test(ua);
        return {
            isIOS: isIOS,
            isAndroid: isAndroid
        };
    }

    function bindDownloadLink($el, url) {
        if (!$el || !$el.length) return false;
        var u = trimStr(url);
        if (u) {
            $el.attr({ href: u, target: '_blank', rel: 'noopener noreferrer' }).removeAttr('data-site-card-act');
            return true;
        }
        $el.attr('href', '#').attr('data-site-card-act', 'apk-none').removeAttr('target').removeAttr('rel');
        return false;
    }

    function siteCardUrl($layer) {
        var u = trimStr($layer.attr('data-site-url'));
        if (!u) {
            if (typeof maccms !== 'undefined' && maccms.base_url) {
                u = String(maccms.base_url).replace(/\/+$/, '');
            } else {
                u = (window.location.protocol + '//' + window.location.host).replace(/\/+$/, '');
            }
        } else {
            u = u.replace(/\/+$/, '');
        }
        return u ? (u + '/') : '/';
    }

    function siteCardName($layer) {
        var n = trimStr($layer.attr('data-site-name'));
        if (n) return n;
        if (typeof maccms !== 'undefined' && maccms.site_name) return String(maccms.site_name);
        return document.title || '';
    }

    function applyTexts($layer) {
        var raw = userSiteCardOpts();
        var siteName = siteCardName($layer);
        $layer.find('.mac-site-card-name').text(siteName);
        $layer.find('.mac-site-card-dh-name').text(siteName);

        var $titleSuf = $layer.find('.mac-site-card-title-suffix');
        if (Object.prototype.hasOwnProperty.call(raw, 'titleSuffix') && trimStr(raw.titleSuffix) !== '') {
            $titleSuf.removeAttr('data-lang').text(trimStr(raw.titleSuffix));
        } else if (Object.prototype.hasOwnProperty.call(raw, 'subtitle') && trimStr(raw.subtitle) !== '') {
            $titleSuf.removeAttr('data-lang').text(trimStr(raw.subtitle));
        } else {
            $titleSuf.attr('data-lang', 'string_site_card_title_suffix');
            var sufTxt = _L('string_site_card_title_suffix', '最新公告');
            try {
                if ($.i18n && $.i18n.map && $.i18n.map.string_site_card_title_suffix) {
                    sufTxt = $.i18n.map.string_site_card_title_suffix;
                }
            } catch (eTs) {}
            $titleSuf.text(sufTxt);
        }

        var url = siteCardUrl($layer);
        $layer.attr('data-site-url', url);
        var display = url.replace(/^https?:\/\//i, '').replace(/\/+$/, '');
        if (display) display += '/';
        $layer.find('.mac-site-card-domain').text(display).attr('title', url);

        var email = trimStr(raw.contactEmail || $layer.attr('data-contact-email'));
        var $emailBlock = $layer.find('.mac-site-card-email-block');
        var $emailLink = $layer.find('.mac-site-card-email-link');
        if (email) {
            $emailBlock.show();
            $emailLink.attr('href', 'mailto:' + email).text(email);
        } else {
            $emailBlock.hide();
        }

        var apkAndroid = trimStr(raw.apkAndroidUrl || $layer.attr('data-apk-android-url'));
        var apkIOS = trimStr(raw.apkIosUrl || raw.apkIOSUrl || $layer.attr('data-apk-ios-url'));
        var apkLegacy = trimStr(raw.apkUrl || $layer.attr('data-apk-url'));
        if (!apkAndroid && apkLegacy) {
            apkAndroid = apkLegacy;
        }
        if (!apkIOS && apkLegacy) {
            apkIOS = apkLegacy;
        }
        var platform = detectMobilePlatform();
        var primaryUrl = platform.isIOS ? apkIOS : apkAndroid;
        if (!primaryUrl) {
            primaryUrl = apkAndroid || apkIOS || '';
        }
        var $apkWrap = $layer.find('.mac-site-card-apk-wrap');
        var $apkMain = $layer.find('.js-site-card-apk');
        $apkWrap.show();
        bindDownloadLink($apkMain, primaryUrl);

        
        
        
        
        
        
        
        
        
        
        syncPwaInstallHint($layer);
    }

    var layerBound = false;

    function bindLayer($layer) {
        if (layerBound) return;
        layerBound = true;
        var prevOverflow = '';

        function applySiteCardZ() {
            try {
                if (window.MAC && typeof MAC.nextOverlayZBase === 'function' && typeof MAC.setZIndexImportant === 'function') {
                    var z = MAC.nextOverlayZBase({ exclude: '#mac_site_card_layer' });
                    MAC.setZIndexImportant($layer[0], z);
                }
            } catch (e1) {}
        }

        function ensureQr() {
            var $box = $layer.find('.mac-site-card-qrcode');
            if (!$box.length) return;
            var url = siteCardUrl($layer);
            if (!url || typeof $.fn.qrcode !== 'function') return;
            var doneUrl = $box.data('qrcodeUrl');
            if (doneUrl === url && $box.data('qrcodeDone')) return;
            $box.empty().qrcode({ width: 108, height: 108, text: url });
            $box.data('qrcodeDone', 1);
            $box.data('qrcodeUrl', url);
        }

        function openCard() {
            applyTexts($layer);
            applySiteCardZ();
            prevOverflow = document.body.style.overflow;
            document.body.style.overflow = 'hidden';
            $layer.addClass('is-open').attr('aria-hidden', 'false');
            requestAnimationFrame(function () { ensureQr(); });
        }

        function closeCard() {
            $layer.removeClass('is-open').attr('aria-hidden', 'true');
            document.body.style.overflow = prevOverflow;
        }

        function i18nKey(key, fallback) {
            try {
                if ($.i18n && $.i18n.map && $.i18n.map[key]) {
                    return $.i18n.map[key];
                }
            } catch (e0) {}
            return fallback;
        }

        function safeFileBase(name) {
            var s = trimStr(name).replace(/[/\\?%*:|"<>]/g, '-').replace(/\s+/g, '_');
            if (!s) s = 'site';
            return s.length > 80 ? s.slice(0, 80) : s;
        }

        function toastMsg(text) {
            if (!text) return;
            if (window.MAC && MAC.Pop && MAC.Pop.Msg) {
                MAC.Pop.Msg(280, 44, text, 1600);
            } else if (window.MAC && MAC.alert) {
                MAC.alert(text);
            }
        }

        function downloadQrPng() {
            var okMsg = i18nKey('string_site_card_save_qr_ok', '二维码图片已保存');
            var failMsg = i18nKey('string_site_card_save_qr_fail', '二维码尚未生成，请稍后再试');

            ensureQr();
            requestAnimationFrame(function () {
                requestAnimationFrame(function () {
                    var $box = $layer.find('.mac-site-card-qrcode');
                    var src = $box.find('canvas')[0];
                    if (!src || !src.getContext) {
                        toastMsg(failMsg);
                        return;
                    }
                    var outW = 512;
                    var outH = 512;
                    var out = document.createElement('canvas');
                    out.width = outW;
                    out.height = outH;
                    var ctx = out.getContext('2d');
                    if (!ctx) {
                        toastMsg(failMsg);
                        return;
                    }
                    ctx.fillStyle = '#ffffff';
                    ctx.fillRect(0, 0, outW, outH);
                    ctx.imageSmoothingEnabled = false;
                    ctx.drawImage(src, 0, 0, outW, outH);
                    var fname = safeFileBase(siteCardName($layer)) + '-qrcode.png';

                    function trigger(href) {
                        var a = document.createElement('a');
                        a.href = href;
                        a.download = fname;
                        document.body.appendChild(a);
                        a.click();
                        document.body.removeChild(a);
                        toastMsg(okMsg);
                    }

                    if (out.toBlob) {
                        out.toBlob(function (blob) {
                            if (!blob) {
                                trigger(out.toDataURL('image/png'));
                                return;
                            }
                            var url = URL.createObjectURL(blob);
                            trigger(url);
                            setTimeout(function () {
                                try {
                                    URL.revokeObjectURL(url);
                                } catch (eRev) {}
                            }, 3000);
                        }, 'image/png');
                    } else {
                        trigger(out.toDataURL('image/png'));
                    }
                });
            });
        }

        $layer.on('click', '[data-site-card-act="close"]', function (e) {
            e.preventDefault();
            closeCard();
        });
        $layer.on('click', '.mac-site-card-dialog', function (e) { e.stopPropagation(); });
        $layer.on('click', function (e) {
            if (e.target === this) closeCard();
        });
        $layer.on('click', '[data-site-card-act="save-qr"]', function (e) {
            e.preventDefault();
            downloadQrPng();
        });
        $layer.on('click', '[data-site-card-act="apk-none"]', function (e) {
            e.preventDefault();
            toastMsg(i18nKey('string_site_card_apk_none', '暂未提供安装包下载'));
        });
        $layer.on('click', '[data-site-card-act="pwa-install"]', function (e) {
            e.preventDefault();
            if (!pwaInstallDeferred) return;
            pwaInstallDeferred.prompt();
            pwaInstallDeferred.userChoice
                .then(function (choice) {
                    if (choice && choice.outcome === 'accepted') {
                        toastMsg(i18nKey('string_site_card_pwa_install_ok', '已发起安装，请按浏览器提示完成'));
                    }
                    pwaInstallDeferred = null;
                    syncPwaInstallHint($layer);
                })
                .catch(function () {
                    pwaInstallDeferred = null;
                    syncPwaInstallHint($layer);
                });
        });

        $(document).on('keydown.macSiteCard', function (e) {
            if (e.key !== 'Escape') return;
            if (!$layer.hasClass('is-open')) return;
            e.preventDefault();
            closeCard();
        });

        if (typeof window.MAC === 'undefined') {
            window.MAC = {};
        }
        MAC.openSiteCardModal = openCard;
        MAC.closeSiteCardModal = closeCard;
        MAC.refreshSiteCardModal = function () { applyTexts($layer); };
    }

    function tryBind() {
        var $layer = $('#mac_site_card_layer');
        if (!$layer.length) return false;
        
        try {
            if ($layer.parent().length && !$layer.parent().is('body')) {
                $layer.appendTo(document.body);
            }
        } catch (eMove) {}
        applyTexts($layer);
        bindLayer($layer);
        return true;
    }

    function cookieGetSeen() {
        try {
            if (typeof $.cookie === 'function') {
                return $.cookie(COOKIE_SEEN) === '1';
            }
        } catch (e0) {}
        try {
            var parts = ('; ' + document.cookie).split('; ' + COOKIE_SEEN + '=');
            if (parts.length === 2) {
                return parts.pop().split(';').shift() === '1';
            }
        } catch (e1) {}
        return false;
    }

    function cookieSetSeen(days) {
        var d = typeof days === 'number' && days > 0 ? days : 365;
        try {
            if (typeof $.cookie === 'function') {
                $.cookie(COOKIE_SEEN, '1', { expires: d, path: '/' });
                return;
            }
        } catch (e1) {}
        try {
            var exp = new Date();
            exp.setTime(exp.getTime() + d * 864e5);
            document.cookie = COOKIE_SEEN + '=1;expires=' + exp.toUTCString() + ';path=/';
        } catch (e2) {}
    }

    function scheduleAutoOpenOnce() {
        if (autoOnceScheduled) return;
        var raw = userSiteCardOpts();
        if (raw.autoOpenOnce === false) return;
        if (!$('#mac_site_card_layer').length) return;
        if (!tryBind()) return;
        if (cookieGetSeen()) return;

        autoOnceScheduled = true;
        var days = typeof raw.autoOpenOnceDays === 'number' && raw.autoOpenOnceDays > 0 ? raw.autoOpenOnceDays : 365;
        var delay = typeof raw.autoOpenOnceDelayMs === 'number' && raw.autoOpenOnceDelayMs >= 0 ? raw.autoOpenOnceDelayMs : 480;

        setTimeout(function () {
            if (cookieGetSeen()) return;
            var $layer = $('#mac_site_card_layer');
            if (!$layer.length || !$layer.hasClass('mac-site-card-layer')) return;
            if ($layer.hasClass('is-open')) return;
            if (window.MAC && typeof MAC.openSiteCardModal === 'function') {
                MAC.openSiteCardModal();
                cookieSetSeen(days);
            }
        }, delay);
    }

    function onSaveClick(e) {
        if (e && typeof e.preventDefault === 'function') e.preventDefault();
        if (!tryBind()) return;
        if (window.MAC && typeof MAC.openSiteCardModal === 'function') {
            MAC.openSiteCardModal();
        }
    }

    
    if (typeof document !== 'undefined' && document.addEventListener) {
        document.addEventListener(
            'click',
            function macSiteCardSaveCapture(e) {
                var t = e.target;
                if (!t || typeof t.closest !== 'function') return;
                if (!t.closest('.js-save-site-url')) return;
                onSaveClick(e);
            },
            true
        );
    }

    $(function () {
        tryBind();
        scheduleAutoOpenOnce();
    });
    $(window).on('load.siteCardModal', function () {
        tryBind();
        scheduleAutoOpenOnce();
    });
})();

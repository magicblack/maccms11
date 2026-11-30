(function () {
    'use strict';

    var MAIN_ID = 'app-main';

    /** 与 {@see LangPrefixedLinks::SEGMENTS} 同步：非默认语言 URL 下 JS 拼站内链也要带前缀。 */
    var KANJU_PREFIX_SEGMENTS = ['type', 'vod', 'play', 'down', 'art', 'manga', 'actor', 'role', 'topic', 'website', 'live', 'label', 'search', 'gbook', 'ai-chat'];

    function kanjuPathLangFromLocation() {
        var cfg = window.__kanjuI18nRouting;
        if (!cfg || !cfg.enabled || !cfg.default) return '';
        var first = (location.pathname || '').replace(/^\/+/, '').split('/')[0] || '';
        if (first === cfg.default) return '';
        for (var i = 0; i < cfg.enabled.length; i++) {
            if (String(cfg.enabled[i]) === first) return first;
        }
        return '';
    }

    function kanjuContentPath(url) {
        if (!url || url.charAt(0) !== '/' || url.indexOf('//') === 0) return url;
        var lang = kanjuUrlLang();
        if (!lang) return url;
        var seg = url.replace(/^\/+/, '').split(/[/?#]/)[0];
        if (KANJU_PREFIX_SEGMENTS.indexOf(seg) < 0) return url;
        if (url.indexOf('/' + lang + '/') === 0 || url === '/' + lang) return url;
        return '/' + lang + url;
    }
    window.kanjuContentPath = kanjuContentPath;

    /** 当前请求的 URL 语言（`/en` 前缀或服务端注入的 data-k-url-lang）；默认语言返回空串。 */
    function kanjuUrlLang() {
        return document.documentElement.getAttribute('data-k-url-lang') || kanjuPathLangFromLocation();
    }

    /** 线性图标（与 icon.twig 同路径；JS 拼 HTML 时用，避免 ← › ✕ ▶ 等字形在 macOS 上变色/怪字形） */
    function kanjuIconSvg(name, size) {
        var s = size || 16;
        var body = '';
        if (name === 'chevronL') body = '<path d="m15 18-6-6 6-6"/>';
        else if (name === 'chevronR') body = '<path d="m9 18 6-6-6-6"/>';
        else if (name === 'close') body = '<path d="M18 6 6 18"/><path d="m6 6 12 12"/>';
        else if (name === 'play') body = '<path d="M6 4.4v15.2L19 12z" fill="currentColor" stroke="none"/>';
        else if (name === 'pause') body = '<rect x="6" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/><rect x="14" y="5" width="4" height="14" rx="1" fill="currentColor" stroke="none"/>';
        else if (name === 'chat') body = '<path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/>';
        else if (name === 'crown') body = '<path d="M11.5 2.5 8 7l-4.5-2L5 17h14l1.5-12L16 7l-3.5-4.5a1 1 0 0 0-1 0Z"/><path d="M5 21h14"/>';
        else if (name === 'coins') body = '<circle cx="8" cy="8" r="6"/><path d="M18.09 10.37A6 6 0 1 1 10.34 18"/><path d="M7 6h1v4"/><path d="m16.71 13.88.7.71-2.82 2.82"/>';
        else if (name === 'gem') body = '<path d="M6 3h12l4 6-10 12L2 9Z"/><path d="M6 3 2 9h20l-4-6"/><path d="m12 21 4-12-4-6-4 6Z"/>';
        else return '';
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + body + '</svg>';
    }
    window.kanjuIconSvg = kanjuIconSvg;

    /**
     * 多语言 key/value 已按语言抽到 app-i18n-<lang>.js（base.twig 按 <html lang> 在 app.js 之前 defer 加载）。
     * 下方 __kanjuT 从 window.__kanjuMsg / window.__kanjuMsgL10N 读取，取值行为不变。
     */
    window.__kanjuT = function (key) {
        var MSG = window.__kanjuMsg || {};
        var MSG_L10N = window.__kanjuMsgL10N || {};
        var l = document.documentElement.getAttribute('lang') || 'zh-Hans';
        if (MSG_L10N[key] && MSG_L10N[key][l]) return MSG_L10N[key][l];
        return (MSG[l] || MSG['zh-Hans'] || {})[key] || key;
    };

    /** 文案：命中才用；若 __kanjuT 回落成 key 原文则用 fallback（避免侧栏露出 rail_*） */
    window.__kanjuLabel = function (key, fallback) {
        var v = window.__kanjuT(key);
        return (v && v !== key) ? v : (fallback || key);
    };

    /** 文本转义（客户端渲染卡片/结果行用，服务端 Twig 那套 autoescape 在 JS 里不可用） */
    function escHtml(t) {
        var d = document.createElement('span');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }
    window.__kanjuEsc = escHtml;

    /** banner1 循环游标：手机首页栏目插播 + 查看更多分批共用，避免同页内重复用同一索引打乱节奏 */
    var banner1Cursor = 0;

    function banner1Rows() {
        var rows = window.__kanjuBanner1;
        return Array.isArray(rows) ? rows : [];
    }

    function banner1EscAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;');
    }

    /** 取下一条 banner1 素材 HTML（仅图片/链接，不含 aside 壳）；空配置返回 '' */
    function nextBanner1ItemHtml() {
        var rows = banner1Rows();
        if (!rows.length) return '';
        var row = rows[banner1Cursor % rows.length] || {};
        banner1Cursor += 1;
        var note = row.note || '广告';
        var href = String(row.url || '').trim();
        var pc = String(row.image || '').trim();
        var mob = String(row.image_mobile || '').trim();
        var src = pc || mob;
        if (!src) return '';
        var img = '<img src="' + banner1EscAttr(src) + '" alt="' + banner1EscAttr(note) + '" loading="lazy" decoding="async">';
        if (mob && pc && mob !== pc) {
            img = '<picture><source media="(max-width: 640px)" srcset="' + banner1EscAttr(mob) + '">' + img + '</picture>';
        } else if (!pc && mob) {
            img = '<img src="' + banner1EscAttr(mob) + '" alt="' + banner1EscAttr(note) + '" loading="lazy" decoding="async">';
        }
        var aHref = href !== '' ? href : '#';
        var blank = href !== '' ? ' target="_blank" rel="nofollow noopener"' : '';
        return '<a class="k-ads-banner1__item" href="' + banner1EscAttr(aHref) + '"' + blank
            + ' title="' + banner1EscAttr(note) + '">' + img + '</a>';
    }

    /** 完整 aside；extraClass 追加到 .k-ads-banner1 */
    function nextBanner1AsideHtml(extraClass) {
        var item = nextBanner1ItemHtml();
        if (!item) return '';
        var cls = 'k-ads-banner1' + (extraClass ? (' ' + extraClass) : '');
        return '<aside class="' + cls + '" data-k-theme-ads="banner1" data-k-banner1-cycle="1" aria-label="广告">'
            + item + '</aside>';
    }
    window.__kanjuBanner1NextAside = nextBanner1AsideHtml;

    /**
     * 首页：每 3 个 .k-sec--feed 后插一条 banner1（已有 data-k-banner1-cycle 则跳过，防重复）。
     * afterEl：刚插入的栏目；省略则扫描 .k-home 内现有栏目补齐。
     */
    function insertHomeBanner1AfterEveryThird(afterEl) {
        if (!banner1Rows().length) return;
        var home = document.querySelector('.k-home');
        if (!home) return;

        function feedIndex(sec) {
            var feeds = home.querySelectorAll('.k-sec--feed');
            for (var i = 0; i < feeds.length; i++) {
                if (feeds[i] === sec) return i;
            }
            return -1;
        }

        function ensureAfter(sec) {
            if (!sec || !sec.parentNode) return;
            var idx = feedIndex(sec);
            if (idx < 0 || (idx + 1) % 3 !== 0) return;
            var next = sec.nextElementSibling;
            if (next && next.getAttribute('data-k-banner1-cycle') === '1') return;
            var html = nextBanner1AsideHtml('k-ads-banner1--home-cycle');
            if (!html) return;
            var wrap = document.createElement('div');
            wrap.innerHTML = html;
            var node = wrap.firstChild;
            if (node) sec.parentNode.insertBefore(node, sec.nextSibling);
        }

        if (afterEl) {
            ensureAfter(afterEl);
            return;
        }
        var feeds = home.querySelectorAll('.k-sec--feed');
        for (var j = 0; j < feeds.length; j++) {
            if ((j + 1) % 3 === 0) ensureAfter(feeds[j]);
        }
    }
    window.__kanjuInsertHomeBanner1 = insertHomeBanner1AfterEveryThird;

    /** 轻提示（任务 1.7 / 1.9）：无端点的入口「如实提示」，不用 alert 也不假装成功 */
    function kanjuToast(msg) {
        var box = document.querySelector('.k-toast');
        if (!box) {
            box = document.createElement('div');
            box.className = 'k-toast';
            box.setAttribute('role', 'status');
            document.body.appendChild(box);
        }
        box.textContent = msg;
        box.setAttribute('data-k-on', '1');
        clearTimeout(kanjuToast._t);
        kanjuToast._t = setTimeout(function () { box.removeAttribute('data-k-on'); }, 2200);
    }
    window.kanjuToast = kanjuToast;

    /** 从当前 URL 推断高亮的导航项（顶栏胶囊 + 底部 tab bar） */
    function currentNavKey() {
        var p = window.location.pathname;
        if (p === '/' || p === '') return 'home';
        if (/^\/(en|zh-Hant|ja|ko|de|es|fr|pt)\/?$/.test(p)) return 'home';
        if (p.indexOf('/short-drama') === 0) return 'short';
        /* 分享是弹层，不是路由页；分享码页归片单 */
        if (p.indexOf('/playlists/share-code') === 0) return 'playlist';
        if (p.indexOf('/playlists') === 0) return 'playlist';
        if (p.indexOf('/user/plays') === 0) return 'history';
        if (p.indexOf('/user') === 0) return 'history';
        /* /ai-search、/ai-chat、/search、browse 等：无对应底栏 tab，勿误亮首页 */
        return '';
    }

    /** 幂等：把当前路由对应的导航项标为 aria-current / is-active
        （底栏分享是 button，不走路由高亮；#k-tabbar 含 a+button） */
    function syncNavHighlight() {
        var key = currentNavKey();
        var nodes = document.querySelectorAll('[data-k-nav], .k-navpill a, #k-tabbar a, #k-tabbar button');
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var nav = el.getAttribute('data-k-nav');
            if (!nav) continue;
            /* 分享是弹层入口，永远不标当前页 */
            if (nav === 'share') {
                el.removeAttribute('aria-current');
                el.classList.remove('is-active');
                continue;
            }
            if (nav === key) {
                el.setAttribute('aria-current', 'page');
                el.classList.add('is-active');
            } else {
                el.removeAttribute('aria-current');
                el.classList.remove('is-active');
            }
        }
    }

    /** 移动端侧栏抽屉：`body[data-sidebar-open]` 的样式一直在，但此前没有任何地方设置它，
        抽屉实际上打不开。这里给汉堡按钮接上开关，并补遮罩点击/Esc/换页关闭。 */
    function initRailDrawer(root) {
        var scope = root || document;
        var burgers = scope.querySelectorAll('[data-k-rail-toggle]');
        for (var bi = 0; bi < burgers.length; bi++) {
            var burger = burgers[bi];
            if (!burger || burger.hasAttribute('data-k-bound')) continue;
            burger.setAttribute('data-k-bound', '1');
            burger.addEventListener('click', function () {
                var open = document.body.getAttribute('data-sidebar-open') === '1';
                setDrawer(!open);
            });
        }

        if (document.body.hasAttribute('data-k-drawer-bound')) return;
        document.body.setAttribute('data-k-drawer-bound', '1');
        document.addEventListener('click', function (e) {
            var t = e.target;
            if (!t || !t.closest) return;
            // 点侧栏之外（含遮罩）关闭
            if (document.body.getAttribute('data-sidebar-open') === '1' &&
                !t.closest('#k-sidebar') && !t.closest('[data-k-rail-toggle]')) {
                setDrawer(false);
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && document.body.getAttribute('data-sidebar-open') === '1') setDrawer(false);
        });
    }

    function setDrawer(open) {
        if (open) document.body.setAttribute('data-sidebar-open', '1');
        else document.body.removeAttribute('data-sidebar-open');
        var toggles = document.querySelectorAll('[data-k-rail-toggle]');
        for (var ti = 0; ti < toggles.length; ti++) {
            toggles[ti].setAttribute('aria-expanded', open ? 'true' : 'false');
        }
    }

    /** 幂等：把片段带出的壳层形态同步到 <html>（见 fragment.twig 的说明）。
        htmx 只换 #app-main，`data-app-shell-layout` 不在其中，不显式同步的话
        "进了沉浸页再点回普通页"会残留隐藏的左栏/顶栏。 */
    function syncShellLayout(root) {
        var marker = (root || document).querySelector('[data-k-shell-layout]');
        if (!marker) return;   // 整页渲染时 base.twig 已写对，无需同步
        var layout = marker.getAttribute('data-k-shell-layout') || 'standard';
        if (document.documentElement.getAttribute('data-app-shell-layout') !== layout) {
            document.documentElement.setAttribute('data-app-shell-layout', layout);
        }
        // 同一套道理：播放页这类页面在移动端不要底栏（参照的移动播放页没有底栏），
        // 而 #k-tabbar 在 #app-main 之外，只能靠这个标记同步。
        // 登录态同样在 <html> 上（侧栏在 #app-main 之外，htmx 换页不会更新它）。
        // 播放页等路由的页面缓存按游客写入，片段标记会是 guest。已有 Bearer 时
        // 不能把 html 打回游客，否则 initGuestPersona 会改写侧栏头像。
        var auth = marker.getAttribute('data-k-auth') || 'guest';
        if (auth !== 'user' && window.__kanjuBearer) auth = 'user';
        if (document.documentElement.getAttribute('data-k-auth') !== auth) {
            document.documentElement.setAttribute('data-k-auth', auth);
        }
        if (marker.getAttribute('data-k-hide-tabbar') === '1') {
            document.documentElement.setAttribute('data-k-hide-tabbar', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-tabbar');
        }
        // 同理：下载/播放等内页 show_topnav=false；#k-topnav 在 #app-main 外，靠标记显隐
        if (marker.getAttribute('data-k-hide-topnav') === '1') {
            document.documentElement.setAttribute('data-k-hide-topnav', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-topnav');
        }
        // 仅手机端隐顶栏（如 /user/plays），PC 保留胶囊导航
        if (marker.getAttribute('data-k-hide-topnav-mobile') === '1') {
            document.documentElement.setAttribute('data-k-hide-topnav-mobile', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-topnav-mobile');
        }
        // 底飘在 #app-main 外常驻；沉浸页靠标记隐藏
        if (marker.getAttribute('data-k-hide-bottom-ads') === '1') {
            document.documentElement.setAttribute('data-k-hide-bottom-ads', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-bottom-ads');
        }
        // 对联同理（播放页 / 沉浸页）
        if (marker.getAttribute('data-k-hide-double-ads') === '1') {
            document.documentElement.setAttribute('data-k-hide-double-ads', '1');
        } else {
            document.documentElement.removeAttribute('data-k-hide-double-ads');
        }
        // 沉浸页显式开启对联（如午夜剧场）：CSS 不再按 immersive 隐藏
        if (marker.getAttribute('data-k-show-double-ads') === '1') {
            document.documentElement.setAttribute('data-k-show-double-ads', '1');
        } else {
            document.documentElement.removeAttribute('data-k-show-double-ads');
        }
        var urlLang = marker.getAttribute('data-k-url-lang') || '';
        if (urlLang) document.documentElement.setAttribute('data-k-url-lang', urlLang);
        else document.documentElement.removeAttribute('data-k-url-lang');
        syncBottomAdsChrome();
    }

    /** 素材里 position:fixed;bottom:0 会逃出 #bottom_ads，压住底栏——打回文档流（对齐 PB theme_ads） */
    function flattenNestedFixedAds(root) {
        if (!root) return;
        var nodes = root.querySelectorAll('*');
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            var styleAttr = el.getAttribute('style') || '';
            var isFixed = /position\s*:\s*fixed/i.test(styleAttr)
                || window.getComputedStyle(el).position === 'fixed';
            if (!isFixed) continue;
            el.style.setProperty('position', 'relative', 'important');
            el.style.setProperty('bottom', 'auto', 'important');
            el.style.setProperty('top', 'auto', 'important');
            el.style.setProperty('left', 'auto', 'important');
            el.style.setProperty('right', 'auto', 'important');
            el.style.setProperty('width', '100%', 'important');
            el.style.setProperty('max-width', '100%', 'important');
            el.style.setProperty('z-index', '1', 'important');
        }
    }

    /** 底栏可视顶边：含中央分享圆钮上凸（parent getBoundingClientRect 不含 absolute 溢出） */
    function measureTabbarChromeTop(tab) {
        var top = tab.getBoundingClientRect().top;
        var shareIcon = tab.querySelector('.k-tabbar__share .k-tabbar__icon');
        if (shareIcon) {
            var ir = shareIcon.getBoundingClientRect();
            if (ir.height > 0) top = Math.min(top, ir.top);
        }
        return top;
    }

    /** PC：底飘左右对齐 #app-main；移动端仍通栏 */
    function pinBottomAdsToAppMain(ad) {
        var main = document.getElementById('app-main');
        var desk = window.matchMedia && window.matchMedia('(min-width: 1024px)').matches;
        if (!ad || !main || !desk) {
            if (ad) {
                ad.classList.remove('k-bottom-ads--main');
                ad.style.removeProperty('left');
                ad.style.removeProperty('width');
                ad.style.removeProperty('right');
            }
            return;
        }
        var r = main.getBoundingClientRect();
        ad.classList.add('k-bottom-ads--main');
        ad.style.left = Math.max(0, Math.round(r.left)) + 'px';
        ad.style.width = Math.max(0, Math.round(r.width)) + 'px';
        ad.style.right = 'auto';
    }

    /** 底飘：关闭 + 抬到 #k-tabbar（含分享凸起）上方（对齐 PB theme_ads/script.js） */
    function syncBottomAdsChrome() {
        var ad = document.getElementById('bottom_ads');
        if (!ad) {
            document.documentElement.classList.remove('has-k-bottom-ads');
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            return;
        }
        if (document.documentElement.getAttribute('data-k-hide-bottom-ads') === '1' ||
            document.documentElement.getAttribute('data-app-shell-layout') === 'immersive') {
            ad.hidden = true;
            document.documentElement.classList.remove('has-k-bottom-ads');
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            return;
        }
        ad.hidden = false;
        flattenNestedFixedAds(ad);
        pinBottomAdsToAppMain(ad);
        if (ad.offsetHeight <= 0) {
            document.documentElement.classList.remove('has-k-bottom-ads');
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            return;
        }
        document.documentElement.classList.add('has-k-bottom-ads');
        var tab = document.getElementById('k-tabbar');
        var h = 0;
        if (tab && !document.documentElement.hasAttribute('data-k-hide-tabbar')) {
            var cs = window.getComputedStyle(tab);
            if (cs.display !== 'none' && cs.visibility !== 'hidden') {
                var top = measureTabbarChromeTop(tab);
                var rect = tab.getBoundingClientRect();
                if (rect.height > 0) {
                    // +8px 与分享圆钮留缝，避免 z-index 更高的底飘切到圆钮上缘
                    h = Math.ceil(window.innerHeight - top) + 8;
                }
            }
        }
        if (h > 0) {
            document.documentElement.style.setProperty('--k-bottom-chrome-h', h + 'px');
            ad.style.bottom = h + 'px';
        } else {
            document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            ad.style.removeProperty('bottom');
        }
    }

    function initBottomAds() {
        // resize 全局只绑一次：首屏无底飘、稍后注入时仍能 sync
        if (!document.documentElement.getAttribute('data-k-bottom-ads-resize')) {
            document.documentElement.setAttribute('data-k-bottom-ads-resize', '1');
            window.addEventListener('resize', syncBottomAdsChrome);
        }
        var ad = document.getElementById('bottom_ads');
        syncBottomAdsChrome();
        if (!ad || ad.getAttribute('data-k-bound')) return;
        ad.setAttribute('data-k-bound', '1');
        var closeBtn = ad.querySelector('[data-k-bottom-ads-close]');
        if (closeBtn) {
            closeBtn.addEventListener('click', function (e) {
                e.preventDefault();
                ad.remove();
                document.documentElement.classList.remove('has-k-bottom-ads');
                document.documentElement.style.removeProperty('--k-bottom-chrome-h');
            });
        }
        // 图片/异步素材撑高后再抬一次
        var imgs = ad.querySelectorAll('img');
        for (var i = 0; i < imgs.length; i++) {
            if (!imgs[i].complete) imgs[i].addEventListener('load', syncBottomAdsChrome, { once: true });
        }
        if (typeof ResizeObserver !== 'undefined') {
            try {
                var ro = new ResizeObserver(function () { syncBottomAdsChrome(); });
                ro.observe(ad);
                var main = document.getElementById('app-main');
                if (main) ro.observe(main);
            } catch (e) {}
        }
    }

    /** 对联关闭（对齐 PB theme_ads LeftDiv/RightDiv） */
    function initDoubleAds() {
        if (document.documentElement.getAttribute('data-k-double-ads-bound')) return;
        document.documentElement.setAttribute('data-k-double-ads-bound', '1');
        document.addEventListener('click', function (ev) {
            var t = ev.target;
            if (!t || !t.closest) return;
            var btn = t.closest('[data-k-double-ads-close]');
            if (!btn) return;
            var side = btn.getAttribute('data-k-double-ads-close');
            var el = document.getElementById(side === 'right' ? 'RightDiv' : 'LeftDiv');
            if (el) el.remove();
            ev.preventDefault();
        });
    }

    /** 幂等：主题自己的 DOM 初始化集中在这里，换入新片段后重跑 */

    /** AI 搜索结果卡：details「点击收起」文案切换 + chips 本地过滤/排序（对照 mirror） */
    function initAisResults(root) {
        var scope = root || document;
        // 调用方可能直接传动态生成的卡片本身（ai-chat.js 的搜索结果卡）。
        // querySelectorAll 只查后代，会把根节点漏掉，导致 toggle 文案不切换。
        var cards = [];
        if (scope.nodeType === 1 && scope.matches && scope.matches('[data-k-ais-card]:not([data-k-ais-bound])')) {
            cards.push(scope);
        }
        var nested = scope.querySelectorAll('[data-k-ais-card]:not([data-k-ais-bound])');
        for (var n = 0; n < nested.length; n++) cards.push(nested[n]);
        for (var i = 0; i < cards.length; i++) {
            (function (card) {
                card.setAttribute('data-k-ais-bound', '1');
                var toggle = card.querySelector('[data-k-ais-collapse-label]');
                function syncLabel() {
                    if (!toggle) return;
                    var open = card.open !== false && card.hasAttribute('open');
                    // details.open is boolean
                    open = !!card.open;
                    toggle.textContent = open
                        ? (toggle.getAttribute('data-k-label-collapse') || '点击收起')
                        : (toggle.getAttribute('data-k-label-expand') || '点击展开');
                }
                card.addEventListener('toggle', syncLabel);
                syncLabel();

                var nav = card.querySelector('[data-k-ais-filters]');
                var rowsHost = card.querySelector('[data-k-ais-rows]');
                var subLabel = card.querySelector('[data-k-ais-sub-label]');
                var subCount = card.querySelector('[data-k-ais-sub-count]');
                if (!nav || !rowsHost) return;

                var rowNodes = Array.prototype.slice.call(rowsHost.querySelectorAll('.k-ais__row'));
                // 记住推荐序
                rowNodes.forEach(function (row, idx) {
                    if (!row.hasAttribute('data-k-ord')) row.setAttribute('data-k-ord', String(idx));
                });

                function applyFilter(key) {
                    var visible = [];
                    rowNodes.forEach(function (row) {
                        var root = row.getAttribute('data-k-type-root') || '';
                        var show = true;
                        if (key === 'all' || key === 'recommended' || key === 'new' || key === 'latest') {
                            show = true;
                        } else if (key.indexOf('kind:') === 0) {
                            show = root === key.slice(5);
                        } else {
                            // 电影 / 电视剧 / 综艺
                            show = root === key;
                        }
                        row.hidden = !show;
                        if (show) visible.push(row);
                    });

                    if (key === 'new' || key === 'latest') {
                        visible.sort(function (a, b) {
                            var ya = parseInt(a.getAttribute('data-k-year') || '0', 10) || 0;
                            var yb = parseInt(b.getAttribute('data-k-year') || '0', 10) || 0;
                            if (yb !== ya) return yb - ya;
                            var ua = a.getAttribute('data-k-updated') || '';
                            var ub = b.getAttribute('data-k-updated') || '';
                            if (ub !== ua) return ub > ua ? 1 : (ub < ua ? -1 : 0);
                            return (parseInt(a.getAttribute('data-k-ord') || '0', 10) || 0)
                                - (parseInt(b.getAttribute('data-k-ord') || '0', 10) || 0);
                        });
                    } else {
                        visible.sort(function (a, b) {
                            return (parseInt(a.getAttribute('data-k-ord') || '0', 10) || 0)
                                - (parseInt(b.getAttribute('data-k-ord') || '0', 10) || 0);
                        });
                    }
                    visible.forEach(function (row) { rowsHost.appendChild(row); });

                    var labelMap = { all: '推荐', recommended: '推荐', new: '最新', latest: '最新' };
                    var label = labelMap[key] || key.replace(/^kind:/, '');
                    if (subLabel) subLabel.textContent = label;
                    if (subCount) subCount.textContent = '已整理 ' + visible.length + ' 个相关版本';
                }

                nav.addEventListener('click', function (e) {
                    var btn = e.target.closest && e.target.closest('[data-k-ais-filter]');
                    if (!btn || !nav.contains(btn)) return;
                    e.preventDefault();
                    e.stopPropagation();
                    var key = btn.getAttribute('data-k-ais-filter') || 'all';
                    var btns = nav.querySelectorAll('[data-k-ais-filter]');
                    for (var b = 0; b < btns.length; b++) {
                        if (btns[b] === btn) {
                            btns[b].setAttribute('aria-current', 'true');
                            btns[b].classList.add('is-active');
                        } else {
                            btns[b].removeAttribute('aria-current');
                            btns[b].classList.remove('is-active');
                        }
                    }
                    applyFilter(key);
                });
            })(cards[i]);
        }
    }

    function initHomeHotWords(root) {
        var scope = root || document;
        var nav = scope.querySelector ? scope.querySelector('[data-k-home-hot]') : null;
        if (!nav || nav.getAttribute('data-k-home-hot-bound') === '1') return;
        nav.setAttribute('data-k-home-hot-bound', '1');
        var hotBase = document.documentElement.getAttribute('data-k-ai') === '1' ? '/ai-chat?wd=' : '/search?wd=';
        function renderHotWords(words) {
            var label = nav.querySelector('.k-chips__label');
            nav.innerHTML = '';
            if (label) nav.appendChild(label);
            for (var i = 0; i < words.length; i++) {
                var word = String(words[i] || '').trim();
                if (!word) continue;
                var link = document.createElement('a');
                link.href = hotBase + encodeURIComponent(word);
                link.textContent = word;
                nav.appendChild(link);
            }
        }
        // 站长配置词优先（config_items）；不足再补搜索日志。勿先清空 SSR，避免加载闪烁。
        fetch('/api/search/hot?limit=8&days=30', { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                var data = j && j.status === 'ok' && j.data ? j.data : {};
                var words = [];
                var seen = {};
                function pushList(list) {
                    for (var i = 0; i < list.length && words.length < 8; i++) {
                        var w = String((list[i] && list[i].keyword) || list[i] || '').trim();
                        if (w && !seen[w]) { seen[w] = 1; words.push(w); }
                    }
                }
                pushList(data.config_items || []);
                if (words.length < 8) pushList(data.items || []);
                if (words.length) renderHotWords(words);
            })
            .catch(function () {});
    }

    // ：CDN/页面缓存轮播不写死片单，客户端按 ThemeAdsService::interleaveCarousel 水合。
    function interleaveRecCarousel(items, ads) {
        var n = (items || []).length;
        if (!n) return [];
        var m = (ads || []).length;
        if (!m) {
            var only = [];
            for (var i = 0; i < n; i++) only.push({ kind: 'item', item: items[i] });
            return only;
        }
        var base = Math.floor(n / m);
        var extra = n % m;
        var out = [];
        var idx = 0;
        for (var a = 0; a < m; a++) {
            var size = base + (a < extra ? 1 : 0);
            for (var j = 0; j < size; j++) {
                out.push({ kind: 'item', item: items[idx] });
                idx += 1;
            }
            out.push({ kind: 'ad', ad: ads[a] });
        }
        return out;
    }

    function scrapeRecCarouselAds(track) {
        var ads = [];
        if (!track) return ads;
        var cards = track.querySelectorAll('.k-rec-carousel__card--ad');
        for (var i = 0; i < cards.length; i++) {
            var card = cards[i];
            var img = card.querySelector('img');
            var title = card.querySelector('.k-rec-carousel__title');
            ads.push({
                url: card.getAttribute('href') || '',
                image: img ? (img.getAttribute('src') || '') : '',
                note: card.getAttribute('data-k-ad-note') || (title ? title.textContent : ''),
            });
        }
        return ads;
    }

    function vodDetailHref(id) {
        var prefix = '';
        var langMatch = window.location.pathname.match(/^\/(zh-Hant|en|ja|ko|de|es|fr|pt)(?=\/|$)/);
        if (langMatch) prefix = '/' + langMatch[1];
        return prefix + '/vod/' + id;
    }

    function buildRecVodCard(vod) {
        var src = vod && vod.pic ? String(vod.pic) : '';
        var name = vod && (vod.name || vod.name_fallback) ? String(vod.name || vod.name_fallback) : '';
        var href = vodDetailHref(vod.id);
        var safeName = name.replace(/</g, '&lt;');
        var esc = function (s) { return String(s).replace(/"/g, '&quot;'); };
        return '<a class="k-rec-carousel__card" href="' + esc(href) + '" title="' + esc(name) + '">' +
            '<span class="k-rec-carousel__backdrop" style="background-image:url(\'' + esc(src) + '\')" aria-hidden="true"></span>' +
            '<span class="k-rec-carousel__thumb"><img src="' + esc(src) + '" alt="" loading="lazy" decoding="async"></span>' +
            '<span class="k-rec-carousel__shade" aria-hidden="true"></span>' +
            '<span class="k-rec-carousel__caption"><strong class="k-rec-carousel__title">' + safeName + '</strong></span></a>';
    }

    function buildRecAdCard(ad) {
        var href = ad && ad.url ? String(ad.url) : '#';
        var note = ad && ad.note ? String(ad.note) : '';
        var src = ad && ad.image ? String(ad.image) : '';
        var esc = function (s) { return String(s).replace(/"/g, '&quot;'); };
        var rel = href !== '#' ? ' target="_blank" rel="nofollow noopener"' : '';
        var noteAttr = note ? ' data-k-ad-note="' + esc(note) + '"' : '';
        return '<a class="k-rec-carousel__card k-rec-carousel__card--ad" href="' + esc(href) + '"' + rel + noteAttr + '>' +
            '<span class="k-rec-carousel__backdrop" style="background-image:url(\'' + esc(src) + '\')" aria-hidden="true"></span>' +
            '<span class="k-rec-carousel__thumb"><img src="' + esc(src) + '" alt="" loading="lazy" decoding="async"></span>' +
            '<span class="k-rec-carousel__shade" aria-hidden="true"></span></a>';
    }

    function recCarouselVodRows(body) {
        if (body && body.data && body.data.items) {
            return body.data.items;
        }
        var rows = body && body.info && body.info.rows ? body.info.rows : [];
        if (!rows.length) return [];
        var out = [];
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            out.push({
                id: r.vod_id != null ? r.vod_id : r.id,
                name: r.vod_name || r.name || r.name_fallback || '',
                pic: r.vod_pic || r.pic || '',
            });
        }
        return out;
    }

    function hydrateRecCarouselVods(root) {
        var boxes = (root || document).querySelectorAll('[data-k-rec-vod-hydrate="1"]:not([data-k-rec-vod-ready])');
        if (!boxes.length) return Promise.resolve();
        var tasks = [];
        for (var b = 0; b < boxes.length; b++) {
            (function (box) {
                var track = box.querySelector('.k-rec-carousel__track');
                if (!track) return;
                box.setAttribute('data-k-rec-vod-ready', '1');
                var ads = scrapeRecCarouselAds(track);
                var url = box.getAttribute('data-k-rec-vod-api') || '/api.php/vod/get_banner?level=9&num=60';
                tasks.push(fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                    .then(function (res) { return res.json().catch(function () { return null; }); })
                    .then(function (body) {
                        var items = recCarouselVodRows(body);
                        if (!items.length) return;
                        var slides = interleaveRecCarousel(items, ads);
                        if (!slides.length) return;
                        var html = '';
                        for (var s = 0; s < slides.length; s++) {
                            var slide = slides[s];
                            if (slide.kind === 'ad') html += buildRecAdCard(slide.ad);
                            else html += buildRecVodCard(slide.item);
                        }
                        track.innerHTML = html;
                        box.removeAttribute('data-k-rec-ready');
                    })
                    .catch(function () {}));
            })(boxes[b]);
        }
        return Promise.all(tasks);
    }

    // ：推荐 9 影片 + banner_swiper 广告轮播（横向滚动 + 自动播放 + 箭头/圆点）
    function initRecCarousel(root) {
        var boxes = (root || document).querySelectorAll('[data-k-rec-carousel]');
        for (var b = 0; b < boxes.length; b++) {
            (function (box) {
                if (box.getAttribute('data-k-rec-ready') === '1') return;
                box.setAttribute('data-k-rec-ready', '1');
                var viewport = box.querySelector('[data-k-rec-viewport]');
                var track = viewport ? viewport.querySelector('.k-rec-carousel__track') : null;
                if (!track) return;
                var cards = Array.prototype.slice.call(track.children);
                if (!cards.length) return;
                var nav = box.querySelector('.k-rec-carousel__nav');
                var dotsBox = box.querySelector('[data-k-rec-dots]');
                var prev = box.querySelector('[data-k-rec-prev]');
                var next = box.querySelector('[data-k-rec-next]');
                var index = 0;
                var timer = null;
                var dots = [];

                function cardStep() {
                    if (cards.length < 2) return track.clientWidth || 1;
                    return (cards[1].offsetLeft - cards[0].offsetLeft) || track.clientWidth || 1;
                }
                function go(i, smooth) {
                    index = (i + cards.length) % cards.length;
                    var left = Math.max(0, cards[index].offsetLeft - cards[0].offsetLeft);
                    if (track.scrollTo) {
                        try { track.scrollTo({ left: left, behavior: smooth ? 'smooth' : 'auto' }); }
                        catch (e) { track.scrollLeft = left; }
                    } else {
                        track.scrollLeft = left;
                    }
                    for (var d = 0; d < dots.length; d++) dots[d].classList.toggle('is-active', d === index);
                }
                function stop() { if (timer) { clearInterval(timer); timer = null; } }
                function start() {
                    stop();
                    if (cards.length < 2) return;
                    var ms = parseInt(box.getAttribute('data-k-rec-interval'), 10) || 5000;
                    timer = setInterval(function () { go(index + 1, true); }, ms);
                }
                if (dotsBox) {
                    for (var i = 0; i < cards.length; i++) {
                        var dot = document.createElement('button');
                        dot.type = 'button';
                        dot.className = 'k-rec-carousel__dot' + (i === 0 ? ' is-active' : '');
                        dot.setAttribute('aria-label', String(i + 1));
                        (function (n) { dot.addEventListener('click', function () { go(n, true); start(); }); })(i);
                        dotsBox.appendChild(dot);
                        dots.push(dot);
                    }
                }
                if (cards.length < 2) {
                    if (nav) nav.style.display = 'none';
                    if (prev) prev.style.display = 'none';
                    if (next) next.style.display = 'none';
                }
                if (prev) prev.addEventListener('click', function () { go(index - 1, true); start(); });
                if (next) next.addEventListener('click', function () { go(index + 1, true); start(); });
                box.addEventListener('pointerenter', stop);
                box.addEventListener('pointerleave', start);
                box.addEventListener('focusin', stop);
                box.addEventListener('focusout', start);
                track.addEventListener('scroll', function () {
                    var step = cardStep();
                    var cur = Math.round(track.scrollLeft / step);
                    if (cur !== index && cur >= 0 && cur < cards.length) {
                        index = cur;
                        for (var d = 0; d < dots.length; d++) dots[d].classList.toggle('is-active', d === index);
                    }
                }, { passive: true });
                start();
            })(boxes[b]);
        }
    }

    function initTheme(root) {
        syncNavHighlight();
        syncShellLayout(root);
        initHomeHotWords(root);
        initRailDrawer(root);
        initReload(root);
        initSafeBack(root);
        initEpsExpand(root);
        initInfoPanel(root);
        restoreGuestHistory(root);
        initHistClear(root);
        loadHistFromApi(root);
        initHistFilter(root);
        initHistManage(root);
        initAddress(root);
        initPrepare(root);
        loadFavsFromApi(root);
        initFavsFilter(root);
        initFavsManage(root);
        initSessFilter(root);
        initDynamicsSessions(root);
        initInvite(root);
        initToggles(root);
        initLocalPlaylistConfirm(root);
        initThemeToggle(root);
        initSettingsPanel(root);
        initRailCollapse(root);
        initRailTabs(root);
        initSectionArrows(root);
        initHomeLazySections(root);
        initLogin(root);
        initEditProfile(root);
        initLogoutClear(root);
        initCal(root);
        if (typeof window.kanjuInitCalendar === 'function') window.kanjuInitCalendar(root);
        initGuestPersona(root);
        initRailData(root);
        initPlaylistFavMeta();
        initContinueWatching(root);
        initAgeGate(root);
        initMidnight(root);
        initMidnightEntryTabReset();
        initMidnightRuntimeGate(root);
        initRailActions(root);
        initComposerMenu(root);
        initAiChatWdLinks(root);
        initComposerQuota(root);
        initRailQuota(root);
        initRailPoints(root);
        initSuggestChips(root);
        initSearchHub(root);
        initSearchRateGuard(root);
        initShareExtras(root);
        initHomeReveal(root);
        initPager(root);
        initFilters(root);
        initInfiniteScroll(root);
        initPlMore(root);
        initEpsTab(root);
        var recRoot = root || document;
        hydrateRecCarouselVods(recRoot).then(function () { initRecCarousel(recRoot); });
        /* cast off */ initAdFlip(root); initQuickMenu(root);
        initBottomAds();
        initDoubleAds();
        initTalkFeedbackPanels(root);
        initTalkComments(root);
        initTabs(root);
        initChansStream(root);
        insertHomeBanner1AfterEveryThird();
        initAisResults(root);

        // 报错可读性：图片加载失败时标记出来，便于排查（不改变版式）
        var imgs = (root || document).querySelectorAll('img:not([data-k-bound])');
        for (var i = 0; i < imgs.length; i++) {
            var img = imgs[i];
            img.setAttribute('data-k-bound', '1');
            img.addEventListener('error', function () {
                this.setAttribute('data-k-img-error', '1');
            });
        }
    }

    /** 埋点（裁定：boost 跳转需在 afterSwap 上报；这里只做主题侧钩子，不引第三方 SDK） */
    function trackPageView(url) {
        // 站点自身的埋点由平台脚本负责；主题侧只派发一个事件，便于对接
        try {
            window.dispatchEvent(new CustomEvent('kanju:pageview', {
                detail: { url: url || window.location.href, at: Date.now() }
            }));
        } catch (e) { /* 老浏览器忽略 */ }
    }

    /** 收藏回家地址提醒：域名由脚本填（取当前访问域名，永远正确），复制走剪贴板。
        首页自动弹一次（sessionStorage 记标记，不反复打扰）；左栏琥珀条点击也能再打开。 */
    /** 复制时用完整 origin（可点开），显示时用裸域名（参照展示的是 kanju4.com 这种） */
    function addressOrigin() { return window.location.origin; }
    function addressHost() { return window.location.hostname; }

    function copyAddress() {
        var text = addressOrigin();
        var done = function () { window.alert(window.__kanjuT('addr_copied')); };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(done, function () {
                window.prompt(window.__kanjuLabel ? window.__kanjuLabel('addr_copy_prompt', '复制地址') : '复制地址', text);
            });
        } else {
            window.prompt(window.__kanjuLabel ? window.__kanjuLabel('addr_copy_prompt', '复制地址') : '复制地址', text);
        }
    }

    function initAddress(root) {
        var scope = root || document;
        var host = scope.querySelector('[data-k-addr-host]');
        if (host && !host.hasAttribute('data-k-bound')) {
            host.setAttribute('data-k-bound', '1');
            host.textContent = addressHost();
        }
        var btns = scope.querySelectorAll('[data-k-copy-addr]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', copyAddress);
        }
    }


    /** /playlists/share-code 等页：模板声明 data-k-auto-ov → 入页自动打开对应弹层 */
    function maybeOpenAutoOverlay() {
        var host = document.querySelector('[data-k-auto-ov]');
        if (!host) return;
        var name = host.getAttribute('data-k-auto-ov');
        if (!name) return;
        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
        // 已开则跳过；延迟一帧让 overlay.js / 布局先落定
        if (window.kanjuOverlay.isOpen && window.kanjuOverlay.isOpen()) return;
        setTimeout(function () {
            if (window.kanjuOverlay && !window.kanjuOverlay.isOpen()) {
                window.kanjuOverlay.open(name);
            }
        }, 40);
    }

    /** 会员页回跳：只认站内 /user/*，避免 open redirect。 */
    function safeAuthReturnUrl() {
        function ok(path) {
            path = String(path || '').split('?')[0].split('#')[0];
            if (!path || path.charAt(0) !== '/' || path.indexOf('//') !== -1) return '';
            if (path.indexOf('/user/') !== 0) return '';
            if (/^\/user\/(login|reg|logout|ajax_login)(\/|$)/.test(path)) return '';
            // kanju 没有 user/index 会员中心模板；继续回这里会落到 ThemeRenderer 的 JSON 兜底。
            if (path === '/user/index') return '/';
            return path;
        }
        try {
            var q = new URLSearchParams(window.location.search || '');
            var fromQ = ok(q.get('redirect') || '');
            if (fromQ) return fromQ;
        } catch (e0) { /* ignore */ }
        try {
            var fromS = ok(sessionStorage.getItem('__kanjuAuthNext') || '');
            if (fromS) {
                sessionStorage.removeItem('__kanjuAuthNext');
                return fromS;
            }
        } catch (e1) { /* ignore */ }
        return '/';
    }

    /** 推广链接落在首页时，把 invite_code / uid 带进注册弹层并从 URL 去掉，避免刷新反复弹。 */
    function inviteSeedFromUrl() {
        try {
            var q = new URLSearchParams(window.location.search || '');
            var code = String(q.get('invite_code') || '').trim().toUpperCase();
            var uid = String(q.get('uid') || '').trim();
            // v10 码可含 L、0、1；超长邀请码不能静默退回 UID，以免绑定错误邀请人。
            if (Array.from(code).length > 20) return { code: '', uid: '' };
            if (!/^[1-9]\d{0,9}$/.test(uid)) uid = '';
            return { code: code, uid: uid };
        } catch (e) {
            return { code: '', uid: '' };
        }
    }

    function prefillLoginInvite(seed) {
        var form = document.querySelector('[data-k-login-form]');
        if (!form) return;
        var codeEl = form.querySelector('input[name=invite_code]');
        var uidEl = form.querySelector('[data-k-login-invite-uid]');
        var details = form.querySelector('[data-k-invite-details]');
        if (codeEl && seed.code && !String(codeEl.value || '').trim()) codeEl.value = seed.code;
        if (uidEl && seed.uid && (!String(uidEl.value || '').trim() || uidEl.value === '0')) uidEl.value = seed.uid;
        if (details && (seed.code || seed.uid)) details.open = true;
    }

    function stripInviteQuery() {
        try {
            var u = new URL(window.location.href);
            if (!u.searchParams.has('invite_code') && !u.searchParams.has('uid')) return;
            u.searchParams.delete('invite_code');
            u.searchParams.delete('uid');
            var qs = u.searchParams.toString();
            window.history.replaceState(window.history.state, '', u.pathname + (qs ? '?' + qs : '') + u.hash);
        } catch (e) { /* 老浏览器忽略 */ }
    }

    function maybeOpenInviteRegister() {
        var seed = inviteSeedFromUrl();
        if (!seed.code && !seed.uid) return;
        prefillLoginInvite(seed);

        // /user/reg 由 maybeOpenAuthGate() 打开注册 tab；这里只负责首页落点。
        if (document.querySelector('[data-k-auth-gate]')) {
            stripInviteQuery();
            return;
        }
        var path = window.location.pathname || '/';
        if (path !== '/' && path !== '') return;
        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;

        setTimeout(function () {
            if (!window.kanjuOverlay || (window.kanjuOverlay.isOpen && window.kanjuOverlay.isOpen())) return;
            openLoginOverlay('register');
            stripInviteQuery();
        }, 60);
    }

    /** 点会员链时记下目标：Bearer 在本地、页面 Cookie 缺/过期时门闸可回跳。 */
    function rememberAuthNextFromClick(ev) {
        var t = ev.target;
        if (!t || !t.closest) return;
        var a = t.closest('a[href]');
        if (!a) return;
        var href = a.getAttribute('href') || '';
        if (href.charAt(0) !== '/') return;
        var path = href.split('?')[0].split('#')[0];
        if (path.indexOf('/user/') !== 0) return;
        if (/^\/user\/(login|reg|logout|ajax_login)(\/|$)/.test(path)) return;
        try { sessionStorage.setItem('__kanjuAuthNext', path); } catch (e) { /* ignore */ }
    }

    /**
     * 壳层已有 Bearer（localStorage / mac_user_token），但整页进了 /user/login 闸门：
     * 常见于页面 Cookie 过期、共享页缓存游客 SSR、htmx 跟随 302 换入闸门后
     * syncShellLayout 仍把 data-k-auth 标成 user——旧逻辑会直接 return，卡在「打开登录」。
     */
    function recoverAuthGateWithToken(tok, mode) {
        if (window.__kanjuAuthGateRecovering) return;
        window.__kanjuAuthGateRecovering = true;
        window.__kanjuBearer = tok;
        setMacUserToken(tok, 30 * 86400);
        var next = safeAuthReturnUrl();
        fetchMeAndApplyAuth().then(function () {
            try { sessionStorage.removeItem('__kanjuAuthNext'); } catch (e) { /* ignore */ }
            window.location.replace(next);
        }).catch(function (err) {
            window.__kanjuAuthGateRecovering = false;
            // 仅 401 才当游客并清 token；临时故障保留 token，只弹登录层兜底
            if (isAuthRejected(err)) {
                setMacUserToken('', 0);
                window.__kanjuBearer = '';
                document.documentElement.setAttribute('data-k-auth', 'guest');
            }
            if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
            openLoginOverlay(mode === 'register' ? 'register' : 'login');
        });
    }

    /** /user/login|/user/reg 闸门：留在 kanju 壳内自动打开登录弹层（注册直链切 register tab）。
        关闭弹层且仍为游客时回首页，避免只剩空闸门页。不覆盖 overlays 表单。 */
    function maybeOpenAuthGate() {
        var gate = document.querySelector('[data-k-auth-gate]');
        if (!gate) return;
        var mode = gate.getAttribute('data-k-auth-gate');
        if (mode !== 'login' && mode !== 'register') return;

        var tok = window.__kanjuBearer || getMacUserToken();
        if (tok) {
            recoverAuthGateWithToken(tok, mode);
            return;
        }

        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
        if (window.kanjuOverlay.isOpen && window.kanjuOverlay.isOpen()) return;

        var seenOpen = false;
        var obs = new MutationObserver(function () {
            var open = document.body.getAttribute('data-k-ov-open');
            if (open === 'login') { seenOpen = true; return; }
            if (!seenOpen) return;
            obs.disconnect();
            if (document.documentElement.getAttribute('data-k-auth') === 'user' || window.__kanjuBearer || getMacUserToken()) return;
            var path = window.location.pathname || '';
            if (path.indexOf('/user/login') === 0 || path.indexOf('/user/reg') === 0 || path.indexOf('/user/ajax_login') === 0) {
                window.location.replace('/');
            }
        });
        obs.observe(document.body, { attributes: true, attributeFilter: ['data-k-ov-open'] });

        setTimeout(function () {
            if (!window.kanjuOverlay || window.kanjuOverlay.isOpen()) return;
            if (window.__kanjuBearer || getMacUserToken()) {
                recoverAuthGateWithToken(window.__kanjuBearer || getMacUserToken(), mode);
                return;
            }
            openLoginOverlay(mode);
        }, 40);
    }

    /** 首页且本会话没弹过 → 打开提醒 */
    function maybeShowAddressReminder() {
        if (window.location.pathname !== '/') return;
        // 邀请链接带着明确的注册动作，优先打开注册弹层；地址提醒不能抢占弹层，
        // 否则 maybeOpenInviteRegister() 会因“已有弹层”直接跳过。
        var inviteSeed = inviteSeedFromUrl();
        if (inviteSeed.code || inviteSeed.uid) return;
        // **只在登录态弹**：参照的普通 home 基线里没有这个弹层，只有登录态 home 才有
        // （实测教训：一开始写成"所有访客都弹"，home 由 6.07% 恶化到 19.81%、
        //  home-mobile 由 11.10% 恶化到 25.09%）。
        if (document.documentElement.getAttribute('data-k-auth') !== 'user') return;
        try {
            if (window.sessionStorage.getItem('__kanjuAddrShown') === '1') return;
            window.sessionStorage.setItem('__kanjuAddrShown', '1');
        } catch (e) { /* 隐私模式忽略 */ }
        // 走弹层系统（overlay.js 暴露了 window.kanjuOverlay）：它管历史标记、Esc、
        // 遮罩关闭 —— 自己置 hidden 会绕开那套状态，导致关不掉或残留标记。
        if (window.kanjuOverlay && typeof window.kanjuOverlay.open === 'function') {
            window.kanjuOverlay.open('address');
        }
    }

    /** 游客 AI 会话：与插件 API 对齐的 X-Client-Id（见 kanju-backend-apis §2.1）。 */
    function kanjuClientId() {
        var k = 'kanju_client_id';
        function syncCookie(id) {
            try {
                document.cookie = k + '=' + encodeURIComponent(id) + '; path=/; max-age=31536000; SameSite=Lax';
            } catch (e) { /* ignore */ }
        }
        try {
            var v = localStorage.getItem(k);
            if (v && /^[A-Za-z0-9_-]{8,36}$/.test(v)) {
                syncCookie(v);
                return v;
            }
            v = 'k' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36).slice(-4);
            localStorage.setItem(k, v);
            syncCookie(v);
            return v;
        } catch (e) {
            return 'kguest' + String(Math.random()).slice(2, 12);
        }
    }
    window.kanjuClientId = kanjuClientId;

    /** 左栏列表对接：历史/收藏/AI 会话均走 API；失败静默保留空态。 */

    /** 游客昵称：对齐源站 app-side-menu-host
     *  localStorage key `movie-search:guest-nickname`
     *  格式：adj(2字) + noun + 4位数字，如 山岚小星星0291
     *  仅游客；登录态不动。头像用昵称首字 + 色相哈希（无精灵图资源时的等价呈现）。 */
    function initGuestPersona(root) {
        if (window.__kanjuBearer) return;
        if (document.documentElement.getAttribute('data-k-auth') === 'user') return;
        var KEY = 'movie-search:guest-nickname';
        var ADJ = ["清风","星河","晨光","山岚","松影","海盐","月白","青柠","暖阳","雨声","晚霞","银杏","飞鸟","远山","溪流","云朵","春风","夏雨","秋叶","冬雪","晴空","微风","朝露","暮色","星光","月影","云海","花火","青山","绿野","蓝鲸","白露","小满","谷雨","惊蛰","初晴","半夏","清欢","安然","悠然","自在","从容","宁静","明朗","温柔","热忱","元气","幸运","开心","美好","轻盈","闪耀","灿烂","明月","繁星","清晨","日暮","长空","林间","湖畔","原野","南风","北辰","新雨"];
        var NOUN = ["旅人","观众","影迷","听风者","拾光者","漫游者","追光者","行者","来客","云雀","星尘","木棉","青鸟","萤火","海鸥","纸鸢","看客","剧迷","观影者","收藏家","故事家","旅行者","探索者","追剧人","放映员","梦想家","小太阳","小星星","蒲公英","向日葵","满天星","四叶草","风铃","海棠","茉莉","桂花","松果","小鹿","小熊","企鹅","海豚","鲸鱼","山雀","燕子","雨燕","白鸽","锦鲤","灯塔","帆船","岛屿","森林","橘猫","白兔","星球","月亮","云舟","书签","胶片","银幕","剧场","片场","时光","光影","故事"];
        function randBytes(n) {
            var a = new Uint8Array(n);
            if (window.crypto && window.crypto.getRandomValues) window.crypto.getRandomValues(a);
            else for (var i = 0; i < n; i++) a[i] = Math.floor(Math.random() * 256);
            return a;
        }
        function genName() {
            var s = randBytes(4);
            var a = ADJ[s[0] % ADJ.length];
            var b = NOUN[s[1] % NOUN.length];
            var num = (((s[2] << 8) | s[3]) % 10000).toString().padStart(4, '0');
            return a + b + num;
        }
        function valid(n) {
            n = (n || '').trim();
            if (!n || n.length < 2 || n.length > 32) return '';
            if (/^(看剧AI|AI Movie)/.test(n)) return '';
            return n;
        }
        var nick = '';
        try { nick = valid(window.localStorage.getItem(KEY)); } catch (e) {}
        if (!nick) {
            nick = genName();
            try { window.localStorage.setItem(KEY, nick); } catch (e) {}
        }
        var scope = root || document;
        var names = scope.querySelectorAll('[data-k-name]');
        for (var i = 0; i < names.length; i++) {
            // 仅替换仍是默认「游客账号」或空的节点，避免覆盖登录态残留
            var cur = (names[i].textContent || '').trim();
            if (!cur || cur === '游客账号' || cur === 'Guest' || names[i].getAttribute('data-k-guest-nick') === '1') {
                names[i].textContent = nick;
                names[i].setAttribute('data-k-guest-nick', '1');
            }
        }
        var avatars = scope.querySelectorAll('[data-k-avatar]');
        var hue = 0;
        for (var j = 0; j < nick.length; j++) hue = (hue * 33 + nick.charCodeAt(j)) % 360;
        for (var k = 0; k < avatars.length; k++) {
            var av = avatars[k];
            if (av.getAttribute('data-k-guest-av') === '1' || av.getAttribute('data-k-user-av') === '1') continue;
            av.setAttribute('data-k-guest-av', '1');
            av.setAttribute('aria-label', nick);
            av.style.background = 'linear-gradient(135deg, hsl(' + hue + ' 55% 42%), hsl(' + ((hue + 40) % 360) + ' 50% 28%))';
            av.style.borderColor = 'hsla(' + hue + ' 50% 60% / 45%)';
            av.style.color = '#e8fffb';
            av.textContent = nick.charAt(0);
        }
    }

    function initRailData(root) {
        var bearer = ensureBearer();
        var isUser = document.documentElement.getAttribute('data-k-auth') === 'user';

        var nameCache = {};
        try { nameCache = JSON.parse(window.sessionStorage.getItem('__kanjuVodNames') || '{}'); } catch (e) {}

        function esc(t) { var d = document.createElement('span'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
        function fmtTime(iso) {
            var m = /^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})/.exec(iso || '');
            return m ? m[2] + '-' + m[3] + ' ' + m[4] + ':' + m[5] : '';
        }
        function fmtDuration(sec) {
            var n = Math.max(0, parseInt(sec, 10) || 0);
            var m = Math.floor(n / 60);
            var s = n % 60;
            return m + ':' + (s < 10 ? '0' : '') + s;
        }
        function railPlayMeta(it, pct) {
            var parts = [];
            var nid = it.nid > 0 ? it.nid : 0;
            // 单集/电影不硬塞「第1集」（对齐 PB / 继续观看）
            if (nid > 1) {
                parts.push(window.__kanjuLabel
                    ? window.__kanjuLabel('rail_ep_n', '第{n}集').replace('{n}', String(nid))
                    : ('第' + nid + '集'));
            }
            if (it.position > 0) parts.push(fmtDuration(it.position));
            if (pct > 0) parts.push(pct + '%');
            return parts.length ? parts.join(' · ') : fmtTime(it.created_at);
        }
        function vodName(rid) {
            if (nameCache[rid]) return Promise.resolve(nameCache[rid]);
            return fetch('/api/vods/' + encodeURIComponent(rid))
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = j && j.data ? j.data : {};
                    var v = { name: d.name || d.name_fallback || ('#' + rid), pic: d.pic || d.pic_thumb || '' };
                    nameCache[rid] = v;
                    try { window.sessionStorage.setItem('__kanjuVodNames', JSON.stringify(nameCache)); } catch (e) {}
                    return v;
                }).catch(function () { return { name: '#' + rid, pic: '' }; });
        }

        function fillList(type, holderSel, countSel) {
            var holder = document.querySelector(holderSel);
            var countEl = document.querySelector(countSel);
            if (!holder && !countEl) return;
            var url = type === '4' ? '/api/user/play-history-preview' : '/api/user/records?type=' + type;
            fetch(url, {
                headers: { 'Authorization': 'Bearer ' + bearer }, credentials: 'same-origin'
            }).then(function (r) {
                if (!r.ok) throw new Error(r.status === 401 ? 'login_required' : 'act_failed');
                return r.json();
            }).then(function (j) {
                if (bearer !== ensureBearer()) return;
                if (!j || j.status !== 'ok') throw new Error('act_failed');
                var d = j.data;
                var total = type === '4' ? d.total : d.pagination.total;
                if (countEl) countEl.textContent = String(total);
                var items = d.items.slice(0, 3);
                if (!holder) return;
                if (!items.length) {
                    var emptyKey = type === '2' ? 'rail_empty_favs' : 'rail_empty_hist';
                    var emptyFb = type === '2' ? '暂无收藏' : '暂无播放历史';
                    var emptyTxt = window.__kanjuLabel
                        ? window.__kanjuLabel(emptyKey, emptyFb)
                        : emptyFb;
                    holder.className = 'k-rail-list';
                    holder.innerHTML = '<div class="k-rail-empty"><i class="k-rail-empty__bar" aria-hidden="true"></i><p>'
                        + emptyTxt + '</p></div>';
                    return;
                }
                return Promise.all(items.map(function (it) { return vodName(it.rid).then(function (v) { return { it: it, v: v }; }); }))
                .then(function (rows) {
                    if (bearer !== ensureBearer()) return;
                    var html = rows.map(function (row) {
                        var it = row.it, v = row.v;
                        var pct = it.duration > 0 ? it.percent : 0;
                        var sid = it.sid > 0 ? it.sid : 1;
                        var nid = it.nid > 0 ? it.nid : 1;
                        var meta = type === '4' ? railPlayMeta(it, pct) : fmtTime(it.created_at);
                        return '<a class="k-rail-row" href="' + kanjuContentPath('/play/' + it.rid + '/' + sid + '/' + nid) + '">'
                            + (v.pic ? '<img class="k-rail-row__pic k-rail-row__pic--vert" src="' + esc(v.pic) + '" alt="" loading="lazy">' : '')
                            + '<span class="k-rail-row__text"><strong>' + esc(v.name) + '</strong>'
                            + '<em>' + esc(meta) + '</em></span></a>';
                    }).join('');
                    holder.className = 'k-rail-list';
                    holder.innerHTML = html;
                });
            }).catch(function (err) {
                if (type !== '4' || bearer !== ensureBearer()) return;
                if (countEl) countEl.textContent = '—';
                if (holder) holder.textContent = window.__kanjuT(err.message === 'login_required' ? 'login_required' : 'act_failed');
            });
        }

        function fillSessions() {
            var countEl = document.querySelector('[data-k-count-sessions]');
            if (!countEl) return;
            // ：会话不落库（AI 关闭或 responses_enabled 关闭）时不拉 /api/ai/threads
            if (document.documentElement.getAttribute('data-k-ai-sess') === '0') return;
            if (isUser && !bearer) return;
            var headers = { 'Accept': 'application/json', 'X-Client-Id': kanjuClientId() };
            if (bearer) headers.Authorization = 'Bearer ' + bearer;
            fetch('/api/ai/threads', {
                headers: headers,
                credentials: 'same-origin'
            }).then(function (r) { return r.json(); }).then(function (j) {
                if (!j || j.status !== 'ok') return;
                var list = (j.data && j.data.items) || [];
                countEl.textContent = String(list.length);
            }).catch(function () { /* 保留 0 */ });
        }

        if (!document.body.hasAttribute('data-k-raildata')) {
            document.body.setAttribute('data-k-raildata', '1');
            if (isUser && bearer) {
                fillList('4', '[data-k-history]', '[data-k-count-history]');
                fillList('2', '[data-k-favs]', '[data-k-count-favs]');
                initNotifyUnread();
            }
            fillSessions();
        } else if (isUser && bearer && root && root.querySelector('[data-k-hist-page]')) {
            // htmx 只换主区；进入历史页时不要沿用播放前侧栏的数字。
            fillList('4', '[data-k-history]', '[data-k-count-history]');
        }
    }

    /** G17：登录态拉未读数，点亮侧栏铃铛 data-k-dot */
    function initNotifyUnread() {
        var bearer = ensureBearer();
        if (!bearer) return;
        fetch('/api/notifications/unread-count', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var n = (j && j.data && typeof j.data.unread === 'number') ? j.data.unread : 0;
            document.querySelectorAll('[data-k-action="notify"]').forEach(function (el) {
                if (n > 0) el.setAttribute('data-k-dot', '1');
                else el.removeAttribute('data-k-dot');
                el.setAttribute('data-k-notify-unread', String(n));
            });
        }).catch(function () { /* 静默 */ });
    }

    var notifyPanelLoaded = false;

    function notifyPreviewText(raw, maxLen) {
        var s = String(raw || '').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
        if (!s) return '';
        var n = maxLen || 120;
        if (s.length <= n) return s;
        return s.slice(0, n) + '…';
    }

    /** 兑换成功等商城通知仅展示，不跳转兑换记录。 */
    function notifyRowIsNavigable(row) {
        if (row.kind !== 'notification') {
            var ah = String(row.href || '').trim();
            return ah !== '' && ah !== '/user/notify';
        }
        var tp = String(row.type || '').trim();
        if (tp === 'trade.order' || tp === 'trade.vip' || tp === 'points.register') return false;
        var href = String(row.href || '').trim();
        if (!href) return false;
        if (/\/user\/mall-orders(?:[?#]|$)/i.test(href)) return false;
        return true;
    }

    function notifyRowHtml(row) {
        var cls = row.unread ? ' k-notify-row--unread' : '';
        var preview = notifyPreviewText(row.body, 120);
        var title = notifyPreviewText(row.title, 80) || window.__kanjuT('notify_untitled');
        var inner = '<strong>' + String(title).replace(/</g, '&lt;') + '</strong>'
            + (preview ? '<span class="k-notify-row__body">' + String(preview).replace(/</g, '&lt;') + '</span>' : '');
        if (notifyRowIsNavigable(row)) {
            return '<a class="k-notify-row' + cls + '" href="' + String(row.href).replace(/"/g, '&quot;') + '" data-k-ov-nav>'
                + inner + '</a>';
        }
        return '<div class="k-notify-row' + cls + '" role="listitem">' + inner + '</div>';
    }

    function setNotifyPanelEmpty(panel, isEmpty) {
        if (!panel) return;
        var list = panel.querySelector('[data-k-notify-list]');
        var empty = panel.querySelector('[data-k-notify-empty]');
        if (list) list.hidden = !!isEmpty;
        if (empty) empty.hidden = !isEmpty;
    }

    function openNotifyPanel() {
        if (!ensureBearer()) {
            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
            return;
        }
        if (window.kanjuOverlay) window.kanjuOverlay.open('notify');
        loadNotifyPanel();
    }

    function loadNotifyPanel() {
        var panel = document.querySelector('[data-k-ov="notify"]');
        if (!panel) return;
        var list = panel.querySelector('[data-k-notify-list]');
        var empty = panel.querySelector('[data-k-notify-empty]');
        var bearer = ensureBearer();
        if (!bearer) return;
        if (notifyPanelLoaded && list && list.children.length) {
            setNotifyPanelEmpty(panel, false);
            return;
        }
        if (list) list.innerHTML = '';
        setNotifyPanelEmpty(panel, true);
        var headers = { Accept: 'application/json', Authorization: 'Bearer ' + bearer };
        Promise.all([
            fetch('/api/plugins/kanjutheme/announcements/manifest', { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then(function (r) { return r.json(); }).catch(function () { return null; }),
            fetch('/api/notifications?page=1&per_page=15', { credentials: 'same-origin', headers: headers }).then(function (r) { return r.json(); }).catch(function () { return null; })
        ]).then(function (res) {
            var manifest = res[0];
            var notes = res[1];
            var rows = [];
            var ann = (manifest && manifest.data && manifest.data.items) || [];
            for (var a = 0; a < ann.length; a++) {
                var ai = ann[a];
                rows.push({
                    title: ai.title || ai.name || window.__kanjuT('notify_untitled'),
                    body: ai.summary || ai.body || '',
                    href: ai.url || ai.link || '/user/notify',
                    unread: true,
                    kind: 'announcement'
                });
            }
            var items = (notes && notes.data && notes.data.items) || (notes && notes.data) || [];
            if (Array.isArray(items)) {
                for (var i = 0; i < items.length; i++) {
                    var it = items[i];
                    rows.push({
                        title: it.title || it.subject || window.__kanjuT('notify_untitled'),
                        body: it.summary || it.content || it.body || '',
                        href: it.link || it.url || '/user/notify',
                        unread: !it.read_at && it.is_read !== true,
                        kind: 'notification',
                        type: it.type || '',
                        id: it.id
                    });
                }
            }
            if (!list) return;
            if (!rows.length) {
                setNotifyPanelEmpty(panel, true);
                return;
            }
            setNotifyPanelEmpty(panel, false);
            list.innerHTML = rows.slice(0, 20).map(notifyRowHtml).join('');
            notifyPanelLoaded = true;
            initNotifyUnread();
        });
    }

    /** 强制重拉侧栏历史/收藏（收藏写入后调用）。 */
    function refreshRailData() {
        document.body.removeAttribute('data-k-raildata');
        initRailData();
    }
    window.kanjuRefreshRail = refreshRailData;

    /** 片单页「我的收藏」卡：计数与 API type=2 对齐。 */
    function initPlaylistFavMeta() {
        var countEl = document.querySelector('[data-k-pl-fav-count]');
        if (!countEl) return;
        var bearer = ensureBearer();
        if (!bearer) return;
        fetch('/api/user/records?type=2&per_page=1', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var pag = (j && j.data && j.data.pagination) ? j.data.pagination : {};
            if (typeof pag.total === 'number') countEl.textContent = String(pag.total);
        }).catch(function () {});
    }

    /** 首页「继续观看」：对照源站 movie-resume。
        GET /api/user/records?type=4&hide_finished=1；按 rid 补查片名/封面。
        无条目时保持 data-k-resume-sec[hidden]（不造假进度）。 */
    function initContinueWatching(root) {
        var scope = root || document;
        var sec = scope.querySelector('[data-k-resume-sec]');
        if (!sec) return;
        var bearer = window.__kanjuBearer;
        if (!bearer) {
            try {
                var tok = (typeof getMacUserToken === 'function') ? getMacUserToken() : '';
                if (tok) { window.__kanjuBearer = tok; bearer = tok; }
            } catch (e) {}
        }
        if (!bearer) {
            /* 游客：保持 hidden，不造假进度 */
            sec.hidden = true;
            return;
        }
        if (sec.getAttribute('data-k-resume-loading') === '1') return;
        sec.setAttribute('data-k-resume-loading', '1');

        var nameCache = {};
        try { nameCache = JSON.parse(window.sessionStorage.getItem('__kanjuVodNames') || '{}'); } catch (e) {}

        function esc(t) {
            var d = document.createElement('span');
            d.textContent = t == null ? '' : String(t);
            return d.innerHTML;
        }
        function fmtPos(sec) {
            sec = Math.max(0, parseInt(sec, 10) || 0);
            if (sec <= 0) return '刚开始';
            var m = Math.floor(sec / 60);
            var s = sec % 60;
            return m + ':' + (s < 10 ? '0' : '') + s;
        }
        function vodMeta(rid) {
            if (nameCache[rid]) return Promise.resolve(nameCache[rid]);
            return fetch('/api/vods/' + encodeURIComponent(rid))
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = j && j.data ? j.data : {};
                    var v = {
                        name: d.name || d.name_fallback || ('#' + rid),
                        pic: d.pic || d.pic_thumb || d.pic_slide || ''
                    };
                    nameCache[rid] = v;
                    try { window.sessionStorage.setItem('__kanjuVodNames', JSON.stringify(nameCache)); } catch (e) {}
                    return v;
                }).catch(function () { return { name: '#' + rid, pic: '' }; });
        }

        var rail = sec.querySelector('[data-k-resume]');
        // 多取几行再按片合并（同 /user/plays 的 mid:rid），否则不同 sid 会各占一张卡
        fetch('/api/user/records?type=4&hide_finished=1&per_page=30', {
            headers: { 'Authorization': 'Bearer ' + bearer, 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var d = j && j.data ? j.data : {};
            var seen = {};
            var items = [];
            (d.items || []).forEach(function (it) {
                if (!it || !it.rid || it.finished === true) return;
                var mid = parseInt(it.mid, 10) || 1;
                var key = mid + ':' + it.rid;
                if (seen[key]) return;
                seen[key] = 1;
                items.push(it);
            });
            items = items.slice(0, 6);
            if (!items.length) {
                sec.hidden = true;
                if (rail) { rail.hidden = true; rail.innerHTML = ''; }
                return;
            }
            return Promise.all(items.map(function (it) {
                return vodMeta(it.rid).then(function (v) { return { it: it, v: v }; });
            })).then(function (rows) {
                if (!rail) return;
                var html = rows.map(function (row) {
                    var it = row.it, v = row.v;
                    var sid = it.sid || 1;
                    var nid = it.nid || 1;
                    var pct = (typeof it.percent === 'number') ? it.percent
                        : (it.duration > 0 ? Math.min(100, Math.floor((it.position || 0) * 100 / it.duration)) : 0);
                    // 对齐 PB：只有明确多集语义时才标「第N集」（nid>1）；电影/单集不硬塞第1集
                    var ep = nid > 1 ? ('第' + nid + '集 · 上次看到') : '上次看到';
                    var time = fmtPos(it.position || 0);
                    var href = '/play/' + encodeURIComponent(it.rid) + '/' + sid + '/' + nid;
                    var pic = v.pic || '';
                    return '<a class="k-resume__card" role="listitem" href="' + href + '" title="' + esc(v.name) + '">'
                        + (pic
                            ? '<img class="k-resume__img" src="' + esc(pic) + '" alt="" loading="lazy" decoding="async">'
                            : '<img class="k-resume__img" src="' + (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg" alt="" loading="lazy">')
                        + '<span class="k-resume__shade" aria-hidden="true"></span>'
                        + '<span class="k-resume__panel">'
                        +   '<span class="k-resume__copy">'
                        +     '<strong class="k-resume__name">' + esc(v.name) + '</strong>'
                        +     '<em class="k-resume__ep">' + esc(ep) + '</em>'
                        +   '</span>'
                        +   '<span class="k-resume__prog">'
                        +     '<span class="k-resume__prog-meta"><span>' + esc(time) + '</span><span>' + pct + '%</span></span>'
                        +     '<span class="k-resume__bar" aria-hidden="true"><i style="width:' + pct + '%"></i></span>'
                        +   '</span>'
                        + '</span></a>';
                }).join('');
                rail.innerHTML = html;
                rail.hidden = false;
                sec.hidden = false;
                // 新卡入轨后让箭头绑定扫到（若他轨已改箭头逻辑，此处只清标记让其重绑）
                rail.removeAttribute('data-k-arrow-bound');
            });
        }).catch(function () {
            /* 静默：失败不露破版空壳 */
            sec.hidden = true;
        }).then(function () {
            sec.removeAttribute('data-k-resume-loading');
        });
    }


    /** 午夜剧场三态门：运行时按 Bearer + 年龄 cookie 切 login/age/app。
        服务端只渲染统一骨架，避免 CDN 缓存把某一种登录态写死给所有访客。
        @param {'login'|'age'|'app'} state
        @param {Document|Element} [root]
     */
    function applyMidnightState(state, root) {
        var scope = root || document;
        var shell = (scope.matches && scope.matches('.k-midnight-shell[data-k-mid-runtime]'))
            ? scope
            : (scope.querySelector ? scope.querySelector('.k-midnight-shell[data-k-mid-runtime]') : null);
        if (!shell) return;
        var blocks = shell.querySelectorAll('[data-k-mid-state]');
        for (var i = 0; i < blocks.length; i++) {
            blocks[i].hidden = blocks[i].getAttribute('data-k-mid-state') !== state;
        }
        shell.classList.toggle('is-app', state === 'app');
        var appOnly = shell.querySelectorAll('[data-k-mid-app-only]');
        var feedTabOn = !!shell.querySelector('[data-k-mid-tab="feed"].is-active');
        for (var j = 0; j < appOnly.length; j++) {
            var el = appOnly[j];
            /* 「最新」排序只在动态 tab；进 app 默认片单时勿被 app-only 一刀切显示 */
            if (el.hasAttribute('data-k-mid-feed-sort')) {
                el.hidden = state !== 'app' || !feedTabOn;
            } else {
                el.hidden = state !== 'app';
            }
        }
    }

    /** 运行时判态入口（initTheme 内调用，覆盖首屏与 htmx afterSwap）。
        无 Bearer → login；有 Bearer → /api/auth/me 确认，再按 k_midnight_ok cookie 选 age/app；
        me 失败按无登录收敛（不误放）。 */
    function initMidnightRuntimeGate(root) {
        var scope = root || document;
        if (!scope.querySelector || !scope.querySelector('.k-midnight-shell[data-k-mid-runtime]')) return;
        if (!window.__kanjuBearer) {
            var tok = getMacUserToken();
            if (tok) window.__kanjuBearer = tok;
        }
        var agreed = cookieGet('k_midnight_ok') === '1';
        if (!window.__kanjuBearer) {
            applyMidnightState('login', scope);
            return;
        }
        applyMidnightState(agreed ? 'app' : 'age', scope);
        fetchMeAndApplyAuth().then(function () {
            applyMidnightState(agreed ? 'app' : 'age', scope);
        }).catch(function () {
            applyMidnightState('login', scope);
        });
    }

    /** 午夜剧场 18+ 确认：种 cookie（180 天）后前端直接切到 app 态，
        不再整页刷新 —— CDN 缓存会把刷新打回登录门。 */
    function initAgeGate(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-age-yes]');
        for (var i = 0; i < btns.length; i++) {
            var btn = btns[i];
            if (btn.hasAttribute('data-k-bound')) continue;
            btn.setAttribute('data-k-bound', '1');
            btn.addEventListener('click', function () {
                document.cookie = 'k_midnight_ok=1; path=/; max-age=' + 180 * 86400 + '; SameSite=Lax';
                // ：不再整页刷新（CDN 缓存会把页面重新打回登录门），前端直接切到 app 态。
                applyMidnightState('app', document);
            });
        }
    }

    /** 午夜生成器：字数联动、生成壳（理解→精选→开场）、发现/历史/我的抽屉。
        「大家都在看」走 /midnight-theater/catalog（午夜分类）；历史落 localStorage。 */
    function initMidnight(root) {
        var scope = root || document;
        var box = scope.querySelector('.k-midnight');
        if (!box) return;

        var HIST_KEY = 'k_midnight_hist_v1';

            function refreshHistCount() {
                var countEl = box.querySelector('[data-k-mid-hist-count]');
                if (!countEl) return;
                countEl.textContent = readHist().length + ' ' + midT('mid_count', '条');
            }
            refreshHistCount();

        function midT(key, fallback) {
            var v = window.__kanjuT ? window.__kanjuT(key) : key;
            return (v && v !== key) ? v : (fallback || key);
        }
        function readHist() {
            try {
                var raw = localStorage.getItem(HIST_KEY);
                var arr = raw ? JSON.parse(raw) : [];
                return Array.isArray(arr) ? arr : [];
            } catch (e) { return []; }
        }
        function writeHist(arr) {
            try { localStorage.setItem(HIST_KEY, JSON.stringify(arr.slice(0, 24))); } catch (e) {}
        }
        function pushHist(entry) {
            var arr = readHist().filter(function (x) { return x && x.id !== entry.id; });
            arr.unshift(entry);
            writeHist(arr);
            var countEl = box.querySelector('[data-k-mid-hist-count]');
            if (countEl) countEl.textContent = arr.length + ' ' + midT('mid_count', '条');
        }
        function playUrl(id) {
            if (!id) return '#';
            var path = '/play/' + id + '/1/1.html';
            return typeof kanjuContentPath === 'function' ? kanjuContentPath(path) : path;
        }
        function cardHtml(it) {
            var id = it.id || 0;
            var name = it.name || it.title || midT('mid_tab_lists', '片单');
            var pic = it.pic || it.pic_thumb || '';
            var href = it.href || (id ? playUrl(id) : '#');
            var meta = it.remarks || it.meta || (it.year ? String(it.year) : '');
            return '<a class="k-midnight__result-card" href="' + escHtml(href) + '" title="' + escHtml(name) + '">' +
                '<img src="' + escHtml(pic || '') + '" alt="" loading="lazy" decoding="async" onerror="this.style.opacity=.3">' +
                '<strong>' + escHtml(name) + '</strong>' +
                (meta ? '<span style="font-size:.7rem;color:var(--k-text-subtle)">' + escHtml(meta) + '</span>' : '') +
                '</a>';
        }
        function mlCardHtml(it) {
            var id = it.id || 0;
            var name = it.name || it.title || midT('mid_tab_lists', '片单');
            var pic = it.pic || it.pic_thumb || '';
            var histId = it.histId ? String(it.histId) : '';
            var href = histId ? '#' : (it.href || (id ? playUrl(id) : '#'));
            var histAttr = histId ? ' data-k-ml-hist="' + escHtml(histId) + '"' : '';
            var ratio = Number(it.picRatio) || 0;
            var style = ratio > 0 ? ' style="--midnight-ml-ratio:' + ratio.toFixed(4) + '"' : '';
            return '<article class="k-midnight-ml__card k-midnight-ml__card--masonry' + (ratio > 0 ? ' is-ratio' : '') + '"' + histAttr + '>' +
                '<a class="k-midnight-ml__masonry-cover" href="' + escHtml(href) + '"' + histAttr + style + '>' +
                    '<img src="' + escHtml(pic || '') + '" alt="" loading="lazy" decoding="async" onerror="this.style.opacity=.3">' +
                '</a>' +
                '<strong>' + escHtml(name) + '</strong>' +
                '<a class="k-btn k-btn--primary k-btn--sm" href="' + escHtml(href) + '"' + histAttr + '>' + midT('mid_play_cost', '播放') + '</a>' +
                '</article>';
        }
        function applyHistCoverRatios(grid, entries) {
            if (!grid) return;
            var cards = grid.querySelectorAll('.k-midnight-ml__card--masonry');
            for (var i = 0; i < cards.length && i < entries.length; i++) {
                (function (card, entry) {
                    var holder = card.querySelector('.k-midnight-ml__masonry-cover');
                    var img = card.querySelector('img');
                    if (!holder || !img) return;
                    function useRatio(ratio) {
                        if (!ratio || !isFinite(ratio)) return;
                        holder.style.setProperty('--midnight-ml-ratio', String(Math.max(0.4, Math.min(2.4, ratio))));
                        card.classList.add('is-ratio');
                        entry.picRatio = ratio;
                    }
                    function fail() {
                        holder.style.removeProperty('--midnight-ml-ratio');
                        card.classList.remove('is-ratio');
                        entry.picRatio = 0;
                    }
                    function load() { useRatio((img.naturalWidth || 0) / (img.naturalHeight || 0)); }
                    img.addEventListener('load', load);
                    img.addEventListener('error', fail);
                    if (img.complete) {
                        if (img.naturalWidth && img.naturalHeight) load();
                        else fail();
                    }
                })(cards[i], entries[i]);
            }
        }
        function fetchVods(limit, order) {
            var url = '/api/vods?per_page=' + (limit || 8) + '&order=' + encodeURIComponent(order || 'hits');
            return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                .then(function (res) {
                    if (!(res.ok && res.j && res.j.status === 'ok' && res.j.data && Array.isArray(res.j.data.items))) {
                        return [];
                    }
                    return res.j.data.items;
                })
                .catch(function () { return []; });
        }
        function midBearer() {
            return window.__kanjuBearer || '';
        }
        function midApi(path, opts) {
            opts = opts || {};
            var headers = Object.assign({ 'Accept': 'application/json' }, opts.headers || {});
            if (midBearer()) headers.Authorization = 'Bearer ' + midBearer();
            if (opts.body && !headers['Content-Type']) headers['Content-Type'] = 'application/json';
            return fetch('/api/plugins/kanjutheme' + path, Object.assign({ credentials: 'same-origin', headers: headers }, opts));
        }
        function mapMidPlItems(items) {
            return (items || []).map(function (x, xi) {
                var id = x.vod_id || x.id;
                return {
                    id: id,
                    name: x.title || x.name || ('推荐 ' + (xi + 1)),
                    pic: x.poster_url || x.img || x.pic || '',
                    href: playUrl(id),
                    duration: 0
                };
            });
        }
        function coreAiFetch(path, opts) {
            var headers = { Accept: 'application/json' };
            if (midBearer()) headers.Authorization = 'Bearer ' + midBearer();
            if (opts && opts.body && !(opts.body instanceof FormData)) {
                headers['Content-Type'] = 'application/json';
            }
            return fetch('/api' + path, Object.assign({
                credentials: 'same-origin',
                headers: headers
            }, opts || {}));
        }
        function pollMidnightPlaylist(id, done) {
            var intervalMs = 800;
            function mapStage(stage) {
                if (stage === 'understand') return 0;
                if (stage === 'recall') return 1;
                if (stage === 'rank' || stage === 'write') return 2;
                return 0;
            }
            function tick() {
                if (genAbort) return done(null);
                coreAiFetch('/ai/playlists/generations/' + encodeURIComponent(String(id)), { method: 'GET' })
                    .then(function (r) { return r.json(); })
                    .then(function (j) {
                        if (genAbort) return done(null);
                        if (!j || j.status !== 'ok' || !j.data) {
                            /* 瞬时坏包：继续轮询，不设前端时限（终态由服务端 succeeded/failed/canceled 决定） */
                            setTimeout(tick, intervalMs);
                            return;
                        }
                        var d = j.data;
                        var st = d.status;
                        if (d.stage && genStatus) {
                            setStage(mapStage(d.stage));
                        }
                        if (st === 'succeeded') {
                            var result = d.result || {};
                            return done({ items: result.items || [], title: result.title || '' });
                        }
                        if (st === 'failed' || st === 'canceled') return done(null, d.error || st);
                        setTimeout(tick, intervalMs);
                    })
                    .catch(function () {
                        if (genAbort) return done(null);
                        setTimeout(tick, intervalMs);
                    });
            }
            tick();
        }
        function runPresetPlay(preset) {
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            var path = preset === 'hot' ? '/midnight/playlists/top/play' : '/midnight/playlists/random/play';
            midApi(path, { method: 'POST', body: '{}' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || j.status !== 'ok' || !j.data || !j.data.items || !j.data.items.length) {
                        kanjuToast(midT('mid_empty', '暂无可用片单'));
                        return;
                    }
                    plItems = mapMidPlItems(j.data.items);
                    paintRing(plItems);
                    beginPlaylistSession(0, { showReady: true });
                })
                .catch(function () { kanjuToast(midT('mid_empty', '暂无可用片单')); });
        }

        /** AI 智能推荐：插件 smart/play（午夜分类 + 搜索历史）→ 核心 generations 轮询 */
        function runSmartPlay() {
            if (window.MacDebounce.isLocked(box)) return;
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            genAbort = false;
            var seedPromise = midApi('/midnight/gen-covers?limit=12')
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                .then(function (res) {
                    if (!(res.ok && res.j && res.j.status === 'ok' && res.j.data && Array.isArray(res.j.data.items))) {
                        return [];
                    }
                    return mapMidPlItems(res.j.data.items);
                })
                .catch(function () { return []; });
            seedPromise.then(function (items) {
                if (genAbort) return;
                showGen(items);
            });
            showGen([]);
            setStage(0);
            if (genStatus) genStatus.textContent = midT('mid_gen_pref', '正在理解您的观看偏好');
            kanjuToast(midT('mid_preset_ok', '正在根据观看记录推荐'));
            window.MacDebounce.lock(box);
            midApi('/midnight/playlists/smart/play', { method: 'POST', body: JSON.stringify({ count: 12 }) })
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, status: r.status, j: j }; }); })
                .then(function (res) {
                    window.MacDebounce.unlock(box);
                    if (genAbort) return;
                    if ((!res.ok && res.status !== 202) || !res.j || res.j.status !== 'ok' || !res.j.data) {
                        var err = (res.j && res.j.error) || '';
                        if (err === 'kanjutheme_midnight_unbound') {
                            kanjuToast(midT('mid_empty', '暂无可用片单'));
                        } else if (err === 'ai_member_quota_exceeded') {
                            kanjuToast(midT('mid_quota', '今日 AI 用量已用完'));
                        } else if (err === 'ai_playlist_disabled') {
                            kanjuToast(midT('mid_playlist_off', 'AI 片单未开启，请在后台打开「AI 片单生成」'));
                        } else if (err === 'ai_playlist_unavailable') {
                            kanjuToast(midT('mid_playlist_cfg', 'AI 片单模型未配置，请检查 ai_search 密钥与模型'));
                        } else if (err === 'ai_playlist_busy') {
                            kanjuToast(midT('mid_playlist_busy', '生成任务较多，请稍后再试'));
                        } else if (err === 'kanjutheme_midnight_forbidden' || res.status === 401 || err === 'unauthenticated') {
                            kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                        } else {
                            kanjuToast((res.j && res.j.message) || midT('mid_fail', '生成失败，请稍后再试'));
                        }
                        resetCompose();
                        return;
                    }
                    var pid = res.j.data.id;
                    pollMidnightPlaylist(pid, function (data, errMsg) {
                        if (genAbort) return;
                        if (!data || !data.items || !data.items.length) {
                            kanjuToast(errMsg ? midT('mid_fail', '生成失败，请稍后再试') : midT('mid_empty', '暂无可用片单'));
                            resetCompose();
                            return;
                        }
                        plItems = mapMidPlItems(data.items);
                        paintRing(plItems);
                        if (genStatus) genStatus.textContent = midT('mid_gen_ready', '专属片单已准备好，即将开场');
                        setStage(2);
                        pushHist({
                            id: 'smart-' + pid,
                            name: midT('mid_ai', 'AI 智能推荐').slice(0, 24),
                            prompt: midT('mid_ai', 'AI 智能推荐').slice(0, 80),
                            pic: plItems[0] && plItems[0].pic || '',
                            href: '#ai-playlist',
                            items: plItems,
                            at: Date.now()
                        });
                        setTimeout(function () {
                            if (genAbort) return;
                            beginPlaylistSession(0, { showReady: true });
                        }, 650);
                    });
                })
                .catch(function () {
                    window.MacDebounce.unlock(box);
                    if (!genAbort) {
                        kanjuToast(midT('mid_fail', '生成失败，请稍后再试'));
                        resetCompose();
                    }
                });
        }

        /* 字数计数 */
        if (!box.hasAttribute('data-k-bound')) {
            box.setAttribute('data-k-bound', '1');
            var ta0 = box.querySelector('.k-midnight__input');
            var counter0 = box.querySelector('.k-midnight__foot span');
            if (ta0 && counter0) {
                ta0.addEventListener('input', function () {
                    counter0.textContent = Math.min(ta0.value.length, 100) + '/100';
                    syncMidGenEnabled();
                });
            }
        }

        var ta = box.querySelector('.k-midnight__input');
        var genBtn = box.querySelector('[data-k-mid-generate]');
        var aiPage = box.querySelector('[data-k-mid-ai]');
        var genPanel = box.querySelector('[data-k-mid-gen]');
        var player = box.querySelector('[data-k-mid-player]');
        var genStatus = box.querySelector('[data-k-mid-gen-status]');
        var genRing = box.querySelector('[data-k-mid-gen-ring]');
        var composerCard = box.querySelector('.k-midnight__card');
        var quickBox = box.querySelector('.k-midnight__quick');
        var discBox = box.querySelector('.k-midnight__discover');
        var acctBox = box.querySelector('.k-midnight__acct');
        var mineBtn = box.querySelector('.k-midnight__mine-btn');
        var showcase = box.querySelector('.k-midnight-showcase');
        var shellEl = box.closest('.k-midnight-shell') || document.querySelector('.k-midnight-shell');

        var genTimer = null;
        var genCancelTimer = null;
        var genAbort = false;
        var plItems = [];
        var midComposeMode = 'composite';
        var midImageInput = box.querySelector('[data-k-mid-image-file]');
        var midImagePick = box.querySelector('[data-k-mid-image-pick]');
        /** 生成按钮可用性：图片模式只选参考图、不要求文字（文案也写的是「可选」），其余模式必须有关键词 */
        function syncMidGenEnabled() {
            if (!genBtn) return;
            var hasText = !!(ta && ta.value.trim());
            genBtn.disabled = midComposeMode !== 'image' && !hasText;
        }
        var plIdx = 0;
        var plPlaying = false;
        var plMuted = false;
        var plRate = 1;
        var plT = 0;
        var plDur = 0;
        var plTick = null;
        var plArt = null;
        var plLoadToken = 0;
        var midArtLibsPromise = null;
        var plReadyTimer = null;
        var plAwaitingStart = false;
        var COACH_KEY = 'k_midnight_pl_coach_v1';

        function setComposerHidden(on) {
            [composerCard, quickBox, discBox, acctBox, mineBtn, showcase].forEach(function (el) {
                if (el) el.hidden = !!on;
            });
        }
        /** AI 独立页 + history（#ai-playlist）：进页 push，gen→play replace，后退 pop 回片单 */
        var AI_HASH = '#ai-playlist';
        var aiHistActive = false;
        var aiPopHandling = false;

        function aiPageUrl() {
            return (location.pathname || '/midnight-theater') + (location.search || '') + AI_HASH;
        }
        function aiBaseUrl() {
            return (location.pathname || '/midnight-theater') + (location.search || '');
        }
        function isAiHash() {
            var h = location.hash || '';
            return h === AI_HASH || h === '#ai-playlist' || h.indexOf('ai-playlist') >= 0;
        }
        function pushAiHist(mode) {
            try {
                if (aiHistActive || isAiHash()) {
                    history.replaceState({ kMidAi: 1, mode: mode || 'gen' }, '', aiPageUrl());
                } else {
                    history.pushState({ kMidAi: 1, mode: mode || 'gen' }, '', aiPageUrl());
                }
                aiHistActive = true;
            } catch (err) { aiHistActive = true; }
        }
        function replaceAiHist(mode) {
            try {
                history.replaceState({ kMidAi: 1, mode: mode || 'play' }, '', aiPageUrl());
                aiHistActive = true;
            } catch (err) { aiHistActive = true; }
        }
        function isMidnightPath() {
            var path = location.pathname || '';
            return /\/midnight-theater\/?$/.test(path) || path.indexOf('/midnight-theater') >= 0;
        }
        /** 顶栏/播控返回：优先同页收起播控，避免 replace 进播后 history.back 跳出午夜页（落到首页且 immersive 侧栏残留）。 */
        function exitAiViaHistory() {
            if (aiPopHandling) {
                leaveAiPage();
                return;
            }
            if (isMidnightPath() && (aiHistActive || isAiHash() || (history.state && history.state.kMidAi) || (shellEl && (shellEl.classList.contains('is-gen') || shellEl.classList.contains('is-playing'))))) {
                leaveAiPage();
                stripAiHashQuiet();
                return;
            }
            if (aiHistActive || isAiHash() || (history.state && history.state.kMidAi)) {
                try {
                    history.back();
                    return;
                } catch (err) { /* fall through */ }
            }
            leaveAiPage();
            stripAiHashQuiet();
        }
        function stripAiHashQuiet() {
            if (!isAiHash() && !(history.state && history.state.kMidAi)) {
                aiHistActive = false;
                return;
            }
            try {
                history.replaceState({}, '', aiBaseUrl());
            } catch (err) {}
            aiHistActive = false;
        }

        function enterAiPage(mode, histOpt) {
            /* mode: 'gen' | 'play' ; histOpt: 'push' | 'replace' | 'none' | undefined(=auto) */
            if (aiPage) aiPage.hidden = false;
            setComposerHidden(true);
            if (shellEl) {
                shellEl.classList.toggle('is-gen', mode === 'gen');
                shellEl.classList.toggle('is-playing', mode === 'play');
                shellEl.classList.remove('is-feed');
            }
            if (genPanel) genPanel.hidden = mode !== 'gen';
            if (player) player.hidden = mode !== 'play';
            var panels = box.querySelectorAll('[data-k-mid-panel]');
            for (var pi = 0; pi < panels.length; pi++) panels[pi].hidden = true;

            if (histOpt === 'none' || aiPopHandling) {
                /* popstate / 恢复：不改 history */
            } else if (histOpt === 'replace') {
                replaceAiHist(mode);
            } else if (histOpt === 'push') {
                pushAiHist(mode);
            } else {
                /* auto：首次进 AI 页 push，已在 #ai-playlist 栈内（含 gen→play）则 replace。
                   注意：不能因 mode==='play' 一律 replace——会盖掉 /midnight-theater 条目，返回落到首页。 */
                if (aiHistActive || isAiHash()) replaceAiHist(mode);
                else pushAiHist(mode);
            }
        }
        function leaveAiPage() {
            teardownMidPlayer();
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            if (genCancelTimer) { clearTimeout(genCancelTimer); genCancelTimer = null; }
            if (plReadyTimer) { clearTimeout(plReadyTimer); plReadyTimer = null; }
            if (player) {
                player.classList.remove('is-ready', 'is-opening', 'is-coach', 'is-paused');
                var readyEl = player.querySelector('[data-k-mid-pl-ready]');
                var coachEl = player.querySelector('[data-k-mid-pl-coach]');
                if (readyEl) {
                    readyEl.hidden = true;
                    readyEl.classList.remove('is-opening');
                }
                if (coachEl) coachEl.hidden = true;
            }
            plAwaitingStart = false;
            if (aiPage) aiPage.hidden = true;
            if (genPanel) genPanel.hidden = true;
            if (player) player.hidden = true;
            setComposerHidden(false);
            if (shellEl) {
                shellEl.classList.remove('is-gen');
                shellEl.classList.remove('is-playing');
            }
            var panels = box.querySelectorAll('[data-k-mid-panel]');
            for (var pi = 0; pi < panels.length; pi++) {
                panels[pi].hidden = panels[pi].getAttribute('data-k-mid-panel') !== 'lists';
            }
            var tabs = shellEl ? shellEl.querySelectorAll('[data-k-mid-tab]') : [];
            for (var ti = 0; ti < tabs.length; ti++) {
                var on = tabs[ti].getAttribute('data-k-mid-tab') === 'lists';
                tabs[ti].classList.toggle('is-active', on);
                tabs[ti].setAttribute('aria-selected', on ? 'true' : 'false');
            }
            var sortBtn = shellEl && shellEl.querySelector('[data-k-mid-feed-sort]');
            if (sortBtn) sortBtn.hidden = true;
            try { localStorage.setItem(MIDNIGHT_TAB_KEY, 'lists'); } catch (err) {}
            if (!aiPopHandling) {
                /* 非 pop 路径若仍带 hash，静默清掉，避免残留 */
                if (isAiHash()) stripAiHashQuiet();
                else aiHistActive = false;
            } else {
                aiHistActive = false;
            }
        }
        function setStage(n) {
            var stages = box.querySelectorAll('[data-k-mid-stage]');
            for (var i = 0; i < stages.length; i++) {
                var s = stages[i];
                var idx = Number(s.getAttribute('data-k-mid-stage'));
                s.classList.toggle('is-active', idx === n);
                s.classList.toggle('is-done', idx < n);
            }
        }
        var GEN_ORBIT = [
            { x: '-118px', y: '-174px', dx: '18px', dy: '-8px', r: '-8deg', s: '.82' },
            { x: '0px', y: '-208px', dx: '14px', dy: '12px', r: '1deg', s: '.92' },
            { x: '118px', y: '-174px', dx: '-16px', dy: '-6px', r: '8deg', s: '.82' },
            { x: '145px', y: '-24px', dx: '-12px', dy: '18px', r: '10deg', s: '.76' },
            { x: '112px', y: '142px', dx: '-18px', dy: '-8px', r: '6deg', s: '.78' },
            { x: '0px', y: '178px', dx: '-12px', dy: '-14px', r: '-1deg', s: '.88' },
            { x: '-112px', y: '142px', dx: '16px', dy: '-12px', r: '-7deg', s: '.78' },
            { x: '-145px', y: '-24px', dx: '12px', dy: '16px', r: '-10deg', s: '.76' }
        ];
        function paintRing(items) {
            if (!genRing) return;
            var list = items && items.length ? items : [];
            var html = '';
            for (var i = 0; i < GEN_ORBIT.length; i++) {
                var o = GEN_ORBIT[i];
                var it = list.length ? list[i % list.length] : {};
                var pic = it.pic || '';
                html += '<span class="is-loading" style="' +
                    '--midnight-cover-x:' + o.x + ';' +
                    '--midnight-cover-y:' + o.y + ';' +
                    '--midnight-cover-drift-x:' + o.dx + ';' +
                    '--midnight-cover-drift-y:' + o.dy + ';' +
                    '--midnight-cover-rotate:' + o.r + ';' +
                    '--midnight-cover-scale:' + o.s + ';' +
                    '--midnight-cover-delay:' + (i * -0.42) + 's;' +
                    '">' +
                    (pic ? '<img src="' + escHtml(pic) + '" alt="" decoding="async">' : '') +
                    '</span>';
            }
            genRing.innerHTML = html;

            var cards = genRing.querySelectorAll('span');
            for (var j = 0; j < cards.length; j++) {
                (function (card) {
                    var img = card.querySelector('img');
                    if (!img) {
                        card.classList.remove('is-loading');
                        card.classList.add('is-pending');
                        return;
                    }
                    function fail() {
                        card.classList.remove('is-loading');
                        card.classList.add('is-pending', 'is-fallback');
                        if (img.parentNode) img.parentNode.removeChild(img);
                    }
                    function ready() {
                        if (card.classList.contains('is-fallback')) return;
                        var width = img.naturalWidth || 0;
                        var height = img.naturalHeight || 0;
                        if (!width || !height) {
                            fail();
                            return;
                        }
                        var ratio = Math.max(0.5, Math.min(2.2, width / height));
                        card.style.setProperty('--midnight-cover-ratio', String(ratio));
                        card.style.setProperty('--midnight-cover-width', (ratio >= 1 ? 145 : 112) + 'px');
                        card.classList.remove('is-loading');
                        card.classList.add('is-loaded');
                    }
                    img.addEventListener('load', ready);
                    img.addEventListener('error', fail);
                    if (img.complete) ready();
                })(cards[j]);
            }
        }
        function armGenCancel() {
            var btn = box.querySelector('[data-k-mid-gen-cancel]');
            if (btn) btn.hidden = true;
            if (genCancelTimer) clearTimeout(genCancelTimer);
            genCancelTimer = setTimeout(function () {
                genCancelTimer = null;
                if (btn && genPanel && !genPanel.hidden) btn.hidden = false;
            }, 15000);
        }
        function showGen(seedItems) {
            enterAiPage('gen');
            paintRing(seedItems || []);
            armGenCancel();
            setStage(0);
            if (genStatus) genStatus.textContent = midT('mid_gen_pref', '正在理解您的观看偏好');
            try { window.scrollTo(0, 0); } catch (e) {}
        }
        function hideGen() {
            if (genPanel) genPanel.hidden = true;
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            if (genCancelTimer) { clearTimeout(genCancelTimer); genCancelTimer = null; }
            if (shellEl) shellEl.classList.remove('is-gen');
        }
        function fmtTime(sec) {
            sec = Math.max(0, Math.floor(sec || 0));
            var h = Math.floor(sec / 3600);
            var m = Math.floor((sec % 3600) / 60);
            var s = sec % 60;
            var pad2 = function (n) { return (n < 10 ? '0' : '') + n; };
            if (h > 0) return h + ':' + pad2(m) + ':' + pad2(s);
            /* 源站时间码：0:00 / 47:14（分钟不补零） */
            return m + ':' + pad2(s);
        }
        function midArtAssetBase() {
            var link = document.querySelector('link[href*="theme/kanju/asset"]');
            if (link) {
                var href = link.getAttribute('href') || '';
                var i = href.indexOf('/css/');
                if (i > 0) return href.slice(0, i);
            }
            return '/theme/kanju/asset';
        }
        function midLoadScript(src) {
            return new Promise(function (resolve, reject) {
                var existed = document.querySelector('script[data-k-mid-art-src="' + src + '"]');
                if (existed && existed.getAttribute('data-loaded') === '1') {
                    resolve();
                    return;
                }
                var s = document.createElement('script');
                s.src = src;
                s.async = true;
                s.setAttribute('data-k-mid-art-src', src);
                s.onload = function () { s.setAttribute('data-loaded', '1'); resolve(); };
                s.onerror = function () { reject(new Error('load fail')); };
                document.head.appendChild(s);
            });
        }
        function midEnsureArtLibs() {
            if (window.Artplayer && window.Hls) return Promise.resolve();
            if (midArtLibsPromise) return midArtLibsPromise;
            var base = midArtAssetBase();
            var css = document.querySelector('link[href*="player-art.css"]');
            if (!css) {
                var link = document.createElement('link');
                link.rel = 'stylesheet';
                link.href = base + '/css/player-art.css';
                document.head.appendChild(link);
            }
            midArtLibsPromise = midLoadScript(base + '/js/vendor/hls.min.js')
                .then(function () { return midLoadScript(base + '/js/vendor/artplayer.js'); })
                .catch(function (e) {
                    midArtLibsPromise = null;
                    throw e;
                });
            return midArtLibsPromise;
        }
        function midAttrFromHtml(html, name) {
            try {
                var doc = new DOMParser().parseFromString(html, 'text/html');
                var el = doc.querySelector('[' + name + ']');
                if (!el) return null;
                var attr = el.getAttribute(name);
                if (!attr) return null;
                return JSON.parse(attr);
            } catch (e) {
                return null;
            }
        }
        /** 从 play_sources 里找第一条有地址的 sid/nid（默认 /1/1 常空：缺线路 / 被过滤） */
        function midFirstPlayableCoord(sources, skipSid, skipNid) {
            var list = Array.isArray(sources) ? sources : [];
            for (var i = 0; i < list.length; i++) {
                var row = list[i] || {};
                var sid = parseInt(row.sid, 10) || 0;
                var urls = row.urls || [];
                for (var j = 0; j < urls.length; j++) {
                    var ep = urls[j] || {};
                    var nid = parseInt(ep.nid, 10) || 0;
                    if (!sid || !nid || !ep.url) continue;
                    if (sid === skipSid && nid === skipNid) continue;
                    return { sid: sid, nid: nid };
                }
            }
            return null;
        }
        function midHtmxUrl(href) {
            if (typeof window !== 'undefined' && typeof window.__kanjuHtmxUrl === 'function') {
                return window.__kanjuHtmxUrl(href);
            }
            try {
                var u = new URL(href, location.href);
                if (u.origin !== location.origin) return href;
                u.searchParams.set('_khtmx', '1');
                return u.pathname + u.search;
            } catch (e) {
                return href + (href.indexOf('?') >= 0 ? '&' : '?') + '_khtmx=1';
            }
        }
        function midFetchPlayPayload(href, allowAlt) {
            if (!href || href === '#') return Promise.reject(new Error('no href'));
            if (allowAlt === undefined) allowAlt = true;
            var headers = {
                'HX-Request': 'true',
                'HX-Target': 'app-main',
                Accept: 'text/html'
            };
            /* 页面 Cookie 通常够用；再带 Bearer，避免仅 localStorage 登录时按游客清空地址 */
            if (midBearer()) headers.Authorization = 'Bearer ' + midBearer();
            return fetch(midHtmxUrl(href), {
                credentials: 'same-origin',
                headers: headers
            }).then(function (r) {
                if (!r.ok) throw new Error('play fetch ' + r.status);
                return r.text();
            }).then(function (html) {
                var aaaa = midAttrFromHtml(html, 'data-k-player-aaaa');
                var config = midAttrFromHtml(html, 'data-k-parse-config') || {};
                var sources = midAttrFromHtml(html, 'data-k-sources') || [];
                if (aaaa && aaaa.url) return { aaaa: aaaa, config: config };
                if (!allowAlt || !aaaa || !aaaa.id) throw new Error('no player_aaaa');
                var curSid = parseInt(aaaa.sid, 10) || 1;
                var curNid = parseInt(aaaa.nid, 10) || 1;
                var alt = midFirstPlayableCoord(sources, curSid, curNid);
                if (!alt) throw new Error('no player_aaaa');
                var altPath = '/play/' + aaaa.id + '/' + alt.sid + '/' + alt.nid + '.html';
                var altHref = typeof kanjuContentPath === 'function' ? kanjuContentPath(altPath) : altPath;
                return midFetchPlayPayload(altHref, false);
            });
        }
        function midDecodePlayUrl(url, mode) {
            if (!url) return '';
            var m = Number(mode) || 0;
            try {
                if (m === 1) {
                    return String(url)
                        .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
                        .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
                }
                if (m === 2) {
                    return String(atob(url))
                        .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
                        .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
                }
            } catch (err) { /* fall through */ }
            return url;
        }
        function midParseBaseFor(aaaa, config) {
            var list = (config && config.player_list) || {};
            var row = list[aaaa.from] || {};
            if (String(row.ps || '0') === '1' && row.parse) return String(row.parse);
            return null;
        }
        function midResolveViaParse(parseBase, url) {
            if (!parseBase) return Promise.resolve(url);
            var target = parseBase + encodeURIComponent(url);
            return fetch(target, { credentials: 'omit' })
                .then(function (r) { return r.json(); })
                .then(function (j) { return (j && (j.url || j.data)) || url; })
                .catch(function () { return url; });
        }
        function midDestroyArt() {
            if (plArt && plArt.destroy) {
                try { plArt.destroy(false); } catch (e) {}
            }
            plArt = null;
            if (!player) return;
            var mount = player.querySelector('[data-k-mid-pl-mount]');
            if (mount) mount.innerHTML = '';
            var apt = player.querySelector('[data-k-mid-pl-apt]');
            if (apt) apt.hidden = true;
            var poster = player.querySelector('[data-k-mid-pl-poster]');
            if (poster) poster.classList.remove('is-dim');
        }
        function midBindArtEvents(inst) {
            if (!inst || !inst.on) return;
            function midSyncFromArt() {
                if (!plArt || plArt !== inst) return;
                plT = Number(inst.currentTime) || 0;
                var d = Number(inst.duration);
                if (d && isFinite(d) && d > 0) plDur = d;
                syncPlayerUI();
            }
            inst.on('video:canplay', function () {
                applyPlMute(inst);
                midSyncFromArt();
                try { inst.resize(); } catch (e) {}
                if (plPlaying && inst.video && inst.video.paused) {
                    var retry = inst.play();
                    if (retry && retry.catch) retry.catch(function () {});
                }
            });
            inst.on('video:timeupdate', midSyncFromArt);
            inst.on('video:play', function () {
                plPlaying = true;
                syncPlayerUI();
            });
            inst.on('video:pause', function () {
                plPlaying = false;
                syncPlayerUI();
            });
            inst.on('video:ended', function () {
                if (plIdx < plItems.length - 1) {
                    plPlaying = true;
                    plAwaitingStart = false;
                    openPlayerAt(plIdx + 1, { fromUserNav: true });
                } else {
                    plPlaying = false;
                    plAwaitingStart = true;
                    syncPlayerUI();
                }
            });
        }
        function applyPlMute(inst) {
            if (!inst) return;
            try { inst.muted = !!plMuted; } catch (e) {}
            try { inst.volume = plMuted ? 0 : 0.8; } catch (e2) {}
            if (inst.video) {
                inst.video.muted = !!plMuted;
                if (plMuted) inst.video.setAttribute('muted', '');
                else inst.video.removeAttribute('muted');
            }
        }
        function midStartArt(url) {
            var mount = player.querySelector('[data-k-mid-pl-mount]');
            var apt = player.querySelector('[data-k-mid-pl-apt]');
            var poster = player.querySelector('[data-k-mid-pl-poster]');
            if (!mount || !window.Artplayer) throw new Error('Artplayer missing');
            midDestroyArt();
            if (apt) apt.hidden = false;
            if (poster) poster.classList.add('is-dim');
            var videoAttr = { crossOrigin: 'anonymous', playsInline: true };
            if (plMuted) videoAttr.muted = true;
            plArt = new window.Artplayer({
                container: mount,
                url: url,
                autoplay: !!plPlaying,
                muted: !!plMuted,
                theme: '#16e09d',
                volume: plMuted ? 0 : 0.8,
                setting: false,
                fullscreen: false,
                fullscreenWeb: false,
                pip: false,
                mutex: true,
                moreVideoAttr: videoAttr
            });
            midBindArtEvents(plArt);
            applyPlMute(plArt);
            try { plArt.playbackRate = plRate; } catch (e) {}
            if (plPlaying) {
                var started = plArt.play();
                if (started && started.catch) started.catch(function () {});
            } else {
                plArt.pause();
            }
        }
        function midLoadCurrentPlay() {
            var it = plItems[plIdx];
            if (!it || !it.id || !player) return Promise.resolve();
            var href = it.href || playUrl(it.id);
            var token = plLoadToken;
            var failAt = plIdx;
            return midEnsureArtLibs()
                .then(function () {
                    if (token !== plLoadToken) return null;
                    return midFetchPlayPayload(href);
                })
                .then(function (payload) {
                    if (!payload || token !== plLoadToken) return null;
                    var aaaa = payload.aaaa;
                    var config = payload.config;
                    var raw = midDecodePlayUrl(aaaa.url, aaaa.encrypt);
                    var parseBase = midParseBaseFor(aaaa, config);
                    return (parseBase ? midResolveViaParse(parseBase, raw) : Promise.resolve(raw)).then(function (real) {
                        if (token !== plLoadToken) return null;
                        if (!real) throw new Error('empty url');
                        midStartArt(real);
                    });
                })
                .catch(function () {
                    if (token !== plLoadToken) return;
                    /* 当前片不可播（空线路 / 门闸 / 解析失败）：静默跳下一集；全失败才 toast */
                    if (failAt < plItems.length - 1) {
                        openPlayerAt(failAt + 1, { fromUserNav: true });
                        return;
                    }
                    kanjuToast(midT('mid_pl_play_fail', '暂时无法播放，请稍后再试'));
                });
        }
        function stopPlTick() {
            if (plTick) { clearInterval(plTick); plTick = null; }
        }
        function teardownMidPlayer() {
            plLoadToken++;
            stopPlTick();
            midDestroyArt();
        }
        function paintBarSegs() {
            if (!player) return;
            var segs = player.querySelector('[data-k-mid-pl-segs]');
            if (!segs) return;
            var n = Math.max(1, plItems.length || 1);
            var html = '';
            for (var i = 0; i < n; i++) html += '<b></b>';
            segs.innerHTML = html;
        }
        function syncPlayerUI() {
            if (!player) return;
            var it = plItems[plIdx] || {};
            var poster = player.querySelector('[data-k-mid-pl-poster]');
            var title = player.querySelector('[data-k-mid-pl-title]');
            var fill = player.querySelector('[data-k-mid-pl-fill]');
            var cur = player.querySelector('[data-k-mid-pl-cur]');
            var dur = player.querySelector('[data-k-mid-pl-dur]');
            var pauseIco = player.querySelector('[data-k-mid-pl-pause-ico]');
            var rateLab = player.querySelector('[data-k-mid-pl-rate-lab]');
            var startLab = player.querySelector('[data-k-mid-pl-start-lab]');
            var soundLab = player.querySelector('[data-k-mid-pl-sound-lab]');
            var toggleBtn = player.querySelector('[data-k-mid-pl-toggle]');
            if (poster) poster.src = it.pic || '';
            if (title) title.textContent = it.name || '—';
            if (fill) fill.style.width = (plDur ? (plT / plDur) * 100 : 0) + '%';
            if (cur) cur.textContent = fmtTime(plT);
            if (dur) dur.textContent = fmtTime(plDur);
            if (pauseIco) pauseIco.innerHTML = kanjuIconSvg(plPlaying ? 'pause' : 'play', 36);
            player.classList.toggle('is-paused', !plPlaying);
            if (startLab) {
                startLab.textContent = plAwaitingStart
                    ? midT('mid_pl_tap_play', '点击开始播放')
                    : (plPlaying ? midT('mid_pl_pause', '暂停') : midT('mid_pl_play', '播放'));
            }
            if (soundLab) {
                soundLab.textContent = plMuted
                    ? midT('mid_pl_sound_off', '声音已关闭')
                    : midT('mid_pl_sound_on', '声音已开启');
            }
            if (toggleBtn) {
                toggleBtn.setAttribute(
                    'aria-label',
                    plPlaying ? midT('mid_pl_pause', '暂停') : midT('mid_pl_tap_play', '点击开始播放')
                );
            }
            if (rateLab) rateLab.textContent = midT('mid_pl_rate', '倍速') + ' ' + plRate + 'x';
            var bar = player.querySelector('[data-k-mid-pl-bar]');
            if (bar) bar.setAttribute('aria-valuenow', String(plDur ? Math.round((plT / plDur) * 100) : 0));
            if (plArt) {
                try { plArt.playbackRate = plRate; } catch (e) {}
            }
        }
        function hideReadyOverlay() {
            if (plReadyTimer) { clearTimeout(plReadyTimer); plReadyTimer = null; }
            if (!player) return;
            var ready = player.querySelector('[data-k-mid-pl-ready]');
            if (ready) {
                ready.hidden = true;
                ready.classList.remove('is-opening');
            }
            player.classList.remove('is-ready', 'is-opening');
        }
        function dismissCoach() {
            if (!player) return;
            var coach = player.querySelector('[data-k-mid-pl-coach]');
            if (coach) coach.hidden = true;
            player.classList.remove('is-coach');
            try { localStorage.setItem(COACH_KEY, '1'); } catch (e) {}
        }
        function maybeShowCoach() {
            if (!player) return;
            var seen = false;
            try { seen = localStorage.getItem(COACH_KEY) === '1'; } catch (e) {}
            var coach = player.querySelector('[data-k-mid-pl-coach]');
            if (!coach || seen) {
                dismissCoach();
                return;
            }
            coach.hidden = false;
            player.classList.add('is-coach');
        }
        function finishReadyAndPlay(idx) {
            if (!player || !plItems.length) return;
            if (plReadyTimer) { clearTimeout(plReadyTimer); plReadyTimer = null; }
            var ready = player.querySelector('[data-k-mid-pl-ready]');
            if (ready && ready.classList.contains('is-opening')) return;

            var reduceMotion = false;
            try {
                reduceMotion = !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
            } catch (e) {}

            /* 先把播控铺在门后，再左右开门露出 */
            openPlayerAt(idx, { awaitStart: true });
            if (!ready) {
                hideReadyOverlay();
                maybeShowCoach();
                return;
            }
            ready.hidden = false;
            ready.classList.add('is-opening');
            player.classList.add('is-opening');
            player.classList.remove('is-ready');

            var doorMs = reduceMotion ? 0 : 720;
            setTimeout(function () {
                hideReadyOverlay();
                maybeShowCoach();
            }, doorMs);
        }
        function showReadyThenPlay(idx) {
            if (!player || !plItems.length) return;
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            plIdx = Math.max(0, Math.min(plItems.length - 1, idx || 0));
            /* 首次进播用 auto（push），保留 /midnight-theater 历史，返回才回片单页 */
            enterAiPage('play');
            var ready = player.querySelector('[data-k-mid-pl-ready]');
            if (ready) {
                ready.hidden = false;
                ready.classList.remove('is-opening');
            }
            player.classList.add('is-ready');
            player.classList.remove('is-opening');
            paintBarSegs();
            syncPlayerUI();
            try { window.scrollTo(0, 0); } catch (e) {}
            if (plReadyTimer) clearTimeout(plReadyTimer);
            plReadyTimer = setTimeout(function () {
                plReadyTimer = null;
                finishReadyAndPlay(plIdx);
            }, 1600);
        }
        function beginPlaylistSession(idx, opts) {
            opts = opts || {};
            if (opts.showReady) showReadyThenPlay(idx);
            else {
                hideReadyOverlay();
                openPlayerAt(idx, { awaitStart: !!opts.awaitStart });
                if (opts.showCoach !== false) maybeShowCoach();
            }
        }
        function openPlayerAt(idx, opts) {
            if (!player || !plItems.length) return;
            opts = opts || {};
            plLoadToken++;
            midDestroyArt();
            plIdx = Math.max(0, Math.min(plItems.length - 1, idx));
            var it = plItems[plIdx];
            plDur = Number(it.duration) || 0;
            plT = 0;
            /* 源站：首进停在「点击开始播放 / 声音已开启」；左右切集延续当前播放态 */
            if (opts.fromUserNav) {
                plAwaitingStart = false;
            } else {
                plAwaitingStart = opts.awaitStart !== false;
                if (plAwaitingStart) {
                    plPlaying = false;
                    plMuted = false;
                } else {
                    plPlaying = true;
                }
            }
            /* 已在 AI 栈则 replace；否则 auto push，避免盖掉午夜页历史 */
            if (genTimer) { clearTimeout(genTimer); genTimer = null; }
            enterAiPage('play', (aiHistActive || isAiHash()) ? 'replace' : undefined);
            paintBarSegs();
            syncPlayerUI();
            midLoadCurrentPlay();
            try { window.scrollTo(0, 0); } catch (e) {}
        }
        function closePlayer() {
            genAbort = false;
            exitAiViaHistory();
        }
        function resetCompose() {
            genAbort = false;
            exitAiViaHistory();
        }
        function startMidnightPlaylistJob(q, mode, imageId) {
            // 连点「生成」或连续选图会并发建多个片单任务：建任务请求返回前再触发一律忽略
            if (window.MacDebounce.isLocked(box)) return;
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            genAbort = false;
            // 等待环封面：午夜分类随机海报（插件 API），不再用全站 hits 热门
            var seedPromise = midApi('/midnight/gen-covers?limit=12')
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                .then(function (res) {
                    if (!(res.ok && res.j && res.j.status === 'ok' && res.j.data && Array.isArray(res.j.data.items))) {
                        return [];
                    }
                    return mapMidPlItems(res.j.data.items);
                })
                .catch(function () { return []; });
            seedPromise.then(function (items) {
                if (genAbort) return;
                showGen(items);
            });
            showGen([]);
            setStage(0);
            if (genStatus) genStatus.textContent = midT('mid_gen_pref', '正在理解您的观看偏好');
            var steps = [
                { t: 700, stage: 0, msg: midT('mid_gen_pref', '正在理解您的观看偏好') },
                { t: 1600, stage: 1, msg: midT('mid_gen_plan', '正在挑选更合心意的内容') },
                { t: 2600, stage: 2, msg: midT('mid_gen_ready', '专属片单已准备好，即将开场') }
            ];
            steps.forEach(function (step) {
                setTimeout(function () {
                    if (genAbort) return;
                    setStage(step.stage);
                    if (genStatus) genStatus.textContent = step.msg;
                }, step.t);
            });
            var postOpts;
            if (mode === 'image' && imageId && imageId instanceof File) {
                var fd = new FormData();
                fd.append('theme', q.slice(0, 200));
                fd.append('image', imageId);
                fd.append('count', '12');
                fd.append('scope_midnight', 'true');
                postOpts = { method: 'POST', body: fd };
            } else {
                postOpts = {
                    method: 'POST',
                    body: JSON.stringify({ theme: q.slice(0, 200), count: 12, scope_midnight: true })
                };
            }
            window.MacDebounce.lock(box);
            coreAiFetch('/ai/playlists', postOpts)
                .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, status: r.status, j: j }; }); })
                .then(function (res) {
                    window.MacDebounce.unlock(box);
                    if (genAbort) return;
                    if ((!res.ok && res.status !== 202) || !res.j || res.j.status !== 'ok' || !res.j.data) {
                        var err = (res.j && res.j.error) || '';
                        if (err === 'ai_member_quota_exceeded') {
                            kanjuToast(midT('mid_quota', '今日 AI 用量已用完'));
                        } else if (err === 'ai_playlist_disabled') {
                            kanjuToast(midT('mid_playlist_off', 'AI 片单未开启，请在后台打开「AI 片单生成」'));
                        } else if (err === 'ai_playlist_unavailable') {
                            kanjuToast(midT('mid_playlist_cfg', 'AI 片单模型未配置，请检查 ai_search 密钥与模型'));
                        } else if (err === 'ai_playlist_busy') {
                            kanjuToast(midT('mid_playlist_busy', '生成任务较多，请稍后再试'));
                        } else if (res.status === 401 || err === 'unauthenticated') {
                            kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                        } else {
                            kanjuToast((res.j && res.j.message) || midT('mid_fail', '生成失败，请稍后再试'));
                        }
                        resetCompose();
                        return;
                    }
                    var pid = res.j.data.id;
                    pollMidnightPlaylist(pid, function (data, errMsg) {
                        if (genAbort) return;
                        if (!data || !data.items || !data.items.length) {
                            kanjuToast(errMsg ? midT('mid_fail', '生成失败，请稍后再试') : midT('mid_empty', '暂无可用片单'));
                            resetCompose();
                            return;
                        }
                        plItems = mapMidPlItems(data.items);
                        paintRing(plItems);
                        if (genStatus) genStatus.textContent = midT('mid_gen_ready', '专属片单已准备好，即将开场');
                        setStage(2);
                        pushHist({
                            id: 'gen-' + pid,
                            name: q.slice(0, 24) || midT('mid_generate', '生成片单'),
                            prompt: q.slice(0, 80),
                            pic: plItems[0] && plItems[0].pic || '',
                            href: '#ai-playlist',
                            items: plItems,
                            at: Date.now()
                        });
                        setTimeout(function () {
                            if (genAbort) return;
                            beginPlaylistSession(0, { showReady: true });
                        }, 650);
                    });
                })
                .catch(function () {
                    window.MacDebounce.unlock(box);
                    if (!genAbort) {
                        kanjuToast(midT('mid_fail', '生成失败，请稍后再试'));
                        resetCompose();
                    }
                });
        }

        function runGenerate(prompt) {
            if (midComposeMode === 'image') {
                if (!midBearer()) {
                    kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                    return;
                }
                if (midImageInput) midImageInput.click();
                else kanjuToast(midT('mid_fail', '生成失败，请稍后再试'));
                return;
            }
            var q = (prompt || (ta && ta.value) || '').trim();
            if (!q) {
                kanjuToast(midT('mid_placeholder', '请先输入偏好'));
                return;
            }
            if (!midBearer()) {
                kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                return;
            }
            if (ta && !ta.value.trim()) ta.value = q.slice(0, 100);
            if (ta) {
                var counter = box.querySelector('.k-midnight__foot span');
                if (counter) counter.textContent = Math.min(ta.value.length, 100) + '/100';
            }
            syncMidGenEnabled();
            startMidnightPlaylistJob(q, midComposeMode, null);
        }

        if (midImageInput && !midImageInput.hasAttribute('data-k-mid-img-bound')) {
            midImageInput.setAttribute('data-k-mid-img-bound', '1');
            midImageInput.addEventListener('change', function () {
                var file = midImageInput.files && midImageInput.files[0];
                midImageInput.value = '';
                if (!file) return;
                /* 格式/大小由服务端可配置策略裁定；浏览器可能不提供 MIME，不能据此错拒合法图。 */
                /* 图片模式 textarea 不可见：theme 固定为空，避免把隐藏的旧文字/快捷词带进片单 */
                startMidnightPlaylistJob('', 'image', file);
            });
        }
        if (midImagePick && !midImagePick.hasAttribute('data-k-mid-pick-bound')) {
            midImagePick.setAttribute('data-k-mid-pick-bound', '1');
            midImagePick.addEventListener('click', function () {
                if (midComposeMode !== 'image' || !midImageInput) return;
                if (!midBearer()) {
                    kanjuToast(midT('mid_login', '请先登录后再生成片单'));
                    return;
                }
                midImageInput.click();
            });
        }

        if (genBtn && !genBtn.hasAttribute('data-k-mid-gen-bound')) {
            genBtn.setAttribute('data-k-mid-gen-bound', '1');
            genBtn.addEventListener('click', function () { runGenerate(); });
        }
        var cancelBtn = box.querySelector('[data-k-mid-gen-cancel]');
        if (cancelBtn && !cancelBtn.hasAttribute('data-k-bound')) {
            cancelBtn.setAttribute('data-k-bound', '1');
            cancelBtn.addEventListener('click', function () {
                genAbort = true;
                resetCompose();
            });
        }

        if (player && !player.hasAttribute('data-k-bound')) {
            player.setAttribute('data-k-bound', '1');
            var back = player.querySelector('[data-k-mid-pl-back]');
            if (back) back.addEventListener('click', function (e) {
                e.preventDefault();
                closePlayer();
            });
            var muteBtn = player.querySelector('[data-k-mid-pl-mute]');
            if (muteBtn) {
                var MUTE_ICO = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="m22 9-6 6"/><path d="m16 9 6 6"/></svg>';
                var VOL_ICO = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>';
                function syncMuteIco() {
                    muteBtn.innerHTML = plMuted ? MUTE_ICO : VOL_ICO;
                    muteBtn.setAttribute('aria-pressed', plMuted ? 'true' : 'false');
                    muteBtn.setAttribute('aria-label', plMuted ? midT('mid_feed_mute', '静音') : midT('mid_feed_unmute', '取消静音'));
                }
                syncMuteIco();
                muteBtn.addEventListener('click', function () {
                    plMuted = !plMuted;
                    if (plArt) applyPlMute(plArt);
                    syncMuteIco();
                    syncPlayerUI();
                });
            }
            function togglePlay() {
                if (player.classList.contains('is-coach') || player.classList.contains('is-ready')) return;
                plPlaying = !plPlaying;
                if (plPlaying) plAwaitingStart = false;
                if (plArt) {
                    if (plPlaying) {
                        applyPlMute(plArt);
                        plArt.play().catch(function () {});
                    } else {
                        plArt.pause();
                    }
                }
                syncPlayerUI();
            }
            var toggle = player.querySelector('[data-k-mid-pl-toggle]');
            if (toggle) toggle.addEventListener('click', function (e) {
                e.stopPropagation();
                togglePlay();
            });
            var prevHit = player.querySelector('[data-k-mid-pl-prev]');
            var nextHit = player.querySelector('[data-k-mid-pl-next]');
            if (prevHit) prevHit.addEventListener('click', function () {
                if (plIdx <= 0) return;
                openPlayerAt(plIdx - 1, { fromUserNav: true });
            });
            if (nextHit) nextHit.addEventListener('click', function () {
                if (plIdx >= plItems.length - 1) return;
                openPlayerAt(plIdx + 1, { fromUserNav: true });
            });
            var readyGo = player.querySelector('[data-k-mid-pl-ready-go]');
            if (readyGo) readyGo.addEventListener('click', function () {
                finishReadyAndPlay(plIdx || 0);
            });
            var coachOk = player.querySelector('[data-k-mid-pl-coach-ok]');
            if (coachOk) coachOk.addEventListener('click', function () {
                dismissCoach();
            });
            /* 左右滑切换片段（对齐源站引导文案） */
            var frame = player.querySelector('.k-midnight-player__frame');
            if (frame && !frame.hasAttribute('data-k-mid-swipe')) {
                frame.setAttribute('data-k-mid-swipe', '1');
                var sx = 0;
                var sy = 0;
                frame.addEventListener('touchstart', function (ev) {
                    if (!ev.touches || !ev.touches[0]) return;
                    sx = ev.touches[0].clientX;
                    sy = ev.touches[0].clientY;
                }, { passive: true });
                frame.addEventListener('touchend', function (ev) {
                    if (player.classList.contains('is-coach') || player.classList.contains('is-ready')) return;
                    var t = ev.changedTouches && ev.changedTouches[0];
                    if (!t) return;
                    var dx = t.clientX - sx;
                    var dy = t.clientY - sy;
                    if (Math.abs(dx) < 56 || Math.abs(dx) < Math.abs(dy) * 1.2) return;
                    if (dx < 0 && plIdx < plItems.length - 1) openPlayerAt(plIdx + 1, { fromUserNav: true });
                    else if (dx > 0 && plIdx > 0) openPlayerAt(plIdx - 1, { fromUserNav: true });
                }, { passive: true });
            }
            var addBtn = player.querySelector('[data-k-mid-pl-add]');
            if (addBtn) addBtn.addEventListener('click', function () {
                if (window.kanjuOverlay) window.kanjuOverlay.open('playlist-picker', undefined, addBtn);
            });
            var rateBtn = player.querySelector('[data-k-mid-pl-rate]');
            if (rateBtn) rateBtn.addEventListener('click', function () {
                var rates = [1, 1.25, 1.5, 2];
                plRate = rates[(rates.indexOf(plRate) + 1) % rates.length];
                if (plArt) {
                    try { plArt.playbackRate = plRate; } catch (e) {}
                }
                syncPlayerUI();
            });
            var rew = player.querySelector('[data-k-mid-pl-rew]');
            if (rew) rew.addEventListener('click', function () {
                plT = Math.max(0, plT - 10);
                if (plArt) plArt.seek = plT;
                syncPlayerUI();
            });
            var ff = player.querySelector('[data-k-mid-pl-ff]');
            if (ff) ff.addEventListener('click', function () {
                plT = plDur ? Math.min(plDur, plT + 10) : plT + 10;
                if (plArt) plArt.seek = plT;
                syncPlayerUI();
            });
            var fs = player.querySelector('[data-k-mid-pl-fs]');
            if (fs) fs.addEventListener('click', function () {
                var frame = player.querySelector('.k-midnight-player__frame') || player;
                try {
                    if (!document.fullscreenElement) {
                        (frame.requestFullscreen || frame.webkitRequestFullscreen || function () {}).call(frame);
                    } else {
                        (document.exitFullscreen || document.webkitExitFullscreen || function () {}).call(document);
                    }
                } catch (err) { /* ignore */ }
            });
            var bar = player.querySelector('[data-k-mid-pl-bar]');
            if (bar) bar.addEventListener('click', function (e) {
                var rect = bar.getBoundingClientRect();
                var pct = rect.width ? ((e.clientX - rect.left) / rect.width) : 0;
                plT = plDur ? Math.max(0, Math.min(plDur, plDur * pct)) : 0;
                if (plArt) plArt.seek = plT;
                syncPlayerUI();
            });
        }

        /* 顶栏返回：AI 页内与浏览器后退一致 */
        var chromeBack = shellEl && shellEl.querySelector('.k-midnight__back');
        if (chromeBack && !chromeBack.hasAttribute('data-k-mid-ai-back')) {
            chromeBack.setAttribute('data-k-mid-ai-back', '1');
            chromeBack.addEventListener('click', function (e) {
                if (aiHistActive || isAiHash() || (shellEl && (shellEl.classList.contains('is-gen') || shellEl.classList.contains('is-playing')))) {
                    e.preventDefault();
                    genAbort = true;
                    exitAiViaHistory();
                }
            });
        }

        /* popstate：后退离开 AI 回片单；前进可恢复 */
        if (!box.hasAttribute('data-k-mid-ai-pop')) {
            box.setAttribute('data-k-mid-ai-pop', '1');
            window.addEventListener('popstate', function (ev) {
                var st = ev.state;
                var onAi = (st && st.kMidAi) || isAiHash();
                aiPopHandling = true;
                try {
                    if (onAi) {
                        aiHistActive = true;
                        var mode = (st && st.mode) || (player && !player.hidden ? 'play' : 'gen');
                        if (mode === 'play' && plItems.length) {
                            enterAiPage('play', 'none');
                            syncPlayerUI();
                            plLoadToken++;
                            midDestroyArt();
                            midLoadCurrentPlay();
                        } else if (mode === 'gen' || mode === 'play') {
                            /* 无片单时回片单，避免空播控 */
                            if (mode === 'play' && !plItems.length) {
                                leaveAiPage();
                                stripAiHashQuiet();
                            } else {
                                enterAiPage('gen', 'none');
                            }
                        }
                    } else {
                        leaveAiPage();
                        aiHistActive = false;
                    }
                } finally {
                    aiPopHandling = false;
                }
            });
        }

        /* 冷启动带 #ai-playlist 且无会话态：清 hash，避免卡在空 AI 页 */
        if (isAiHash() && !(history.state && history.state.kMidAi && plItems.length)) {
            stripAiHashQuiet();
        }

        /* 生成模式：composite / keyword / scene / image（滑块跟 data-k-mode-i） */
        var modeHost = box.querySelector('.k-midnight__modes');
        var modeBtns = box.querySelectorAll('.k-midnight__modes [data-k-tabs]');
        for (var mi = 0; mi < modeBtns.length; mi++) {
            if (modeBtns[mi].hasAttribute('data-k-mid-mode-bound')) continue;
            modeBtns[mi].setAttribute('data-k-mid-mode-bound', '1');
            (function (btn) {
                btn.addEventListener('click', function () {
                    var m = btn.getAttribute('data-k-mid-mode');
                    if (m) midComposeMode = m;
                    if (modeHost) {
                        modeHost.setAttribute('data-k-mode', m || 'composite');
                        modeHost.setAttribute('data-k-mode-i', btn.getAttribute('data-k-mode-i') || '0');
                    }
                    for (var j = 0; j < modeBtns.length; j++) {
                        var on = modeBtns[j] === btn;
                        modeBtns[j].classList.toggle('is-active', on);
                        modeBtns[j].setAttribute('aria-checked', on ? 'true' : 'false');
                    }
                    if (ta) {
                        ta.placeholder = midComposeMode === 'image'
                            ? midT('mid_img_hint', '可选：补充文字偏好；生成时将选择参考图')
                            : midT('mid_placeholder', '描述你想看的…');
                    }
                    syncMidGenEnabled();
                });
            })(modeBtns[mi]);
        }
        syncMidGenEnabled();
        initComposerQuota(box);
        initRailQuota(box);
        initRailPoints(box);

        /* 快捷 preset：热门/随机同步；AI 智能推荐走插件 smart/play（午夜池 + 搜索历史） */
        var presetBtns = box.querySelectorAll('[data-k-mid-preset]');
        for (var pi = 0; pi < presetBtns.length; pi++) {
            if (presetBtns[pi].hasAttribute('data-k-bound')) continue;
            (function (btn) {
                btn.setAttribute('data-k-bound', '1');
                btn.addEventListener('click', function () {
                    var key = btn.getAttribute('data-k-mid-preset');
                    if (key === 'hot' || key === 'random') {
                        runPresetPlay(key);
                        return;
                    }
                    if (key === 'ai') {
                        runSmartPlay();
                        return;
                    }
                });
            })(presetBtns[pi]);
        }

        /* 发现 / 历史 / 我的 → 侧栏 */
        function openLists(kind) {
            var meta = {
                history: { title: midT('mid_hist', '历史片单'), desc: midT('mid_hist_desc', '打开已经生成的片单'), empty: midT('mid_hist_empty', '生成过的片单会出现在这里') },
                watching: { title: midT('mid_trending', '大家都在看'), desc: midT('mid_watch_desc', '查看其他用户生成的片单'), empty: midT('mid_watch_empty', '暂时还没有其他用户的片单') },
                mine: { title: midT('mid_mine', '我的午夜片单'), desc: '', empty: midT('mid_mine_empty', '生成或收藏后会出现在这里') }
            }[kind] || { title: midT('mid_tab_lists', '片单'), desc: '', empty: midT('mid_hist_empty', '暂无') };

            if (window.kanjuOverlay) window.kanjuOverlay.open('midnight-lists');
            var panel = document.querySelector('[data-k-ov="midnight-lists"]');
            if (!panel) return;
            panel.setAttribute('data-k-ml-kind', kind || 'watching');
            var titleEl = panel.querySelector('[data-k-ml-title]');
            var descEl = panel.querySelector('[data-k-ml-desc]');
            var grid = panel.querySelector('[data-k-ml-grid]');
            var empty = panel.querySelector('[data-k-ml-empty]');
            var emptyText = panel.querySelector('[data-k-ml-empty-text]');
            var more = panel.querySelector('[data-k-ml-more]');
            if (titleEl) titleEl.textContent = meta.title;
            if (descEl) {
                descEl.textContent = meta.desc;
                descEl.hidden = !meta.desc;
            }
            if (grid) {
                grid.innerHTML = '';
                grid.classList.remove('k-midnight-ml__grid--cover');
            }
            if (empty) empty.hidden = true;
            if (emptyText) emptyText.textContent = meta.empty;
            if (more) more.hidden = true;

            function render(items) {
                if (!grid) return;
                if (!items.length) {
                    grid.innerHTML = '';
                    if (empty) empty.hidden = false;
                    return;
                }
                if (empty) empty.hidden = true;
                var sourceItems = items;
                grid.innerHTML = items.map(mlCardHtml).join('');
                applyHistCoverRatios(grid, sourceItems);
            }

            if (kind === 'history' || kind === 'mine') {
                var hist = readHist();
                var mapped = hist.map(function (h) {
                    var firstId = (h.items && h.items[0] && h.items[0].id) || 0;
                    var hasItems = !!(h.items && h.items.length && h.id);
                    return {
                        id: firstId,
                        name: h.name,
                        pic: h.pic || (h.items && h.items[0] && h.items[0].pic) || '',
                        histId: hasItems ? h.id : '',
                        href: hasItems ? '#' : playUrl(firstId),
                        prompt: h.prompt || ''
                    };
                });
                render(mapped);
            } else {
                // 大家都在看：必须锁在午夜分类（同伦理 tab catalog）。
                // 勿走 /api/vods——公开列表会排除午夜分类，结果变成全站热播。
                if (more) { more.hidden = false; more.textContent = midT('load_more', 'Loading…'); }
                fetch('/midnight-theater/catalog?per_page=12&page=1&order=hits', {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin'
                }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                    .then(function (res) {
                        if (more) more.hidden = true;
                        var items = (res.ok && res.j && res.j.status === 'ok' && res.j.data && res.j.data.items)
                            ? res.j.data.items : [];
                        render(items.map(function (it) {
                            return {
                                id: it.id,
                                name: it.name,
                                pic: it.pic || it.pic_thumb,
                                remarks: it.remarks || '',
                                href: playUrl(it.id),
                                hits: it.hits || 0,
                                from: midT('mid_from_hot', '热播精选')
                            };
                        }));
                    })
                    .catch(function () {
                        if (more) more.hidden = true;
                        render([]);
                    });
            }
        }

        var listTriggers = scope.querySelectorAll('[data-k-mid-lists]');
        for (var li = 0; li < listTriggers.length; li++) {
            if (listTriggers[li].hasAttribute('data-k-mid-lists-bound')) continue;
            (function (el) {
                el.setAttribute('data-k-mid-lists-bound', '1');
                el.addEventListener('click', function () {
                    openLists(el.getAttribute('data-k-mid-lists') || 'watching');
                });
            })(listTriggers[li]);
        }

        /* 历史/我的片单卡：恢复 localStorage items 并直接开播（勿只跳 #ai-playlist） */
        function resumeHistPlaylist(histId) {
            var list = readHist();
            var entry = null;
            for (var hi = 0; hi < list.length; hi++) {
                if (list[hi] && String(list[hi].id) === String(histId)) {
                    entry = list[hi];
                    break;
                }
            }
            if (!entry || !entry.items || !entry.items.length) {
                kanjuToast(midT('mid_empty', '暂无可用片单'));
                return;
            }
            if (window.kanjuOverlay && typeof window.kanjuOverlay.close === 'function') {
                window.kanjuOverlay.close({ skipHistory: true });
            }
            plItems = mapMidPlItems(entry.items);
            beginPlaylistSession(0, { showReady: true });
        }
        /* 每次 init 刷新钩子，避免 htmx 重进后仍走旧闭包 */
        window.__kanjuResumeMidHist = resumeHistPlaylist;
        if (!document.documentElement.hasAttribute('data-k-ml-hist-bound')) {
            document.documentElement.setAttribute('data-k-ml-hist-bound', '1');
            document.addEventListener('click', function (e) {
                var node = e.target && e.target.closest ? e.target.closest('[data-k-ml-hist]') : null;
                if (!node) return;
                var hid = node.getAttribute('data-k-ml-hist');
                if (!hid) return;
                e.preventDefault();
                if (e.stopPropagation) e.stopPropagation();
                if (typeof window.__kanjuResumeMidHist === 'function') {
                    window.__kanjuResumeMidHist(hid);
                }
            });
        }

        var invite = scope.querySelector('.k-midnight__invite:not([data-k-bound])');
        if (invite) {
            invite.setAttribute('data-k-bound', '1');
            invite.style.cursor = 'pointer';
            invite.setAttribute('role', 'button');
            invite.addEventListener('click', function () {
                var authed = document.documentElement.getAttribute('data-k-auth') === 'user' || !!ensureBearer();
                if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
                if (!authed) {
                    window.kanjuOverlay.open('login');
                    return;
                }
                window.kanjuOverlay.open('invite');
            });
        }

        /* 动态 tab：见 midnight-feed.js（分类片库 API + 竖滑播 + 聊天室评论） */

        /* 伦理 tab：插件片库 GET /midnight-theater/catalog（只含午夜分类） */
        var ethPanel = scope.querySelector('#mid-ethics, [data-k-mid-panel="ethics"]');
        if (ethPanel && !ethPanel.hasAttribute('data-k-eth-bound')) {
            ethPanel.setAttribute('data-k-eth-bound', '1');
            var ethState = { q: '', order: 'hits', area: '', year: '', anime: '', page: 1 };
            var ethList = ethPanel.querySelector('[data-k-mid-eth-list]');
            var ethEmpty = ethPanel.querySelector('[data-k-mid-eth-empty]');
            var ethForm = ethPanel.querySelector('[data-k-mid-eth-search]');
            var ethQ = ethPanel.querySelector('[data-k-mid-eth-q]');
            var ethMore = ethPanel.querySelector('[data-k-mid-eth-more]');
            var ethSentinel = ethPanel.querySelector('[data-k-mid-eth-sentinel]');
            var ethEnd = ethPanel.querySelector('[data-k-mid-eth-end]');
            var ethLoading = false;
            var ethHasMore = false;
            var ethRendered = 0;

            function ethCard(it) {
                var id = it.id || 0;
                var name = it.name || '';
                var pic = it.pic || it.pic_thumb || '';
                var remarks = it.remarks || '';
                var year = it.year || '';
                var area = it.area || '';
                var sub = (year && area) ? (year + ' · ' + area) : (year || area || '');
                var href = id ? ('/play/' + id + '/1/1') : '#';
                return '<a class="k-lcard" href="' + escHtml(href) + '">' +
                    '<span class="k-lcard__poster">' +
                    '<img class="k-lcard__img" src="' + escHtml(pic) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async" onerror="this.style.opacity=.35">' +
                    (remarks ? '<span class="k-lcard__badge">' + escHtml(remarks) + '</span>' : '') +
                    '</span>' +
                    (name ? '<span class="k-lcard__title">' + escHtml(name) + '</span>' : '') +
                    (sub ? '<span class="k-lcard__meta">' + escHtml(sub) + '</span>' : '') +
                    '</a>';
            }
            /** 封面适配（auto）：横图完整显示、竖图填满；比例在 CSS 里按 data-k-eth-fit 切换。 */
            function fitEthCovers(nodes) {
                for (var i = 0; i < nodes.length; i++) {
                    (function (img) {
                        function mark() {
                            if (!img.naturalWidth || !img.naturalHeight) return;
                            img.setAttribute('data-k-eth-fit', img.naturalWidth > img.naturalHeight * 1.15 ? 'wide' : 'tall');
                        }
                        if (img.complete) mark();
                        else img.addEventListener('load', mark);
                    })(nodes[i]);
                }
            }
            function renderEth(items, append) {
                var list = items || [];
                if (!ethList) return;
                if (!append) {
                    ethList.innerHTML = '';
                    ethRendered = 0;
                }
                if (!list.length) {
                    if (ethEmpty) ethEmpty.hidden = ethRendered > 0;
                    return;
                }
                if (ethEmpty) ethEmpty.hidden = true;
                ethList.insertAdjacentHTML('beforeend', list.map(ethCard).join(''));
                ethRendered += list.length;
                fitEthCovers(ethList.querySelectorAll('.k-lcard__img:not([data-k-eth-fit])'));
            }
            function loadEth(reset) {
                if (ethLoading) return;
                if (reset) {
                    var resetScrollTarget = ethPanel.querySelector('[data-k-mid-eth-search]') || ethPanel;
                    var resetScrollTop = resetScrollTarget.getBoundingClientRect().top + (window.pageYOffset || document.documentElement.scrollTop || 0) - 12;
                    ethState.page = 1;
                    ethRendered = 0;
                    if (ethList) ethList.innerHTML = '';
                    if (ethMore) ethMore.hidden = true;
                    if (ethEnd) ethEnd.hidden = true;
                    /* 排序/筛选重置后回到列表顶部：否则 IntersectionObserver 的哨兵位置不变，
                       已滚到过底部时不会再次触发，表现为切回排序只显示第一页。 */
                    try { window.scrollTo(0, Math.max(0, resetScrollTop)); } catch (e) {}
                }
                if (ethEmpty) ethEmpty.hidden = true;
                ethLoading = true;
                ethHasMore = false;
                if (ethMore) {
                    ethMore.disabled = true;
                    ethMore.hidden = true;
                }
                var params = ['page=' + (ethState.page || 1), 'order=' + encodeURIComponent(ethState.order || 'hits')];
                if (ethState.q) params.push('wd=' + encodeURIComponent(ethState.q));
                if (ethState.area) params.push('area=' + encodeURIComponent(ethState.area));
                if (ethState.year) params.push('year=' + encodeURIComponent(ethState.year));
                if (ethState.anime) params.push('anime=' + encodeURIComponent(ethState.anime));
                fetch('/midnight-theater/catalog?' + params.join('&'), {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                    .then(function (res) {
                        ethLoading = false;
                        var data = (res.ok && res.j && res.j.status === 'ok' && res.j.data) ? res.j.data : null;
                        var items = (data && data.items) ? data.items : [];
                        var total = data ? (parseInt(data.total, 10) || 0) : 0;
                        renderEth(items, (ethState.page || 1) > 1);
                        ethHasMore = items.length > 0 && ethRendered < total;
                        if (ethMore) {
                            ethMore.disabled = false;
                            ethMore.hidden = true;
                        }
                        if (ethEnd) ethEnd.hidden = ethHasMore || ethRendered === 0;
                        ethSchedulePrefill();
                    })
                    .catch(function () {
                        ethLoading = false;
                        if (ethState.page > 1) {
                            // 翻页失败：回退页码并保留「加载更多」，否则一次网络抖动就再也拉不到下一页
                            ethState.page -= 1;
                            ethHasMore = true;
                            if (ethMore) { ethMore.disabled = false; ethMore.hidden = false; }
                            if (ethEnd) ethEnd.hidden = true;
                            if (window.kanjuToast) {
                                window.kanjuToast(window.__kanjuT('mid_eth_load_fail'));
                            }
                            return;
                        }
                        ethHasMore = false;
                        if (ethMore) { ethMore.disabled = false; ethMore.hidden = true; }
                        if (ethEnd) ethEnd.hidden = true;
                        renderEth([]);
                    });
            }

            if (ethForm) {
                ethForm.addEventListener('submit', function (e) {
                    /* body 上有 hx-boost:inherited：只 preventDefault 挡不住 htmx 的 submit 转发，
                       会按 action（当前 /midnight-theater）换掉 #app-main，表现为「搜索跳回午夜首页」 */
                    e.preventDefault();
                    e.stopPropagation();
                    ethState.q = ethQ ? ethQ.value.trim() : '';
                    loadEth(true);
                });
            }
            if (ethMore) {
                ethMore.addEventListener('click', function () {
                    ethState.page = (ethState.page || 1) + 1;
                    loadEth(false);
                });
            }
            function ethNearBottom() {
                if (!ethPanel || ethPanel.hidden) return false;
                if (ethSentinel) {
                    return ethSentinel.getBoundingClientRect().top <= window.innerHeight + 400;
                }
                return ethPanel.getBoundingClientRect().bottom <= window.innerHeight + 400;
            }
            function ethLoadOnReachEnd() {
                if (!ethHasMore || ethLoading) return;
                if (!ethNearBottom()) return;
                ethState.page = (ethState.page || 1) + 1;
                loadEth(false);
            }
            /** 首屏/排序重置后列表不够高：哨兵仍在视口内但 IO 不会因交叉状态变化再触发，主动续载直到可滚动或没有更多 */
            function ethSchedulePrefill() {
                setTimeout(function () {
                    ethLoadOnReachEnd();
                }, 350);
            }
            if (ethSentinel && 'IntersectionObserver' in window) {
                var ethIo = new IntersectionObserver(function (entries) {
                    for (var ei = 0; ei < entries.length; ei++) {
                        if (entries[ei].isIntersecting) ethLoadOnReachEnd();
                    }
                }, { root: document.querySelector('.k-midnight'), rootMargin: '400px 0px' });
                ethIo.observe(ethSentinel);
            }
            var onEthScroll = function () { ethLoadOnReachEnd(); };
            window.addEventListener('scroll', onEthScroll, { passive: true });
            var ethScrollRoot = document.querySelector('.k-midnight');
            if (ethScrollRoot) ethScrollRoot.addEventListener('scroll', onEthScroll, { passive: true });
            var orderBtns = ethPanel.querySelectorAll('[data-k-mid-eth-order]');
            for (var oi = 0; oi < orderBtns.length; oi++) {
                orderBtns[oi].addEventListener('click', function () {
                    ethState.order = this.getAttribute('data-k-mid-eth-order') || 'hits';
                    for (var j = 0; j < orderBtns.length; j++) {
                        var on = orderBtns[j] === this;
                        orderBtns[j].classList.toggle('is-active', on);
                        orderBtns[j].setAttribute('aria-pressed', on ? 'true' : 'false');
                    }
                    loadEth(true);
                });
            }
            var animeBtns = ethPanel.querySelectorAll('[data-k-mid-eth-anime]');
            for (var ai = 0; ai < animeBtns.length; ai++) {
                animeBtns[ai].addEventListener('click', function () {
                    ethState.anime = this.getAttribute('data-k-mid-eth-anime') || '';
                    for (var j = 0; j < animeBtns.length; j++) {
                        var on = animeBtns[j] === this;
                        animeBtns[j].classList.toggle('is-active', on);
                        animeBtns[j].setAttribute('aria-pressed', on ? 'true' : 'false');
                    }
                    loadEth(true);
                });
            }
            function bindEthSelect(root, onPick) {
                if (!root || root.getAttribute('data-k-eth-select-bound') === '1') return;
                root.setAttribute('data-k-eth-select-bound', '1');
                var btn = root.querySelector('.k-eth-select__btn');
                var menu = root.querySelector('.k-eth-select__menu');
                var label = root.querySelector('[data-k-eth-select-label]');
                if (!btn || !menu) return;
                function close() {
                    menu.hidden = true;
                    btn.setAttribute('aria-expanded', 'false');
                    root.classList.remove('is-open');
                }
                function place() {
                    var rect = btn.getBoundingClientRect();
                    var room = window.innerHeight - rect.bottom - 12;
                    menu.style.position = 'fixed';
                    menu.style.left = Math.max(8, rect.left) + 'px';
                    menu.style.top = (rect.bottom + 6) + 'px';
                    menu.style.width = Math.max(rect.width, 148) + 'px';
                    menu.style.maxHeight = Math.max(160, Math.min(320, room)) + 'px';
                }
                function open() {
                    var openOnes = ethPanel.querySelectorAll('[data-k-eth-select].is-open');
                    for (var i = 0; i < openOnes.length; i++) {
                        if (openOnes[i] === root) continue;
                        var otherBtn = openOnes[i].querySelector('.k-eth-select__btn');
                        var otherMenu = openOnes[i].querySelector('.k-eth-select__menu');
                        openOnes[i].classList.remove('is-open');
                        if (otherMenu) otherMenu.hidden = true;
                        if (otherBtn) otherBtn.setAttribute('aria-expanded', 'false');
                    }
                    menu.hidden = false;
                    btn.setAttribute('aria-expanded', 'true');
                    root.classList.add('is-open');
                    place();
                    var current = menu.querySelector('[role="option"].is-selected');
                    if (current && current.scrollIntoView) current.scrollIntoView({ block: 'nearest' });
                }
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    if (root.classList.contains('is-open')) close();
                    else open();
                });
                menu.addEventListener('click', function (e) {
                    var opt = e.target.closest && e.target.closest('[role="option"]');
                    if (!opt || !menu.contains(opt)) return;
                    e.preventDefault();
                    var val = opt.getAttribute('data-value') || '';
                    root.setAttribute('data-value', val);
                    if (label) label.textContent = (opt.textContent || '').trim();
                    var opts = menu.querySelectorAll('[role="option"]');
                    for (var i = 0; i < opts.length; i++) {
                        var on = opts[i] === opt;
                        opts[i].classList.toggle('is-selected', on);
                        opts[i].setAttribute('aria-selected', on ? 'true' : 'false');
                    }
                    close();
                    onPick(val);
                });
                root.__kEthClose = close;
            }
            if (!document.documentElement.hasAttribute('data-k-eth-select-doc')) {
                document.documentElement.setAttribute('data-k-eth-select-doc', '1');
                document.addEventListener('click', function () {
                    var openOnes = document.querySelectorAll('[data-k-eth-select].is-open');
                    for (var i = 0; i < openOnes.length; i++) {
                        if (typeof openOnes[i].__kEthClose === 'function') openOnes[i].__kEthClose();
                    }
                });
                document.addEventListener('keydown', function (e) {
                    if (e.key !== 'Escape') return;
                    var openOnes = document.querySelectorAll('[data-k-eth-select].is-open');
                    for (var i = 0; i < openOnes.length; i++) {
                        if (typeof openOnes[i].__kEthClose === 'function') openOnes[i].__kEthClose();
                    }
                });
            }
            bindEthSelect(ethPanel.querySelector('[data-k-mid-eth-area]'), function (val) {
                ethState.area = val;
                loadEth(true);
            });
            bindEthSelect(ethPanel.querySelector('[data-k-mid-eth-year]'), function (val) {
                ethState.year = val;
                loadEth(true);
            });

            // 切到伦理 tab 时再拉一次（首次也预拉，避免空闪）
            loadEth(true);
            var ethTab = scope.querySelector('[data-k-mid-tab="ethics"]') || document.querySelector('[data-k-mid-tab="ethics"]');
            if (ethTab && !ethTab.hasAttribute('data-k-eth-tab-bound')) {
                ethTab.setAttribute('data-k-eth-tab-bound', '1');
                // 切到伦理 tab：只在还没有数据时拉一次，避免每次切换把已加载的分页冲掉
                ethTab.addEventListener('click', function () { if (!ethRendered) loadEth(true); });
            }
        }
    }

    /** ═══ 以下为 reference-interactions 变更（任务 1.5–1.9 / 2.x / 5.3）的接线 ═══ */

    /** 通用 tab 组（playlists/midnight 的页签）：is-active 在同一容器内移动，纯本地视觉态。
        这些页签没有独立路由/数据（mock 形状对齐参照），不做假请求。 */
    function initTabs(root) {
        var scope = root || document;
        var tabs = scope.querySelectorAll('[data-k-tabs]:not([data-k-bound])');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].setAttribute('data-k-bound', '1');
            tabs[i].addEventListener('click', function (e) {
                e.preventDefault();
                var group = this.parentElement;
                if (!group) return;
                var all = group.querySelectorAll('[data-k-tabs]');
                for (var j = 0; j < all.length; j++) {
                    all[j].classList.toggle('is-active', all[j] === this);
                }
            });
        }
    }

    /** 首页底部「更多分类横条」（站长 2026-10-11：参照底部是按分类不断出现新横条，
        每条横向滑动）。分类队列来自模板注入的真实分类树（data-k-chans），跳过
        data-k-skip 与名称含「测试」的项；每个分类取 /api/vods?tid= 的真实影片，
        渲染成「大家都在看」同款大海报横滑行。空 items 插入「没有数据」空态行并清加载；
        空结果续载带短延迟（非 0）；队列耗尽展示「没有更多」并断开观察器。 */
    // 当前活动的首页分类流清理句柄：htmx 换页换入新 DOM，旧实例的全局 scroll / IO
    // 不随节点移除而释放；不主动清理则多次往返首页会叠加监听、疯狂请求 /api/vods。
    var chansStreamDispose = null;

    function initChansStream(root) {
        var scope = root || document;
        var host = scope.querySelector('[data-k-chans]:not([data-k-chans-bound])');
        if (!host) return;
        // 新建前先销毁上一次的流（监听、定时器、进行中的回调）
        if (chansStreamDispose) { chansStreamDispose(); chansStreamDispose = null; }
        host.setAttribute('data-k-chans-bound', '1');
        var cats = [];
        try { cats = JSON.parse(host.getAttribute('data-k-chans') || '[]') || []; } catch (e) {}
        var excludeIds = [];
        try { excludeIds = JSON.parse(host.getAttribute('data-k-chans-exclude') || '[]') || []; } catch (e) {}
        var excludeSet = {};
        for (var ei = 0; ei < excludeIds.length; ei++) {
            excludeSet[String(excludeIds[ei])] = true;
        }
        var skip = (host.getAttribute('data-k-skip') || '').split(',').filter(function (s) { return s !== ''; });
        /* 空态与结束文案由服务端按页面语言渲染（i18n.twig 九种语言）；JS 字典按 lang 分文件加载（每种语言全 190 键），此处仅作缺省回落 */
        var emptyText = host.getAttribute('data-k-empty-text') || window.__kanjuLabel('sec_feed_empty', '没有数据');
        var endText = host.getAttribute('data-k-end-text') || window.__kanjuT('load_end');
        var primary = [];   /* 有父级的叶子（如电影→动作片），优先触底出现 */
        var secondary = []; /* 无子节点的顶栏 mid=1（大量空壳，排后） */
        /** mid=1（或缺省）才是影片；子类优先；名称含「测试」整支丢掉；skip 只拦父级频道名；
            data-k-chans-exclude再拦午夜根+子，勿靠名字硬编码 */
        function isTestName(nm) { return /测试/.test(nm || ''); }
        function isVodMid(m) { return m === undefined || m === null || m === '' || Number(m) === 1; }
        function isExcludedId(id) { return !!excludeSet[String(id)]; }
        function pushLeaf(bucket, c) {
            if (!c || !c.id) return;
            if (isExcludedId(c.id)) return;
            var nm = c.name || '';
            if (isTestName(nm)) return;
            if (skip.indexOf(nm) !== -1) return;
            if (!isVodMid(c.mid)) return;
            bucket.push({ id: c.id, name: nm });
        }
        for (var i = 0; i < cats.length; i++) {
            var c = cats[i];
            if (!c) continue;
            if (isExcludedId(c.id)) continue;
            if (isTestName(c.name)) continue;
            if (!isVodMid(c.mid)) continue;
            var kids = c.children || [];
            if (kids.length) {
                for (var j = 0; j < kids.length; j++) pushLeaf(primary, kids[j]);
            } else {
                pushLeaf(secondary, c);
            }
        }
        var queue = primary.concat(secondary);
        if (!queue.length) return;

        var busy = false;
        var done = false;
        var disposed = false;
        var io = null;
        var kickTimer = null;
        var nextTimer = null;

        var sentinel = document.createElement('div');
        sentinel.className = 'k-inf__sentinel';
        host.appendChild(sentinel);

        function nearSentinel() {
            var r = sentinel.getBoundingClientRect();
            return r.top < window.innerHeight + 400 && r.bottom > -400;
        }

        /** 一条分类横滑行：与「大家都在看」同一套形状（k-sec--feed 头 + k-cards 大海报卡），
            行头 = 分类名 + 左右箭头 + 查看更多（打开右侧抽屉 see-more）；无片时落「没有数据」。
            data-k-rail-*：下一页近端再请求 /api/vods 续 12 条。 */
        function buildRail(cat, d) {
            var items = (d && d.items) || [];
            var emptyTxt = emptyText;
            var more = items.length >= 12 ? '1' : '0';
            var html = '<section class="k-sec k-sec--feed" data-k-chans-rail="' + escHtml(cat.id) + '"'
                + ' data-k-rail="1" data-k-rail-page="1" data-k-rail-per="12" data-k-rail-order="time"'
                + ' data-k-rail-tid="' + escHtml(cat.id) + '" data-k-rail-more="' + more + '">'
                + '<div class="k-sec__head"><div><h2 class="k-sec__title">' + escHtml(cat.name) + '</h2></div>'
                + '<div class="k-sec__tools">'
                + '<button type="button" class="k-sec__arrow" data-k-scroll="prev" aria-label="' + window.__kanjuT('pager_prev') + '">' + arrowSvg('chevronL') + '</button>'
                + '<button type="button" class="k-sec__arrow" data-k-scroll="next" aria-label="' + window.__kanjuT('pager_next') + '">' + arrowSvg('chevronR') + '</button>'
                + '<button type="button" class="k-sec__more" data-k-open="see-more" data-k-sm-title="' + escHtml(cat.name) + '" data-k-sm-tid="' + escHtml(cat.id) + '" data-k-sm-order-default="time" aria-haspopup="dialog">' + window.__kanjuT('sec_more') + '</button>'
                + '</div></div>'
                + '<div class="k-cards" role="list">';
            if (!items.length) {
                html += '<p class="k-cards__empty k-rail-empty" role="status">' + escHtml(emptyTxt) + '</p>';
            }
            for (var i = 0; i < items.length; i++) {
                html += feedRailCardHtml(items[i], i);
            }
            html += '</div></section>';
            var row = document.createElement('div');
            row.innerHTML = html;
            return row.firstChild;
        }

        /** 箭头图标（委托顶层 kanjuIconSvg） */
        function arrowSvg(name) {
            return kanjuIconSvg(name === 'chevronL' ? 'chevronL' : 'chevronR', 16);
        }

        /** 通用加载提示（不带分类名，避免空分类连闪错误 title） */
        function ensureLoadingHint() {
            var el = host.querySelector('[data-k-chans-loading]');
            if (el) return el;
            el = document.createElement('div');
            el.className = 'k-inf__loading';
            el.setAttribute('data-k-chans-loading', '1');
            el.setAttribute('aria-live', 'polite');
            el.textContent = window.__kanjuT('load_more');
            host.insertBefore(el, sentinel);
            return el;
        }
        function clearLoadingHint() {
            var el = host.querySelector('[data-k-chans-loading]');
            if (el) el.remove();
        }

        function dispose() {
            if (disposed) return;
            disposed = true;
            done = true;
            if (kickTimer) { clearTimeout(kickTimer); kickTimer = null; }
            if (nextTimer) { clearTimeout(nextTimer); nextTimer = null; }
            try { if (io) io.disconnect(); } catch (e) {}
            window.removeEventListener('scroll', onScroll);
            if (chansStreamDispose === dispose) chansStreamDispose = null;
        }
        chansStreamDispose = dispose;

        function markStreamDone() {
            if (done) {
                clearLoadingHint();
                return;
            }
            done = true;
            clearLoadingHint();
            if (!host.querySelector('[data-k-chans-end]')) {
                var end = document.createElement('p');
                end.className = 'k-inf__state';
                end.setAttribute('data-k-chans-end', '1');
                end.setAttribute('aria-live', 'polite');
                end.textContent = endText;
                host.insertBefore(end, sentinel);
            }
            dispose();
        }

        function loadNextCat() {
            if (busy || done || disposed) return;
            if (!queue.length) { markStreamDone(); return; }
            busy = true;
            var cat = queue.shift();
            ensureLoadingHint();
            fetch('/api/vods?tid=' + encodeURIComponent(cat.id) + '&per_page=12&page=1&order=time', { credentials: 'same-origin' })
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(function (j) {
                    if (disposed) return;   // 已切页：丢弃过期响应，不再插 DOM / 续拉
                    var d = (j && j.data) || {};
                    var items = d.items || [];
                    clearLoadingHint();
                    var rail = buildRail(cat, d);
                    host.insertBefore(rail, sentinel);
                    if (items.length) initSectionArrows(rail);
                    insertHomeBanner1AfterEveryThird(rail);
                    busy = false;
                    if (!queue.length) { markStreamDone(); return; }
                    /* 有片 350ms；空结果也续但 ≥120ms，并已落空态行，避免 setTimeout(0) 空转无反馈 */
                    if (nearSentinel()) nextTimer = setTimeout(loadNextCat, items.length ? 350 : 120);
                })
                .catch(function () { if (disposed) return; clearLoadingHint(); busy = false; /* 滚动改变交叉后观察器会再触发 */ });
        }

        io = new IntersectionObserver(function (entries) {
            for (var k = 0; k < entries.length; k++) {
                if (entries[k].isIntersecting) loadNextCat();
            }
        }, { rootMargin: '400px 0px' });
        io.observe(sentinel);
        /* scroll 兜底：部分环境（自动化/嵌套滚动）IO 交叉回调可能不触发 */
        function onScroll() {
            if (!done && !disposed && nearSentinel()) loadNextCat();
        }
        window.addEventListener('scroll', onScroll, { passive: true });
        /* 首屏若已接近底部，主动踢一次 */
        if (nearSentinel()) kickTimer = setTimeout(loadNextCat, 0);
    }

    /** 动作行「选集」tab：切回选集面板（隐藏投屏/讨论/反馈/详情）。展开留给 expand 按钮。 */
    function initEpsTab(root) {
        var scope = root || document;
        var tabs = scope.querySelectorAll('[data-k-eps-tab]:not([data-k-bound])');
        for (var i = 0; i < tabs.length; i++) {
            tabs[i].setAttribute('data-k-bound', '1');
            tabs[i].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var aside = document.querySelector('.k-aside');
                if (!aside) return;
                asideRemoveExtraPanels(aside);
                aside.removeAttribute('data-k-panel');
                var nav = aside.querySelector('.k-aside__tabs');
                if (nav) {
                    var all = nav.querySelectorAll('a');
                    for (var j = 0; j < all.length; j++) all[j].removeAttribute('aria-current');
                }
                this.setAttribute('aria-current', 'page');
                var grid = document.querySelector('[data-k-eps-grid]');
                if (grid) {
                    try { grid.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
                }
            });
        }
    }

    function asideHideEl(el) {
        if (!el) return;
        el.hidden = true;
        el.setAttribute('hidden', '');
    }
    function asideShowEl(el) {
        if (!el) return;
        el.hidden = false;
        el.removeAttribute('hidden');
    }
    function asideRemoveExtraPanels(aside) {
        asideHideEl(aside.querySelector('[data-k-info]'));
        asideHideEl(aside.querySelector('[data-k-cast-panel]'));
        asideHideEl(aside.querySelector('[data-k-talk-panel]'));
        asideHideEl(aside.querySelector('[data-k-fb-panel]'));
    }
    function asideSetTab(aside, sel) {
        var nav = aside.querySelector('.k-aside__tabs');
        if (!nav) return;
        var all = nav.querySelectorAll('a');
        for (var i = 0; i < all.length; i++) all[i].removeAttribute('aria-current');
        var el = nav.querySelector(sel);
        if (el) el.setAttribute('aria-current', 'page');
    }

    /** 讨论面板：GET/POST /api/comments（头像/列表/发帖），对照源站 movie-comment-panel。 */
    function initTalkComments(root) {
        var scope = root || document;
        var panels = [];
        if (scope.querySelectorAll) {
            panels = Array.prototype.slice.call(scope.querySelectorAll('[data-k-talk-panel][data-k-cm-rid], [data-k-ov="comment"]'));
        }
        if (!panels.length) {
            var one = document.querySelector('[data-k-talk-panel][data-k-cm-rid], #k-ov-comment');
            if (one) panels = [one];
        }
        for (var i = 0; i < panels.length; i++) bindTalkComments(panels[i]);
        // 首屏刷新角标总数（不打开面板）；rid<=0 时 loadTalkComments 会直接 return
        for (var j = 0; j < panels.length; j++) {
            if (panels[j].getAttribute('data-k-cm-boot') !== '1') {
                panels[j].setAttribute('data-k-cm-boot', '1');
                // 短剧页：用当前激活条的 vod id 预填 rid，角标与真评论对齐
                if (panels[j].getAttribute('data-k-ov') === 'comment') {
                    syncCommentOverlayRid(panels[j], null);
                }
                loadTalkComments(panels[j], { silent: true });
            }
        }
    }

    /** 短剧/触发器 → 评论弹层 data-k-cm-rid */
    function syncCommentOverlayRid(panel, triggerEl) {
        if (!panel) return 0;
        var rid = 0;
        var slide = document.querySelector('[data-k-short-slide].is-active, [data-k-sd] [data-k-short-slide].is-active');
        if (slide) rid = parseInt(slide.getAttribute('data-vod-id'), 10) || 0;
        if (!rid && triggerEl) {
            rid = parseInt(triggerEl.getAttribute('data-k-cm-rid') || triggerEl.getAttribute('data-vod-id'), 10) || 0;
            var host = triggerEl.closest && triggerEl.closest('[data-vod-id], [data-k-sd]');
            if (!rid && host) rid = parseInt(host.getAttribute('data-vod-id') || host.getAttribute('data-short-id'), 10) || 0;
        }
        if (!rid) {
            var sd = document.querySelector('[data-k-sd][data-short-id]');
            if (sd) rid = parseInt(sd.getAttribute('data-short-id'), 10) || 0;
        }
        if (rid > 0) panel.setAttribute('data-k-cm-rid', String(rid));
        if (!panel.getAttribute('data-k-cm-mid')) panel.setAttribute('data-k-cm-mid', '1');
        return rid;
    }

    function talkCmEscAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/"/g, '&quot;')
            .replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }
    function talkCmEscText(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function talkCmRelTime(iso) {
        var s = String(iso || '').trim();
        if (!s) return '';
        var d = new Date(s.replace(/-/g, '/'));
        if (isNaN(d.getTime())) return s;
        var diff = Math.floor((Date.now() - d.getTime()) / 1000);
        if (diff < 60) return '刚刚';
        if (diff < 3600) return Math.floor(diff / 60) + ' 分钟前';
        if (diff < 86400) return Math.floor(diff / 3600) + ' 小时前';
        if (diff < 86400 * 30) return Math.floor(diff / 86400) + ' 天前';
        var m = d.getMonth() + 1, day = d.getDate();
        return d.getFullYear() + '-' + (m < 10 ? '0' : '') + m + '-' + (day < 10 ? '0' : '') + day;
    }
    function talkCmEmReplace(html) {
        return String(html == null ? '' : html).replace(/\[em:(\d{1,})?\]/g, '<img src="/static/images/face/$1.gif" alt="" border="0">');
    }
    /** API content 经 GbookText::restore 后仍是实体转义文本（如 &lt;b&gt;）；解码一层再白名单渲染 */
    function talkCmDecodeEntities(s) {
        var ta = document.createElement('textarea');
        ta.innerHTML = String(s == null ? '' : s);
        return ta.value;
    }
    /**
     * 安全 HTML：允许 b/strong/i/em/u/br/p/span + 表情 img（仅 /static/images/face/N.gif）
     * 先实体解码，再 DOM 白名单，防 XSS。
     */
    function talkCmSanitizeHtml(raw) {
        var decoded = talkCmDecodeEntities(raw);
        var withEm = talkCmEmReplace(decoded);
        var wrap = document.createElement('div');
        wrap.innerHTML = withEm;
        var allowed = { B: 1, STRONG: 1, I: 1, EM: 1, U: 1, BR: 1, P: 1, SPAN: 1, IMG: 1 };
        function scrub(node) {
            var kids = Array.prototype.slice.call(node.childNodes);
            for (var i = 0; i < kids.length; i++) {
                var c = kids[i];
                if (c.nodeType === 3) continue;
                if (c.nodeType !== 1) { node.removeChild(c); continue; }
                var tag = c.tagName;
                if (!allowed[tag]) {
                    while (c.firstChild) node.insertBefore(c.firstChild, c);
                    node.removeChild(c);
                    continue;
                }
                var attrs = Array.prototype.slice.call(c.attributes || []);
                for (var a = 0; a < attrs.length; a++) {
                    var name = attrs[a].name;
                    var val = attrs[a].value || '';
                    if (tag === 'IMG') {
                        if (name === 'src' && /^\/static\/images\/face\/\d+\.gif$/i.test(val)) continue;
                        if (name === 'alt' || name === 'border' || name === 'width' || name === 'height') continue;
                    }
                    c.removeAttribute(name);
                }
                if (tag === 'IMG' && !c.getAttribute('src')) {
                    node.removeChild(c);
                    continue;
                }
                scrub(c);
            }
        }
        scrub(wrap);
        return wrap.innerHTML;
    }
    function talkCmLevelMeta(item) {
        var isVip = !!(item && (item.is_vip === true || item.is_vip === 1 || item.is_vip === '1'));
        var gid = parseInt(item && item.group_id, 10);
        if (!isVip && isFinite(gid) && gid >= 3) isVip = true;
        var iconKey = String((item && (item.level_icon_key || item.level_icon)) || '').trim();
        var title = String((item && (item.level_title || item.group_name)) || '').trim();
        if (!iconKey) {
            if (isVip) { iconKey = 'jindan-1'; title = title || 'VIP会员'; }
            else if (isFinite(gid) && gid >= 2) { iconKey = 'lianqi-1'; title = title || '默认会员'; }
            else if ((item && item.user_id) > 0) { iconKey = 'lianqi-1'; title = title || '会员'; }
            else { iconKey = ''; title = title || '游客'; }
        }
        if (!title) {
            if (iconKey.indexOf('jindan') === 0) title = '金丹';
            else if (iconKey.indexOf('yuanying') === 0) title = '元婴';
            else if (iconKey.indexOf('huashen') === 0) title = '化神';
            else if (iconKey.indexOf('zhuji') === 0) title = '筑基';
            else if (iconKey.indexOf('lianqi') === 0) title = '练气';
            else title = isVip ? 'VIP会员' : '会员';
        }
        return { isVip: isVip, iconKey: iconKey, title: title };
    }
    function talkCmBuildItem(item, isReply) {
        var name = item.user_name || '游客';
        var portrait = item.user_portrait || '';
        var content = talkCmSanitizeHtml(item.content || '');
        var time = talkCmRelTime(item.created_at);
        var up = item.up || 0;
        var replyCount = parseInt(item.reply_count, 10) || 0;
        var lv = talkCmLevelMeta(item);
        var avatarInner = portrait
            ? '<img class="k-cm__avatar-img" src="' + talkCmEscAttr(portrait) + '" alt="" loading="lazy" decoding="async">'
            : '<span class="k-cm__avatar-fallback">' + talkCmEscText(String(name).charAt(0) || '?') + '</span>';
        var cls = 'k-cm__item' + (isReply ? ' k-cm__item--reply' : '') + (lv.isVip ? ' k-cm__item--vip' : '');
        var badge = lv.iconKey
            ? ('<span class="k-cm__badge' + (lv.isVip ? ' k-cm__badge--vip' : '') + '" data-level-icon="' + talkCmEscAttr(lv.iconKey) + '">' +
               '<i class="k-cm__badge-dot" aria-hidden="true"></i>' + talkCmEscText(lv.title) + '</span>')
            : '<span class="k-cm__badge k-cm__badge--guest">游客</span>';
        var joinLabel = (!isReply && replyCount > 0) ? (replyCount + ' 条回复') : '参与讨论';
        // ：昵称已是「游客」时不再叠游客徽标，避免「游客游客」
        var nameTrim = String(name || '').trim();
        if (!lv.iconKey && (/^游客/.test(nameTrim) || /^guest$/i.test(nameTrim))) {
            badge = '';
        }
        return (
            '<article class="' + cls + '" data-k-cm-id="' + talkCmEscAttr(item.id) + '"' +
            (lv.iconKey ? ' data-level-icon="' + talkCmEscAttr(lv.iconKey) + '"' : '') +
            (lv.isVip ? ' data-k-cm-vip="1"' : '') + '>' +
            '<div class="k-cm__main">' +
            '<div class="k-cm__avatar" aria-hidden="true">' + avatarInner + '</div>' +
            '<div class="k-cm__body">' +
            '<div class="k-cm__head">' +
            '<span class="k-cm__name">' + talkCmEscText(name) + '</span>' +
            badge +
            '<time class="k-cm__time" datetime="' + talkCmEscAttr(item.created_at || '') + '">' + talkCmEscText(time) + '</time>' +
            '</div>' +
            '<div class="k-cm__text">' + content + '</div>' +
            '<div class="k-cm__foot">' +
            '<button type="button" class="k-cm__join" data-k-cm-join="' + talkCmEscAttr(item.id) + '">' + talkCmEscText(joinLabel) + '</button>' +
            '<div class="k-cm__actions">' +
            '<button type="button" class="k-cm__act" data-k-cm-like="' + talkCmEscAttr(item.id) + '" aria-label="点赞">' +
            '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" d="M12 20s-7-4.35-7-10a4 4 0 0 1 7-2.5A4 4 0 0 1 19 10c0 5.65-7 10-7 10z"/></svg>' +
            '<span data-k-cm-like-n>' + talkCmEscText(up) + '</span></button>' +
            '<button type="button" class="k-cm__act" data-k-cm-reply="' + talkCmEscAttr(item.id) + '" data-k-cm-reply-name="' + talkCmEscAttr(name) + '" aria-label="回复">' +
            '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true"><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M9 14 4 9l5-5"/><path fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" d="M4 9h10a6 6 0 0 1 0 12h-2"/></svg>' +
            '<span>回复</span></button>' +
            '</div></div></div></div></article>'
        );
    }
    function talkCmBuildThread(item) {
        var html = talkCmBuildItem(item, false);
        var replies = item.replies || [];
        var replyCount = parseInt(item.reply_count, 10) || replies.length;
        if (!replies.length && replyCount <= 0) return html;
        var rid = talkCmEscAttr(item.id);
        var repliesHtml = '';
        for (var r = 0; r < replies.length; r++) {
            repliesHtml += talkCmBuildItem(replies[r], true);
        }
        // 单条回复：直接展示，不画「展开 1 条回复」；≥2 条才折叠
        var n = Math.max(replyCount, replies.length);
        var autoExpand = n <= 1;
        html += '<div class="k-cm__thread" data-k-cm-thread="' + rid + '">';
        if (!autoExpand) {
            html += '<button type="button" class="k-cm__toggle" data-k-cm-toggle="' + rid + '" aria-expanded="false">' +
                '展开 ' + talkCmEscText(n) + ' 条回复</button>';
        }
        html += '<div class="k-cm__replies" data-k-cm-replies="' + rid + '"' +
            (autoExpand ? '' : ' hidden') + '>' +
            (repliesHtml || '<p class="k-cm__replies-empty">暂无公开回复</p>') +
            '</div></div>';
        return html;
    }
    function talkCmUpdateBadge(total) {
        var n = parseInt(total, 10);
        if (!isFinite(n) || n < 0) n = 0;
        var badge = document.querySelector('[data-k-talk-badge]');
        if (badge) badge.textContent = '讨论(' + n + ')';
        var titles = document.querySelectorAll('[data-k-cm-title]');
        for (var ti = 0; ti < titles.length; ti++) titles[ti].textContent = '讨论 (' + n + ')';
        var sdBadge = document.querySelector('[data-k-sd-badge]');
        var sdBtn = document.querySelector('[data-k-sd-comment-count]');
        if (sdBadge) {
            sdBadge.textContent = String(n);
            sdBadge.hidden = n <= 0;
        }
        if (sdBtn) {
            sdBtn.setAttribute('data-k-sd-comment-count', String(n));
            sdBtn.setAttribute('aria-label', '评论 · ' + n + ' 条');
            sdBtn.setAttribute('title', '评论 · ' + n + ' 条');
        }
        // 同步当前激活短剧 slide 的 data-comment-count，竖滑切条时角标一致
        var slide = document.querySelector('[data-k-short-slide].is-active');
        if (slide) slide.setAttribute('data-comment-count', String(n));
    }
    function talkCmRefreshCaptcha(panel) {
        if (!panel || panel.getAttribute('data-k-cm-verify') !== '1') return;
        var img = panel.querySelector('[data-k-cm-captcha-img]');
        var idInput = panel.querySelector('[data-k-cm-captcha-id]');
        var codeInput = panel.querySelector('[data-k-cm-captcha-code]');
        if (!img) return;
        fetch('/api/captcha', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return null; }); })
            .then(function (j) {
                var d = j && j.status === 'ok' ? j.data : null;
                if (!d || !d.image) { img.removeAttribute('src'); return; }
                img.src = d.image;
                if (idInput) idInput.value = d.captcha_id || '';
                if (codeInput) codeInput.value = '';
            }).catch(function () { img.removeAttribute('src'); });
    }
    /** 反馈面板（弹层 / 播放页内嵌）复用留言板接口，`gbook.verify` 开启时同样要出图形码。 */
    function fbRefreshCaptcha(panel) {
        if (!panel || panel.getAttribute('data-k-fb-verify') !== '1') return;
        var img = panel.querySelector('[data-k-fb-captcha-img]');
        var idInput = panel.querySelector('[data-k-fb-captcha-id]');
        var codeInput = panel.querySelector('[data-k-fb-captcha-code]');
        if (!img) return;
        if (img.getAttribute('data-k-fb-cap-bound') !== '1') {
            img.setAttribute('data-k-fb-cap-bound', '1');
            img.addEventListener('click', function () { fbRefreshCaptcha(panel); });
        }
        fetch('/api/captcha', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return null; }); })
            .then(function (j) {
                var d = j && j.status === 'ok' ? j.data : null;
                if (!d || !d.image) { img.removeAttribute('src'); return; }
                img.src = d.image;
                if (idInput) idInput.value = d.captcha_id || '';
                if (codeInput) codeInput.value = '';
            }).catch(function () { img.removeAttribute('src'); });
    }
    function loadTalkComments(panel, opts) {
        opts = opts || {};
        if (!panel) return;
        var mid = parseInt(panel.getAttribute('data-k-cm-mid'), 10) || 1;
        var rid = parseInt(panel.getAttribute('data-k-cm-rid'), 10) || 0;
        if (rid <= 0) return;
        var list = panel.querySelector('[data-k-cm-list]');
        if (!list) return;
        if (!opts.silent) list.setAttribute('data-k-cm-loading', '1');
        var url = '/api/comments?mid=' + encodeURIComponent(mid) +
            '&rid=' + encodeURIComponent(rid) + '&page=1&per_page=20';
        fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().catch(function () { return null; }); })
            .then(function (j) {
                list.removeAttribute('data-k-cm-loading');
                if (!j || j.status !== 'ok' || !j.data) return;
                var items = j.data.items || [];
                var total = (j.data.pagination && j.data.pagination.total != null)
                    ? j.data.pagination.total : items.length;
                talkCmUpdateBadge(total);
                if (opts.silent && panel.hidden) {
                    // 仅刷新角标，不动列表 DOM（避免未打开时闪空态）
                    panel.setAttribute('data-k-cm-total', String(total));
                    return;
                }
                var emptyHtml =
                    '<div class="k-talk__empty" data-k-cm-empty>' +
                    '<p class="k-talk__empty-title">还没有公开讨论</p>' +
                    '<p class="k-talk__empty-desc">写下第一句观后感。</p></div>';
                if (!items.length) {
                    list.innerHTML = emptyHtml;
                    return;
                }
                var html = '';
                for (var i = 0; i < items.length; i++) {
                    html += talkCmBuildThread(items[i]);
                }
                list.innerHTML = html;
                panel.setAttribute('data-k-cm-total', String(total));
            })
            .catch(function () { list.removeAttribute('data-k-cm-loading'); });
    }
    function submitTalkComment(panel) {
        if (!panel) return;
        var input = panel.querySelector('[data-k-cm-input]');
        var btn = panel.querySelector('[data-k-cm-submit]');
        var text = input ? String(input.value || '').trim() : '';
        if (!text) {
            kanjuToast(window.__kanjuT('toast_comment_empty'));
            if (input) input.focus();
            return;
        }
        var mid = parseInt(panel.getAttribute('data-k-cm-mid'), 10) || 1;
        var rid = parseInt(panel.getAttribute('data-k-cm-rid'), 10) || 0;
        if (rid <= 0) {
            kanjuToast(window.__kanjuT('toast_comment_fail'));
            return;
        }
        var replyPid = parseInt(panel.getAttribute('data-k-cm-reply-pid'), 10) || 0;
        var payload = { mid: mid, rid: rid, pid: replyPid > 0 ? replyPid : 0, content: text };
        if (panel.getAttribute('data-k-cm-verify') === '1') {
            var codeEl = panel.querySelector('[data-k-cm-captcha-code]');
            var idEl = panel.querySelector('[data-k-cm-captcha-id]');
            var code = codeEl ? String(codeEl.value || '').trim() : '';
            if (!code) {
                kanjuToast(window.__kanjuT('toast_comment_captcha'));
                if (codeEl) codeEl.focus();
                return;
            }
            payload.captcha_code = code;
            payload.captcha_id = idEl ? idEl.value : '';
        }
        if (btn && btn.getAttribute('data-k-cm-busy') === '1') return;
        if (btn) btn.setAttribute('data-k-cm-busy', '1');
        var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
        if (window.__kanjuBearer) headers['Authorization'] = 'Bearer ' + window.__kanjuBearer;
        fetch('/api/comments', {
            method: 'POST',
            credentials: 'same-origin',
            headers: headers,
            body: JSON.stringify(payload)
        }).then(function (r) {
            return r.json().catch(function () { return null; }).then(function (j) {
                return { ok: r.ok, status: r.status, j: j };
            });
        }).then(function (res) {
            if (btn) btn.removeAttribute('data-k-cm-busy');
            if (res.ok && res.j && res.j.status === 'ok') {
                var pending = res.j.data && parseInt(res.j.data.status, 10) === 0;
                if (input) input.value = '';
                panel.removeAttribute('data-k-cm-reply-pid');
                var hint = panel.querySelector('[data-k-cm-reply-hint]');
                if (hint) { hint.hidden = true; hint.textContent = ''; }
                talkCmRefreshCaptcha(panel);
                if (pending) {
                    kanjuToast(window.__kanjuLabel('toast_comment_pending', '评论已提交，等待审核'));
                } else {
                    kanjuToast(window.__kanjuT('toast_comment_ok'));
                    loadTalkComments(panel);
                }
                return;
            }
            if (res.status === 401 || (res.j && res.j.error === 'unauthenticated')) {
                kanjuToast(window.__kanjuT('login_required'));
                if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                return;
            }
            var msg = (res.j && res.j.message) || window.__kanjuT('toast_comment_fail');
            kanjuToast(msg);
            talkCmRefreshCaptcha(panel);
        }).catch(function () {
            if (btn) btn.removeAttribute('data-k-cm-busy');
            kanjuToast(window.__kanjuT('toast_comment_fail'));
            talkCmRefreshCaptcha(panel);
        });
    }
    function bindTalkComments(panel) {
        if (!panel || panel.getAttribute('data-k-cm-bound') === '1') return;
        panel.setAttribute('data-k-cm-bound', '1');
        var send = panel.querySelector('[data-k-cm-submit]');
        if (send) {
            send.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                submitTalkComment(panel);
            });
        }
        var input = panel.querySelector('[data-k-cm-input]');
        if (input) {
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' && !e.shiftKey) {
                    e.preventDefault();
                    submitTalkComment(panel);
                }
            });
        }
        var capImg = panel.querySelector('[data-k-cm-captcha-img]');
        if (capImg) {
            capImg.addEventListener('click', function () { talkCmRefreshCaptcha(panel); });
            talkCmRefreshCaptcha(panel);
        }

        // 列表交互：展开/收起回复、点赞、回复、参与讨论（事件委托）
        var list = panel.querySelector('[data-k-cm-list]');
        if (list && list.getAttribute('data-k-cm-actions') !== '1') {
            list.setAttribute('data-k-cm-actions', '1');
            list.addEventListener('click', function (e) {
                var t = e.target;
                if (!t || !t.closest) return;
                var toggle = t.closest('[data-k-cm-toggle]');
                if (toggle) {
                    e.preventDefault();
                    var tid = toggle.getAttribute('data-k-cm-toggle');
                    var box = list.querySelector('[data-k-cm-replies="' + tid + '"]');
                    if (!box) return;
                    var open = box.hidden;
                    box.hidden = !open;
                    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                    var n = box.querySelectorAll('.k-cm__item').length;
                    toggle.textContent = open ? '收起回复' : ('展开 ' + n + ' 条回复');
                    return;
                }
                var likeBtn = t.closest('[data-k-cm-like]');
                if (likeBtn) {
                    e.preventDefault();
                    if (likeBtn.getAttribute('data-busy') === '1') return;
                    var lid = likeBtn.getAttribute('data-k-cm-like');
                    likeBtn.setAttribute('data-busy', '1');
                    var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
                    if (window.__kanjuBearer) headers['Authorization'] = 'Bearer ' + window.__kanjuBearer;
                    fetch('/api/comments/' + encodeURIComponent(lid) + '/vote', {
                        method: 'POST', credentials: 'same-origin', headers: headers,
                        body: JSON.stringify({ direction: 'up' })
                    }).then(function (r) {
                        likeBtn.removeAttribute('data-busy');
                        if (r.status === 401) {
                            kanjuToast(window.__kanjuT('login_required'));
                            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            return;
                        }
                        if (!r.ok && r.status !== 204) {
                            // 评论顶踩照 v10 有 30 秒去重窗口（v10 Cookie 的 v11 等价），
                            // 窗口内重复提交返回 429。这不是失败：按钮保持已赞态、计数不动，
                            // 避免用户看到「点赞失败」以为点赞没生效。
                            if (r.status === 429) {
                                likeBtn.classList.add('is-on');
                                kanjuToast(window.__kanjuT('toast_comment_liked'));
                                return;
                            }
                            kanjuToast(window.__kanjuT('toast_comment_like_fail'));
                            return;
                        }
                        likeBtn.classList.add('is-on');
                        var nEl = likeBtn.querySelector('[data-k-cm-like-n]');
                        if (nEl) nEl.textContent = String((parseInt(nEl.textContent, 10) || 0) + 1);
                    }).catch(function () {
                        likeBtn.removeAttribute('data-busy');
                        kanjuToast(window.__kanjuLabel('toast_comment_like_fail', '点赞失败'));
                    });
                    return;
                }
                var replyBtn = t.closest('[data-k-cm-reply], [data-k-cm-join]');
                if (replyBtn) {
                    e.preventDefault();
                    var pid = replyBtn.getAttribute('data-k-cm-reply') || replyBtn.getAttribute('data-k-cm-join');
                    var rname = replyBtn.getAttribute('data-k-cm-reply-name') || '';
                    panel.setAttribute('data-k-cm-reply-pid', String(pid || '0'));
                    var hint = panel.querySelector('[data-k-cm-reply-hint]');
                    if (hint) {
                        hint.hidden = false;
                        hint.innerHTML = '回复 <b>' + talkCmEscText(rname || ('#' + pid)) + '</b> <button type="button" class="k-cm__reply-cancel" data-k-cm-reply-cancel>取消</button>';
                    }
                    var inp = panel.querySelector('[data-k-cm-input]');
                    if (inp) { inp.focus(); inp.placeholder = rname ? ('回复 @' + rname) : '写一句回复'; }
                    // 若点「N 条回复/参与讨论」且有折叠区，顺带展开
                    var tog = list.querySelector('[data-k-cm-toggle="' + pid + '"]');
                    var box2 = list.querySelector('[data-k-cm-replies="' + pid + '"]');
                    if (tog && box2 && box2.hidden) tog.click();
                    return;
                }
            });
        }
        panel.addEventListener('click', function (e) {
            var c = e.target && e.target.closest && e.target.closest('[data-k-cm-reply-cancel]');
            if (!c) return;
            e.preventDefault();
            panel.removeAttribute('data-k-cm-reply-pid');
            var hint = panel.querySelector('[data-k-cm-reply-hint]');
            if (hint) { hint.hidden = true; hint.textContent = ''; }
            var inp = panel.querySelector('[data-k-cm-input]');
            if (inp) inp.placeholder = '写一句刚看完的感受';
        });

        // 对外暴露刷新，供切到讨论 tab 时调用
        panel._kLoadComments = function () { loadTalkComments(panel); };
    }

    window.kanjuTalk = {
        load: loadTalkComments,
        bind: bindTalkComments,
        updateBadge: talkCmUpdateBadge,
        syncRid: syncCommentOverlayRid,
        // 弹层每次打开都换一张新图：旧图可能已过期，服务端会直接判 captcha_invalid。
        refreshCaptcha: talkCmRefreshCaptcha,
        openOverlay: function (triggerEl) {
            var panel = document.getElementById('k-ov-comment') || document.querySelector('[data-k-ov="comment"]');
            if (!panel) return;
            syncCommentOverlayRid(panel, triggerEl || null);
            bindTalkComments(panel);
            if (window.kanjuOverlay && window.kanjuOverlay.open) {
                window.kanjuOverlay.open('comment', undefined, triggerEl || null);
            } else {
                panel.hidden = false;
                loadTalkComments(panel);
            }
        }
    };
    window.kanjuFeedback = { refreshCaptcha: fbRefreshCaptcha };

        /** 讨论 / 反馈 inline 面板 + FAB 快捷切反馈（对照源站右侧栏切 panel，不弹层）。 */
    function initTalkFeedbackPanels(root) {
        var scope = root || document;
        var aside = scope.querySelector ? scope.querySelector('.k-aside') : null;
        if (!aside && scope.classList && scope.classList.contains('k-aside')) aside = scope;
        if (!aside) aside = document.querySelector('.k-aside');
        if (!aside) {
            // 仍绑定全局 FAB（详情/404）
        } else if (aside.getAttribute('data-k-tf-bound') !== '1') {
            aside.setAttribute('data-k-tf-bound', '1');
            var talkTab = aside.querySelector('[data-k-talk-tab]');
            var fbTab = aside.querySelector('[data-k-fb-tab]');
            var talkPanel = aside.querySelector('[data-k-talk-panel]');
            var fbPanel = aside.querySelector('[data-k-fb-panel]');

            function showTalk(e) {
                if (e) { e.preventDefault(); e.stopPropagation(); }
                if (!talkPanel) return;
                asideRemoveExtraPanels(aside);
                aside.setAttribute('data-k-panel', 'talk');
                asideShowEl(talkPanel);
                asideSetTab(aside, '[data-k-talk-tab]');
                // 归零侧栏滚动，避免 sticky tabs 压住首条评论（勿 scrollIntoView 把面板顶到 tabs 下）
                try { aside.scrollTop = 0; } catch (ex) {}
                try {
                    var list = talkPanel.querySelector('[data-k-cm-list]');
                    if (list) list.scrollTop = 0;
                } catch (ex2) {}
                if (talkPanel._kLoadComments) talkPanel._kLoadComments();
                else loadTalkComments(talkPanel);
                if (talkPanel.getAttribute('data-k-cm-verify') === '1') talkCmRefreshCaptcha(talkPanel);
            }
            function showFb(e) {
                if (e) { e.preventDefault(); e.stopPropagation(); }
                if (!fbPanel) return;
                asideRemoveExtraPanels(aside);
                aside.setAttribute('data-k-panel', 'feedback');
                asideShowEl(fbPanel);
                asideSetTab(aside, '[data-k-fb-tab]');
                try { aside.scrollTop = 0; } catch (ex) {}
                if (fbPanel.getAttribute('data-k-fb-verify') === '1') fbRefreshCaptcha(fbPanel);
            }
            if (talkTab) talkTab.addEventListener('click', showTalk);
            if (fbTab) fbTab.addEventListener('click', showFb);
            aside._kShowTalk = showTalk;
            aside._kShowFb = showFb;
        }

        var fabs = scope.querySelectorAll('[data-k-aside-panel]:not([data-k-bound])');
        for (var fi = 0; fi < fabs.length; fi++) {
            fabs[fi].setAttribute('data-k-bound', '1');
            fabs[fi].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var which = this.getAttribute('data-k-aside-panel') || 'feedback';
                var a = document.querySelector('.k-aside');
                if (a && which === 'feedback' && a._kShowFb) { a._kShowFb(); return; }
                if (a && which === 'talk' && a._kShowTalk) { a._kShowTalk(); return; }
                // 无 aside 时退回弹层
                if (window.kanjuOverlay) window.kanjuOverlay.open(which === 'talk' ? 'comment' : 'feedback');
            });
        }
    }


    /** 播放页侧栏「投屏」：对照 mirror 切到空态面板（TV版 / DLNA），无真投屏。 */
    function initCastPanel(root) {
        var scope = root || document;
        var aside = scope.querySelector ? scope.querySelector('.k-aside') : null;
        if (!aside && scope.classList && scope.classList.contains('k-aside')) aside = scope;
        if (!aside) aside = document.querySelector('.k-aside');
        if (!aside) return;
        var panel = aside.querySelector('[data-k-cast-panel]');
        if (!panel) return;
        if (aside.getAttribute('data-k-cast-bound') === '1') return;
        aside.setAttribute('data-k-cast-bound', '1');

        function setTabCurrent(which) {
            var nav = aside.querySelector('.k-aside__tabs');
            if (!nav) return;
            var all = nav.querySelectorAll('a');
            for (var i = 0; i < all.length; i++) all[i].removeAttribute('aria-current');
            var el = nav.querySelector(which === 'cast' ? '[data-k-cast-tab]' : '[data-k-eps-tab]');
            if (el) el.setAttribute('aria-current', 'page');
        }

        function showCast() {
            if (typeof asideRemoveExtraPanels === 'function') asideRemoveExtraPanels(aside);
            else {
                var info = aside.querySelector('[data-k-info]');
                if (info) { info.hidden = true; info.setAttribute('hidden', ''); }
            }
            aside.setAttribute('data-k-panel', 'cast');
            panel.hidden = false;
            panel.removeAttribute('hidden');
            setTabCurrent('cast');
            try { panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
        }

        function setProv(name) {
            var provs = panel.querySelectorAll('[data-k-cast-prov]');
            for (var i = 0; i < provs.length; i++) {
                var on = provs[i].getAttribute('data-k-cast-prov') === name;
                provs[i].classList.toggle('is-active', on);
                provs[i].setAttribute('aria-selected', on ? 'true' : 'false');
            }
            var panes = panel.querySelectorAll('[data-k-cast-pane]');
            for (var j = 0; j < panes.length; j++) {
                var show = panes[j].getAttribute('data-k-cast-pane') === name;
                panes[j].hidden = !show;
                if (show) panes[j].removeAttribute('hidden');
                else panes[j].setAttribute('hidden', '');
            }
        }

        var tabs = aside.querySelectorAll('[data-k-cast-tab]');
        for (var ti = 0; ti < tabs.length; ti++) {
            tabs[ti].addEventListener('click', function (e) {
                e.preventDefault();
                showCast();
            });
        }

        var provBtns = panel.querySelectorAll('[data-k-cast-prov]');
        for (var pi = 0; pi < provBtns.length; pi++) {
            provBtns[pi].addEventListener('click', function () {
                setProv(this.getAttribute('data-k-cast-prov') || 'tv');
            });
        }

        var addBtn = panel.querySelector('[data-k-cast-add]');
        if (addBtn) {
            addBtn.addEventListener('click', function () {
                kanjuToast(window.__kanjuT('cast_soon'));
            });
        }
        var refreshes = panel.querySelectorAll('[data-k-cast-refresh]');
        for (var ri = 0; ri < refreshes.length; ri++) {
            refreshes[ri].addEventListener('click', function () {
                kanjuToast(window.__kanjuT('cast_refreshed'));
            });
        }
    }

    /** 左栏动作钮（任务 1.7）：notify 开通知；share 开分享弹层；app 为 /download 真链接。 */
    function initRailActions(root) {
        var scope = root || document;
        var els = scope.querySelectorAll('[data-k-action]:not([data-k-bound])');
        for (var i = 0; i < els.length; i++) {
            els[i].setAttribute('data-k-bound', '1');
            els[i].addEventListener('click', function (e) {
                var act = this.getAttribute('data-k-action');
                if (act === 'share') {
                    e.preventDefault();
                    fillShareUrl();
                    if (window.kanjuOverlay) window.kanjuOverlay.open('share');
                    return;
                }
                if (act === 'notify') {
                    e.preventDefault();
                    openNotifyPanel();
                    return;
                }
                if (act === 'cast') { e.preventDefault(); return; }
                if (act === 'app') return;   /* /download 真链接，不拦 */
                e.preventDefault();           /* 其余（more 等）= 明确占位入口 */
                kanjuToast(window.__kanjuT('toast_soon'));
            });
        }
    }

    /** composer 状态（任务 1.8）：范围 all|title|cast、模式 quick|smart；
        skill=image 为 AI 生图（对照源站 image_generation）。
        localStorage 记忆；/ai-chat?scope=&mode= 的 URL 参数优先（落地页回显）。 */
    var CM = { scope: 'all', mode: 'quick', skill: null, ready: false };
    var CM_DEFAULT_PH = '';

    function cmLoad() {
        if (CM.ready) return;
        CM.ready = true;
        window.kanjuComposer = CM;
        try {
            CM.scope = localStorage.getItem('k_scope') || 'all';
            CM.mode = localStorage.getItem('k_mode') || 'quick';
            CM.skill = localStorage.getItem('k_skill') === 'image' ? 'image' : null;
        } catch (e) { /* 隐私模式忽略 */ }
        var q = new URLSearchParams(window.location.search);
        var s = q.get('scope'), m = q.get('mode'), sk = q.get('skill');
        if (s === 'all' || s === 'title' || s === 'cast') CM.scope = s;
        if (m === 'quick' || m === 'smart') CM.mode = m;
        if (sk === 'image') CM.skill = 'image';
        else if (sk === '' || sk === '0' || sk === 'none') CM.skill = null;
    }

    function cmSave() {
        try {
            localStorage.setItem('k_scope', CM.scope);
            localStorage.setItem('k_mode', CM.mode);
            if (CM.skill === 'image') localStorage.setItem('k_skill', 'image');
            else localStorage.removeItem('k_skill');
        } catch (e) { /* 隐私模式忽略 */ }
    }

    /* 胶囊用短标签；菜单标题用完整「综合搜索」等文案 */
    var CM_SCOPE_CHIP = { all: 'cmenu_chip_all', title: 'cmenu_chip_title', cast: 'cmenu_chip_cast' };

    /** @文生图 / @午夜剧场 唤醒（对照源站 midnight-theater-composer-route） */
    function parseComposerSkill(raw) {
        var t = String(raw || '').trimStart();
        var mid = t.match(/^@午夜剧场\s*/u);
        if (mid) return { skill: 'midnight', text: t.slice(mid[0].length).trim() };
        var img = t.match(/^@(文生图|AI生图|ai生图|生图)\s*/u);
        if (img) return { skill: 'image', text: t.slice(img[0].length).trim() };
        return { skill: null, text: String(raw || '').trim() };
    }

    /** 会话页发送看 data-k-chat-skill；与 CM.skill / 胶囊保持一致。 */
    function cmSyncChatSkillAttr() {
        var hosts = document.querySelectorAll('[data-k-chat]');
        for (var i = 0; i < hosts.length; i++) {
            if (CM.skill === 'image') hosts[i].setAttribute('data-k-chat-skill', 'image');
            else hosts[i].removeAttribute('data-k-chat-skill');
        }
    }

    function cmEnterImageSkill() {
        cmLoad();
        CM.skill = 'image';
        cmSave();
        cmSyncChips();
        var inputs = document.querySelectorAll('.k-composer__input');
        for (var i = 0; i < inputs.length; i++) {
            try { inputs[i].focus(); } catch (e) {}
        }
    }

    function cmClearSkill() {
        cmLoad();
        CM.skill = null;
        cmSave();
        cmSyncChips();
    }

    window.kanjuEnterImageSkill = cmEnterImageSkill;
    window.kanjuClearComposerSkill = cmClearSkill;
    window.kanjuSyncComposerChips = cmSyncChips;

    function cmSyncPlaceholders() {
        var inputs = document.querySelectorAll('.k-composer__input');
        for (var i = 0; i < inputs.length; i++) {
            var el = inputs[i];
            if (!el.getAttribute('data-k-ph-default')) {
                el.setAttribute('data-k-ph-default', el.getAttribute('placeholder') || CM_DEFAULT_PH || '');
            }
            var ph = CM.skill === 'image'
                ? window.__kanjuT('img_ph')
                : (el.getAttribute('data-k-ph-default') || '');
            el.setAttribute('placeholder', ph);
        }
    }

    /** 生图技能时露出可关闭胶囊；模式/范围改在工具条与「+」面板同步。 */
    function cmSyncChips() {
        var chips = document.querySelectorAll('[data-k-chip]');
        for (var i = 0; i < chips.length; i++) {
            var chip = chips[i];
            if (CM.skill === 'image') {
                chip.hidden = false;
                chip.classList.add('is-skill');
                chip.setAttribute('data-k-skill', 'image');
                chip.innerHTML =
                    '<span data-k-chip-label>' + window.__kanjuT('img_chip') + '</span>' +
                    '<button type="button" class="k-composer__chip-x" data-k-chip-clear aria-label="' +
                    (window.__kanjuT('sec_back') || '关闭') + '">' + kanjuIconSvg('close', 12) + '</button>';
            } else {
                chip.hidden = true;
                chip.classList.remove('is-skill');
                chip.removeAttribute('data-k-skill');
            }
        }
        cmSyncPlaceholders();
        cmSyncChatSkillAttr();
        var picks = document.querySelectorAll('[data-k-composer] [data-k-scope], [data-k-composer] [data-k-mode-opt], #k-cmenu [data-k-scope], #k-cmenu [data-k-mode-opt]');
        for (var j = 0; j < picks.length; j++) {
            var el = picks[j];
            var on = el.hasAttribute('data-k-scope')
                ? el.getAttribute('data-k-scope') === CM.scope
                : el.getAttribute('data-k-mode-opt') === CM.mode;
            el.setAttribute('aria-checked', on ? 'true' : 'false');
            el.classList.toggle('is-on', on);
        }
        var modeHosts = document.querySelectorAll('[data-k-composer] .k-composer__modes');
        for (var m = 0; m < modeHosts.length; m++) {
            modeHosts[m].setAttribute('data-k-mode', CM.mode === 'smart' ? 'smart' : 'quick');
        }
        var hint = document.querySelector('#k-cmenu [data-k-cmenu-mode-hint]');
        if (hint) {
            hint.textContent = window.__kanjuT(CM.mode === 'quick' ? 'mode_hint_fast' : 'mode_hint_smart');
        }
        var imgItems = document.querySelectorAll('[data-k-cmenu-img]');
        for (var k = 0; k < imgItems.length; k++) {
            imgItems[k].classList.toggle('is-on', CM.skill === 'image');
        }
    }

    function cmSetPlusOpen(composer, open) {
        if (!composer) return;
        var panel = composer.querySelector('[data-k-composer-panel]');
        var plus = composer.querySelector('[data-k-composer-plus], .k-composer__plus');
        var plusIco = composer.querySelector('[data-k-plus-ico]');
        var closeIco = composer.querySelector('[data-k-close-ico]');
        var foots = composer.querySelectorAll('[data-k-cmenu-img], [data-k-cmenu-midnight]');
        var fi;
        if (open) {
            composer.setAttribute('data-k-menu-open', '1');
            if (panel) panel.setAttribute('aria-hidden', 'false');
            if (plus) plus.setAttribute('aria-expanded', 'true');
            if (plusIco) plusIco.hidden = true;
            if (closeIco) closeIco.hidden = false;
            for (fi = 0; fi < foots.length; fi++) foots[fi].removeAttribute('tabindex');
        } else {
            composer.removeAttribute('data-k-menu-open');
            if (panel) panel.setAttribute('aria-hidden', 'true');
            if (plus) plus.setAttribute('aria-expanded', 'false');
            if (plusIco) plusIco.hidden = false;
            if (closeIco) closeIco.hidden = true;
            for (fi = 0; fi < foots.length; fi++) foots[fi].setAttribute('tabindex', '-1');
        }
    }

    function cmClose() {
        var composers = document.querySelectorAll('[data-k-composer][data-k-menu-open="1"]');
        for (var i = 0; i < composers.length; i++) cmSetPlusOpen(composers[i], false);
        var menu = document.getElementById('k-cmenu');
        if (menu) menu.hidden = true;
    }

    function cmToggleMenu(anchor) {
        var composer = anchor && anchor.closest ? anchor.closest('[data-k-composer]') : null;
        if (!composer) return;
        cmLoad();
        cmSyncChips();
        var open = composer.getAttribute('data-k-menu-open') === '1';
        // 先关其它 composer 的面板，再切换当前
        cmClose();
        if (!open) cmSetPlusOpen(composer, true);
    }


    /** 精确「午夜剧场」（trim）→ /midnight-theater；菜单/@唤醒同路径。 */
    function isMidnightTheaterQuery(q) {
        return String(q || '').trim() === '午夜剧场';
    }

    var MIDNIGHT_TAB_KEY = 'k_midnight_tab_v1';

    function resetMidnightTabForEntry() {
        try { localStorage.setItem(MIDNIGHT_TAB_KEY, 'lists'); } catch (e) {}
    }

    function initMidnightEntryTabReset() {
        if (document.documentElement.hasAttribute('data-k-mid-entry-tab-bound')) return;
        document.documentElement.setAttribute('data-k-mid-entry-tab-bound', '1');
        document.addEventListener('click', function (e) {
            var a = e.target.closest && e.target.closest('a[href]');
            if (!a) return;
            var href = (a.getAttribute('href') || '').split('#')[0];
            if (href.indexOf('midnight-theater') < 0) return;
            if (/\/midnight-theater\/?$/.test(location.pathname || '')) return;
            resetMidnightTabForEntry();
        }, true);
    }

    function goMidnightTheater() {
        resetMidnightTabForEntry();
        window.location.href = '/midnight-theater';
    }

    /** ：站点关了 AI 搜索（`<html data-k-ai="0">`，由 base.twig 按 `ai_search_enabled` 输出） */
    function kanjuAiOff() {
        return document.documentElement.getAttribute('data-k-ai') === '0';
    }

    function aiChatLandingUrl(q, scope, mode) {
        // AI 关闭：composer、推荐 chip 等一律落普通搜索（服务端 /ai-chat 在 kanju 下也会 302 到这里）
        if (kanjuAiOff()) return kanjuContentPath('/search?wd=' + encodeURIComponent(q));
        var url = '/ai-chat?wd=' + encodeURIComponent(q);
        if (scope && scope !== 'all') url += '&scope=' + encodeURIComponent(scope);
        if (mode && mode !== 'quick') url += '&mode=' + encodeURIComponent(mode);
        return kanjuContentPath(url);
    }

    /** 解析带 wd 的 /ai-chat 链（含 /{lang}/ai-chat）；无 wd 返回 null。 */
    function parseAiChatWdHref(href) {
        try {
            var u = new URL(href, location.origin);
            var path = (u.pathname || '').replace(/\/+$/, '');
            if (!/\/ai-chat$/.test(path)) return null;
            var wd = (u.searchParams.get('wd') || '').trim();
            if (!wd) return null;
            var scope = u.searchParams.get('scope') || 'all';
            var mode = u.searchParams.get('mode') || 'quick';
            if (scope !== 'all' && scope !== 'title' && scope !== 'cast') scope = 'all';
            if (mode !== 'quick' && mode !== 'smart') mode = 'quick';
            return { wd: wd, scope: scope, mode: mode, href: u.pathname + u.search };
        } catch (e) {
            return null;
        }
    }

    /** 播放页等：点「找类似」等 /ai-chat?wd= 链 — 禁 boost，直接建会话（避免只换 #app-main 不 boot）。 */
    function initAiChatWdLinks(root) {
        var scope = root || document;
        var links = scope.querySelectorAll('a[href]:not([data-k-ai-wd-bound])');
        for (var i = 0; i < links.length; i++) {
            var a = links[i];
            var parsed = parseAiChatWdHref(a.getAttribute('href') || '');
            if (!parsed) continue;
            a.setAttribute('data-k-ai-wd-bound', '1');
            a.setAttribute('hx-boost', 'false');
            a.addEventListener('click', function (e) {
                var el = e.currentTarget;
                var p = parseAiChatWdHref(el.getAttribute('href') || '');
                if (!p) return;
                e.preventDefault();
                if (isMidnightTheaterQuery(p.wd)) { goMidnightTheater(); return; }
                cmLoad();
                cmSave();
                if (typeof window.kanjuStartAiSession === 'function') {
                    window.kanjuStartAiSession(p.wd, { scope: p.scope, mode: p.mode }).catch(function () {
                        window.location.href = p.href;
                    });
                } else {
                    window.location.href = p.href;
                }
            });
        }
    }

    function composerGo(input) {
        var raw = (input && input.value) || '';
        var parsed = parseComposerSkill(raw);
        if (parsed.skill === 'midnight' || isMidnightTheaterQuery(parsed.text || raw)) {
            goMidnightTheater();
            return;
        }
        if (kanjuAiOff()) {
            var plain = String(parsed.text || raw || '').trim();
            if (plain) window.location.href = aiChatLandingUrl(plain);
            return;
        }
        cmLoad();
        if (parsed.skill === 'image') {
            CM.skill = 'image';
            cmSave();
            cmSyncChips();
            if (input) input.value = parsed.text || '';
            if (!parsed.text) {
                try { input && input.focus(); } catch (e) {}
                return;
            }
            raw = parsed.text;
        }
        var q = String(raw || '').trim();
        if (!q) return;
        cmSave();
        var opts = { scope: CM.scope, mode: CM.mode, skill: CM.skill || null };
        if (CM.skill === 'image') {
            if (typeof window.kanjuStartAiImage === 'function') {
                window.kanjuStartAiImage(q, opts);
                return;
            }
            opts.skill = 'image';
        }
        if (typeof window.kanjuStartAiSession === 'function') {
            window.kanjuStartAiSession(q, opts).catch(function () {
                window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
            });
            return;
        }
        window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
    }

    /** 片库搜 /search/hub：默认 GET /search（行式）；勾选「问AI」→ /ai-chat?wd=（智能搜会话）。 */
    /** 经典搜限流友好：表单短 cooldown 提示 + 限流页「稍后再试」。不绕过后台 timespan。 */
    function initSearchRateGuard(root) {
        var scope = root || document;
        var KEY = 'kanju_srch_cd';
        var forms = scope.querySelectorAll('form[data-k-search-form]:not([data-k-srch-cd-bound])');
        for (var i = 0; i < forms.length; i++) {
            var form = forms[i];
            form.setAttribute('data-k-srch-cd-bound', '1');
            form.addEventListener('submit', function (e) {
                var f = e.currentTarget;
                var input = f.querySelector('input[name="wd"]');
                var q = ((input && input.value) || '').trim();
                if (!q) return;
                if (isMidnightTheaterQuery(q)) { e.preventDefault(); goMidnightTheater(); return; }
                var sec = parseInt(f.getAttribute('data-k-search-cooldown') || '3', 10);
                if (!(sec > 0)) sec = 3;
                var last = 0;
                try { last = parseInt(sessionStorage.getItem(KEY) || '0', 10) || 0; } catch (err) {}
                var now = Date.now();
                if (last && now - last < sec * 1000) {
                    e.preventDefault();
                    kanjuToast(window.__kanjuT('toast_srch_wait') || window.__kanjuT('srch_rate_wait') || '请稍等几秒再搜索');
                    return;
                }
                try { sessionStorage.setItem(KEY, String(now)); } catch (err2) {}
            });
        }
        var retries = scope.querySelectorAll('[data-k-search-retry]:not([data-k-bound])');
        for (var j = 0; j < retries.length; j++) {
            var btn = retries[j];
            btn.setAttribute('data-k-bound', '1');
            btn.addEventListener('click', function () {
                var box = this.closest('[data-k-search-rate]');
                var wait = box ? parseInt(box.getAttribute('data-retry-after') || '3', 10) : 3;
                if (!(wait > 0)) wait = 3;
                var last = 0;
                try { last = parseInt(sessionStorage.getItem(KEY) || '0', 10) || 0; } catch (err3) {}
                var elapsed = Date.now() - last;
                if (last && elapsed < wait * 1000) {
                    kanjuToast(window.__kanjuT('toast_srch_wait') || '请稍等几秒再搜索');
                    return;
                }
                var form = document.querySelector('form[data-k-search-form]');
                if (form) form.requestSubmit ? form.requestSubmit() : form.submit();
                else window.location.reload();
            });
        }
    }

    function initSearchHub(root) {
        var scope = root || document;
        var forms = scope.querySelectorAll('#searchHubForm:not([data-k-shub-bound]), form.k-shub__form[action="/search"]:not([data-k-shub-bound])');
        for (var i = 0; i < forms.length; i++) {
            var form = forms[i];
            // 跳过 /search 页自带的同壳表单（无 AskAI checkbox，普通 GET 即可）
            if (!form.id && !form.querySelector('#searchHubAskAi')) {
                continue;
            }
            form.setAttribute('data-k-shub-bound', '1');
            form.addEventListener('submit', function (e) {
                var f = e.currentTarget;
                var input = f.querySelector('input[name="wd"], #searchHubWd');
                var q = ((input && input.value) || '').trim();
                if (isMidnightTheaterQuery(q)) { e.preventDefault(); goMidnightTheater(); return; }
                var ask = f.querySelector('#searchHubAskAi');
                if (ask && ask.checked) {
                    e.preventDefault();
                    if (!q) { if (input) input.focus(); return; }
                    cmLoad();
                    if (typeof window.kanjuStartAiSession === 'function') {
                        window.kanjuStartAiSession(q, { scope: CM.scope, mode: CM.mode }).catch(function () {
                            window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
                        });
                    } else {
                        window.location.href = aiChatLandingUrl(q, CM.scope, CM.mode);
                    }
                }
                // 未勾选：浏览器默认 GET /search?wd=
            });
        }
    }

        /** composer 接线（任务 1.8）：容器 data-k-composer —— 发送建会话进 /ai-chat/:id，
        「+」开菜单，麦克风占位提示；Enter 提交。首页 / AI 落地 / AI 会话页共用。 */

    /* ── composer 语音转文字（对照源站 movie-voice-pad；优先 Web Speech） ── */
    var VOICE_MAX_MS = 15000;
    /* 探测/上传都要有界：连接一直 pending 时不能把语音状态永久卡住*/
    var VOICE_PROBE_TIMEOUT_MS = 5000;
    var VOICE_UPLOAD_TIMEOUT_MS = 30000;
    var VoiceCtl = {
        active: false,
        state: 'idle',
        composer: null,
        pad: null,
        recognition: null,
        engine: null,          // null = 未探测；'server' = 本站语音转写；'web' = 浏览器识别
        asrProbe: null,
        asrProbeCtl: null,
        asrProbeToken: '',
        asrProbeAt: 0,
        captureSeq: 0,
        sessionId: 0,
        requestSeq: 0,
        uploadCtl: null,
        recorder: null,
        capture: null,
        webSeq: 0,
        pressSeq: 0,
        asrProbeCancel: null,
        uploadCancel: null,
        stream: null,
        chunks: [],
        pointerId: null,
        startedAt: 0,
        elapsedMs: 0,
        transcript: '',
        interim: '',
        timerTick: null,
        timerMax: null,
        mockTimer: null,
        error: ''
    };

    function voiceIsMobile() {
        try {
            return !!(window.matchMedia && (
                window.matchMedia('(pointer: coarse)').matches ||
                window.matchMedia('(max-width: 768px)').matches
            ));
        } catch (e) { return false; }
    }

    function voiceMockEnabled() {
        if (window.__kanjuVoiceMock === true) return true;
        try {
            return /(?:^|[?&])voice_mock=1(?:&|$)/.test(location.search || '');
        } catch (e) { return false; }
    }

    function voiceSR() {
        if (typeof window === 'undefined') return null;
        return window.SpeechRecognition || window.webkitSpeechRecognition || null;
    }

    /** 服务端转写需要登录态；没有 Bearer 时只能走浏览器识别。 */
    function voiceServerPossible() {
        try { return !!ensureBearer(); } catch (e) { return false; }
    }

    /**
     * 探测服务端语音转写是否可用：`MemberAsrService` 先查配置再校验参数，
     * 所以未配置 = 503 `ai_asr_unavailable`，已配置但请求不合法 = 422（探测用空 FormData，不产生额度）。
     */
    /* 截止独立于 fetch/AbortController：即使网络替身或旧浏览器忽略 abort 也会收尾。 */
    function voiceRequest(url, opts, timeout) {
        var ctl = typeof AbortController === 'function' ? new AbortController() : null;
        if (ctl) opts.signal = ctl.signal;
        var finish, timer;
        var promise = new Promise(function (resolve, reject) {
            var settled = false;
            finish = function (err, value) {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                if (err) reject(err); else resolve(value);
            };
            timer = setTimeout(function () {
                var err = new Error('Voice request timed out');
                err.name = 'TimeoutError';
                finish(err);
                if (ctl) ctl.abort();
            }, timeout);
            var pending;
            try { pending = fetch(url, opts); } catch (err) { finish(err); return; }
            Promise.resolve(pending).then(function (r) {
                /* 上传 JSON 读取也属于同一次请求的截止范围。 */
                if (!opts.voiceReadBody) return r;
                return r.json().catch(function () { return null; }).then(function (j) {
                    return { ok: r.ok, status: r.status, j: j };
                });
            }).then(function (r) { finish(null, r); }, function (err) { finish(err); });
        });
        return { promise: promise, ctl: ctl, cancel: function () {
            var err = new Error('Voice request cancelled');
            err.name = 'AbortError';
            finish(err);
            if (ctl) ctl.abort();
        } };
    }

    function voiceProbeServerAsr() {
        if (VoiceCtl.asrProbe) return VoiceCtl.asrProbe;
        if (!voiceServerPossible()) {
            /* 游客失败不写死缓存：登录后下一次按键会重新探测*/
            VoiceCtl.engine = 'web';
            VoiceCtl.asrProbeToken = '';
            return Promise.resolve(false);
        }
        var token = ensureBearer();
        var session = VoiceCtl.sessionId;
        var opts = {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + token },
            body: new FormData()
        };
        var request = voiceRequest('/api/ai/voice/transcriptions', opts, VOICE_PROBE_TIMEOUT_MS);
        VoiceCtl.asrProbeCtl = request.ctl;
        VoiceCtl.asrProbeCancel = request.cancel;
        VoiceCtl.asrProbeToken = token;
        var p = request.promise.then(function (r) {
            return r.status === 422;
        }).catch(function (err) {
            return err && err.name === 'AbortError' ? null : false;
        }).then(function (ok) {
            /* 所有者才能释放槽位；身份失效的结果不可缓存，但已结算请求必须释放。 */
            if (session !== VoiceCtl.sessionId || VoiceCtl.asrProbe !== p) return null;
            VoiceCtl.asrProbeCtl = null;
            VoiceCtl.asrProbeCancel = null;
            VoiceCtl.asrProbe = null;
            if (ok === null || token !== ensureBearer()) return null;
            VoiceCtl.engine = ok ? 'server' : 'web';
            VoiceCtl.asrProbeAt = Date.now();
            return ok;
        });
        VoiceCtl.asrProbe = p;
        return p;
    }

    function voiceStopStream() {
        if (!VoiceCtl.stream) return;
        try { VoiceCtl.stream.getTracks().forEach(function (tr) { tr.stop(); }); } catch (e) {}
        VoiceCtl.stream = null;
    }

    function voiceStopRecorder(abort) {
        var capture = VoiceCtl.capture;
        if (!capture) return;
        capture.cancelled = capture.cancelled || !!abort;
        voiceClearTimers();
        var rec = capture.recorder;
        if (rec && rec.state !== 'inactive') {
            try { rec.stop(); } catch (e) { capture.cancelled = true; }
        }
        /* stop 事件可能延迟；轨道立即释放，最终数据仍由 capture 收集。 */
        if (capture.stream) capture.stream.getTracks().forEach(function (tr) { tr.stop(); });
        if (VoiceCtl.stream === capture.stream) VoiceCtl.stream = null;
    }

    function voiceEnsurePad() {
        var pad = document.getElementById('k-voice-pad');
        if (!pad) {
            pad = document.createElement('div');
            pad.id = 'k-voice-pad';
            pad.className = 'k-voice-pad';
            pad.setAttribute('data-k-voice-pad', '');
            pad.setAttribute('role', 'button');
            pad.tabIndex = 0;
            pad.hidden = true;
            pad.innerHTML = ''
                + '<span class="k-voice-pad__progress" data-k-voice-progress aria-hidden="true"></span>'
                + '<span class="k-voice-pad__pulse" data-k-voice-pulse hidden aria-hidden="true"></span>'
                + '<span class="k-voice-pad__inner">'
                +   '<span class="k-voice-pad__orb" data-k-voice-orb aria-hidden="true">'
                +     '<span class="k-voice-pad__orb-ring"></span>'
                +     '<span class="k-voice-pad__orb-core">'
                +       '<svg class="k-voice-pad__ico k-voice-pad__ico--mic" data-k-voice-ico="mic" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect width="6" height="11" x="9" y="2" rx="3"/><path d="M5 10a7 7 0 0 0 14 0"/><path d="M12 17v4"/></svg>'
                +       '<svg class="k-voice-pad__ico k-voice-pad__ico--err" data-k-voice-ico="err" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" hidden><circle cx="12" cy="12" r="10"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>'
                +     '</span>'
                +   '</span>'
                +   '<span class="k-voice-pad__text">'
                +     '<span class="k-voice-pad__title" data-k-voice-title></span>'
                +     '<span class="k-voice-pad__hint" data-k-voice-hint></span>'
                +   '</span>'
                +   '<span class="k-voice-pad__meta">'
                +     '<span class="k-voice-pad__wave" data-k-voice-wave hidden aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i></span>'
                +     '<span class="k-voice-pad__timer" data-k-voice-timer>15s</span>'
                +     '<span class="k-voice-pad__spin" data-k-voice-spin hidden aria-hidden="true"></span>'
                +   '</span>'
                + '</span>';
            document.body.appendChild(pad);
        }
        if (!pad.hasAttribute('data-k-voice-bound')) {
            pad.setAttribute('data-k-voice-bound', '1');
            pad.addEventListener('pointerdown', onVoicePadPointerDown);
            pad.addEventListener('pointerup', onVoicePadPointerUp);
            pad.addEventListener('pointercancel', onVoicePadPointerCancel);
            pad.addEventListener('pointerleave', function (e) {
                if (VoiceCtl.state === 'recording' && e.pointerType === 'mouse') onVoicePadPointerCancel(e);
            });
            pad.addEventListener('click', onVoicePadClick);
        }
        return pad;
    }

    function voiceLabels(state, err) {
        var mob = voiceIsMobile();
        var t = window.__kanjuT;
        if (state === 'requesting') return { title: t('voice_prep'), hint: t('voice_prep_hint') };
        if (state === 'recording') return { title: t('voice_listening'), hint: t('voice_listening_hint') };
        if (state === 'timeout') return { title: t('voice_timeout'), hint: t('voice_timeout_hint') };
        if (state === 'transcribing') return { title: t('voice_transcribe'), hint: t('voice_transcribe_hint') };
        if (state === 'error') return { title: err || t('voice_err'), hint: t('voice_err_hint') };
        return {
            title: mob ? t('voice_hold_m') : t('voice_hold'),
            hint: mob ? t('voice_hint_m') : t('voice_hint')
        };
    }

    function voiceMapError(code) {
        var t = window.__kanjuT;
        if (code === 'not-allowed' || code === 'service-not-allowed') return t('voice_denied');
        if (code === 'no-speech') return t('voice_err');
        if (code === 'audio-capture') return t('voice_no_mic');
        if (code === 'network') return t('voice_net');
        return t('voice_fail');
    }

    function voiceSetState(state, err) {
        VoiceCtl.state = state;
        VoiceCtl.error = err || '';
        var pad = VoiceCtl.pad || voiceEnsurePad();
        pad.setAttribute('data-state', state);
        /* 图标互斥：同步 hidden，避免 SVG [hidden] / display 打架叠显 */
        var icoMic = pad.querySelector('.k-voice-pad__ico--mic, [data-k-voice-ico="mic"]');
        var icoErr = pad.querySelector('.k-voice-pad__ico--err, [data-k-voice-ico="err"]');
        if (state === 'error') {
            if (icoMic) icoMic.setAttribute('hidden', '');
            if (icoErr) icoErr.removeAttribute('hidden');
        } else {
            if (icoMic) icoMic.removeAttribute('hidden');
            if (icoErr) icoErr.setAttribute('hidden', '');
        }
        var lab = voiceLabels(state, err);
        var title = pad.querySelector('[data-k-voice-title]');
        var hint = pad.querySelector('[data-k-voice-hint]');
        if (title) title.textContent = lab.title;
        if (hint) hint.textContent = lab.hint;
        pad.setAttribute('aria-label', lab.title);
        var wave = pad.querySelector('[data-k-voice-wave]');
        var pulse = pad.querySelector('[data-k-voice-pulse]');
        var spin = pad.querySelector('[data-k-voice-spin]');
        var timer = pad.querySelector('[data-k-voice-timer]');
        var prog = pad.querySelector('[data-k-voice-progress]');
        var busy = state === 'requesting' || state === 'timeout' || state === 'transcribing';
        if (wave) wave.hidden = state !== 'recording';
        if (pulse) pulse.hidden = state !== 'recording';
        if (spin) spin.hidden = !busy;
        if (timer) {
            if (state === 'recording') {
                var left = Math.max(0, VOICE_MAX_MS - VoiceCtl.elapsedMs);
                timer.textContent = Math.ceil(left / 1000) + 's';
            } else if (busy) {
                timer.textContent = '';
            } else if (state === 'error') {
                timer.textContent = '';
            } else {
                timer.textContent = Math.ceil(VOICE_MAX_MS / 1000) + 's';
            }
        }
        if (prog) {
            var k = state === 'recording' ? Math.min(1, VoiceCtl.elapsedMs / VOICE_MAX_MS) : (state === 'error' ? 1 : 0);
            prog.style.width = Math.round(k * 100) + '%';
        }
        var ring = pad.querySelector('.k-voice-pad__orb-ring');
        if (ring) {
            var deg = state === 'recording' ? Math.round(Math.min(1, VoiceCtl.elapsedMs / VOICE_MAX_MS) * 360) : 0;
            ring.style.background = 'conic-gradient(var(--k-primary) ' + deg + 'deg, rgba(255,255,255,.12) 0deg)';
        }
    }


    function voiceEnsureMicIcons(mic) {
        if (!mic) return;
        if (mic.querySelector('[data-k-voice-kbd-ico]')) return;
        var html = mic.innerHTML;
        mic.innerHTML = ''
            + '<span class="k-composer__mic-ico" data-k-voice-mic-ico>' + html + '</span>'
            + '<span class="k-composer__kbd-ico" data-k-voice-kbd-ico hidden>'
            +   '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            +     '<rect width="20" height="16" x="2" y="4" rx="2"/><path d="M6 8h.01"/><path d="M10 8h.01"/><path d="M14 8h.01"/><path d="M18 8h.01"/><path d="M6 12h.01"/><path d="M10 12h.01"/><path d="M14 12h.01"/><path d="M18 12h.01"/><path d="M7 16h10"/>'
            +   '</svg>'
            + '</span>';
    }

    function voiceSetToggleUi(composer, on) {
        if (!composer) return;
        var mic = composer.querySelector('.k-composer__mic');
        if (!mic) return;
        voiceEnsureMicIcons(mic);
        var micIco = mic.querySelector('[data-k-voice-mic-ico]');
        var kbdIco = mic.querySelector('[data-k-voice-kbd-ico]');
        if (on) {
            if (micIco) micIco.setAttribute('hidden', '');
            if (kbdIco) kbdIco.removeAttribute('hidden');
            mic.setAttribute('aria-label', window.__kanjuT('voice_kbd'));
            mic.setAttribute('title', window.__kanjuT('voice_kbd'));
            mic.classList.add('is-voice-on');
        } else {
            if (micIco) micIco.removeAttribute('hidden');
            if (kbdIco) kbdIco.setAttribute('hidden', '');
            mic.setAttribute('aria-label', window.__kanjuT('ais_voice'));
            mic.setAttribute('title', window.__kanjuT('ais_voice'));
            mic.classList.remove('is-voice-on');
        }
    }

    /** 语音条挂载点：新壳用 `.k-composer__field`（替换输入行）；旧壳回落到 row。 */
    function voiceMountTarget(composer) {
        if (!composer) return null;
        return composer.querySelector('.k-composer__field')
            || composer.querySelector('.k-composer__row, .k-chat__row')
            || composer;
    }

    function voiceMount(composer) {
        if (VoiceCtl.active) voiceUnmount();
        var pad = voiceEnsurePad();
        VoiceCtl.pad = pad;
        VoiceCtl.composer = composer;
        var target = voiceMountTarget(composer);
        var input = voiceComposerInput(composer);
        var mic = composer.querySelector('.k-composer__mic');
        /* 新壳：输入行换成按住说话；旧壳：插到 mic 前 */
        if (target) {
            if (input && input.parentElement === target) target.insertBefore(pad, input);
            else if (mic && mic.parentElement === target) target.insertBefore(pad, mic);
            else target.appendChild(pad);
        } else if (pad.parentElement !== composer) {
            composer.appendChild(pad);
        }
        pad.hidden = false;
        composer.setAttribute('data-k-voice', '1');
        voiceSetToggleUi(composer, true);
        VoiceCtl.active = true;
        VoiceCtl.sessionId++;
        VoiceCtl.requestSeq++;
        voiceSetState('idle');
    }

    function voiceUnmount() {
        /* 作废本次会话/请求：迟到的探测与上传响应不得写入下一个 composer*/
        VoiceCtl.sessionId++;
        VoiceCtl.requestSeq++;
        VoiceCtl.captureSeq++;
        VoiceCtl.pressSeq++;
        if (VoiceCtl.uploadCancel) VoiceCtl.uploadCancel();
        if (VoiceCtl.asrProbeCancel) VoiceCtl.asrProbeCancel();
        VoiceCtl.uploadCancel = null;
        VoiceCtl.asrProbeCancel = null;
        if (VoiceCtl.uploadCtl) {
            try { VoiceCtl.uploadCtl.abort(); } catch (e) {}
            VoiceCtl.uploadCtl = null;
        }
        if (VoiceCtl.asrProbeCtl) {
            try { VoiceCtl.asrProbeCtl.abort(); } catch (e2) {}
            VoiceCtl.asrProbeCtl = null;
        }
        VoiceCtl.asrProbe = null;
        voiceStopRecognition(true);
        VoiceCtl.capture = null;
        VoiceCtl.recorder = null;
        voiceClearTimers();
        var pad = VoiceCtl.pad;
        var composer = VoiceCtl.composer;
        if (composer) {
            composer.removeAttribute('data-k-voice');
            voiceSetToggleUi(composer, false);
        }
        if (pad) {
            pad.hidden = true;
            pad.setAttribute('data-state', 'idle');
            /* park back under body so htmx swap won't destroy permanently */
            if (pad.parentElement !== document.body) document.body.appendChild(pad);
        }
        VoiceCtl.active = false;
        VoiceCtl.composer = null;
        VoiceCtl.pointerId = null;
        VoiceCtl.transcript = '';
        VoiceCtl.interim = '';
        VoiceCtl.elapsedMs = 0;
        VoiceCtl.error = '';
        VoiceCtl.state = 'idle';
    }

    function voiceClearTimers() {
        if (VoiceCtl.timerTick) { clearInterval(VoiceCtl.timerTick); VoiceCtl.timerTick = null; }
        if (VoiceCtl.timerMax) { clearTimeout(VoiceCtl.timerMax); VoiceCtl.timerMax = null; }
        if (VoiceCtl.mockTimer) { clearTimeout(VoiceCtl.mockTimer); VoiceCtl.mockTimer = null; }
        ['timerRelease', 'timerApply', 'timerRestart'].forEach(function (key) {
            if (VoiceCtl[key]) { clearTimeout(VoiceCtl[key]); VoiceCtl[key] = null; }
        });
    }

    function voiceComposerInput(composer) {
        if (!composer) return null;
        return composer.querySelector('.k-composer__input, .k-chat__input, input[type="text"], textarea');
    }

    function voiceApplyTranscript(text) {
        var input = voiceComposerInput(VoiceCtl.composer);
        var q = (text || '').trim();
        if (!input || !q) return false;
        input.value = q;
        try {
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        } catch (e) {}
        try { input.focus(); } catch (e2) {}
        return true;
    }

    function voiceStopRecognition(abort) {
        if (VoiceCtl.recorder) voiceStopRecorder(abort);
        var rec = VoiceCtl.recognition;
        VoiceCtl.recognition = null;
        if (!rec) return;
        try {
            if (abort) rec.abort();
            else rec.stop();
        } catch (e) {}
    }

    function voiceFinishFromTranscript(forcedTimeout) {
        voiceClearTimers();
        var text = (VoiceCtl.transcript || VoiceCtl.interim || '').trim();
        if (!text) {
            voiceSetState('error', window.__kanjuT('voice_err'));
            return;
        }
        voiceSetState(forcedTimeout ? 'timeout' : 'transcribing');
        var session = VoiceCtl.sessionId, press = VoiceCtl.pressSeq;
        VoiceCtl.timerApply = setTimeout(function () {
            if (!VoiceCtl.active || session !== VoiceCtl.sessionId || press !== VoiceCtl.pressSeq) return;
            VoiceCtl.timerApply = null;
            voiceApplyTranscript(text);
            voiceUnmount();
        }, 220);
    }

    function voiceStartRecognition() {
        /* 登录态变化或负缓存过期时允许重新探测服务端 ASR*/
        if (VoiceCtl.engine === 'web' && voiceServerPossible()) {
            var curToken = ensureBearer();
            var tokenChanged = curToken && VoiceCtl.asrProbeToken !== curToken;
            var probeExpired = !VoiceCtl.asrProbeAt || (Date.now() - VoiceCtl.asrProbeAt > 60000);
            if (tokenChanged || probeExpired) {
                VoiceCtl.engine = null;
                VoiceCtl.asrProbe = null;
                VoiceCtl.asrProbeToken = '';
            }
        }
        if (voiceMockEnabled()) {
            voiceSetState('recording');
            VoiceCtl.startedAt = Date.now();
            VoiceCtl.elapsedMs = 0;
            VoiceCtl.transcript = '';
            VoiceCtl.interim = '';
            voiceClearTimers();
            VoiceCtl.timerTick = setInterval(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.elapsedMs = Math.min(VOICE_MAX_MS, Date.now() - VoiceCtl.startedAt);
                voiceSetState('recording');
            }, 120);
            VoiceCtl.timerMax = setTimeout(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.transcript = VoiceCtl.transcript || '兰香如故';
                voiceFinishFromTranscript(true);
            }, VOICE_MAX_MS);
            return;
        }

        if (VoiceCtl.engine === null) {
            voiceSetState('requesting');
            var session = VoiceCtl.sessionId, press = VoiceCtl.pressSeq;
            voiceProbeServerAsr().then(function (ok) {
                if (!VoiceCtl.active || session !== VoiceCtl.sessionId || press !== VoiceCtl.pressSeq) return;
                if (ok === null) { voiceSetState('idle'); return; }
                if (VoiceCtl.pointerId == null) { voiceSetState('idle'); return; }
                if (ok) { voiceStartServerCapture(); return; }
                if (voiceServerPossible() && voiceSR()) kanjuToast(window.__kanjuT('voice_asr_off'));
                VoiceCtl.engine = 'web';
                voiceStartWebRecognition();
            });
            return;
        }
        if (VoiceCtl.engine === 'server') {
            voiceStartServerCapture();
            return;
        }
        voiceStartWebRecognition();
    }

    /** 本站语音转写：MediaRecorder 录音，松开后 multipart 上传；失败降级浏览器识别。 */
    function voiceStartServerCapture() {
        var t = window.__kanjuT;
        if (!window.MediaRecorder || !navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
            VoiceCtl.engine = 'web';
            voiceStartWebRecognition();
            return;
        }
        /* 每次录音一个 capture 代际：异步授权回来时旧代际不得覆盖新录音*/
        var gen = ++VoiceCtl.captureSeq;
        var session = VoiceCtl.sessionId, press = VoiceCtl.pressSeq;
        var capture = { cancelled: false, recorder: null, stream: null, startedAt: 0 };
        VoiceCtl.capture = capture;
        function current() {
            return VoiceCtl.active && session === VoiceCtl.sessionId && press === VoiceCtl.pressSeq &&
                gen === VoiceCtl.captureSeq && VoiceCtl.capture === capture && !capture.cancelled;
        }
        voiceSetState('requesting');
        navigator.mediaDevices.getUserMedia({ audio: true }).then(function (stream) {
            if (!current() || VoiceCtl.pointerId == null) {
                try { stream.getTracks().forEach(function (tr) { tr.stop(); }); } catch (e) {}
                if (current()) voiceSetState('idle');
                return;
            }
            var mime = '';
            try {
                if (MediaRecorder.isTypeSupported('audio/webm;codecs=opus')) mime = 'audio/webm;codecs=opus';
                else if (MediaRecorder.isTypeSupported('audio/webm')) mime = 'audio/webm';
                else if (MediaRecorder.isTypeSupported('audio/mp4')) mime = 'audio/mp4';
            } catch (e) {}
            var rec;
            try {
                rec = mime ? new MediaRecorder(stream, { mimeType: mime }) : new MediaRecorder(stream);
            } catch (e2) {
                try { stream.getTracks().forEach(function (tr) { tr.stop(); }); } catch (e3) {}
                VoiceCtl.engine = 'web';
                voiceStartWebRecognition();
                return;
            }
            /* stream/chunks 绑定本次 capture，不用可被下一指覆盖的全局槽位 */
            var chunks = [];
            capture.stream = stream;
            capture.recorder = rec;
            VoiceCtl.stream = stream;
            VoiceCtl.recorder = rec;
            VoiceCtl.chunks = chunks;
            rec.ondataavailable = function (ev) {
                if (capture.cancelled) return;
                if (ev.data && ev.data.size) chunks.push(ev.data);
            };
            rec.onstop = function () {
                var blob = new Blob(chunks, { type: rec.mimeType || mime || 'audio/webm' });
                var ms = Date.now() - capture.startedAt;
                try { stream.getTracks().forEach(function (tr) { tr.stop(); }); } catch (e) {}
                if (VoiceCtl.stream === stream) VoiceCtl.stream = null;
                if (VoiceCtl.recorder === rec) VoiceCtl.recorder = null;
                if (!current()) return;
                VoiceCtl.capture = null;
                voiceFinishServerCapture(blob, ms);
            };
            rec.onerror = function () {
                try { stream.getTracks().forEach(function (tr) { tr.stop(); }); } catch (e) {}
                if (VoiceCtl.stream === stream) VoiceCtl.stream = null;
                if (VoiceCtl.recorder === rec) VoiceCtl.recorder = null;
                if (!current()) return;
                capture.cancelled = true;
                voiceClearTimers();
                voiceSetState('error', t('voice_fail'));
            };
            capture.startedAt = Date.now();
            VoiceCtl.startedAt = capture.startedAt;
            VoiceCtl.elapsedMs = 0;
            voiceClearTimers();
            try { rec.start(250); } catch (e4) {
                VoiceCtl.recorder = null;
                try { stream.getTracks().forEach(function (tr) { tr.stop(); }); } catch (e5) {}
                if (VoiceCtl.stream === stream) VoiceCtl.stream = null;
                if (VoiceCtl.active) voiceSetState('error', t('voice_fail'));
                return;
            }
            voiceSetState('recording');
            VoiceCtl.timerTick = setInterval(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.elapsedMs = Math.min(VOICE_MAX_MS, Date.now() - VoiceCtl.startedAt);
                voiceSetState('recording');
            }, 120);
            VoiceCtl.timerMax = setTimeout(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                voiceStopRecorder(false);
                voiceSetState('timeout');
            }, VOICE_MAX_MS);
        }).catch(function (err) {
            if (!current()) return;
            var name = (err && err.name) || '';
            kanjuToast(name === 'NotAllowedError' || name === 'SecurityError' ? t('voice_denied') : t('voice_no_mic'));
            voiceUnmount();
        });
    }

    function voiceFinishServerCapture(blob, ms) {
        voiceClearTimers();
        var t = window.__kanjuT;
        if (!blob || !blob.size || ms < 450) {
            voiceSetState('error', t('voice_err'));
            return;
        }
        if (!voiceServerPossible()) {
            VoiceCtl.engine = 'web';
            kanjuToast(t(voiceSR() ? 'voice_asr_off' : 'voice_no_api'));
            voiceSetState('error', t('voice_err'));
            return;
        }
        voiceSetState('transcribing');
        var fd = new FormData();
        var ext = blob.type.indexOf('mp4') >= 0 ? 'm4a' : 'webm';
        fd.append('file', blob, 'audio.' + ext);
        /* OpenAI/Groq 兼容接口要求 ISO 639-1 语言码（zh / en ...），不接受 zh-CN */
        fd.append('language', String(document.documentElement.getAttribute('lang') || 'zh').split(/[-_]/)[0]);
        fd.append('duration', String(Math.max(1, Math.round(ms / 1000))));
        /* 请求带会话代际与 AbortSignal：卸载或超时后迟到响应不得写新 composer*/
        var reqId = ++VoiceCtl.requestSeq;
        var session = VoiceCtl.sessionId;
        var composer = VoiceCtl.composer;
        function stale() {
            return reqId !== VoiceCtl.requestSeq || session !== VoiceCtl.sessionId ||
                !VoiceCtl.active || VoiceCtl.composer !== composer;
        }
        var opts = {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + ensureBearer() },
            body: fd,
            voiceReadBody: true
        };
        var request = voiceRequest('/api/ai/voice/transcriptions', opts, VOICE_UPLOAD_TIMEOUT_MS);
        VoiceCtl.uploadCtl = request.ctl;
        VoiceCtl.uploadCancel = request.cancel;
        function cleanup() {
            if (VoiceCtl.uploadCancel === request.cancel) {
                VoiceCtl.uploadCtl = null;
                VoiceCtl.uploadCancel = null;
            }
        }
        request.promise.then(function (res) {
            if (stale()) return;
            var text = res.ok && res.j && res.j.data && typeof res.j.data.text === 'string'
                ? res.j.data.text.trim()
                : '';
            if (text) {
                voiceApplyTranscript(text);
                voiceUnmount();
                return;
            }
            var err = (res.j && res.j.error) || '';
            if (res.status === 503 || res.status === 401 || err === 'ai_asr_unavailable' || err === 'unauthenticated') {
                VoiceCtl.engine = 'web';
                kanjuToast(t(voiceSR() ? 'voice_asr_off' : 'voice_no_api'));
            } else {
                kanjuToast(t('voice_fail'));
            }
            voiceSetState('error', t('voice_err'));
        }).catch(function (err) {
            if (stale()) return;
            kanjuToast(t('voice_net'));
            voiceSetState('error', t('voice_err'));
        }).then(cleanup, cleanup);
    }

    function voiceStartWebRecognition() {
        var SR = voiceSR();
        if (!SR) {
            kanjuToast(window.__kanjuT('voice_no_api'));
            voiceUnmount();
            return;
        }

        voiceSetState('requesting');
        var session = VoiceCtl.sessionId, press = VoiceCtl.pressSeq, gen = ++VoiceCtl.webSeq;
        function current() {
            return VoiceCtl.active && session === VoiceCtl.sessionId && press === VoiceCtl.pressSeq && gen === VoiceCtl.webSeq;
        }
        var rec;
        try {
            rec = new SR();
        } catch (e) {
            kanjuToast(window.__kanjuT('voice_no_api'));
            voiceUnmount();
            return;
        }
        rec.lang = 'zh-CN';
        rec.continuous = true;
        rec.interimResults = true;
        rec.maxAlternatives = 1;

        rec.onstart = function () {
            if (!current() || VoiceCtl.recognition !== rec) { try { rec.abort(); } catch (e) {} return; }
            VoiceCtl.startedAt = Date.now();
            VoiceCtl.elapsedMs = 0;
            VoiceCtl.transcript = '';
            VoiceCtl.interim = '';
            voiceSetState('recording');
            voiceClearTimers();
            VoiceCtl.timerTick = setInterval(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                VoiceCtl.elapsedMs = Math.min(VOICE_MAX_MS, Date.now() - VoiceCtl.startedAt);
                voiceSetState('recording');
            }, 120);
            VoiceCtl.timerMax = setTimeout(function () {
                if (!VoiceCtl.active || VoiceCtl.state !== 'recording') return;
                voiceStopRecognition(false);
                voiceFinishFromTranscript(true);
            }, VOICE_MAX_MS);
        };

        rec.onresult = function (ev) {
            if (!current()) return;
            var finalText = '';
            var interim = '';
            for (var i = 0; i < ev.results.length; i++) {
                var r = ev.results[i];
                var piece = (r[0] && r[0].transcript) ? r[0].transcript : '';
                if (r.isFinal) finalText += piece;
                else interim += piece;
            }
            if (finalText) VoiceCtl.transcript = (VoiceCtl.transcript + ' ' + finalText).replace(/\s+/g, ' ').trim();
            VoiceCtl.interim = interim.trim();
        };

        rec.onerror = function (ev) {
            if (!current()) return;
            var code = (ev && ev.error) || '';
            /* no-speech while still holding: ignore until release */
            if (code === 'no-speech' && VoiceCtl.state === 'recording') return;
            voiceClearTimers();
            voiceStopRecognition(true);
            if (code === 'not-allowed' || code === 'service-not-allowed') {
                kanjuToast(voiceMapError(code));
                voiceUnmount();
                return;
            }
            voiceSetState('error', voiceMapError(code));
        };

        rec.onend = function () {
            if (!current()) return;
            if (VoiceCtl.recognition === rec) VoiceCtl.recognition = null;
            /* if still holding and under max, try restart (Chrome ends periodically) */
            if (VoiceCtl.active && VoiceCtl.state === 'recording' && VoiceCtl.pointerId != null) {
                var elapsed = Date.now() - VoiceCtl.startedAt;
                if (elapsed < VOICE_MAX_MS - 200) {
                    try {
                        var again = voiceSR();
                        if (again) {
                            /* soft restart */
                            VoiceCtl.recognition = null;
                            VoiceCtl.timerRestart = setTimeout(function () {
                                if (current() && VoiceCtl.state === 'recording' && VoiceCtl.pointerId != null) {
                                    VoiceCtl.timerRestart = null;
                                    voiceStartRecognition();
                                }
                            }, 160);
                        }
                    } catch (e) {}
                    return;
                }
            }
        };

        VoiceCtl.recognition = rec;
        try {
            rec.start();
        } catch (e2) {
            kanjuToast(window.__kanjuT('voice_no_api'));
            voiceUnmount();
        }
    }

    function onVoicePadPointerDown(e) {
        if (!VoiceCtl.active) return;
        /* 已有一指按住或正在录音时拒绝新 pointer，避免双录音器/麦克风泄漏*/
        if (VoiceCtl.pointerId != null) return;
        if (VoiceCtl.state === 'recording') return;
        if (VoiceCtl.state === 'requesting' || VoiceCtl.state === 'timeout' || VoiceCtl.state === 'transcribing') return;
        if (VoiceCtl.state === 'error') return; /* click handler retries */
        e.preventDefault();
        try { e.currentTarget.setPointerCapture(e.pointerId); } catch (err) {}
        VoiceCtl.pointerId = e.pointerId;
        VoiceCtl.pressSeq++;
        voiceStartRecognition();
    }

    function onVoicePadPointerUp(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.pointerId != null && e.pointerId !== VoiceCtl.pointerId) return;
        VoiceCtl.pointerId = null;
        if (VoiceCtl.state !== 'recording' && VoiceCtl.state !== 'requesting') return;
        e.preventDefault();
        /* 还在探测服务端 / 等麦克风授权就松手：直接取消，不弹错误 */
        if (VoiceCtl.state === 'requesting' && !VoiceCtl.recognition && !VoiceCtl.recorder) {
            VoiceCtl.pressSeq++;
            voiceSetState('idle');
            return;
        }
        if (VoiceCtl.engine === 'server' && VoiceCtl.recorder) {
            voiceClearTimers();
            voiceStopRecognition(false); /* onstop → 上传转写 */
            return;
        }
        if (voiceMockEnabled()) {
            var held = Date.now() - (VoiceCtl.startedAt || Date.now());
            voiceStopRecognition(false);
            if (held < 450) {
                voiceClearTimers();
                voiceSetState('error', window.__kanjuT('voice_err'));
            } else {
                VoiceCtl.transcript = VoiceCtl.transcript || '兰香如故';
                voiceFinishFromTranscript(false);
            }
            return;
        }
        voiceStopRecognition(false);
        /* small delay to let final onresult flush */
        var session = VoiceCtl.sessionId, press = VoiceCtl.pressSeq;
        VoiceCtl.timerRelease = setTimeout(function () {
            if (!VoiceCtl.active || session !== VoiceCtl.sessionId || press !== VoiceCtl.pressSeq) return;
            VoiceCtl.timerRelease = null;
            if (VoiceCtl.state === 'error') return;
            voiceFinishFromTranscript(false);
        }, 180);
    }

    function onVoicePadPointerCancel(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.pointerId != null && e && e.pointerId !== VoiceCtl.pointerId) return;
        VoiceCtl.pointerId = null;
        VoiceCtl.pressSeq++;
        /* timeout/上传/apply 都还是本按次的收尾；作废回调的同时必须负责 UI 终态。 */
        if (VoiceCtl.state === 'recording' || VoiceCtl.state === 'requesting' ||
            VoiceCtl.state === 'timeout' || VoiceCtl.state === 'transcribing') {
            VoiceCtl.webSeq++;
            VoiceCtl.requestSeq++;
            if (VoiceCtl.uploadCancel) VoiceCtl.uploadCancel();
            VoiceCtl.uploadCancel = null;
            VoiceCtl.uploadCtl = null;
            voiceStopRecognition(true);
            voiceClearTimers();
            voiceSetState('error', window.__kanjuT('voice_err'));
        }
    }

    function onVoicePadClick(e) {
        if (!VoiceCtl.active) return;
        if (VoiceCtl.state === 'error') {
            e.preventDefault();
            VoiceCtl.transcript = '';
            VoiceCtl.interim = '';
            VoiceCtl.elapsedMs = 0;
            voiceSetState('idle');
        }
    }

    function bindComposerMic(mic, composer) {
        if (!mic || mic.hasAttribute('data-k-voice-mic')) return;
        mic.setAttribute('data-k-voice-mic', '1');
        mic.addEventListener('click', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (VoiceCtl.active && VoiceCtl.composer === composer) {
                voiceUnmount();
                return;
            }
            if (VoiceCtl.active) voiceUnmount();
            if (!voiceMockEnabled() && !voiceSR() && !voiceServerPossible()) {
                kanjuToast(window.__kanjuT('voice_no_api'));
                return;
            }
            /* insecure context without mock */
            if (!voiceMockEnabled() && typeof window.isSecureContext === 'boolean' && !window.isSecureContext) {
                kanjuToast(window.__kanjuT('voice_denied'));
                return;
            }
            voiceMount(composer);
        });
    }

    /* Esc 退出语音态；htmx 换页时收起 */
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && VoiceCtl.active) voiceUnmount();
    });
    document.body.addEventListener('htmx:before:swap', function () {
        if (VoiceCtl.active) voiceUnmount();
        // 换页立即销毁首页分类流：旧 host 会被换掉，但其全局 scroll / IO 不会自动释放
        // 注意 htmx 4 事件名是冒号分隔（htmx 3 才是驼峰 htmx:beforeSwap，不触发）
        if (chansStreamDispose) { chansStreamDispose(); chansStreamDispose = null; }
    });

    window.__kanjuVoice = {
        mount: voiceMount,
        unmount: voiceUnmount,
        setState: voiceSetState,
        mock: function (on) { window.__kanjuVoiceMock = !!on; },
        getState: function () { return VoiceCtl.state; },
        isActive: function () { return !!VoiceCtl.active; }
    };

    function kanjuApplyQuotaSummary(el, data) {
        if (!el || !data) return;
        if (data.left === undefined || data.left === null) return;
        var label = window.__kanjuLabel
            ? window.__kanjuLabel('rail_ai_quota_left', '剩余')
            : '剩余';
        el.textContent = label + ' ' + String(data.left);
        el.hidden = false;
        el.removeAttribute('hidden');
    }

    function ensureComposerQuotaEl(host) {
        if (!host) return null;
        var el = host.querySelector('[data-k-quota-summary]');
        var end = host.querySelector('.k-composer__toolbar-end');
        var mic = end && end.querySelector('[data-k-voice-toggle], .k-composer__mic');
        if (!el) {
            el = document.createElement('span');
            el.className = 'k-composer__quota';
            el.setAttribute('data-k-quota-summary', '1');
            el.setAttribute('aria-live', 'polite');
            el.hidden = true;
        }
        /* 挂到工具栏「智能」与麦克风之间；清掉旧版右上角 absolute 内联 */
        el.style.position = '';
        el.style.top = '';
        el.style.right = '';
        el.style.left = '';
        el.style.bottom = '';
        el.style.zIndex = '';
        el.style.margin = '';
        el.style.pointerEvents = '';
        el.style.whiteSpace = '';
        if (end) {
            if (mic) {
                if (el.parentNode !== end || el.nextSibling !== mic) end.insertBefore(el, mic);
            } else if (el.parentNode !== end) {
                end.insertBefore(el, end.firstChild);
            }
        } else if (!el.parentNode) {
            host.appendChild(el);
        }
        return el;
    }

    /** textarea 随内容增高；超过 max-height 后内部滚动。 */
    function kanjuAutosizeComposerInput(el) {
        if (!el || !el.style || String(el.tagName || '').toLowerCase() !== 'textarea') return;
        el.style.height = 'auto';
        var next = el.scrollHeight;
        if (!(next > 0)) next = el.offsetHeight || 0;
        el.style.height = next + 'px';
    }

    function bindComposerAutosize(composer) {
        if (!composer || composer.getAttribute('data-k-autosize-bound') === '1') return;
        var input = composer.querySelector('.k-composer__input');
        if (!input || String(input.tagName || '').toLowerCase() !== 'textarea') return;
        composer.setAttribute('data-k-autosize-bound', '1');
        var grow = function () { kanjuAutosizeComposerInput(input); };
        input.addEventListener('input', grow);
        input.addEventListener('change', grow);
        grow();
    }
    window.kanjuAutosizeComposerInput = kanjuAutosizeComposerInput;

    /** 核心 `GET /api/users/me/quota`；游客也可调（login_required）。 */
    function kanjuFetchQuotaSummary() {
        var headers = { Accept: 'application/json' };
        var bearer = ensureBearer();
        if (bearer) headers.Authorization = 'Bearer ' + bearer;
        return fetch('/api/users/me/quota', {
            credentials: 'same-origin',
            headers: headers
        }).then(function (r) { return r.json(); }).then(function (body) {
            if (!body || body.status !== 'ok' || !body.data) return null;
            return body.data;
        }).catch(function () { return null; });
    }

    function kanjuFetchPointsBalance() {
        var bearer = ensureBearer();
        if (!bearer) return Promise.resolve(null);
        return fetch('/api/user/points?per_page=1', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer }
        }).then(function (r) {
            if (!r.ok) return null;
            return r.json();
        }).then(function (body) {
            if (!body || body.status !== 'ok' || !body.data || body.data.balance === undefined || body.data.balance === null) return null;
            return Math.max(0, parseInt(body.data.balance, 10) || 0);
        }).catch(function () { return null; });
    }

    function railPointsAuthed(host) {
        if (!host) return false;
        var card = host.closest('[data-k-rail-quota]') || host;
        return document.documentElement.getAttribute('data-k-auth') === 'user'
            || card.getAttribute('data-k-points-auth') === '1'
            || !!ensureBearer();
    }

    function paintRailPoints(card, balance) {
        if (!card) return;
        var host = card.matches && card.matches('[data-k-rail-points]')
            ? card
            : card.querySelector('[data-k-rail-points]');
        if (!host) return;
        var value = host.querySelector('[data-k-rail-points-value]');
        if (!railPointsAuthed(host)) {
            host.hidden = true;
            host.setAttribute('hidden', '');
            return;
        }
        host.hidden = false;
        host.removeAttribute('hidden');
        if (value) {
            if (balance === 'loading') {
                value.textContent = window.__kanjuLabel
                    ? window.__kanjuLabel('rail_points_loading', 'Loading…')
                    : '…';
            } else {
                value.textContent = balance === null ? '—' : String(balance);
            }
        }
    }

    function refreshRailPoints(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-rail-points]');
        if (!cards.length) return;
        var anyAuthed = false;
        for (var i = 0; i < cards.length; i++) {
            if (!railPointsAuthed(cards[i])) {
                cards[i].hidden = true;
                cards[i].setAttribute('hidden', '');
            } else {
                anyAuthed = true;
            }
        }
        if (!anyAuthed) return;
        for (var k = 0; k < cards.length; k++) {
            if (railPointsAuthed(cards[k])) paintRailPoints(cards[k], 'loading');
        }
        kanjuFetchPointsBalance().then(function (balance) {
            for (var j = 0; j < cards.length; j++) paintRailPoints(cards[j], balance);
        });
    }

    function initRailPoints(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-rail-points]:not([data-k-points-bound])');
        if (!cards.length) return;
        for (var i = 0; i < cards.length; i++) cards[i].setAttribute('data-k-points-bound', '1');
        refreshRailPoints(scope);
    }

    function paintRailQuota(card, data) {
        if (!card) return;
        var barFill = card.querySelector('[data-k-quota-bar] i');
        var barWrap = card.querySelector('[data-k-quota-bar]');
        var leftEl = card.querySelector('[data-k-quota-left]');
        var meta = card.querySelector('[data-k-quota-meta]');
        var todayEl = card.querySelector('[data-k-quota-today]');
        var badgeEl = card.querySelector('[data-k-quota-badge]');
        var isMid = card.hasAttribute('data-k-mid-quota');
        card.hidden = false;
        card.removeAttribute('hidden');

        function setBadge(text) {
            if (badgeEl) badgeEl.textContent = text;
        }
        function setToday(text) {
            if (todayEl) todayEl.textContent = text;
        }
        function label(key, fallback) {
            return window.__kanjuLabel ? window.__kanjuLabel(key, fallback) : fallback;
        }

        if (!data) {
            if (leftEl) leftEl.textContent = '—';
            if (barFill) barFill.style.width = '0%';
            setToday('—');
            setBadge('—');
            if (meta) meta.textContent = label('rail_ai_quota_loading', '加载中…');
            return;
        }
        /* ：游客用不了 AI（额度开启要登录，或 ai_search.require_login 开着）时先提示登录，不报「不限」 */
        if (!data.logged_in && (data.login_required || data.ai_login_required)) {
            if (leftEl) leftEl.textContent = '—';
            if (barFill) barFill.style.width = '0%';
            if (barWrap) barWrap.setAttribute('aria-valuenow', '0');
            setToday('—');
            setBadge('—');
            if (meta) meta.textContent = label('rail_ai_quota_login', '登录后查看今日额度');
            return;
        }
        /* 后台未开 member_quota_enabled：仍展示卡片，标明不限（勿整卡隐藏） */
        if (!data.enabled) {
            if (leftEl) leftEl.textContent = '∞';
            if (barFill) barFill.style.width = isMid ? '100%' : '0%';
            if (barWrap) {
                barWrap.setAttribute('aria-valuenow', isMid ? '100' : '0');
                barWrap.setAttribute('aria-valuetext', 'unlimited');
            }
            setToday('∞');
            setBadge(label('mid_quota_unlim', '不限'));
            if (meta) meta.textContent = label('rail_ai_quota_off', '今日不限额度');
            return;
        }
        if (!data.logged_in) {
            if (leftEl) leftEl.textContent = '—';
            if (barFill) barFill.style.width = '0%';
            if (barWrap) barWrap.setAttribute('aria-valuenow', '0');
            setToday('—');
            setBadge('—');
            if (meta) meta.textContent = label('rail_ai_quota_login', '登录后查看今日额度');
            return;
        }
        var total = Math.max(0, parseInt(data.total, 10) || 0);
        var left = Math.max(0, parseInt(data.left, 10) || 0);
        var used = Math.max(0, parseInt(data.used_today, 10) || 0);
        var pct = total > 0 ? Math.min(100, Math.round((used / total) * 100)) : 0;
        if (leftEl) leftEl.textContent = String(left);
        if (barFill) barFill.style.width = pct + '%';
        if (barWrap) {
            barWrap.setAttribute('aria-valuenow', String(pct));
            barWrap.setAttribute('aria-valuetext', used + '/' + total);
        }
        setToday(used + ' / ' + total);
        setBadge(label('mid_quota_badge', '{n}次').replace('{n}', String(left)));
        if (meta) {
            var tpl = label('rail_ai_quota_today', '今日已用 {used}/{total}');
            meta.textContent = tpl.replace('{used}', String(used)).replace('{total}', String(total));
        }
    }

    function refreshRailQuota(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-rail-quota]');
        if (!cards.length) return;
        kanjuFetchQuotaSummary().then(function (data) {
            for (var i = 0; i < cards.length; i++) paintRailQuota(cards[i], data);
        });
    }

    function initRailQuota(root) {
        var scope = root || document;
        var cards = scope.querySelectorAll('[data-k-rail-quota]:not([data-k-quota-bound])');
        if (!cards.length) return;
        for (var i = 0; i < cards.length; i++) cards[i].setAttribute('data-k-quota-bound', '1');
        refreshRailQuota(scope);
    }

    function initComposerQuota(root) {
        var scope = root || document;
        if (!ensureBearer()) return;
        var targets = [];
        var hosts = scope.querySelectorAll('[data-k-composer-quota]:not([data-k-quota-bound])');
        for (var h = 0; h < hosts.length; h++) {
            hosts[h].setAttribute('data-k-quota-bound', '1');
            var el = ensureComposerQuotaEl(hosts[h]);
            if (el) targets.push(el);
        }
        var els = scope.querySelectorAll('[data-k-quota-summary]:not([data-k-quota-bound])');
        for (var i = 0; i < els.length; i++) {
            els[i].setAttribute('data-k-quota-bound', '1');
            targets.push(els[i]);
        }
        if (!targets.length) return;
        kanjuFetchQuotaSummary().then(function (data) {
            if (!data || data.left === undefined || data.left === null) return;
            for (var j = 0; j < targets.length; j++) {
                kanjuApplyQuotaSummary(targets[j], data);
            }
        });
    }

    function initSuggestChips(root) {
        var scope = root || document;
        // 主热词行 data-k-home-hot 由 initHomeHotWords 维护；勿再用 suggest 盖掉
        var nav = scope.querySelector('.k-hero .k-chips:not(.k-chips--sub):not([data-k-home-hot])');
        if (!nav || nav.getAttribute('data-k-suggest-bound')) return;
        nav.setAttribute('data-k-suggest-bound', '1');
        fetch('/api/plugins/kanjutheme/suggest?mode=home', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (body) {
                if (!body || body.status !== 'ok') return;
                var items = (body.data && body.data.items) || [];
                if (!items.length) return;
                var label = nav.querySelector('.k-chips__label');
                var html = label ? label.outerHTML : '';
                for (var i = 0; i < Math.min(items.length, 8); i++) {
                    var it = items[i];
                    var plan = it.plan || {};
                    var kw = plan.q || it.keyword || '';
                    if (!kw) continue;
                    var sugMode = (plan.mode && plan.mode !== 'fast' && plan.mode !== 'quick') ? 'smart' : 'quick';
                    var href = aiChatLandingUrl(kw, plan.scope || 'all', sugMode);
                    var text = it.label || kw;
                    html += '<a href="' + href.replace(/"/g, '&quot;') + '">' + String(text).replace(/</g, '&lt;') + '</a>';
                }
                nav.innerHTML = html;
                initAiChatWdLinks(nav);
            }).catch(function () { /* 回落 SSR tagwall */ });
    }

    function initComposerMenu(root) {

        var scope = root || document;
        var composers = scope.querySelectorAll('[data-k-composer]:not([data-k-cmenu-bound])');
        for (var i = 0; i < composers.length; i++) {
            var c = composers[i];
            c.setAttribute('data-k-cmenu-bound', '1');
            /* AI 会话页（data-k-chat-form）的提交归 ai-chat.js：只接「+」菜单，
               发送/Enter 不劫持（那是 /api/ai/chat，不是 /ai-search） */
            var isChat = c.hasAttribute('data-k-chat-form');
            var send = c.querySelector('.k-composer__send');
            var plus = c.querySelector('.k-composer__plus');
            var mic = c.querySelector('.k-composer__mic');
            /* 打运行时绑定标记：死交互扫描以 data-k-bound 认定「已接处理器」 */
            if (send) send.setAttribute('data-k-bound', '1');
            if (plus) plus.setAttribute('data-k-bound', '1');
            if (mic) mic.setAttribute('data-k-bound', '1');
            if (send && !isChat) send.addEventListener('click', function () {
                composerGo(this.closest('[data-k-composer]').querySelector('.k-composer__input'));
            });
            /* Enter 发送；Shift+Enter 换行（textarea） */
            if (!isChat) c.addEventListener('keydown', function (e) {
                if (e.key !== 'Enter' || e.shiftKey) return;
                var t = e.target;
                if (!t || !t.classList || !t.classList.contains('k-composer__input')) return;
                e.preventDefault();
                composerGo(t);
            });
            bindComposerAutosize(c);
            if (plus) plus.addEventListener('click', function (e) {
                e.stopPropagation();
                cmToggleMenu(this);
            });
            if (mic) bindComposerMic(mic, c);
            /* 工具条模式 / 面板范围 / 底栏快捷：就近委托在本 composer 上 */
            c.addEventListener('click', function (e) {
                var t = e.target.closest && e.target.closest('[data-k-scope], [data-k-mode-opt], [data-k-cmenu-img], [data-k-cmenu-midnight]');
                if (!t || !this.contains(t)) return;
                if (t.hasAttribute('data-k-scope')) {
                    if (CM.skill === 'image') CM.skill = null;
                    CM.scope = t.getAttribute('data-k-scope');
                    cmSave(); cmSyncChips();
                } else if (t.hasAttribute('data-k-mode-opt')) {
                    if (CM.skill === 'image') CM.skill = null;
                    CM.mode = t.getAttribute('data-k-mode-opt');
                    cmSave(); cmSyncChips();
                } else if (t.hasAttribute('data-k-cmenu-img')) {
                    cmClose();
                    cmEnterImageSkill();
                } else if (t.hasAttribute('data-k-cmenu-midnight') || (t.tagName === 'A' && /\/midnight-theater\/?$/.test(t.getAttribute('href') || ''))) {
                    cmClose();
                }
            });
        }

        if (!document.documentElement.hasAttribute('data-k-cmenu-ready')) {
            document.documentElement.setAttribute('data-k-cmenu-ready', '1');
            /* 旧浮层 #k-cmenu 仍保留（兼容旧脚本）；主路径已改成 composer 内面板 */
            var menu = document.getElementById('k-cmenu');
            if (menu) {
                menu.addEventListener('click', function (e) {
                    var t = e.target.closest && e.target.closest('.k-cmenu__item, .k-cmenu__mode-btn');
                    if (!t) return;
                    if (t.hasAttribute('data-k-scope')) {
                        if (CM.skill === 'image') CM.skill = null;
                        CM.scope = t.getAttribute('data-k-scope');
                        cmSave(); cmSyncChips();
                    } else if (t.hasAttribute('data-k-mode-opt')) {
                        if (CM.skill === 'image') CM.skill = null;
                        CM.mode = t.getAttribute('data-k-mode-opt');
                        cmSave(); cmSyncChips();
                    } else if (t.hasAttribute('data-k-cmenu-img')) {
                        cmClose();
                        cmEnterImageSkill();
                    } else if (t.hasAttribute('data-k-cmenu-midnight') || (t.tagName === 'A' && /\/midnight-theater\/?$/.test(t.getAttribute('href') || ''))) {
                        cmClose();
                    }
                });
            }
            document.addEventListener('click', function (e) {
                var clearBtn = e.target.closest && e.target.closest('[data-k-chip-clear]');
                if (clearBtn) {
                    e.preventDefault();
                    e.stopPropagation();
                    cmClearSkill();
                    return;
                }
                if (e.target.closest && e.target.closest('[data-k-composer][data-k-menu-open="1"], #k-cmenu, .k-composer__plus')) return;
                cmClose();
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') cmClose();
            });
        }
        cmLoad();
        cmSyncChips();
    }

    /** 分享弹层底部「复制链接」填当前页 URL（对照 mirror；原先误放站点名）。 */
    function fillShareUrl() {
        var el = document.querySelector('[data-k-ov="share"] [data-k-share-url]');
        if (el) el.textContent = window.location.href;
    }

    /** 分享渠道格：一律复制当前页 URL，再按渠道给本地反馈（无原生 SDK；不落库）。
        「更多」优先 navigator.share；失败则回退复制 + toast。讨论/反馈仍走本地提交。 */
    function copyShareUrl(okKey, failKey) {
        var text = window.location.href;
        var done = function (ok) {
            kanjuToast(window.__kanjuT(ok ? (okKey || 'share_link_ok') : (failKey || 'inv_copy_fail')));
        };
        var legacyCopy = function () {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.left = '-9999px';
                document.body.appendChild(ta);
                ta.select();
                ta.setSelectionRange(0, text.length);
                var ok = document.execCommand('copy');
                document.body.removeChild(ta);
                return !!ok;
            } catch (e) { return false; }
        };
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () { done(true); }, function () {
                done(legacyCopy());
            });
        } else {
            done(legacyCopy());
        }
    }

    function initShareExtras(root) {
        var scope = root || document;
        fillShareUrl();
        var items = scope.querySelectorAll('[data-k-ov="share"] .k-sharegrid__item:not([data-k-bound])');
        var toastKey = {
            link: 'share_link_ok',
            wechat: 'share_wechat_ok',
            weibo: 'share_weibo_ok',
            qq: 'share_qq_ok',
            qr: 'share_qr_ok',
            more: 'share_more_ok'
        };
        for (var i = 0; i < items.length; i++) {
            (function (el) {
                el.setAttribute('data-k-bound', '1');
                el.addEventListener('click', function () {
                    var ch = el.getAttribute('data-k-share-ch') || 'link';
                    if (ch === 'more' && navigator.share) {
                        navigator.share({
                            title: document.title || '',
                            url: window.location.href
                        }).then(function () {
                            kanjuToast(window.__kanjuT('share_more_ok'));
                        }).catch(function () {
                            copyShareUrl('share_native_fail');
                        });
                        return;
                    }
                    copyShareUrl(toastKey[ch] || 'share_link_ok');
                });
            })(items[i]);
        }
        initLocalPanelSubmit(scope);
        // 只给真正的占位按钮兜底；午夜/短剧评论的发送按钮有自己的提交逻辑，
        // 不能在这里再叠一个「功能即将上线」，否则评论成功时提示串台。
        var submits = scope.querySelectorAll('.k-ov__foot button.k-btn:not([data-k-bound]):not([data-k-ov-close]):not([data-k-open]):not([data-k-local-confirm]):not([data-k-local-submit]):not([data-k-mfc-submit]):not([data-k-cm-submit])');
        for (var j = 0; j < submits.length; j++) {
            submits[j].setAttribute('data-k-bound', '1');
            submits[j].addEventListener('click', function () { kanjuToast(window.__kanjuT('toast_soon')); });
        }
    }

    /** 讨论/反馈：本地成功态（对齐源站交互：校验 → toast → 清空 → 关弹层；不落库）。 */
    function initLocalPanelSubmit(scope) {
        var btns = scope.querySelectorAll('[data-k-local-submit]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound', '1');
                btn.addEventListener('click', function () {
                    var kind = btn.getAttribute('data-k-local-submit');
                    if (kind === 'comment') {
                        var panel = btn.closest('[data-k-talk-panel], [data-k-ov="comment"]')
                            || document.querySelector('[data-k-talk-panel]')
                            || document.getElementById('k-ov-comment');
                        if (!panel) return;
                        var input = panel.querySelector('[data-k-cm-input]');
                        var text = input ? String(input.value || '').trim() : '';
                        if (!text) {
                            kanjuToast(window.__kanjuT('toast_comment_empty'));
                            if (input) input.focus();
                            return;
                        }
                        var list = panel.querySelector('[data-k-cm-list]');
                        var empty = panel.querySelector('[data-k-cm-empty]');
                        if (empty) empty.remove();
                        if (list) {
                            var row = document.createElement('div');
                            row.className = 'k-cm__item';
                            row.textContent = text;
                            list.appendChild(row);
                        }
                        var n = list ? list.querySelectorAll('.k-cm__item').length : 1;
                        // 角标 = 标题真实条数（同步 +1），不再从旧假数累加
                        talkCmUpdateBadge(n);
                        if (input) input.value = '';
                        kanjuToast(window.__kanjuT('toast_comment_ok'));
                        // 仅弹层关闭；inline 面板保持打开
                        if (panel.getAttribute('data-k-ov') === 'comment' && window.kanjuOverlay && window.kanjuOverlay.close) {
                            window.kanjuOverlay.close({ skipHistory: true });
                        }
                        return;
                    }
                    if (kind === 'feedback') {
                        var fb = btn.closest('[data-k-fb-panel], [data-k-ov="feedback"]')
                            || document.querySelector('[data-k-fb-panel]')
                            || document.getElementById('k-ov-feedback');
                        if (!fb) return;
                        var ta = fb.querySelector('[data-k-fb-input]');
                        var desc = ta ? String(ta.value || '').trim() : '';
                        if (!desc) {
                            kanjuToast(window.__kanjuT('toast_feedback_empty'));
                            if (ta) ta.focus();
                            return;
                        }
                        // 复用其他主题的留言板接口（POST /api/gbook）：后台「留言管理」可直接
                        // 看到并回复。留言板没有类型列，类型以正文前缀的形式落库。
                        var fbLabel = '【其他】';
                        var radios = fb.querySelectorAll('input[name="k-fb-type"]');
                        for (var r = 0; r < radios.length; r++) {
                            if (radios[r].checked) {
                                var rv = radios[r].value;
                                fbLabel = rv === 'play' ? '【播放问题】' : (rv === 'content' ? '【内容问题】' : '【其他】');
                            }
                        }
                        var gbPayload = { content: fbLabel + desc };
                        if (fb.getAttribute('data-k-fb-verify') === '1') {
                            var fbCodeEl = fb.querySelector('[data-k-fb-captcha-code]');
                            var fbIdEl = fb.querySelector('[data-k-fb-captcha-id]');
                            var fbCode = fbCodeEl ? String(fbCodeEl.value || '').trim() : '';
                            if (!fbCode) {
                                kanjuToast(window.__kanjuT('toast_feedback_captcha'));
                                if (fbCodeEl) fbCodeEl.focus();
                                return;
                            }
                            gbPayload.captcha_code = fbCode;
                            gbPayload.captcha_id = fbIdEl ? String(fbIdEl.value || '') : '';
                        }
                        if (!window.MacDebounce.lock(btn)) return;
                        var headers = { 'Accept': 'application/json', 'Content-Type': 'application/json' };
                        if (window.__kanjuBearer) headers.Authorization = 'Bearer ' + window.__kanjuBearer;
                        fetch('/api/gbook', {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: headers,
                            body: JSON.stringify(gbPayload)
                        }).then(function (r) {
                            return r.json().catch(function () { return null; }).then(function (j) {
                                return { ok: r.ok, status: r.status, j: j };
                            });
                        }).then(function (res) {
                            window.MacDebounce.unlock(btn);
                            var j = res.j;
                            if (res.ok && j && j.status === 'ok') {
                                if (ta) ta.value = '';
                                for (var r2 = 0; r2 < radios.length; r2++) {
                                    radios[r2].checked = radios[r2].value === 'play';
                                }
                                kanjuToast(window.__kanjuT('toast_feedback_ok'));
                                fbRefreshCaptcha(fb);
                                if (fb.getAttribute('data-k-ov') === 'feedback' && window.kanjuOverlay && window.kanjuOverlay.close) {
                                    window.kanjuOverlay.close({ skipHistory: true });
                                }
                                return;
                            }
                            if (res.status === 401) {
                                // gbook.login 开启时游客不能提交：直接引导到登录弹层。
                                var loginTrigger = document.querySelector('[data-k-login]');
                                if (loginTrigger) loginTrigger.click();
                                else kanjuToast(window.__kanjuT('login_required'));
                                return;
                            }
                            var msg = '';
                            if (j) {
                                msg = String(j.message || (j.error && j.error.message) || '').trim();
                            }
                            fbRefreshCaptcha(fb);
                            kanjuToast(msg || window.__kanjuT('toast_feedback_fail'));
                        }).catch(function () {
                            window.MacDebounce.unlock(btn);
                            kanjuToast(window.__kanjuT('toast_feedback_fail'));
                        });
                    }
                });
            })(btns[i]);
        }
    }

    /** 首页分区渐显（任务 2.2）：只对**首屏以下**的分区做进视口渐显——
        首屏内不动画（加载即所见，像素门禁与 LCP 都不受影响）；
        JS 不可用时分区原样可见（隐藏态只在 JS 打了 data-k-reveal 后才生效）。 */
    function initHomeReveal(root) {
        var scope = root || document;
        var secs = scope.querySelectorAll('.k-sec:not([data-k-reveal])');
        var below = [];
        for (var i = 0; i < secs.length; i++) {
            // 只给首屏以下的打标记（CSS 只隐藏带标记的）—— 全打的话首屏内的
            // 分区藏了却没人观察它，整个内容区会一直空白（实测踩过）
            if (secs[i].getBoundingClientRect().top > window.innerHeight * 0.9) {
                below.push(secs[i]);
            }
        }
        if (!below.length) return;
        var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        // 关键：必须先确认能观察，再打 data-k-reveal。
        // 旧逻辑先藏再 return，会导致减动效/无 IO 时分区永久 opacity:0（首页像「没内容」）。
        if (reduce || !('IntersectionObserver' in window)) return;
        var io = new IntersectionObserver(function (entries) {
            for (var k = 0; k < entries.length; k++) {
                if (!entries[k].isIntersecting) continue;
                entries[k].target.classList.add('is-in');
                io.unobserve(entries[k].target);
            }
        }, { rootMargin: '120px 0px 120px 0px', threshold: 0.01 });
        for (var j = 0; j < below.length; j++) {
            below[j].setAttribute('data-k-reveal', '1');
            io.observe(below[j]);
        }
    }

    /** 分页链接补全（任务 5.3）：服务端只写 ?page=N，JS 把当前筛选参数（tid/year/wd…）合并回去。
        JS 不可用时退化成 ?page=N（丢筛选但能翻页）。 */
    function initPager(root) {
        var scope = root || document;
        var links = scope.querySelectorAll('a[data-k-page]:not([data-k-bound])');
        for (var i = 0; i < links.length; i++) {
            links[i].setAttribute('data-k-bound', '1');
            var n = links[i].getAttribute('data-k-page');
            if (!n) continue;
            var sp = new URLSearchParams(window.location.search);
            sp.set('page', n);
            links[i].setAttribute('href', window.location.pathname + '?' + sp.toString());
        }
    }

    /** 筛选条选中态（任务 5.1）：chip 链接的查询参数与当前 URL 全部吻合 → aria-current */
    function initFilters(root) {
        var scope = root || document;
        var bars = scope.querySelectorAll('[data-k-filter]:not([data-k-filter-bound])');
        var cur = new URLSearchParams(window.location.search);
        for (var i = 0; i < bars.length; i++) {
            bars[i].setAttribute('data-k-filter-bound', '1');
            var links = bars[i].querySelectorAll('a');
            for (var j = 0; j < links.length; j++) {
                var a = links[j];
                var q = a.getAttribute('href') || '';
                var qs = q.split('?')[1] || '';
                var hit;
                if (qs === '') {
                    // 「全部」chip：URL 上没有任何筛选参数时高亮
                    hit = ['tid', 'year', 'wd', 'class', 'area'].every(function (k) { return !cur.get(k); });
                } else {
                    hit = true;
                    var pairs;
                    try { pairs = new URLSearchParams(qs); } catch (e) { pairs = null; }
                    if (pairs) pairs.forEach(function (v, k) {
                        if (cur.get(k) !== v) hit = false;
                    });
                }
                if (hit) a.setAttribute('aria-current', 'true');
            }
        }
    }

    /** 列表项的站内链接：API 行没有 url 字段 —— module 名即路径段（vod/art/manga/…） */
    function itemHref(it) {
        if (it.url) return String(it.url);
        var id = it.id || '';
        if (!id) return '#';
        // 对照 mirror：列表/首页卡进播放页，不是 /vod/:id 详情
        return '/play/' + id + '/1/1';
    }

    /** 客户端卡片渲染（任务 2.1）：与 widget/content_card.twig 同一套 k-lcard 形状 */
    function kanjuCard(it) {
        var name = it.name || it.name_fallback || '';
        var pic = it.pic || it.pic_thumb || '';
        var remarks = it.remarks || '';
        var sub = it.sub || it.blurb || it.year || '';
        var href = itemHref(it);
        var ph = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg';
        var html = '<a class="k-lcard" href="' + escHtml(href) + '">'
            + '<span class="k-lcard__poster"><img class="k-lcard__img" src="' + escHtml(pic || ph) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async">'
            + (remarks !== '' ? '<span class="k-lcard__badge">' + escHtml(remarks) + '</span>' : '')
            + '</span>'
            + (name !== '' ? '<span class="k-lcard__title">' + escHtml(name) + '</span>' : '')
            + (sub !== '' ? '<span class="k-lcard__meta">' + escHtml(sub) + '</span>' : '')
            + '</a>';
        var tpl = document.createElement('template');
        tpl.innerHTML = html.trim();
        return tpl.content.firstChild;
    }

    /** 客户端结果行渲染（任务 5.2 /search 结果区）：与 k-ais__row 同形状 */
    function kanjuRow(it) {
        var name = it.name || it.name_fallback || '';
        var pic = it.pic || it.pic_thumb || '';
        var href = itemHref(it);
        var meta = [it.year, it.remarks].filter(function (v) { return v && v !== ''; }).join(' · ');
        var playLabel = window.__kanjuLabel('watch_play', '播放');
        var playIcon = '<svg xmlns="http://www.w3.org/2000/svg" width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 4.4v15.2L19 12z" fill="currentColor" stroke="none"/></svg>';
        var ph = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg';
        var html = '<article class="k-ais__row">'
            + '<a class="k-ais__poster" href="' + escHtml(href) + '">'
            + '<img src="' + escHtml(pic || ph) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async"></a>'
            + '<div class="k-ais__info"><h3><a href="' + escHtml(href) + '">' + escHtml(name) + '</a></h3>'
            + (meta !== '' ? '<p class="k-ais__meta">' + escHtml(meta) + '</p>' : '')
            + '<div class="k-ais__ops"><a class="k-ais__play" href="' + escHtml(href) + '">'
            + playIcon + ' ' + escHtml(playLabel) + '</a></div>'
            + '</div></article>';
        var tpl = document.createElement('template');
        tpl.innerHTML = html.trim();
        return tpl.content.firstChild;
    }
    window.kanjuCard = kanjuCard;
    window.kanjuRow = kanjuRow;

    /** 骨架屏（参照 movie-skeleton-shimmer 同款）：kind=card(2:3 海报位) | row(横向条目位) */
    function kanjuSkeleton(kind) {
        var el = document.createElement('div');
        el.className = 'k-skel k-skel--' + kind;
        el.setAttribute('aria-hidden', 'true');
        return el;
    }
    function fillSkeletons(grid, kind, n, before) {
        for (var i = 0; i < n; i++) grid.insertBefore(kanjuSkeleton(kind), before || null);
    }
    function clearSkeletons(host) {
        var sk = host.querySelectorAll('.k-skel');
        for (var i = 0; i < sk.length; i++) sk[i].remove();
    }


    /** 主题侧 mock「加载更多」：片单广场 / 详情 / search_hub 无真分页接口时追加骨架卡 */
    function initPlMore(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-pl-more-btn]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound', '1');
                btn.addEventListener('click', function () {
                    var wrap = btn.closest('.k-plmore') || btn.parentElement;
                    var hostSel = btn.getAttribute('data-k-pl-more-host');
                    var host = hostSel ? document.querySelector(hostSel) : (scope.querySelector('[data-k-pl-more]') || document.querySelector('[data-k-pl-more]'));
                    if (!host) return;
                    var kind = host.getAttribute('data-k-pl-more-kind') || 'card';
                    var batch = parseInt(host.getAttribute('data-k-pl-more-batch') || '6', 10) || 6;
                    var max = parseInt(host.getAttribute('data-k-pl-more-max') || '2', 10) || 2;
                    var round = parseInt(host.getAttribute('data-k-pl-more-round') || '0', 10) || 0;
                    if (round >= max) {
                        if (wrap) {
                            wrap.setAttribute('data-k-pl-more-done', '1');
                            var hint = wrap.querySelector('[data-k-inf-hint]');
                            if (hint) { hint.hidden = false; hint.textContent = window.__kanjuT ? window.__kanjuT('load_end') : '没有更多了'; }
                        }
                        return;
                    }
                    // 骨架闪一下再落卡
                    if (typeof fillSkeletons === 'function') {
                        try { fillSkeletons(host, kind === 'row' ? 'row' : 'card', batch); } catch (e) {}
                    }
                    setTimeout(function () {
                        if (typeof clearSkeletons === 'function') {
                            try { clearSkeletons(host); } catch (e) {}
                        }
                        var posters = ['poster-1.svg','poster-2.svg','poster-3.svg','poster-4.svg','poster-5.svg','poster-6.svg','poster-7.svg','poster-8.svg'];
                        var base = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/';
                        for (var k = 0; k < batch; k++) {
                            var n = round * batch + k + 1;
                            var poster = posters[n % posters.length];
                            var el;
                            if (kind === 'plcard') {
                                el = document.createElement('a');
                                el.className = 'k-plcard';
                                el.href = '/playlists/p' + (20 + n);
                                el.innerHTML = '<span class="k-plcard__cover"><img src="' + base + poster + '" alt="" loading="lazy"></span>' +
                                    '<span class="k-plcard__title">更多片单 ' + n + '</span>' +
                                    '<span class="k-plcard__meta">探索 · ' + (3 + (n % 40)) + ' 部影片</span>';
                            } else if (kind === 'pldet') {
                                el = document.createElement('div');
                                el.className = 'k-pldet__cell';
                                el.innerHTML = '<a class="k-pldet__poster" href="' + kanjuContentPath('/play/' + (1000 + n) + '/1/1') + '">' +
                                    '<img src="' + base + poster + '" alt="" loading="lazy">' +
                                    '<span class="k-pldet__shade" aria-hidden="true"></span>' +
                                    '<span class="k-pldet__name">续载作品 ' + n + '</span>' +
                                    '<span class="k-pldet__mt">2026 · 推荐</span></a>' +
                                    '<button type="button" class="k-pldet__add" data-k-toggle="playlist" data-k-open="playlist-picker" aria-pressed="false">加入片单</button>';
                            } else {
                                el = document.createElement('a');
                                el.className = 'k-lcard';
                                el.href = '/search?wd=more' + n;
                                el.innerHTML = '<span class="k-lcard__poster"><img class="k-lcard__img" src="' + base + poster + '" alt="" loading="lazy">' +
                                    '<span class="k-lcard__badge">更多</span></span>' +
                                    '<span class="k-lcard__title">发现影片 ' + n + '</span>' +
                                    '<span class="k-lcard__meta">2026 · 推荐</span>';
                            }
                            host.appendChild(el);
                        }
                        host.setAttribute('data-k-pl-more-round', String(round + 1));
                        if (round + 1 >= max && wrap) {
                            wrap.setAttribute('data-k-pl-more-done', '1');
                            var hint2 = wrap.querySelector('[data-k-inf-hint]');
                            if (hint2) { hint2.hidden = false; hint2.textContent = window.__kanjuT ? window.__kanjuT('load_end') : '没有更多了'; }
                        }
                    }, 380);
                });
            })(btns[i]);
        }
    }

    /** 列表滚动分页（任务 2.1）：容器 data-k-infinite（data-k-endpoint 去掉 page 参数的查询基址，
        data-k-page 当前页，data-k-total 总页数，data-k-kind=card|row）。
        IntersectionObserver 阈值 400px；无更多页即停，加载中给占位文案。 */
    function initInfiniteScroll(root) {
        var scope = root || document;
        var hosts = scope.querySelectorAll('[data-k-infinite]:not([data-k-inf-bound])');
        for (var i = 0; i < hosts.length; i++) {
            var host = hosts[i];
            host.setAttribute('data-k-inf-bound', '1');
            setupInfinite(host);
        }
    }

    function setupInfinite(host) {
        var endpoint = host.getAttribute('data-k-endpoint') || '';
        var kind = host.getAttribute('data-k-kind') || 'card';
        var grid = host.querySelector('[data-k-inf-target]') || host;
        var page = parseInt(host.getAttribute('data-k-page') || '1', 10) || 1;
        var totalPages = parseInt(host.getAttribute('data-k-total') || '1', 10) || 1;
        var busy = false;
        if (!endpoint || page >= totalPages) return;

        // 服务端不注入查询串（channel 页的筛选在 URL 上）：这里把当前筛选并进 JSON 端点，
        // per_page 与首屏一致，追加的卡片才接得上；搜索区用 data-k-wd 显式带词
        if (endpoint.indexOf('?') === -1) {
            var sp = new URLSearchParams(window.location.search);
            sp.delete('page');
            var wd = host.getAttribute('data-k-wd');
            if (wd) sp.set('wd', wd);
            var pp = host.getAttribute('data-k-perpage');
            if (pp) sp.set('per_page', pp);
            var qs = sp.toString();
            if (qs) endpoint += '?' + qs;
        }

        var state = host.querySelector('[data-k-inf-hint]');
        if (!state) {
            state = document.createElement('p');
            state.className = 'k-inf__state';
            host.appendChild(state);
        }
        state.textContent = '';

        var sentinel = document.createElement('div');
        sentinel.className = 'k-inf__sentinel';
        host.appendChild(sentinel);

        /** 哨兵是否已在「临近底部」窗口内（与 rootMargin 同一阈值） */
        function nearSentinel() {
            var r = sentinel.getBoundingClientRect();
            return r.top < window.innerHeight + 400 && r.bottom > -400;
        }

        function loadNext() {
            if (busy || page >= totalPages) return;
            busy = true;
            state.textContent = '';
            // 加载动画：参照是骨架微光，不出「加载中」文字
            fillSkeletons(grid, kind === 'row' ? 'row' : 'card', kind === 'row' ? 3 : 6, sentinel);
            var sep = endpoint.indexOf('?') === -1 ? '?' : '&';
            fetch(endpoint + sep + 'page=' + (page + 1), { credentials: 'same-origin' })
                .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    var items = d.items || [];
                    clearSkeletons(grid);
                    for (var k = 0; k < items.length; k++) {
                        // 必须插在哨兵**前面**：appendChild 会排到哨兵之后，哨兵不被推走，
                        // nearSentinel 恒真 → 连环取页一次涌出十几页（实测踩过）
                        grid.insertBefore(kind === 'row' ? kanjuRow(items[k]) : kanjuCard(items[k]), sentinel);
                    }
                    page = (d.pagination && d.pagination.page) || (page + 1);
                    totalPages = (d.pagination && d.pagination.total_pages) || totalPages;
                    busy = false;
                    if (page >= totalPages) {
                        state.textContent = window.__kanjuT('load_end');
                        return;   // 无更多页：停止
                    }
                    state.textContent = '';
                    // 受控续传：哨兵还在加载窗口内才继续（延时给图片/布局留落定时间，
                    // 避免观察器重挂造成连环爆发 —— 一次涌出十几页那种）
                    if (nearSentinel()) setTimeout(loadNext, 350);
                })
                .catch(function () {
                    busy = false;
                    clearSkeletons(grid);
                    state.textContent = '';
                    // 失败不再自动续传：滚动改变交叉状态后观察器会再触发（可重试）
                });
        }

        // 常驻观察器（不 unobserve）：交叉进入 → 触发一次；busy 期间忽略
        var io = new IntersectionObserver(function (entries) {
            for (var k = 0; k < entries.length; k++) {
                if (entries[k].isIntersecting) loadNext();
            }
        }, { rootMargin: '400px 0px' });
        io.observe(sentinel);
    }

    /** 打开登录弹层；preferredMode=register 时切到注册 tab（整页 /user/reg 闸门用）。 */

    var MAC_TOKEN_KEY = 'mac_user_token';

    function cookieGet(name) {
        var m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : '';
    }
    function cookieSet(name, value, maxAgeSec) {
        var parts = [
            name + '=' + encodeURIComponent(value || ''),
            'path=/',
            'max-age=' + Math.max(0, Math.floor(Number(maxAgeSec) || 0)),
            'SameSite=Lax'
        ];
        if (window.location && window.location.protocol === 'https:') parts.push('Secure');
        document.cookie = parts.join(';');
    }
    function setMacUserToken(token, expiresIn) {
        token = String(token || '').trim();
        if (!token) {
            try { localStorage.removeItem(MAC_TOKEN_KEY); } catch (e) {}
            cookieSet(MAC_TOKEN_KEY, '', 0);
            return;
        }
        try { localStorage.setItem(MAC_TOKEN_KEY, token); } catch (e) {}
        cookieSet(MAC_TOKEN_KEY, token, expiresIn > 0 ? expiresIn : 30 * 86400);
    }
    function getMacUserToken() {
        try {
            var ls = localStorage.getItem(MAC_TOKEN_KEY);
            if (ls) return ls;
        } catch (e) {}
        return cookieGet(MAC_TOKEN_KEY) || '';
    }

    /** 共享页缓存会把 SSR user 打成游客；用 Bearer + /api/auth/me 补齐壳层登录态。 */
    function applyAuthShell(me) {
        if (!me) return;
        var name = (me.nick_name || me.name || me.user_name || '').trim() || '会员';
        var portrait = me.portrait_thumb || me.portrait || me.user_portrait || '';
        var primary = me.primary_group || {};
        var primaryId = parseInt(primary.id || me.group_id || 0, 10) || 0;
        var vipEndAt = me.vip_end_at || '';
        var isPaid = primaryId > 2 && (!vipEndAt || new Date(vipEndAt).getTime() > Date.now());
        var memberBadge = typeof window.__kanjuLabel === 'function'
            ? window.__kanjuLabel('member_badge', 'VIP')
            : 'VIP';
        var expireText = '';
        if (isPaid) {
            var label = typeof window.__kanjuLabel === 'function' ? window.__kanjuLabel : function (key, fallback) { return fallback; };
            var time = vipEndAt ? Date.parse(String(vipEndAt).replace(/-/g, '/')) : 0;
            if (time > 0) {
                var d = new Date(time);
                var date = d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
                expireText = label('vip_expire_at', 'Valid until {date}').replace('{date}', date);
            } else {
                expireText = label('vip_lifetime', 'Lifetime');
            }
        }
        document.documentElement.setAttribute('data-k-auth', 'user');
        document.documentElement.setAttribute('data-k-member', isPaid ? 'vip' : 'member');
        var names = document.querySelectorAll('[data-k-name]');
        for (var i = 0; i < names.length; i++) {
            names[i].textContent = name;
            names[i].removeAttribute('data-k-guest-nick');
            var account = names[i].closest('.k-rail-account');
            var badge = account ? account.querySelector('[data-k-member-badge]') : null;
            if (badge) {
                badge.hidden = !isPaid;
                var badgeText = badge.querySelector('span');
                if (badgeText) badgeText.textContent = memberBadge;
                badge.setAttribute('aria-label', memberBadge);
                badge.setAttribute('title', memberBadge);
            }
            var row = account ? account.querySelector('[data-k-member-row]') : null;
            if (row) row.hidden = !isPaid;
            var expiry = account ? account.querySelector('[data-k-member-expiry]') : null;
            if (expiry) {
                expiry.hidden = !isPaid || expireText === '';
                expiry.textContent = expireText;
            }
        }
        var subs = document.querySelectorAll('[data-k-sub]');
        for (var s = 0; s < subs.length; s++) {
            if (subs[s].closest('.k-rail-account')) {
                subs[s].hidden = true;
            } else {
                subs[s].textContent = window.__kanjuLabel('rail_acc_active', '账号已登录');
            }
        }
        var avatars = document.querySelectorAll('[data-k-avatar]');
        for (var a = 0; a < avatars.length; a++) {
            var av = avatars[a];
            av.removeAttribute('data-k-guest-av');
            av.setAttribute('data-k-user-av', '1');
            av.setAttribute('aria-label', name);
            av.style.background = '';
            av.style.borderColor = '';
            av.style.color = '';
            if (portrait) {
                av.textContent = '';
                av.style.backgroundImage = 'url("' + String(portrait).replace(/["\\]/g, '') + '")';
                av.style.backgroundSize = 'cover';
                av.style.backgroundPosition = 'center';
            } else {
                av.style.backgroundImage = '';
                av.textContent = name.charAt(0);
            }
        }
        var foot = document.querySelector('[data-k-foot]');
        if (foot) {
            foot.classList.remove('k-rail-foot--user');
            foot.innerHTML =
                '<button type="button" class="k-btn k-btn--outline" data-k-open="settings">' +
                window.__kanjuLabel('rail_settings_account', '设置与账号') + '</button>';
            initSettingsPanel(document);
        }
        var setAccount = document.querySelector('[data-k-set-account]');
        if (setAccount) setAccount.hidden = false;
        var setLogoutFoot = document.querySelector('[data-k-set-logout-foot]');
        if (setLogoutFoot) setLogoutFoot.hidden = false;
        initLogoutClear(document);
        hideRailGuestWarn();
        var rail = document.querySelector('.k-rail');
        if (rail) rail.setAttribute('data-k-auth', 'user');
        refreshRailQuota(document);
        refreshRailPoints(document);
        // 收起态：登录图标换成会员中心
        var miniLogin = document.querySelector('.k-rail-mini [data-k-login]');
        if (miniLogin) {
            var profBtn = document.createElement('button');
            profBtn.type = 'button';
            profBtn.className = 'k-iconbtn';
            profBtn.setAttribute('data-k-open', 'edit-profile');
            profBtn.setAttribute('aria-label', window.__kanjuLabel('rail_edit_profile', '编辑资料'));
            profBtn.innerHTML = miniLogin.innerHTML;
            miniLogin.replaceWith(profBtn);
        }
        document.body.removeAttribute('data-k-raildata');
        initRailData();
        restoreGuestHistory(document);
        initContinueWatching(document);
        var dynPg = document.querySelector('[data-k-dynamics-sessions]');
        if (dynPg) {
            dynPg.removeAttribute('data-k-dyn-bound');
            initDynamicsSessions(document);
        }
    }

    function fetchMeAndApplyAuth() {
        var t = window.__kanjuBearer;
        if (!t) return Promise.reject(new Error('no token'));
        return fetch('/api/auth/me', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + t },
            credentials: 'same-origin'
        }).then(function (r) {
            // 502/HTML 错误页解析 JSON 会抛 SyntaxError：吞掉，只保留 HTTP 状态码给调用方判断
            return r.json().catch(function () { return null; }).then(function (j) {
                return { ok: r.ok, status: r.status, j: j };
            });
        }).then(function (res) {
            if (!(res.ok && res.j && res.j.status === 'ok' && res.j.data)) {
                var e = new Error((res.j && res.j.message) || 'me failed');
                e.status = res.status;
                throw e;
            }
            applyAuthShell(res.j.data);
            return res.j.data;
        });
    }

    /**
     * token 是否被服务端明确拒绝（401）。网络中断/超时/5xx/限流都不算：
     * 此时服务端会话（HttpOnly 页面 Cookie）仍有效，清掉本地 Bearer 会造成
     * 「页面显示已登录、点收藏/加入片单却弹登录框」。
     */
    function isAuthRejected(err) {
        return !!err && err.status === 401;
    }

    /** 游客琥珀条：CSS 有 display:flex，必须 hidden + 规则配套，否则登录后仍看得见。 */
    function hideRailGuestWarn() {
        var warns = document.querySelectorAll('.k-rail-warn, [data-k-warn]');
        for (var i = 0; i < warns.length; i++) {
            warns[i].hidden = true;
            warns[i].setAttribute('hidden', '');
        }
    }

    function bootstrapAuthFromCookie() {
        if (!window.__kanjuBearer) {
            var tok = getMacUserToken();
            if (tok) window.__kanjuBearer = tok;
        }
        if (!window.__kanjuBearer) return;
        // Cookie/Bearer 已在：立刻藏游客条，避免 /api/auth/me 返回前闪一下。
        hideRailGuestWarn();
        document.documentElement.setAttribute('data-k-auth', 'user');
        // 首页 SSR 已是 user 时也要拉 /api/auth/me 画头像。
        // 只刷新列表会让内页（缓存成游客、先画了字头）和首页（空头像）来回变。
        fetchMeAndApplyAuth().catch(function (err) {
            // 仅 401 才清 token（避免反复 401）；临时故障保留 token，稍后重试一次
            if (isAuthRejected(err)) {
                setMacUserToken('', 0);
                window.__kanjuBearer = '';
                return;
            }
            setTimeout(function () {
                if (!window.__kanjuBearer) return;
                fetchMeAndApplyAuth().catch(function (err2) {
                    if (isAuthRejected(err2)) {
                        setMacUserToken('', 0);
                        window.__kanjuBearer = '';
                    }
                });
            }, 3000);
        });
    }


    function openLoginOverlay(preferredMode) {
        if (!window.kanjuOverlay || typeof window.kanjuOverlay.open !== 'function') return;
        window.kanjuOverlay.open('login');
        var want = preferredMode === 'register' ? 'register' : 'login';
        setTimeout(function () {
            var tab = document.querySelector('[data-k-ov="login"] [data-k-mode="' + want + '"]');
            if (tab) tab.click();
        }, 0);
    }
    window.openLoginOverlay = openLoginOverlay;

    /** 账号登录 / 注册弹层：左栏「登录账号」原先 data-k-login 没有任何 JS 接（死按钮）。
        真行为：POST /api/auth/login|register；成功时服务端 Set-Cookie cmsai_user_token，
        刷新页面即登录态（服务端渲染的左栏随之更新）。失败把服务端 message 原样显示。 */

    /** 首页追剧日历：点选日停留本页高亮（对照 mirror）；cmd/ctrl/中键仍进 /updates。 */
    function initCal(root) {
        var scope = root || document;
        var cals = scope.querySelectorAll('[data-k-cal]:not([data-k-bound])');
        for (var i = 0; i < cals.length; i++) {
            (function (cal) {
                cal.setAttribute('data-k-bound', '1');
                // capture：抢在 htmx boost 之前；仅首页页内点选（对照 mirror）
                cal.addEventListener('click', function (e) {
                    var day = e.target.closest && e.target.closest('a.k-cal__day');
                    if (!day || !cal.contains(day)) return;
                    if (e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button === 1) return;
                    var path = (location.pathname || '/').replace(/\/+$/, '') || '/';
                    if (path !== '/') return; // 非首页仍走 /updates（boost 或整页）
                    e.preventDefault();
                    e.stopPropagation();
                    if (e.stopImmediatePropagation) e.stopImmediatePropagation();
                    var date = day.getAttribute('data-k-cal-date') || '';
                    var days = cal.querySelectorAll('.k-cal__day');
                    for (var j = 0; j < days.length; j++) {
                        var dEl = days[j];
                        if ((dEl.getAttribute('data-k-cal-date') || '') === date) {
                            dEl.setAttribute('aria-current', 'date');
                        } else {
                            dEl.removeAttribute('aria-current');
                        }
                    }
                    var chans = document.querySelector('[data-k-cal-chans]');
                    if (chans) {
                        chans.setAttribute('data-k-cal-date', date);
                        chans.classList.add('is-cal-pulse');
                        window.setTimeout(function () { chans.classList.remove('is-cal-pulse'); }, 220);
                    }
                    try {
                        window.dispatchEvent(new CustomEvent('kanju:cal-day', { detail: { date: date } }));
                    } catch (err) { /* ignore */ }
                }, true);
            })(cals[i]);
        }
    }


    function initEditProfile(root) {
        var scope = root || document;
        var ov = document.querySelector('[data-k-ov="edit-profile"]');
        if (!ov) return;

        // tabs
        if (!ov.hasAttribute('data-k-ep-tabs-bound')) {
            ov.setAttribute('data-k-ep-tabs-bound', '1');
            var tabs = ov.querySelectorAll('[data-k-ep-tab]');
            tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    var key = tab.getAttribute('data-k-ep-tab');
                    tabs.forEach(function (t) {
                        var on = t === tab;
                        t.classList.toggle('is-active', on);
                        t.setAttribute('aria-selected', on ? 'true' : 'false');
                    });
                    var panes = ov.querySelectorAll('[data-k-ep-pane]');
                    for (var i = 0; i < panes.length; i++) {
                        var show = panes[i].getAttribute('data-k-ep-pane') === key;
                        panes[i].hidden = !show;
                    }
                });
            });
        }

        function fillFromMe(me) {
            if (!me) return;
            ov.__kEpMe = me;
            var nick = ov.querySelector('[name="nick_name"]');
            if (nick && !nick.value) nick.value = me.nick_name || me.name || '';
            var preview = ov.querySelector('[data-k-ep-avatar-preview]');
            if (preview) {
                var pic = me.portrait_thumb || me.portrait || '';
                var label = (me.nick_name || me.name || '?').charAt(0);
                if (pic) {
                    preview.style.backgroundImage = 'url(' + pic + ')';
                    preview.textContent = '';
                } else {
                    preview.style.backgroundImage = '';
                    preview.textContent = label;
                }
            }
            var bindBtns = ov.querySelectorAll('[data-k-ep-bind]');
            for (var bi = 0; bi < bindBtns.length; bi++) {
                var b = bindBtns[bi];
                var ch = b.getAttribute('data-k-ep-bind');
                var bound = !!(ch === 'phone' ? me.phone : me.email);
                var lab = bound
                    ? (b.getAttribute('data-k-ep-bind-label-bound') || b.textContent)
                    : (b.getAttribute('data-k-ep-bind-label-bind') || b.textContent);
                b.textContent = lab;
                b.setAttribute('data-k-ep-bound', bound ? '1' : '0');
            }
        }

        // open: load me
        if (!ov.hasAttribute('data-k-ep-open-bound')) {
            ov.setAttribute('data-k-ep-open-bound', '1');
            var mo = new MutationObserver(function () {
                if (ov.hidden) return;
                if (!window.__kanjuBearer) {
                    if (window.kanjuOverlay) window.kanjuOverlay.close();
                    openLoginOverlay('login');
                    return;
                }
                fetch('/api/auth/me', {
                    headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + window.__kanjuBearer },
                    credentials: 'same-origin'
                }).then(function (r) { return r.json(); }).then(function (j) {
                    if (j && j.status === 'ok' && j.data) fillFromMe(j.data);
                }).catch(function () {});
            });
            mo.observe(ov, { attributes: true, attributeFilter: ['hidden'] });
        }

        var form = ov.querySelector('[data-k-edit-profile-form]');
        if (form && !form.hasAttribute('data-k-bound')) {
            form.setAttribute('data-k-bound', '1');
            var err = form.querySelector('[data-k-ep-err]');
            var ok = form.querySelector('[data-k-ep-ok]');
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (err) { err.hidden = true; err.textContent = ''; }
                if (ok) { ok.hidden = true; }
                if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                var nickEl = form.querySelector('[name="nick_name"]');
                var nick = nickEl ? String(nickEl.value || '').trim() : '';
                var btn = form.querySelector('[data-k-ep-save]');
                if (btn) btn.disabled = true;
                fetch('/api/user/profile', {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'Authorization': 'Bearer ' + window.__kanjuBearer
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ nick_name: nick })
                }).then(function (r) {
                    return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                }).then(function (res) {
                    if (btn) btn.disabled = false;
                    if (res.ok && res.j && res.j.status === 'ok') {
                        if (ok) { ok.textContent = window.__kanjuLabel('profile_save_ok', '保存成功'); ok.hidden = false; }
                        kanjuToast(window.__kanjuLabel('profile_save_ok', '保存成功'));
                        fetchMeAndApplyAuth().catch(function () {});
                    } else {
                        var msg = (res.j && res.j.message) || window.__kanjuLabel('profile_save_fail', '保存失败');
                        if (err) { err.textContent = msg; err.hidden = false; }
                        kanjuToast(msg);
                    }
                }).catch(function () {
                    if (btn) btn.disabled = false;
                    if (err) { err.textContent = window.__kanjuLabel('net_error', '网络错误'); err.hidden = false; }
                });
            });

            var file = form.querySelector('[data-k-ep-file]');
            if (file) {
                file.addEventListener('change', function () {
                    if (!file.files || !file.files[0]) return;
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    // 上传在途时禁用文件框，防止再选一张并发上传
                    if (!window.MacDebounce.lock(file)) return;
                    var fd = new FormData();
                    fd.append('file', file.files[0]);
                    fetch('/api/user/portrait', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Authorization': 'Bearer ' + window.__kanjuBearer },
                        body: fd
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        window.MacDebounce.unlock(file);
                        if (res.ok && res.j && res.j.status === 'ok') {
                            kanjuToast(window.__kanjuLabel('portrait_ok', '头像已更新'));
                            fetchMeAndApplyAuth().then(function (me) { fillFromMe(me); }).catch(function () {});
                        } else {
                            kanjuToast((res.j && res.j.message) || window.__kanjuLabel('portrait_upload_fail', '上传失败'));
                        }
                    }).catch(function () { window.MacDebounce.unlock(file); kanjuToast(window.__kanjuLabel('net_error', '网络错误')); });
                });
            }
            var reset = form.querySelector('[data-k-ep-avatar-reset]');
            if (reset) {
                reset.addEventListener('click', function () {
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    if (!window.MacDebounce.lock(reset)) return;
                    fetch('/api/user/portrait', {
                        method: 'DELETE',
                        credentials: 'same-origin',
                        headers: { 'Authorization': 'Bearer ' + window.__kanjuBearer, 'Accept': 'application/json' }
                    }).then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
                      .then(function (res) {
                          window.MacDebounce.unlock(reset);
                          if (res.ok && res.j && res.j.status === 'ok') {
                              kanjuToast(window.__kanjuLabel('portrait_reset_ok', '已恢复默认头像'));
                              fetchMeAndApplyAuth().then(function (me) { fillFromMe(me); }).catch(function () {});
                          } else kanjuToast((res.j && res.j.message) || window.__kanjuLabel('act_failed', '操作失败'));
                      }).catch(function () { window.MacDebounce.unlock(reset); kanjuToast(window.__kanjuLabel('net_error', '网络错误')); });
                });
            }
        }

        var sec = ov.querySelector('[data-k-ep-security-form]');
        if (sec && !sec.hasAttribute('data-k-bound')) {
            sec.setAttribute('data-k-bound', '1');
            var serr = sec.querySelector('[data-k-ep-sec-err]');
            var sok = sec.querySelector('[data-k-ep-sec-ok]');
            sec.addEventListener('submit', function (e) {
                e.preventDefault();
                e.stopPropagation();
                if (serr) { serr.hidden = true; }
                if (sok) { sok.hidden = true; }
                if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                var oldPwd = sec.querySelector('[name="user_pwd"]');
                var newPwd = sec.querySelector('[name="user_pwd1"]');
                var newPwd2 = sec.querySelector('[name="user_pwd2"]');
                if (!oldPwd || !newPwd || !newPwd2) return;
                if (String(newPwd.value) !== String(newPwd2.value)) {
                    if (serr) { serr.textContent = window.__kanjuLabel('profile_pwd_mismatch', '两次输入密码不一致'); serr.hidden = false; }
                    return;
                }
                if (!window.MacDebounce.lock(sec)) return;
                fetch('/api/user/password', {
                    method: 'PUT',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'Authorization': 'Bearer ' + window.__kanjuBearer
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        old_password: String(oldPwd.value || ''),
                        new_password: String(newPwd.value || '')
                    })
                }).then(function (r) {
                    return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                }).then(function (res) {
                    window.MacDebounce.unlock(sec);
                    if (res.ok && res.j && res.j.status === 'ok') {
                        if (sok) { sok.textContent = window.__kanjuLabel('profile_pwd_updated', '密码已更新'); sok.hidden = false; }
                        kanjuToast(window.__kanjuLabel('profile_pwd_updated', '密码已更新'));
                        oldPwd.value = newPwd.value = newPwd2.value = '';
                    } else {
                        var msg = (res.j && res.j.message) || window.__kanjuLabel('profile_pwd_fail', '修改失败');
                        if (serr) { serr.textContent = msg; serr.hidden = false; }
                        kanjuToast(msg);
                    }
                }).catch(function () {
                    window.MacDebounce.unlock(sec);
                    if (serr) { serr.textContent = window.__kanjuLabel('net_error', '网络错误'); serr.hidden = false; }
                });
            });
        }

        /* 邮箱/手机绑定：嵌套子面板，对接 /api/user/bind*，不跳 /user/bind */
        if (!ov.hasAttribute('data-k-ep-bind-bound')) {
            ov.setAttribute('data-k-ep-bind-bound', '1');
            var bindSheet = ov.querySelector('[data-k-ep-bind-sheet]');
            var bindForm = ov.querySelector('[data-k-ep-bind-form]');
            var bindReadonly = ov.querySelector('[data-k-ep-bind-readonly]');
            var bindTitle = ov.querySelector('[data-k-ep-bind-title]');
            var bindErr = ov.querySelector('[data-k-ep-bind-err]');
            var bindOk = ov.querySelector('[data-k-ep-bind-ok]');
            var bindChannel = ov.querySelector('[data-k-ep-bind-channel]');
            var bindTarget = ov.querySelector('[data-k-ep-bind-target]');
            var bindTargetLabel = ov.querySelector('[data-k-ep-bind-target-label]');
            var bindIntro = ov.querySelector('[data-k-ep-bind-intro]');
            var bindAlready = ov.querySelector('[data-k-ep-bind-already]');
            var bindRoLabel = ov.querySelector('[data-k-ep-bind-ro-label]');
            var bindRoValue = ov.querySelector('[data-k-ep-bind-ro-value]');
            var bindSend = ov.querySelector('[data-k-ep-bind-send]');
            var bindSubmit = ov.querySelector('[data-k-ep-bind-submit]');
            var bindCode = ov.querySelector('[data-k-ep-bind-code]');
            var bindPwd = ov.querySelector('[data-k-ep-bind-pwd]');

            function showBindErr(msg) {
                if (!bindErr) return;
                if (msg) { bindErr.textContent = msg; bindErr.hidden = false; }
                else { bindErr.textContent = ''; bindErr.hidden = true; }
            }
            function showBindOk(msg) {
                if (!bindOk) return;
                if (msg) { bindOk.textContent = msg; bindOk.hidden = false; }
                else { bindOk.textContent = ''; bindOk.hidden = true; }
            }
            function closeBindSheet() {
                if (!bindSheet) return;
                bindSheet.hidden = true;
                showBindErr('');
                showBindOk('');
            }
            function openBindSheet(channel) {
                if (!bindSheet) return;
                var ch = channel === 'phone' ? 'phone' : 'email';
                var me = ov.__kEpMe || {};
                var boundVal = ch === 'phone' ? (me.phone || '') : (me.email || '');
                if (bindTitle) {
                    bindTitle.textContent = bindTitle.getAttribute(ch === 'phone' ? 'data-title-phone' : 'data-title-email') || bindTitle.textContent;
                }
                if (bindChannel) bindChannel.value = ch;
                showBindErr('');
                showBindOk('');
                if (boundVal) {
                    if (bindForm) bindForm.hidden = true;
                    if (bindIntro) bindIntro.hidden = true;
                    if (bindReadonly) bindReadonly.hidden = false;
                    if (bindAlready) {
                        bindAlready.textContent = bindAlready.getAttribute(ch === 'phone' ? 'data-msg-phone' : 'data-msg-email') || '';
                    }
                    if (bindRoLabel && bindTargetLabel) {
                        bindRoLabel.textContent = bindTargetLabel.getAttribute(ch === 'phone' ? 'data-label-phone' : 'data-label-email') || '';
                    }
                    if (bindRoValue) bindRoValue.value = boundVal;
                } else {
                    if (bindReadonly) bindReadonly.hidden = true;
                    if (bindForm) bindForm.hidden = false;
                    if (bindIntro) bindIntro.hidden = false;
                    if (bindTargetLabel) {
                        bindTargetLabel.textContent = bindTargetLabel.getAttribute(ch === 'phone' ? 'data-label-phone' : 'data-label-email') || '';
                    }
                    if (bindTarget) {
                        bindTarget.value = '';
                        bindTarget.placeholder = bindTarget.getAttribute(ch === 'phone' ? 'data-ph-phone' : 'data-ph-email') || '';
                    }
                    if (bindCode) bindCode.value = '';
                    if (bindPwd) bindPwd.value = '';
                }
                bindSheet.hidden = false;
                var focusEl = boundVal ? (ov.querySelector('[data-k-ep-bind-back]')) : bindTarget;
                if (focusEl && focusEl.focus) try { focusEl.focus({ preventScroll: true }); } catch (ex) {}
            }

            var openers = ov.querySelectorAll('[data-k-ep-bind]');
            for (var oi = 0; oi < openers.length; oi++) {
                openers[oi].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    openBindSheet(this.getAttribute('data-k-ep-bind'));
                });
            }
            var backs = ov.querySelectorAll('[data-k-ep-bind-back]');
            for (var bi = 0; bi < backs.length; bi++) {
                backs[bi].addEventListener('click', function (e) {
                    e.preventDefault();
                    closeBindSheet();
                });
            }
            // 关编辑资料时一并收起绑定子面板
            var moBind = new MutationObserver(function () {
                if (ov.hidden) closeBindSheet();
            });
            moBind.observe(ov, { attributes: true, attributeFilter: ['hidden'] });

            if (bindSend) {
                bindSend.addEventListener('click', function () {
                    showBindErr('');
                    showBindOk('');
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    var ch = bindChannel ? bindChannel.value : 'email';
                    var target = bindTarget ? String(bindTarget.value || '').trim() : '';
                    if (!target) { showBindErr(ch === 'phone' ? window.__kanjuLabel('bind_need_phone', '请输入手机号码') : window.__kanjuLabel('bind_need_email', '请输入邮箱')); return; }
                    bindSend.disabled = true;
                    fetch('/api/user/bind/send-code', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'Authorization': 'Bearer ' + window.__kanjuBearer
                        },
                        body: JSON.stringify({ channel: ch, target: target })
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        bindSend.disabled = false;
                        if (res.ok && res.j && res.j.status === 'ok') {
                            kanjuToast(window.__kanjuLabel('bind_code_sent', '验证码已发送'));
                            showBindOk(window.__kanjuLabel('bind_code_sent', '验证码已发送'));
                        } else {
                            var msg = (res.j && res.j.message) || window.__kanjuLabel('bind_send_fail', '发送失败');
                            showBindErr(msg);
                            kanjuToast(msg);
                        }
                    }).catch(function () {
                        bindSend.disabled = false;
                        showBindErr(window.__kanjuLabel('net_error', '网络错误'));
                    });
                });
            }

            if (bindForm) {
                bindForm.addEventListener('submit', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    showBindErr('');
                    showBindOk('');
                    if (!window.__kanjuBearer) { openLoginOverlay('login'); return; }
                    var ch = bindChannel ? bindChannel.value : 'email';
                    var payload = {
                        channel: ch,
                        target: bindTarget ? String(bindTarget.value || '').trim() : '',
                        code: bindCode ? String(bindCode.value || '').trim() : '',
                        password: bindPwd ? String(bindPwd.value || '') : ''
                    };
                    if (!payload.target || !payload.code || !payload.password) {
                        showBindErr(window.__kanjuLabel('bind_need_all', '请完整填写绑定信息'));
                        return;
                    }
                    if (bindSubmit) bindSubmit.disabled = true;
                    fetch('/api/user/bind', {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'Authorization': 'Bearer ' + window.__kanjuBearer
                        },
                        body: JSON.stringify(payload)
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        if (bindSubmit) bindSubmit.disabled = false;
                        if (res.ok && res.j && res.j.status === 'ok') {
                            kanjuToast(window.__kanjuLabel('bind_ok', '绑定成功'));
                            showBindOk(window.__kanjuLabel('bind_ok', '绑定成功'));
                            fetch('/api/auth/me', {
                                headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + window.__kanjuBearer },
                                credentials: 'same-origin'
                            }).then(function (r) { return r.json(); }).then(function (j) {
                                if (j && j.status === 'ok' && j.data) fillFromMe(j.data);
                            }).catch(function () {});
                            setTimeout(closeBindSheet, 600);
                        } else {
                            var msg = (res.j && res.j.message) || window.__kanjuLabel('bind_fail', '绑定失败');
                            showBindErr(msg);
                            kanjuToast(msg);
                        }
                    }).catch(function () {
                        if (bindSubmit) bindSubmit.disabled = false;
                        showBindErr(window.__kanjuLabel('net_error', '网络错误'));
                    });
                });
            }
        }

        var prefs = ov.querySelector('[data-k-ep-prefs]');
        if (prefs && !prefs.hasAttribute('data-k-bound')) {
            prefs.setAttribute('data-k-bound', '1');
            var storeKey = 'k_ep_prefs';
            var saved = {};
            try { saved = JSON.parse(localStorage.getItem(storeKey) || '{}') || {}; } catch (ex) { saved = {}; }
            var inputs = prefs.querySelectorAll('[data-k-ep-pref]');
            for (var pi = 0; pi < inputs.length; pi++) {
                (function (inp) {
                    var key = inp.getAttribute('data-k-ep-pref');
                    if (Object.prototype.hasOwnProperty.call(saved, key)) inp.checked = !!saved[key];
                    inp.addEventListener('change', function () {
                        saved[key] = !!inp.checked;
                        try { localStorage.setItem(storeKey, JSON.stringify(saved)); } catch (ex) {}
                        kanjuToast(window.__kanjuLabel('profile_save_ok', '已保存'));
                    });
                })(inputs[pi]);
            }
        }
    }



    /** 注销前清本地 mac_user_token，避免共享页缓存下残留 Bearer */
    function initLogoutClear(root) {
        var scope = root || document;
        var links = scope.querySelectorAll('a[href="/user/logout"]:not([data-k-logout-bound])');
        for (var i = 0; i < links.length; i++) {
            links[i].setAttribute('data-k-logout-bound', '1');
            links[i].addEventListener('click', function () {
                setMacUserToken('', 0);
                window.__kanjuBearer = '';
                if (window.kanjuOverlay && window.kanjuOverlay.close) {
                    window.kanjuOverlay.close({ skipHistory: true });
                }
            });
        }
    }

    function initLogin(root) {
        var scope = root || document;
        var triggers = scope.querySelectorAll('[data-k-login]:not([data-k-bound])');
        for (var ti = 0; ti < triggers.length; ti++) {
            (function (trigger) {
                trigger.setAttribute('data-k-bound', '1');
                trigger.addEventListener('click', function (e) {
                    e.preventDefault();
                    openLoginOverlay(trigger.getAttribute('data-k-auth-open') || 'login');
                });
            })(triggers[ti]);
        }

        var form = scope.querySelector('[data-k-login-form]');
        if (!form || form.hasAttribute('data-k-bound')) return;
        form.setAttribute('data-k-bound', '1');
        var mode = 'login';
        var tabs = form.querySelectorAll('.k-login__tabs > button');
        // 图形验证码：后台 `user.reg_verify` / `user.login_verify` 开启时接口必填
        // `captcha_id` + `captcha_code`（422 captcha_invalid）。开关由模板从 Twig 全局
        // `user_auth_flags` 写成 data-*，这里按当前 tab 决定显隐。
        var capRow = form.querySelector('[data-k-login-captcha]');
        var capImg = capRow && capRow.querySelector('[data-k-login-captcha-img]');
        var capId = capRow && capRow.querySelector('[data-k-login-captcha-id]');
        var capCode = capRow && capRow.querySelector('[data-k-login-captcha-code]');
        var capModes = {
            login: form.getAttribute('data-k-captcha-login') === '1',
            register: form.getAttribute('data-k-captcha-reg') === '1'
        };
        function captchaOn(m) {
            return !!(capRow && capModes[m]);
        }
        function refreshLoginCaptcha() {
            if (!capRow || !capImg) return;
            fetch('/api/captcha', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.json().catch(function () { return null; }); })
                .then(function (j) {
                    var d = j && j.status === 'ok' ? j.data : null;
                    if (!d || !d.image) { capImg.removeAttribute('src'); return; }
                    capImg.src = d.image;
                    if (capId) capId.value = d.captcha_id || '';
                    if (capCode) capCode.value = '';
                })
                .catch(function () { capImg.removeAttribute('src'); });
        }
        var captchaMode = '';
        function syncLoginCaptcha(m, loadNow) {
            if (!capRow) return;
            var on = captchaOn(m);
            capRow.hidden = !on;
            if (!on) {
                capRow.setAttribute('hidden', '');
                if (capCode) { capCode.value = ''; capCode.disabled = true; }
                return;
            }
            capRow.removeAttribute('hidden');
            if (capCode) capCode.disabled = false;
            if (loadNow === false) return;
            // 同一模式已经有图就不重复取：打开弹层的 hook 与紧随其后的 tab 点击会前后触发，
            // 而 /api/captcha 按 IP 限频（captcha.rate_max）。
            if (captchaMode === m && capImg && capImg.getAttribute('src')) return;
            captchaMode = m;
            // 验证码一次性、30 分钟过期：切到需要验证码的模式都换一张，避免复用失效答案。
            refreshLoginCaptcha();
        }
        // 弹层还会被 `kanjuOverlay.open('login')` 直接打开（收藏/点赞等「请先登录」流程不点 tab），
        // 那时上面的初始 sync 传的是 loadNow=false，图还空着；overlay.js 打开弹层时回调这里补图。
        window.kanjuLoginCaptchaSync = function () { syncLoginCaptcha(mode); };
        if (capImg) {
            capImg.addEventListener('click', refreshLoginCaptcha);
            capImg.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); refreshLoginCaptcha(); }
            });
        }
        function setRegOnly(on) {
            var nodes = form.querySelectorAll('[data-k-reg-only]');
            for (var i = 0; i < nodes.length; i++) {
                // 登录 tab 必须藏协议/确认密码；属性+属性同步，防 CSS display 盖掉
                nodes[i].hidden = !on;
                if (on) nodes[i].removeAttribute('hidden');
                else nodes[i].setAttribute('hidden', '');
                var fields = nodes[i].querySelectorAll('input');
                for (var j = 0; j < fields.length; j++) {
                    fields[j].disabled = !on;
                }
            }
            var passInp = form.querySelector('input[name=password]');
            if (passInp) passInp.setAttribute('autocomplete', on ? 'new-password' : 'current-password');
            // 注册只收账号名（后端 name 白名单不含 @ .），登录才支持邮箱；占位符必须跟着模式切换，
            // 否则用户会照「账号 / 邮箱」把邮箱填进注册框，被 422 挡下且只看到通用「参数校验失败」。
            var nameInp = form.querySelector('input[name=name]');
            if (nameInp) {
                var accountPh = window.__kanjuT(on ? 'register_account_ph' : 'login_account_ph');
                nameInp.setAttribute('placeholder', accountPh);
                nameInp.setAttribute('aria-label', accountPh);
            }
        }
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                mode = this.getAttribute('data-k-mode');
                tabs.forEach(function (t) {
                    var on = t === tab;
                    t.classList.toggle('is-active', on);
                    t.setAttribute('aria-selected', on ? 'true' : 'false');
                });
                var submitBtn = form.querySelector('.k-login__submit');
                var submitLabel = submitBtn && submitBtn.querySelector('[data-k-login-label]');
                var submitText = window.__kanjuT(mode === 'login' ? 'login_go' : 'register_go');
                if (submitLabel) submitLabel.textContent = submitText;
                else if (submitBtn) submitBtn.textContent = submitText;
                setRegOnly(mode === 'register');
                // 切 tab 时清掉上一个模式的报错，避免登录页挂着「账号不能使用邮箱」这类注册提示。
                var errBox = form.querySelector('[data-k-login-err]');
                if (errBox) {
                    errBox.hidden = true;
                    errBox.textContent = '';
                }
                // 验证码状态跟着 tab 走：注册看 reg_verify、登录看 login_verify。
                syncLoginCaptcha(mode);
            });
        });
        setRegOnly(false);
        syncLoginCaptcha('login', false);

        var eye = form.querySelector('[data-k-eye]');
        function syncEyeIcons(revealed) {
            if (!eye) return;
            var iconMasked = eye.querySelector('[data-k-eye-icon="masked"]');
            var iconRevealed = eye.querySelector('[data-k-eye-icon="revealed"]');
            // 图标表示「当前状态」，不是点击后的动作：密码遮住 → 闭眼（斜线）；明文 → 睁眼。互斥，避免叠放。
            if (iconMasked) {
                iconMasked.hidden = !!revealed;
                if (revealed) iconMasked.setAttribute('hidden', '');
                else iconMasked.removeAttribute('hidden');
            }
            if (iconRevealed) {
                iconRevealed.hidden = !revealed;
                if (!revealed) iconRevealed.setAttribute('hidden', '');
                else iconRevealed.removeAttribute('hidden');
            }
            eye.setAttribute('aria-label', revealed
                ? (eye.getAttribute('data-k-eye-hide') || window.__kanjuT('login_hide'))
                : (eye.getAttribute('data-k-eye-show') || window.__kanjuT('login_show')));
        }
        if (eye) {
            syncEyeIcons(false); // 初始：密码隐藏，显示闭眼（斜线）图标
            eye.addEventListener('click', function () {
                var inp = form.querySelector('input[name=password]');
                var inp2 = form.querySelector('input[name=password2]');
                if (!inp) return;
                var reveal = inp.type === 'password';
                inp.type = reveal ? 'text' : 'password';
                if (inp2) inp2.type = inp.type;
                syncEyeIcons(reveal);
            });
        }

        form.addEventListener('submit', function (e) {
            e.preventDefault();
            e.stopPropagation(); // 阻止 body hx-boost 再 POST action="#"
            var err = form.querySelector('[data-k-login-err]');
            var btn = form.querySelector('.k-login__submit');
            var nameEl = form.querySelector('input[name=name]');
            var passEl = form.querySelector('input[name=password]');
            var name = nameEl ? nameEl.value.trim() : '';
            var pass = passEl ? passEl.value : '';
            if (err) { err.hidden = true; err.textContent = ''; }
            function showLoginErr(msg) {
                if (err) { err.textContent = msg; err.hidden = false; }
                else kanjuToast(msg);
                // 失败必须保持弹层打开，方便改密重试
                if (window.kanjuOverlay && window.kanjuOverlay.isOpen && !window.kanjuOverlay.isOpen()) {
                    openLoginOverlay(mode);
                }
            }
            if (!name || !pass) {
                showLoginErr(window.__kanjuT('login_bad'));
                return;
            }
            if (mode === 'register') {
                // 与后端 Auth::register() 的 name 规则保持一致：3–30 位 ASCII 字母/数字/下划线/中文/短横线。
                // 登录支持邮箱，注册不支持；命中邮箱时给专门的提示，不要含糊成「参数校验失败」。
                if (!/^[A-Za-z0-9_\u4e00-\u9fa5-]{3,30}$/.test(name)) {
                    showLoginErr(window.__kanjuT(name.indexOf('@') >= 0 ? 'register_account_email_err' : 'register_account_err'));
                    return;
                }
                var pass2El = form.querySelector('input[name=password2]');
                var pass2 = pass2El ? pass2El.value : '';
                if (pass !== pass2) {
                    showLoginErr(window.__kanjuT('register_pass_mismatch'));
                    return;
                }
            }
            var captchaCode = '';
            if (captchaOn(mode)) {
                captchaCode = capCode ? String(capCode.value || '').trim() : '';
                if (!captchaCode) {
                    showLoginErr(window.__kanjuT('captcha_empty'));
                    if (capCode) capCode.focus();
                    return;
                }
            }
            if (btn) btn.disabled = true;
            var payload = { name: name, password: pass };
            if (mode === 'register') {
                var inviteEl = form.querySelector('input[name=invite_code]');
                var invite = inviteEl ? String(inviteEl.value || '').trim().toUpperCase() : '';
                var uidEl = form.querySelector('[data-k-login-invite-uid]');
                var uid = uidEl ? String(uidEl.value || '').trim() : '';
                // v10：invite_code 非空优先；为空时才用旧推广链的 uid。
                if (invite) payload.invite_code = invite;
                else if (/^[1-9]\d{0,9}$/.test(uid)) payload.uid = parseInt(uid, 10);
            }
            if (captchaOn(mode)) {
                payload.captcha_id = capId ? capId.value : '';
                payload.captcha_code = captchaCode;
            }
            fetch('/api/auth/' + mode, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                credentials: 'same-origin',
                body: JSON.stringify(payload)
            }).then(function (r) {
                return r.json().then(function (j) { return { ok: r.ok, j: j }; }).catch(function () {
                    return { ok: false, j: null };
                });
            }).then(function (res) {
                if (res.ok && res.j && res.j.status === 'ok') {
                    var data = res.j.data || {};
                    var token = data.token || '';
                    var expiresIn = data.expires_in || 7200;
                    if (token) {
                        window.__kanjuBearer = token;
                        setMacUserToken(token, expiresIn);
                    }
                    // 共享页缓存导致 SSR 仍是游客：用 /api/auth/me 软刷新壳层。
                    // 关闭弹层必须 skipHistory，否则 history.back → htmx 拉游客缓存冲掉登录态。
                    return fetchMeAndApplyAuth().then(function () {
                        if (btn) btn.disabled = false;
                        if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
                        kanjuToast(window.__kanjuT(mode === 'login' ? 'login_ok' : 'register_ok'));
                        // 闸门页登录成功：带 Cookie 回原会员页，勿停在「打开登录」。
                        if (document.querySelector('[data-k-auth-gate]')) {
                            window.location.replace(safeAuthReturnUrl());
                            return;
                        }
                        // 午夜剧场三态门已改为前端运行时判态：
                        // 登录成功后直接切门，不再 location.reload()（会命中同一份 CDN 缓存回到登录门死循环）。
                        if (document.querySelector('.k-gate--login') ||
                            /\/midnight-theater\/?$/.test(location.pathname || '')) {
                            var _midAgree = cookieGet('k_midnight_ok') === '1';
                            applyMidnightState(_midAgree ? 'app' : 'age', document);
                        }
                    }).catch(function () {
                        // me 失败：不整页刷新（会再次命中 CDN 缓存死循环），按无登录收敛到 login 门。
                        if (document.querySelector('.k-gate--login') ||
                            /\/midnight-theater\/?$/.test(location.pathname || '')) {
                            applyMidnightState('login', document);
                        }
                    });
                }
                if (btn) btn.disabled = false;
                // 验证码一次性（getDel）：任何失败都换一张，否则重试必然还是 captcha_invalid。
                if (captchaOn(mode)) refreshLoginCaptcha();
                showLoginErr((res.j && res.j.message) ? res.j.message : window.__kanjuT('login_bad'));
            }).catch(function () {
                if (btn) btn.disabled = false;
                if (captchaOn(mode)) refreshLoginCaptcha();
                showLoginErr(window.__kanjuT('login_bad'));
            });
        });
    }

    /** 首页 feed 横滑卡：与 feed_section.twig / chans rail 同形（.k-card） */
    function feedRailFmtHeat(n) {
        n = parseInt(n, 10) || 0;
        if (n >= 10000) return (Math.round(n / 1000) / 10) + '万';
        return String(n);
    }

    function feedRailHeatHtml(hits) {
        if (hits === undefined || hits === null || hits === '') return '';
        var heatLabel = window.__kanjuT ? window.__kanjuT('trend_heat') : '热度';
        var flame = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M8.5 14.5A2.5 2.5 0 0 0 11 12c0-1.38-.5-2-1-3-1.072-2.143-.224-4.054 2-6 .5 2.5 2 4.9 4 6.5 2 1.6 3 3.5 3 5.5a7 7 0 1 1-14 0c0-1.153.433-2.294 1-3a2.5 2.5 0 0 0 2.5 2.5z"/></svg>';
        return '<span class="k-card__heat" title="' + escHtml(heatLabel) + '">'
            + '<span class="k-card__heat-ico" aria-hidden="true">' + flame + '</span>'
            + '<span class="k-card__heat-n">' + escHtml(feedRailFmtHeat(hits)) + '</span></span>';
    }

    function feedRailCardHtml(it, i) {
        var ph = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/';
        var pic = it.pic || it.pic_thumb || '';
        if (!pic) pic = ph + 'poster-' + (((i || 0) % 8) + 1) + '.svg';
        var name = it.name || it.title || '';
        var id = it.id || 0;
        var y = it.year || 0;
        var area = it.area || '';
        var sub = '';
        if (y && y !== 0 && area) sub = y + ' · ' + area;
        else if (y && y !== 0) sub = String(y);
        else if (area) sub = area;
        else sub = [it.year, it.classes || it.class].filter(function (v) { return v && v !== '' && v !== 0; }).join(' · ');
        var href = it.href || (id ? kanjuContentPath('/play/' + id + '/1/1') : '#');
        var vipExclusive = parseInt(it.type_is_vip_exclusive || 0, 10) > 0;
        var coinPrice = parseInt(it.vod_points_play || it.vod_points || 0, 10) || 0;
        var locks = '';
        if (vipExclusive || coinPrice > 0) {
            locks = '<span class="k-card__locks">';
            if (vipExclusive) {
                locks += '<span class="k-card__lock k-card__lock--vip" title="' + escHtml(window.__kanjuLabel('card_vip_only', 'Members only')) + '">'
                    + kanjuIconSvg('crown', 11)
                    + '<span>' + escHtml(window.__kanjuLabel('member_badge', 'VIP')) + '</span></span>';
            }
            if (coinPrice > 0) {
                var coinTitle = window.__kanjuLabel('card_points_price', 'Requires {n} points').replace('{n}', String(coinPrice));
                locks += '<span class="k-card__lock k-card__lock--coins" title="' + escHtml(coinTitle) + '">'
                    + kanjuIconSvg('coins', 11)
                    + '<span>' + coinPrice + '</span></span>';
            }
            locks += '</span>';
        }
        return '<a class="k-card" role="listitem" href="' + escHtml(href) + '" title="' + escHtml(name) + '" data-k-vid="' + escHtml(id) + '">'
            + '<img class="k-card__img" src="' + escHtml(pic) + '" alt="' + escHtml(name) + '" loading="lazy" decoding="async">'
            + (it.remarks ? '<span class="k-card__badge">' + escHtml(it.remarks) + '</span>' : '')
            + locks
            + feedRailHeatHtml(it.hits)
            + '<span class="k-card__copy"><strong>' + escHtml(name) + '</strong>'
            + (sub ? '<em>' + escHtml(sub) + '</em>' : '') + '</span></a>';
    }

    function feedRailHasMore(sec) {
        return !!(sec && sec.getAttribute('data-k-rail-more') === '1');
    }

    /**
     * 首页折叠分区：先骨架，进入视口（含预取边距）再按 data-k-rail-* 拉 /api/vods。
     * 整页与 htmx 片段均可带 data-k-home-lazy；主轨「大家都在看」仍 SSR。
     */
    function initHomeLazySections(root) {
        var scope = root || document;
        var secs = scope.querySelectorAll('[data-k-home-lazy]:not([data-k-home-lazy-bound])');
        if (!secs.length) return;

        function fillSec(sec) {
            if (sec.getAttribute('data-k-home-lazy-loading') === '1') return;
            sec.setAttribute('data-k-home-lazy-loading', '1');
            var row = sec.querySelector('.k-cards');
            if (!row) return;
            var per = parseInt(sec.getAttribute('data-k-rail-per') || '12', 10) || 12;
            var order = sec.getAttribute('data-k-rail-order') || 'time';
            var tid = sec.getAttribute('data-k-rail-tid') || '';
            /* 没绑定分类的分区与 SSR 一致：显示空态，不要回落成全站列表 */
            if (!tid) {
                row.innerHTML = '<p class="k-cards__empty k-rail-empty" role="status">' + escHtml(window.__kanjuT('sec_feed_empty') || '暂无内容') + '</p>';
                row.removeAttribute('aria-busy');
                sec.setAttribute('data-k-rail-more', '0');
                sec.removeAttribute('data-k-home-lazy');
                sec.removeAttribute('data-k-home-lazy-loading');

                return;
            }
            var qs = 'page=1&per_page=' + per + '&order=' + encodeURIComponent(order);
            qs += '&tid=' + encodeURIComponent(tid);
            var pageLang = kanjuUrlLang();
            if (pageLang) qs += '&lang=' + encodeURIComponent(pageLang);
            fetch('/api/vods?' + qs, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);

                    return r.json();
                })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    var items = d.items || [];
                    var html = '';
                    for (var k = 0; k < items.length; k++) html += feedRailCardHtml(items[k], k);
                    row.innerHTML = html || '<p class="k-cards__empty k-rail-empty" role="status">' + escHtml(window.__kanjuT('sec_feed_empty') || '暂无内容') + '</p>';
                    row.removeAttribute('aria-busy');
                    sec.setAttribute('data-k-rail-page', '1');
                    var more = items.length >= per;
                    if (d.pagination && typeof d.pagination.total_pages === 'number') {
                        more = (d.pagination.page || 1) < d.pagination.total_pages;
                    }
                    sec.setAttribute('data-k-rail-more', more ? '1' : '0');
                    sec.removeAttribute('data-k-home-lazy');
                    sec.removeAttribute('data-k-home-lazy-loading');
                    try { row.dispatchEvent(new Event('scroll')); } catch (e) {}
                })
                .catch(function () {
                    row.innerHTML = '<p class="k-cards__empty k-rail-empty" role="status">' + escHtml(window.__kanjuT('sec_feed_empty') || '暂无内容') + '</p>';
                    row.removeAttribute('aria-busy');
                    sec.setAttribute('data-k-rail-more', '0');
                    sec.removeAttribute('data-k-home-lazy');
                    sec.removeAttribute('data-k-home-lazy-loading');
                    try { row.dispatchEvent(new Event('scroll')); } catch (e) {}
                });
        }

        var io = null;
        if (typeof IntersectionObserver === 'function') {
            io = new IntersectionObserver(function (entries) {
                for (var e = 0; e < entries.length; e++) {
                    if (!entries[e].isIntersecting) continue;
                    var sec = entries[e].target;
                    io.unobserve(sec);
                    fillSec(sec);
                }
            }, { root: null, rootMargin: '200px 0px', threshold: 0.01 });
        }

        for (var i = 0; i < secs.length; i++) {
            (function (sec) {
                sec.setAttribute('data-k-home-lazy-bound', '1');
                if (!sec.querySelector('.k-cards')) return;
                if (io) io.observe(sec);
                else fillSec(sec);
            })(secs[i]);
        }
    }

    /** 首页分区横滑：近端再拉一页（默认 12）追加到 .k-cards */
    function loadRailNextPage(sec, row) {
        if (!sec || !row || !sec.hasAttribute('data-k-rail')) {
            return Promise.resolve(false);
        }
        if (!feedRailHasMore(sec) || sec._kRailBusy) {
            return Promise.resolve(false);
        }
        var page = parseInt(sec.getAttribute('data-k-rail-page') || '1', 10) || 1;
        var per = parseInt(sec.getAttribute('data-k-rail-per') || '12', 10) || 12;
        var order = sec.getAttribute('data-k-rail-order') || 'time';
        var tid = sec.getAttribute('data-k-rail-tid') || '';
        var nextPage = page + 1;
        var qs = 'page=' + nextPage + '&per_page=' + per + '&order=' + encodeURIComponent(order);
        if (tid) qs += '&tid=' + encodeURIComponent(tid);
        var railLang = kanjuUrlLang();
        if (railLang) qs += '&lang=' + encodeURIComponent(railLang);
        sec._kRailBusy = true;
        return fetch('/api/vods?' + qs, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
            .then(function (j) {
                var d = (j && j.data) || {};
                var items = d.items || [];
                var seen = {};
                var existing = row.querySelectorAll('.k-card[data-k-vid], .k-card[href]');
                for (var ei = 0; ei < existing.length; ei++) {
                    var vid = existing[ei].getAttribute('data-k-vid');
                    if (!vid) {
                        var m = (existing[ei].getAttribute('href') || '').match(/\/play\/(\d+)/);
                        vid = m ? m[1] : '';
                    }
                    if (vid) seen[String(vid)] = true;
                }
                var empty = row.querySelector('.k-cards__empty');
                if (empty && items.length) empty.remove();
                var appended = 0;
                var frag = document.createDocumentFragment();
                var wrap = document.createElement('div');
                for (var i = 0; i < items.length; i++) {
                    var it = items[i];
                    var id = String(it.id || '');
                    if (id && seen[id]) continue;
                    if (id) seen[id] = true;
                    wrap.innerHTML = feedRailCardHtml(it, page * per + i);
                    if (wrap.firstChild) {
                        frag.appendChild(wrap.firstChild);
                        appended++;
                    }
                }
                if (appended) row.appendChild(frag);
                sec.setAttribute('data-k-rail-page', String((d.pagination && d.pagination.page) || nextPage));
                var more = false;
                if (d.pagination && typeof d.pagination.total_pages === 'number') {
                    more = ((d.pagination.page || nextPage) < d.pagination.total_pages);
                } else {
                    more = items.length >= per;
                }
                sec.setAttribute('data-k-rail-more', more ? '1' : '0');
                sec._kRailBusy = false;
                try { row.dispatchEvent(new Event('scroll')); } catch (e) {}
                return appended > 0;
            })
            .catch(function () {
                sec._kRailBusy = false;
                sec.setAttribute('data-k-rail-more', '0');
                return false;
            });
    }

    /** 分区左右箭头（任务 1.4）：data-k-scroll 此前模板在、JS 0 接线。
        根因修复（smooth 不稳 / delta=0）：
        - 旧逻辑 step = max(240, clientWidth*0.85)，在 1920 宽下常 > maxScroll（如 1088>988）；
          叠加 scroll-snap: mandatory 时，Chrome 对「越界」scrollBy({behavior:smooth}) 会直接空操作。
        - 改为按卡片间距对齐的页宽，clamp 到剩余可滚距离，用 scrollTo(target) 而非越界 scrollBy。
        - 滚动中连点：记下 pending target，避免 smooth 未完成时二次 scrollBy 被取消。
        prev/next 到端点给箭头禁用态。
        首页 data-k-rail：下一页近端再请求 /api/vods 续 12 条，避免「只有首屏 12 条」。 */
    function initSectionArrows(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-scroll]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var dir = this.getAttribute('data-k-scroll') === 'prev' ? -1 : 1;
                var sec = this.closest('.k-sec');
                var row = sec && (
                    sec.querySelector('.k-cards')
                    || sec.querySelector('.k-chan__items')
                    || sec.querySelector('.k-resume')
                );
                if (!row) return;
                if (dir > 0 && sec && sec.hasAttribute('data-k-rail') && feedRailHasMore(sec)) {
                    // 仅动画进行中用 pending target；结束后 _kAnim.to 会过期，误判「未到末尾」导致无法续页
                    var curLeft = (row._kAnim && row._kAnim.running && typeof row._kAnim.to === 'number')
                        ? row._kAnim.to
                        : row.scrollLeft;
                    var max = Math.max(0, row.scrollWidth - row.clientWidth);
                    var remain = max - curLeft;
                    var stepHint = railPageStep(row);
                    // 剩余不足「再翻一页」时先拉下一批 12 条，避免卡在首屏/当前已加载末尾
                    var nearEnd = max <= 2 || remain <= stepHint + 80;
                    if (nearEnd) {
                        var btn = this;
                        if (row._kAnimTimer) {
                            clearTimeout(row._kAnimTimer);
                            row._kAnimTimer = 0;
                            row._kAnim = { to: row.scrollLeft, running: false };
                        }
                        btn.disabled = true;
                        loadRailNextPage(sec, row).then(function () {
                            scrollRowByPage(row, 1);
                            requestAnimationFrame(function () {
                                var max2 = row.scrollWidth - row.clientWidth;
                                btn.disabled = (max2 <= 2 || row.scrollLeft >= max2 - 2) && !feedRailHasMore(sec);
                            });
                        }, function () {
                            var max2 = row.scrollWidth - row.clientWidth;
                            btn.disabled = (max2 <= 2 || row.scrollLeft >= max2 - 2) && !feedRailHasMore(sec);
                        });
                        return;
                    }
                }
                scrollRowByPage(row, dir);
            });
        }
        // 端点禁用态：滚动时更新同一分区的两个箭头
        // 注意：必须 IIFE 固定 row/prev/next，否则 var 循环闭包让所有 listener 绑到最后一区，
        // 左箭头 scrollLeft 变了也不解禁（表现为「左滑箭头点不了」）。
        var rows = scope.querySelectorAll('.k-cards, .k-chan__items, .k-resume');
        for (var r = 0; r < rows.length; r++) {
            var row0 = rows[r];
            if (row0.hasAttribute('data-k-arrow-bound')) continue;
            row0.setAttribute('data-k-arrow-bound', '1');
            var sec0 = row0.closest('.k-sec');
            if (!sec0) continue;
            var prev0 = sec0.querySelector('[data-k-scroll="prev"]');
            var next0 = sec0.querySelector('[data-k-scroll="next"]');
            if (!prev0 && !next0) continue;
            (function (row, prev, next, sec) {
                var update = function () {
                    var max = row.scrollWidth - row.clientWidth;
                    if (prev) prev.disabled = max <= 2 || row.scrollLeft <= 2;
                    // 还有下一页可拉时，右箭头不因滚到当前末尾而永久禁用
                    if (next) {
                        var atEnd = max <= 2 || row.scrollLeft >= max - 2;
                        next.disabled = atEnd && !feedRailHasMore(sec);
                    }
                };
                row.addEventListener('scroll', update, { passive: true });
                if (typeof row.onscrollend !== 'undefined' || 'onscrollend' in window) {
                    row.addEventListener('scrollend', update, { passive: true });
                }
                // 程序化 scrollLeft 偶发不触发 scroll：点击后再刷一次端点态
                if (prev) prev.addEventListener('click', function () { requestAnimationFrame(update); });
                if (next) next.addEventListener('click', function () { requestAnimationFrame(update); });
                // 布局稳定后再算一次（图片/字体可能撑宽）
                if (typeof ResizeObserver !== 'undefined') {
                    try {
                        var ro = new ResizeObserver(function () { update(); });
                        ro.observe(row);
                    } catch (e) {}
                }
                update();
            })(row0, prev0, next0, sec0);
        }
    }

    /** 横滑一行的「一页」步长（与 scrollRowByPage 同口径） */
    function railPageStep(row) {
        var card = row.querySelector('.k-card, .k-mini, .k-resume__card, [role="listitem"]');
        var gap = 0;
        try {
            var cs = getComputedStyle(row);
            gap = parseFloat(cs.columnGap || cs.gap) || 0;
        } catch (e) {}
        var pitch = 200;
        if (card) {
            var w = card.getBoundingClientRect().width;
            if (w > 0) pitch = w + gap;
        }
        var perPage = Math.max(1, Math.floor((row.clientWidth + gap) / pitch));
        var step = Math.round(pitch * perPage);
        if (!(step > 8)) step = Math.max(160, Math.floor(row.clientWidth * 0.8));
        return step;
    }

    /** 按「一页可见卡片」滚动。
        不用 element.scrollTo/scrollBy + CSS snap：Chrome 在 snap/smooth 组合下常把越界/连点滚动取消（delta=0）。
        用 setTimeout 插值（不用 rAF：后台/自动化页 rAF 会被掐到 0，导致「running 但 scrollLeft 不动」）。
        首帧同步写入，保证一次 click 后 mid 读数也有正增量。 */
    function scrollRowByPage(row, dir) {
        var max = Math.max(0, row.scrollWidth - row.clientWidth);
        if (max <= 2) return;

        var step = railPageStep(row);
        step = Math.min(step, max);
        if (step < 1) return;

        var cur = (row._kAnim && row._kAnim.running && typeof row._kAnim.to === 'number')
            ? row._kAnim.to
            : row.scrollLeft;
        var target;
        var edge = Math.max(40, step * 0.25);
        if (dir > 0) {
            target = Math.min(max, cur + step);
            if (max - target < edge) target = max;
        } else {
            target = Math.max(0, cur - step);
            if (target < edge) target = 0;
        }

        // 关掉 snap / CSS smooth，避免浏览器改写我们的 scrollLeft
        if (!row._kSnapSaved) {
            row._kSnapSaved = true;
            row._kSnapInline = row.style.scrollSnapType;
            row._kBehInline = row.style.scrollBehavior;
            row.style.scrollSnapType = 'none';
            row.style.scrollBehavior = 'auto';
        }

        // 取消上一趟定时器
        if (row._kAnimTimer) {
            clearTimeout(row._kAnimTimer);
            row._kAnimTimer = 0;
        }

        var startLeft = row.scrollLeft;
        var dist = target - startLeft;
        if (Math.abs(dist) < 1) {
            row._kAnim = { to: target, running: false };
            restoreRowSnap(row);
            return;
        }

        var duration = Math.min(480, Math.max(200, Math.abs(dist) * 0.32));
        var t0 = performance.now();
        var animToken = (row._kAnimToken || 0) + 1;
        row._kAnimToken = animToken;
        row._kAnim = { to: target, running: true };

        function easeOutCubic(p) { return 1 - Math.pow(1 - p, 3); }

        function paint(now) {
            if (row._kAnimToken !== animToken) return false;
            var p = Math.min(1, (now - t0) / duration);
            row.scrollLeft = startLeft + dist * easeOutCubic(p);
            if (p >= 1) {
                row.scrollLeft = target;
                row._kAnim = { to: target, running: false };
                row._kAnimTimer = 0;
                restoreRowSnap(row);
                try { row.dispatchEvent(new Event('scroll')); } catch (e) {}
                return false;
            }
            return true;
        }

        // 首帧同步：click 后立刻有可见位移（测 mid 也不再是 0）
        paint(t0 + 16);

        function tick() {
            if (!paint(performance.now())) return;
            row._kAnimTimer = setTimeout(tick, 16);
        }
        row._kAnimTimer = setTimeout(tick, 16);
    }

    function restoreRowSnap(row) {
        if (!row._kSnapSaved) return;
        row._kSnapSaved = false;
        if (row._kSnapInline) row.style.scrollSnapType = row._kSnapInline;
        else row.style.removeProperty('scroll-snap-type');
        if (row._kBehInline) row.style.scrollBehavior = row._kBehInline;
        else row.style.removeProperty('scroll-behavior');
        row._kSnapInline = row._kBehInline = null;
    }

    /** 侧栏折叠（任务 1.3）：data-k-rail-collapse 此前无 JS、折叠态 CSS 也不存在。
        切 #k-shell[data-rail-collapsed] + localStorage 持久化；首帧恢复在 base.twig 内联脚本。 */
    /** 侧栏历史/收藏 Tab（对照源站药丸切换） */
    function initRailTabs(root) {
        var scope = root || document;
        var lib = scope.querySelector('[data-k-rail-library]:not([data-k-tabs-bound])');
        if (!lib) return;
        lib.setAttribute('data-k-tabs-bound', '1');
        var tabs = lib.querySelectorAll('[data-k-rail-tab]');
        var panels = lib.querySelectorAll('[data-k-rail-panel]');
        function activate(name) {
            for (var i = 0; i < tabs.length; i++) {
                var on = tabs[i].getAttribute('data-k-rail-tab') === name;
                tabs[i].classList.toggle('is-active', on);
                tabs[i].setAttribute('aria-selected', on ? 'true' : 'false');
                tabs[i].tabIndex = on ? 0 : -1;
            }
            for (var p = 0; p < panels.length; p++) {
                var show = panels[p].getAttribute('data-k-rail-panel') === name;
                panels[p].classList.toggle('is-active', show);
                if (show) panels[p].removeAttribute('hidden');
                else panels[p].setAttribute('hidden', '');
            }
        }
        for (var t = 0; t < tabs.length; t++) {
            tabs[t].addEventListener('click', function () {
                activate(this.getAttribute('data-k-rail-tab'));
            });
        }
    }

    function initRailCollapse(root) {
        var scope = root || document;
        // 收起态图标列与宽栏账号卡各有一个收起/展开钮 —— 全量绑定，
        // 只绑第一个的话图标列的「展开」就是死钮（E2E 实测踩过）
        var btns = scope.querySelectorAll('[data-k-rail-collapse]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                /* 移动端是抽屉（body[data-sidebar-open]），折叠 CSS 仅 ≥1024px；
                   若仍切 data-rail-collapsed，收起钮只会写 localStorage、抽屉不关。 */
                var mobile = window.matchMedia('(max-width: 1023.98px)').matches;
                if (mobile) {
                    if (document.body.getAttribute('data-sidebar-open') === '1') setDrawer(false);
                    return;
                }
                var shell = document.getElementById('k-shell');
                var on = shell.hasAttribute('data-rail-collapsed');
                if (on) shell.removeAttribute('data-rail-collapsed');
                else shell.setAttribute('data-rail-collapsed', '1');
                try { localStorage.setItem('k_rail_collapsed', on ? '0' : '1'); } catch (e) {}
                // 侧栏宽变后 PC 底飘要对齐新的 #app-main 左右
                window.requestAnimationFrame(function () { syncBottomAdsChrome(); });
            });
        }
    }

    /** 黑白主题切换（任务 1.2）：data-k-theme-toggle 此前 4 处模板 0 接线（死钮）。
        切 html.light 类 + localStorage 持久化；首帧恢复由 base.twig head 内联脚本负责。 */
    function applySiteTheme(mode) {
        var el = document.documentElement;
        var light = mode === 'light';
        if (light) el.classList.add('light');
        else el.classList.remove('light');
        try { localStorage.setItem('k_theme', light ? 'light' : 'dark'); } catch (e) {}
        syncSettingsThemeUi();
    }

    function syncSettingsThemeUi() {
        var light = document.documentElement.classList.contains('light');
        document.querySelectorAll('[data-k-set-theme]').forEach(function (btn) {
            var on = btn.getAttribute('data-k-set-theme') === (light ? 'light' : 'dark');
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    /** ：设置面板语言 chip 与当前 URL / html[lang] 对齐 */
    function syncSettingsLangUi() {
        var cur = document.documentElement.getAttribute('lang')
            || (window.__kanjuI18nRouting && window.__kanjuI18nRouting.default)
            || 'zh-Hans';
        var pathLang = kanjuPathLangFromLocation();
        if (pathLang) cur = pathLang;
        document.querySelectorAll('[data-k-lang-code]').forEach(function (btn) {
            var on = btn.getAttribute('data-k-lang-code') === cur;
            btn.classList.toggle('is-active', on);
            btn.setAttribute('aria-pressed', on ? 'true' : 'false');
        });
    }

    function switchKanjuLang(code) {
        if (!code) return;
        var cfg = window.__kanjuI18nRouting || {};
        var enabled = cfg.enabled || [];
        var ok = false;
        for (var i = 0; i < enabled.length; i++) {
            if (String(enabled[i]) === String(code)) { ok = true; break; }
        }
        if (!ok && enabled.length) return;
        var back = (location.pathname || '/') + (location.search || '');
        window.location.href = '/lang/switch?to=' + encodeURIComponent(code)
            + '&back=' + encodeURIComponent(back);
    }

    window.kanjuEditProfileTab = function (tabKey) {
        var ov = document.querySelector('[data-k-ov="edit-profile"]');
        if (!ov) return;
        var tab = ov.querySelector('[data-k-ep-tab="' + tabKey + '"]');
        if (tab) tab.click();
    };

    function initSettingsPanel(root) {
        var scope = root || document;
        var box = scope.querySelector('[data-k-settings]:not([data-k-set-bound])');
        if (!box) return;
        box.setAttribute('data-k-set-bound', '1');
        syncSettingsThemeUi();
        syncSettingsLangUi();
        box.querySelectorAll('[data-k-set-theme]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                applySiteTheme(btn.getAttribute('data-k-set-theme'));
            });
        });
        box.querySelectorAll('[data-k-lang-code]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                switchKanjuLang(btn.getAttribute('data-k-lang-code'));
            });
        });
        box.querySelectorAll('[data-k-set-go]').forEach(function (row) {
            row.addEventListener('click', function () {
                if (row.getAttribute('data-k-set-requires-auth') === '1') {
                    var authed = document.documentElement.getAttribute('data-k-auth') === 'user' || !!window.__kanjuBearer;
                    if (!authed) {
                        if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
                        openLoginOverlay('login');
                        return;
                    }
                }
                var target = row.getAttribute('data-k-set-go');
                var tab = row.getAttribute('data-k-set-tab') || 'basic';
                if (window.kanjuOverlay) {
                    window.kanjuOverlay.close({ skipHistory: true });
                    if (target) window.kanjuOverlay.open(target);
                }
                if (target === 'edit-profile' && window.kanjuEditProfileTab) {
                    window.setTimeout(function () { window.kanjuEditProfileTab(tab); }, 0);
                }
            });
        });
        scope.querySelectorAll('[data-k-open="settings"]:not([data-k-set-open-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-set-open-bound', '1');
            btn.addEventListener('click', function () {
                window.setTimeout(function () {
                    syncSettingsThemeUi();
                    syncSettingsLangUi();
                }, 0);
            });
        });
    }

    function initThemeToggle(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-theme-toggle]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var el = document.documentElement;
                var light = el.classList.toggle('light');
                try { localStorage.setItem('k_theme', light ? 'light' : 'dark'); } catch (e) {}
                syncSettingsThemeUi();
            });
        }
    }

    /** 通用开关视觉：aria-pressed + is-active + 实心图标。 */
    function applyToggleVisual(el, on) {
        el.setAttribute('aria-pressed', on ? 'true' : 'false');
        el.classList.toggle('is-active', !!on);
        var svgs = el.querySelectorAll('svg');
        for (var s = 0; s < svgs.length; s++) {
            if (on) {
                svgs[s].setAttribute('fill', 'currentColor');
                svgs[s].setAttribute('data-k-filled', '1');
            } else if (svgs[s].getAttribute('data-k-filled') === '1') {
                svgs[s].setAttribute('fill', 'none');
                svgs[s].removeAttribute('data-k-filled');
            }
        }
    }

    function toggleToastKey(kind, on) {
        if (kind === 'like') return on ? 'toast_liked' : 'toast_unliked';
        if (kind === 'fav') return on ? 'toast_faved' : 'toast_unfaved';
        if (kind === 'playlist-save') return on ? 'toast_pl_saved' : 'toast_pl_unsaved';
        if (kind === 'playlist') return on ? 'toast_pl_on' : 'toast_pl_off';
        return on ? 'toast_pl_on' : 'toast_pl_off';
    }

    /** 从按钮 / 播放器 aaaa / URL 解析当前影片 rid。 */
    function resolveVodRid(el) {
        if (el) {
            var a = parseInt(el.getAttribute('data-k-vod-id') || '', 10);
            if (a > 0) return a;
            var card = el.closest('[data-k-vod-id]');
            if (card) {
                a = parseInt(card.getAttribute('data-k-vod-id') || '', 10);
                if (a > 0) return a;
            }
        }
        var host = document.querySelector('[data-k-artplayer], [data-k-player-aaaa]');
        if (host) {
            try {
                var meta = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}');
                if (meta && meta.id) return parseInt(meta.id, 10) || 0;
            } catch (e) {}
        }
        var m = (location.pathname || '').match(/\/(?:play|vod)\/(\d+)/);
        return m ? (parseInt(m[1], 10) || 0) : 0;
    }

    function ensureBearer() {
        var t = window.__kanjuBearer;
        if (!t) {
            try {
                var tok = (typeof getMacUserToken === 'function') ? getMacUserToken() : '';
                if (tok) { window.__kanjuBearer = tok; t = tok; }
            } catch (e) {}
        }
        return t || '';
    }

    /** POST type=2 收藏；返回 Promise<record|null> */
    function favApiAdd(rid) {
        var bearer = ensureBearer();
        if (!bearer) return Promise.reject(new Error('auth'));
        return fetch('/api/user/records', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'Authorization': 'Bearer ' + bearer
            },
            credentials: 'same-origin',
            body: JSON.stringify({ mid: 1, type: 2, rid: rid })
        }).then(function (r) {
            return r.json().then(function (j) { return { ok: r.ok, code: r.status, j: j }; });
        }).then(function (res) {
            if (res.ok && res.j && res.j.status === 'ok') return res.j.data || {};
            if (res.code === 401) throw new Error('auth');
            throw new Error((res.j && res.j.message) || 'fail');
        });
    }

    /** 取消收藏：先按 rid 查 id，再 DELETE */
    function favApiRemove(rid) {
        var bearer = ensureBearer();
        if (!bearer) return Promise.reject(new Error('auth'));
        return fetch('/api/user/records?type=2&rid=' + encodeURIComponent(rid) + '&per_page=5', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var items = (j && j.data && j.data.items) ? j.data.items : [];
            var id = items.length ? items[0].id : 0;
            if (!id) return null;
            return fetch('/api/user/records/' + id, {
                method: 'DELETE',
                headers: { 'Authorization': 'Bearer ' + bearer },
                credentials: 'same-origin'
            }).then(function (r) {
                if (r.status === 204 || r.ok) return true;
                if (r.status === 401) throw new Error('auth');
                throw new Error('fail');
            });
        });
    }

    /** 查当前 rid 是否已收藏（用于播放页初态 / 片单弹层同步） */
    function favApiIsSaved(rid) {
        var bearer = ensureBearer();
        if (!bearer || !rid) return Promise.resolve(false);
        return fetch('/api/user/records?type=2&rid=' + encodeURIComponent(rid) + '&per_page=1', {
            headers: { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var items = (j && j.data && j.data.items) ? j.data.items : [];
            return items.length > 0;
        }).catch(function () { return false; });
    }

    window.kanjuFavApi = { add: favApiAdd, remove: favApiRemove, isSaved: favApiIsSaved, resolveRid: resolveVodRid };

    function initToggles(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-toggle]:not([data-k-bound-toggle])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound-toggle', '1');
                if (!btn.hasAttribute('aria-pressed')) btn.setAttribute('aria-pressed', 'false');
                applyToggleVisual(btn, btn.getAttribute('aria-pressed') === 'true');
                btn.addEventListener('click', function () {
                    var kind = btn.getAttribute('data-k-toggle') || '';
                    var on = btn.getAttribute('aria-pressed') === 'true';
                    var next = !on;

                    // 片单弹层触发器：记下触发器；真加条目由 picker API 完成
                    if (kind === 'playlist' && btn.hasAttribute('data-k-open')) {
                        applyToggleVisual(btn, next);
                        window.__kanjuLastPlToggle = btn;
                        return;
                    }
                    if (btn.hasAttribute('data-k-open')) {
                        applyToggleVisual(btn, next);
                        return;
                    }

                    // 片单详情：收藏他人公开片单
                    if (kind === 'playlist-save') {
                        var detRoot = btn.closest('.k-pldet');
                        var plId = detRoot ? parseInt(detRoot.getAttribute('data-k-pl-id') || '', 10) : 0;
                        if (!plId) {
                            kanjuToast(window.__kanjuT('act_failed'));
                            return;
                        }
                        if (!ensureBearer()) {
                            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            return;
                        }
                        if (!window.kanjuPlaylistApi || !window.kanjuPlaylistApi.savePublic) {
                            kanjuToast(window.__kanjuT('act_failed'));
                            return;
                        }
                        if (btn.getAttribute('data-k-busy') === '1') return;
                        btn.setAttribute('data-k-busy', '1');
                        applyToggleVisual(btn, next);
                        var plOp = next
                            ? window.kanjuPlaylistApi.savePublic(plId)
                            : window.kanjuPlaylistApi.unsavePublic(plId);
                        plOp.then(function () {
                            var toastKey = toggleToastKey('playlist-save', next);
                            var msg = window.__kanjuT(toastKey);
                            if (!msg || msg === toastKey) {
                                msg = next
                                    ? (window.__kanjuLabel && window.__kanjuLabel('toast_pl_saved', '已收藏片单'))
                                    : (window.__kanjuLabel && window.__kanjuLabel('toast_pl_unsaved', '已取消收藏'));
                            }
                            kanjuToast(msg);
                            if (window.kanjuPlaylistApi.refreshMineSaved) {
                                return window.kanjuPlaylistApi.refreshMineSaved('movies');
                            }
                        }).catch(function (err) {
                            applyToggleVisual(btn, on);
                            if (err && (err.status === 401 || (err.body && err.body.error === 'unauthenticated'))) {
                                if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                                else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            } else {
                                kanjuToast(window.__kanjuT('act_failed'));
                            }
                        }).then(function () {
                            btn.removeAttribute('data-k-busy');
                        });
                        return;
                    }

                    // 收藏：走 POST/DELETE /api/user/records type=2
                    if (kind === 'fav') {
                        var rid = resolveVodRid(btn);
                        if (!rid) {
                            kanjuToast(window.__kanjuT('act_failed'));
                            return;
                        }
                        if (!ensureBearer()) {
                            if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                            else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            return;
                        }
                        if (btn.getAttribute('data-k-fav-busy') === '1') return;
                        btn.setAttribute('data-k-fav-busy', '1');
                        applyToggleVisual(btn, next); // 乐观更新
                        var op = next ? favApiAdd(rid) : favApiRemove(rid);
                        op.then(function () {
                            kanjuToast(window.__kanjuT(toggleToastKey('fav', next)));
                            refreshRailData();
                            // 片单页「我的收藏」计数
                            var meta = document.querySelector('[data-k-pl-fav-count]');
                            if (meta) {
                                var n = parseInt(meta.textContent, 10) || 0;
                                meta.textContent = String(Math.max(0, n + (next ? 1 : -1)));
                            }
                        }).catch(function (err) {
                            applyToggleVisual(btn, on); // 回滚
                            if (err && err.message === 'auth') {
                                if (typeof openLoginOverlay === 'function') openLoginOverlay('login');
                                else if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                            } else {
                                kanjuToast(window.__kanjuT('act_failed'));
                            }
                        }).then(function () {
                            btn.removeAttribute('data-k-fav-busy');
                        });
                        return;
                    }

                    // 喜欢等：仍本地视觉
                    applyToggleVisual(btn, next);
                    kanjuToast(window.__kanjuT(toggleToastKey(kind, next)));
                });
            })(btns[i]);
        }

        // 播放/详情页：按 API 同步收藏钮初态
        syncFavButtonsState(scope);
    }

    function syncFavButtonsState(root) {
        var scope = root || document;
        var favBtns = scope.querySelectorAll('[data-k-toggle="fav"]');
        if (!favBtns.length || !ensureBearer()) return;
        // 按 rid 去重查询
        var byRid = {};
        for (var i = 0; i < favBtns.length; i++) {
            if (favBtns[i].closest('.k-pldet__acts')) continue;
            var rid = resolveVodRid(favBtns[i]);
            if (!rid) continue;
            if (!byRid[rid]) byRid[rid] = [];
            byRid[rid].push(favBtns[i]);
        }
        var ids = Object.keys(byRid);
        if (!ids.length) return;
        var bearer = ensureBearer();
        fetch('/api/plugins/kanjutheme/users/me/library/status?ids=' + encodeURIComponent(ids.join(',')), {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            var items = (j && j.data && j.data.items) || [];
            var favMap = {};
            for (var k = 0; k < items.length; k++) {
                var it = items[k];
                favMap[String(it.vod_id)] = !!it.favorited;
            }
            ids.forEach(function (ridKey) {
                var saved = !!favMap[ridKey];
                byRid[ridKey].forEach(function (b) { applyToggleVisual(b, saved); });
            });
        }).catch(function () {
            ids.forEach(function (ridKey) {
                favApiIsSaved(parseInt(ridKey, 10)).then(function (saved) {
                    byRid[ridKey].forEach(function (b) { applyToggleVisual(b, !!saved); });
                });
            });
        });
    }

    /** 片单弹层「确定 / 创建」：API 就绪则 POST；否则回落本地 toast。 */
    function currentPlaylistKind() {
        var overlay = document.getElementById('k-ov-create-playlist');
        var overlayKind = overlay && overlay.getAttribute('data-k-pl-kind');
        if (overlayKind === 'midnight' || overlayKind === 'movies') return overlayKind;
        var buttons = document.querySelectorAll('[data-k-open="create-playlist"][data-k-pl-kind]');
        for (var i = 0; i < buttons.length; i++) {
            var button = buttons[i];
            var panel = button.closest('[data-k-pl-kind-panel]');
            if (panel && !panel.hidden) {
                var explicit = button.getAttribute('data-k-pl-kind');
                if (explicit === 'midnight' || explicit === 'movies') return explicit;
            }
        }
        var tab = document.querySelector('[data-k-pl-kind="midnight"][aria-selected="true"]');
        return tab ? 'midnight' : 'movies';
    }

    function initLocalPlaylistConfirm(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-local-confirm]:not([data-k-bound-confirm])');
        for (var i = 0; i < btns.length; i++) {
            (function (btn) {
                btn.setAttribute('data-k-bound-confirm', '1');
                btn.addEventListener('click', function (e) {
                    e.preventDefault();
                    var kind = btn.getAttribute('data-k-local-confirm') || 'playlist';
                    var last = window.__kanjuLastPlToggle || null;
                    if (!last) {
                        var openers = document.querySelectorAll('[data-k-toggle="playlist"]');
                        last = openers.length ? openers[openers.length - 1] : null;
                    }

                    // 新建片单：API 就绪则 POST；否则保留本地 toast（不毁掉壳）
                    if (kind === 'create-playlist' && window.kanjuPlaylistApi && window.kanjuPlaylistApi.create) {
                        var ov = btn.closest('[data-k-ov="create-playlist"]') || document.getElementById('k-ov-create-playlist');
                        var titleInp = ov && ov.querySelector('input[type="text"]');
                        var sumInp = ov && ov.querySelector('textarea');
                        var visEl = ov && ov.querySelector('input[name="k-pl-vis"]:checked');
                        var title = titleInp ? String(titleInp.value || '').trim() : '';
                        if (!title) {
                            kanjuToast(window.__kanjuLabel('pl_create_need_name', '请填写片单名称'));
                            if (titleInp) titleInp.focus();
                            return;
                        }
                        var visibility = (visEl && visEl.value === 'private') ? 0 : 1;
                        if (btn.getAttribute('data-k-busy') === '1') return;
                        btn.setAttribute('data-k-busy', '1');
                        var plKind = currentPlaylistKind();
                        window.kanjuPlaylistApi.create({
                            title: title,
                            summary: sumInp ? String(sumInp.value || '').trim() : '',
                            visibility: visibility,
                            kind: plKind
                        }).then(function (created) {
                            kanjuToast(window.__kanjuLabel('toast_pl_created', '已创建片单'));
                            if (titleInp) titleInp.value = '';
                            if (sumInp) sumInp.value = '';
                            var visPublic = ov && ov.querySelector('input[name="k-pl-vis"][value="public"]');
                            if (visPublic) visPublic.checked = true;
                            // 刷新 picker 列表（若开着）
                            var picker = document.querySelector('[data-k-ov="playlist-picker"]');
                            if (picker && window.kanjuPlaylistApi.loadInto) {
                                window.kanjuPlaylistApi.loadInto(picker);
                            }
                            // 若有待加影片，创建后直接加入
                            var rid = picker ? parseInt(picker.getAttribute('data-k-pp-rid') || '', 10) : 0;
                            var newId = created && (created.id || created.playlist_id);
                            if (newId && rid && window.kanjuPlaylistApi.addItem) {
                                return window.kanjuPlaylistApi.addItem(newId, rid).then(function () {
                                    if (last) applyToggleVisual(last, true);
                                    kanjuToast(window.__kanjuLabel('toast_pl_ok', '已加入片单'));
                                });
                            }
                            if (last) applyToggleVisual(last, true);
                        }).catch(function (err) {
                            // API 未就绪 / 401：回落本地提示，不砸流程
                            if (err && (err.status === 404 || err.status === 501)) {
                                if (last) applyToggleVisual(last, true);
                                kanjuToast(window.__kanjuT('toast_pl_ok'));
                            } else if (err && (err.status === 401 || (err.body && err.body.error === 'unauthenticated'))) {
                                if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                                return;
                            } else {
                                kanjuToast((err && err.body && err.body.message) || window.__kanjuT('toast_pl_ok'));
                                if (last) applyToggleVisual(last, true);
                            }
                        }).then(function () {
                            if (window.kanjuPlaylistApi && window.kanjuPlaylistApi.refreshMine) {
                                return window.kanjuPlaylistApi.refreshMine(plKind);
                            }
                        }).then(function () {
                            btn.removeAttribute('data-k-busy');
                            if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close({ skipHistory: true });
                        });
                        return;
                    }

                    // 其它 confirm：本地 toast（片单 API 未接时的主路径）
                    if (last) applyToggleVisual(last, true);
                    kanjuToast(window.__kanjuT('toast_pl_ok'));
                    if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close();
                });
            })(btns[i]);
        }
    }

    window.kanjuInitAisResults = initAisResults;
    window.kanjuInitToggles = initToggles; // AI 动态卡插入后可再绑；收藏已接 /api/user/records type=2

    /** ：收藏页 Bearer 拉 /api/user/records?type=2 填空壳，避免 CDN 串号。 */
    var pendingFavsApi = new WeakMap();

    function loadFavsFromApi(root, force) {
        var scope = root || document;
        // root 可能就是空壳节点本身（删收藏后重拉），querySelector 只搜后代，需先 matches。
        var page = (scope.getAttribute && scope.getAttribute('data-k-favs-api') === '1')
            ? scope
            : (scope.querySelector ? scope.querySelector('[data-k-favs-api="1"]') : null);
        if (!page || !page.isConnected) return Promise.resolve();
        var bearer = ensureBearer();
        if (!bearer) {
            var st = page.querySelector('[data-k-favs-loading]');
            if (st) st.textContent = window.__kanjuT('login_required');
            return Promise.resolve();
        }
        // force：删收藏后必须重拉；pending 短路只挡并发的自动填充。
        if (!force && pendingFavsApi.get(page) === bearer) return Promise.resolve();
        pendingFavsApi.set(page, bearer);

        var mid = parseInt(page.getAttribute('data-k-favs-mid'), 10) || 0;
        var pageN = parseInt(page.getAttribute('data-k-favs-page-n'), 10) || 1;
        var perPage = parseInt(page.getAttribute('data-k-favs-per-page'), 10) || 20;
        var qs = new URLSearchParams();
        qs.set('type', '2');
        qs.set('page', String(pageN));
        qs.set('per_page', String(perPage));
        if (mid > 0) qs.set('mid', String(mid));

        function esc(t) {
            // 属性上下文必须转义双引号（DOM textContent→innerHTML 只转 &<> 不转 "）。
            var s = t == null ? '' : String(t);
            return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
        function dayKey(iso) {
            var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
            return m ? m[1] + '-' + m[2] + '-' + m[3] : '';
        }
        function friendlyDay(iso) {
            var key = dayKey(iso);
            if (!key) return '';
            var today = new Date();
            var y = today.getFullYear();
            var mo = today.getMonth() + 1;
            var d = today.getDate();
            var tkey = y + '-' + (mo < 10 ? '0' : '') + mo + '-' + (d < 10 ? '0' : '') + d;
            if (key === tkey) return window.__kanjuLabel ? window.__kanjuLabel('hist_just_now', '刚刚') : '刚刚';
            return key;
        }
        function contentMeta(apiBase, pathPrefix, rid) {
            return fetch(apiBase + encodeURIComponent(rid), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    var typeName = '';
                    if (d.type && typeof d.type === 'object') {
                        typeName = d.type.type_name || d.type.name || '';
                    } else if (typeof d.type_name === 'string') {
                        typeName = d.type_name;
                    }
                    return {
                        name: d.name || d.name_fallback || ('#' + rid),
                        pic: d.pic || d.pic_thumb || '',
                        typeName: typeName || '',
                        link: kanjuContentPath(pathPrefix + rid)
                    };
                })
                .catch(function () {
                    return {
                        name: '#' + rid,
                        pic: '',
                        typeName: '',
                        link: kanjuContentPath(pathPrefix + rid)
                    };
                });
        }
        function itemMeta(it) {
            var rid = it.rid;
            if (it.mid === 1) return contentMeta('/api/vods/', '/vod/', rid);
            if (it.mid === 2) return contentMeta('/api/arts/', '/art/', rid);
            if (it.mid === 3) return contentMeta('/api/topics/', '/topic/', rid);
            if (it.mid === 12) return contentMeta('/api/mangas/', '/manga/', rid);
            return Promise.resolve({
                name: '#' + rid,
                pic: '',
                typeName: '',
                link: '#'
            });
        }

        return fetch('/api/user/records?' + qs.toString(), {
            headers: { Authorization: 'Bearer ' + bearer, Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(function (r) {
            if (r.status === 401) throw new Error('login_required');
            if (!r.ok) throw new Error('act_failed');
            return r.json();
        }).then(function (j) {
            if (!page.isConnected || bearer !== ensureBearer()) return;
            if (!j || j.status !== 'ok' || !j.data) throw new Error('act_failed');
            var total = (j.data.pagination && j.data.pagination.total) || 0;
            var items = j.data.items || [];
            var countEl = page.querySelector('[data-k-favs-count]');
            if (countEl) countEl.textContent = String(total);

            var panel = page.querySelector('[data-k-favs-panel]');
            if (!panel) return;

            if (!items.length) {
                panel.innerHTML = '<p class="k-lib__empty k-favs__empty">' + esc(window.__kanjuT('favs_empty')) + '</p>';
                var filtersEmpty = page.querySelector('[data-k-favs-filters]');
                if (filtersEmpty) filtersEmpty.hidden = true;
                return;
            }

            return Promise.all(items.map(function (it) {
                return itemMeta(it).then(function (v) { return { it: it, v: v }; });
            })).then(function (rows) {
                if (!page.isConnected || bearer !== ensureBearer()) return;
                var typeSet = [];
                var html = '';
                var lastDate = '';
                var ph = '/theme/kanju/asset/images/placeholder/poster-2.svg';
                rows.forEach(function (row) {
                    var it = row.it;
                    var v = row.v;
                    var typeName = v.typeName || '';
                    if (typeName && typeSet.indexOf(typeName) < 0) typeSet.push(typeName);
                    var dk = dayKey(it.created_at);
                    if (dk && dk !== lastDate) {
                        html += '<h2 class="k-hist__date" data-k-favs-date>' + esc(friendlyDay(it.created_at)) + '</h2>';
                        lastDate = dk;
                    }
                    var metaBits = [];
                    if (typeName) metaBits.push(typeName);
                    var dayLabel = friendlyDay(it.created_at);
                    if (dayLabel) metaBits.push(dayLabel);
                    html += '<div class="k-hist__row" data-k-favs-row'
                        + ' data-k-favs-name="' + esc(v.name) + '"'
                        + ' data-k-favs-type="' + esc(typeName) + '"'
                        + ' data-ulog-id="' + esc(String(it.id || 0)) + '"'
                        + ' data-ulog-rid="' + esc(String(it.rid || 0)) + '">'
                        + '<a class="k-hist__item" href="' + esc(v.link) + '">'
                        + '<span class="k-hist__cover-wrap">'
                        + '<img class="k-hist__cover" src="' + esc(v.pic || ph) + '" alt="' + esc(v.name) + '"'
                        + ' loading="lazy" decoding="async">'
                        + '</span>'
                        + '<span class="k-hist__text">'
                        + '<strong class="k-hist__name">' + esc(v.name || window.__kanjuT('hist_unknown')) + '</strong>'
                        + '<em class="k-hist__type">' + esc(metaBits.join(' · ')) + '</em>'
                        + '</span></a>'
                        + '<button type="button" class="k-hist__del" data-k-favs-del aria-label="'
                        + esc(window.__kanjuT('favs_unfav')) + '">'
                        + '<svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none"'
                        + ' stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
                        + '<path d="M3 6h18"/><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6"/>'
                        + '<path d="M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"/><path d="M10 11v6"/><path d="M14 11v6"/>'
                        + '</svg></button></div>';
                });
                panel.innerHTML = html;

                var filters = page.querySelector('[data-k-favs-filters]');
                if (filters) {
                    if (typeSet.length) {
                        var chips = '<button type="button" class="k-hist__chip is-active" data-k-favs-type="" aria-pressed="true">'
                            + esc(window.__kanjuLabel ? window.__kanjuLabel('hist_filter_all', '全部') : '全部')
                            + '</button>';
                        typeSet.forEach(function (tn) {
                            chips += '<button type="button" class="k-hist__chip" data-k-favs-type="'
                                + esc(tn) + '" aria-pressed="false">' + esc(tn) + '</button>';
                        });
                        filters.innerHTML = chips;
                        filters.hidden = false;
                    } else {
                        filters.innerHTML = '';
                        filters.hidden = true;
                    }
                }

                // 只重绑筛选（chip 会重建）；管理态用事件委托，勿重复 addEventListener。
                page.removeAttribute('data-k-favs-filter-bound');
                initFavsFilter(page);
            });
        }).catch(function (err) {
            if (!page.isConnected || bearer !== ensureBearer()) return;
            pendingFavsApi.delete(page);
            var tip = page.querySelector('[data-k-favs-loading]') || page.querySelector('[data-k-favs-panel]');
            if (tip) tip.textContent = window.__kanjuT(err.message === 'login_required' ? 'login_required' : 'act_failed');
        }).then(function () {
            if (pendingFavsApi.get(page) === bearer) pendingFavsApi.delete(page);
        });
    }

    /** 收藏页：搜索 + 分类 chip（同播放历史壳层）。 */
    function initFavsFilter(root) {
        var scope = root || document;
        var page = scope.querySelector ? scope.querySelector('[data-k-favs-page]') : null;
        if (!page || page.getAttribute('data-k-favs-filter-bound') === '1') return;
        var input = page.querySelector('[data-k-favs-filter]');
        var panel = page.querySelector('[data-k-favs-panel]');
        if (!input || !panel) return;
        page.setAttribute('data-k-favs-filter-bound', '1');

        function activeType() {
            var chip = page.querySelector('[data-k-favs-filters] .k-hist__chip.is-active');
            return chip ? (chip.getAttribute('data-k-favs-type') || '') : '';
        }

        function syncDates() {
            var dates = panel.querySelectorAll('[data-k-favs-date]');
            for (var d = 0; d < dates.length; d++) {
                var shown = false;
                var el = dates[d].nextElementSibling;
                while (el && !el.matches('[data-k-favs-date]')) {
                    if (el.matches('[data-k-favs-row]') && el.style.display !== 'none') {
                        shown = true;
                        break;
                    }
                    el = el.nextElementSibling;
                }
                dates[d].style.display = shown ? '' : 'none';
            }
        }

        function apply() {
            var q = input.value.trim().toLowerCase();
            var typeQ = activeType().toLowerCase();
            var rows = panel.querySelectorAll('[data-k-favs-row]');
            var shown = 0;
            for (var i = 0; i < rows.length; i++) {
                var name = (rows[i].getAttribute('data-k-favs-name') || '').toLowerCase();
                var type = (rows[i].getAttribute('data-k-favs-type') || '').toLowerCase();
                var hitType = !typeQ || type === typeQ;
                var hitQ = !q || name.indexOf(q) !== -1 || type.indexOf(q) !== -1;
                var hit = hitType && hitQ;
                rows[i].style.display = hit ? '' : 'none';
                if (hit) shown++;
            }
            syncDates();
            var tip = panel.querySelector('.k-favs__nomatch');
            if (shown === 0 && rows.length > 0) {
                if (!tip) {
                    tip = document.createElement('p');
                    tip.className = 'k-favs__nomatch k-lib__empty';
                    panel.appendChild(tip);
                }
                tip.textContent = window.__kanjuT('favs_nomatch');
                tip.style.display = '';
            } else if (tip) {
                tip.style.display = 'none';
            }
        }

        input.addEventListener('input', apply);
        var chips = page.querySelectorAll('[data-k-favs-type]');
        for (var c = 0; c < chips.length; c++) {
            (function (chip) {
                chip.addEventListener('click', function () {
                    var all = page.querySelectorAll('.k-hist__chip[data-k-favs-type]');
                    for (var j = 0; j < all.length; j++) {
                        var on = all[j] === chip;
                        all[j].classList.toggle('is-active', on);
                        all[j].setAttribute('aria-pressed', on ? 'true' : 'false');
                    }
                    apply();
                });
            })(chips[c]);
        }
    }

    /** 收藏页管理态：取消收藏 DELETE /api/user/records/{id} */
    function initFavsManage(root) {
        var scope = root || document;
        var page = scope.querySelector ? scope.querySelector('[data-k-favs-page]') : null;
        if (!page || page.getAttribute('data-k-favs-manage-bound') === '1') return;
        var toggle = page.querySelector('[data-k-favs-manage]');
        if (!toggle) return;
        page.setAttribute('data-k-favs-manage-bound', '1');
        var manageLabel = toggle.textContent || '';
        var doneLabel = toggle.getAttribute('data-k-done-label') || '';

        function setManaging(on) {
            page.classList.toggle('is-managing', on);
            toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            if (doneLabel) toggle.textContent = on ? doneLabel : manageLabel;
        }

        toggle.addEventListener('click', function () {
            setManaging(!page.classList.contains('is-managing'));
        });

        page.addEventListener('click', function (ev) {
            var delBtn = ev.target.closest('[data-k-favs-del]');
            if (!delBtn || !page.contains(delBtn)) return;
            ev.preventDefault();
            ev.stopPropagation();
            var row = delBtn.closest('[data-k-favs-row]');
            if (!row) return;
            var id = String(row.getAttribute('data-ulog-id') || '').trim();
            if (!id || id === '0') return;
            if (!window.confirm(window.__kanjuT('confirm_favs_del'))) return;
            var bearer = ensureBearer();
            if (!bearer) {
                window.alert(window.__kanjuT('login_required'));
                return;
            }
            delBtn.disabled = true;
            fetch('/api/user/records/' + encodeURIComponent(id), {
                method: 'DELETE',
                headers: { Authorization: 'Bearer ' + bearer },
                credentials: 'same-origin'
            }).then(function (r) {
                if (r.status === 204 || r.ok) {
                    if (page.getAttribute('data-k-favs-api') === '1') {
                        return loadFavsFromApi(page, true).then(function () {
                            refreshRailData();
                            delBtn.disabled = false;
                        });
                    }
                    row.remove();
                    var panel = page.querySelector('[data-k-favs-panel]');
                    if (panel && !panel.querySelector('[data-k-favs-row]')) {
                        window.location.reload();
                        return;
                    }
                    var countEl = page.querySelector('[data-k-favs-count]');
                    if (countEl && panel) {
                        countEl.textContent = String(panel.querySelectorAll('[data-k-favs-row]').length);
                    }
                    refreshRailData();
                    return;
                }
                delBtn.disabled = false;
                window.alert(window.__kanjuT('act_failed'));
            }).catch(function () {
                delBtn.disabled = false;
                window.alert(window.__kanjuT('act_failed'));
            });
        });
    }


    function initInvite(root) {
        var scope = root || document;
        var boxes = scope.querySelectorAll('[data-k-invite]');
        if (!boxes.length) return;

        function absHref(href) {
            try { return new URL(href, window.location.href).href; }
            catch (e) { return href; }
        }
        function copyText(text) {
            var done = function (ok) {
                kanjuToast(window.__kanjuT(ok ? 'inv_copied' : 'inv_copy_fail'));
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(function () { done(true); }, function () { done(false); });
                return;
            }
            var ta = document.createElement('textarea');
            ta.value = text; ta.setAttribute('readonly', '');
            ta.style.position = 'fixed'; ta.style.opacity = '0';
            document.body.appendChild(ta); ta.select();
            var ok = false;
            try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
            document.body.removeChild(ta);
            done(ok);
        }
        function applyUid(box, uid) {
            var id = parseInt(uid, 10) || 0;
            if (!id) return;
            box.setAttribute('data-k-invite-uid', String(id));
            var path = '/?uid=' + id;
            var full = absHref(path);
            var link = box.querySelector('[data-k-invite-uid-link]');
            if (link) {
                link.setAttribute('href', full);
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener');
                link.textContent = full;
            }
        }
        function applyCode(box, code) {
            if (!code) return;
            var path = '/?invite_code=' + encodeURIComponent(code);
            var full = absHref(path);
            var codeEl = box.querySelector('[data-k-invite-code]');
            if (codeEl) codeEl.textContent = code;
            var link = box.querySelector('[data-k-invite-code-link]');
            if (link) {
                link.setAttribute('href', full);
                link.setAttribute('target', '_blank');
                link.setAttribute('rel', 'noopener');
                link.textContent = full;
            }
            var block = box.querySelector('[data-k-invite-code-block]');
            if (block) block.hidden = false;
            var gen = box.querySelector('[data-k-invite-gen]');
            if (gen) { gen.hidden = true; gen.disabled = false; gen.textContent = window.__kanjuT('inv_gen'); }
        }
        function applyTotal(box, total) {
            var el = box.querySelector('[data-k-invite-total]');
            if (el) el.textContent = String(total == null ? 0 : total);
        }
        function invT(key, fallback) {
            return typeof window.__kanjuT === 'function' ? window.__kanjuT(key) || fallback : fallback;
        }
        function invFill(tpl, vars) {
            return String(tpl || '').replace(/\{(\w+)\}/g, function (_, key) {
                return Object.prototype.hasOwnProperty.call(vars, key) ? String(vars[key]) : _;
            });
        }
        function applyRewards(box, rules) {
            var card = box.querySelector('[data-k-invite-rewards]');
            if (!card) return;
            rules = rules || {};
            var regPoints = Math.max(0, parseInt(rules.reg_points, 10) || 0);
            var tiers = Array.isArray(rules.tiers) && Number(rules.reward_status) === 1 ? rules.tiers : [];
            var count = Math.max(0, parseInt(rules.invite_count, 10) || 0);
            if (!regPoints && !tiers.length) {
                card.hidden = true;
                return;
            }
            var countEl = card.querySelector('[data-k-invite-reward-count]');
            if (countEl) countEl.textContent = String(count);
            var regEl = card.querySelector('[data-k-invite-reward-reg]');
            if (regEl) {
                regEl.hidden = regPoints < 1;
                regEl.textContent = regPoints > 0
                    ? invFill(invT('inv_reward_reg_tpl', '每成功邀请 1 位好友注册，立即获得 {n} 金币'), { n: regPoints })
                    : '';
            }
            var tiersEl = card.querySelector('[data-k-invite-reward-tiers]');
            if (tiersEl) {
                tiersEl.hidden = !tiers.length;
                tiersEl.innerHTML = tiers.map(function (tier) {
                    var need = Math.max(0, parseInt(tier.count, 10) || 0);
                    var done = Number(tier.achieved) === 1;
                    var remaining = Math.max(0, need - count);
                    var state = done
                        ? invT('inv_reward_done', '已到账')
                        : remaining === 0
                            ? invT('inv_reward_pending', '待发放')
                            : invFill(invT('inv_reward_remain_tpl', '还差 {n} 人'), { n: remaining });
                    var gifts = [];
                    if (Number(tier.group_id) > 0 && tier.long) {
                        gifts.push(invFill(invT('inv_reward_vip_tpl', '{group}（{long}）'), {
                            group: tier.group_name || 'VIP',
                            long: invT('inv_reward_long_' + tier.long, tier.long)
                        }));
                    }
                    var pts = Math.max(0, parseInt(tier.points, 10) || 0);
                    if (pts > 0) {
                        gifts.push(invFill(invT('inv_reward_points_tpl', '{n} 金币'), { n: pts }));
                    }
                    var sep = invT('inv_reward_sep', '、');
                    return '<div class="k-invite__reward-tier' + (done ? ' is-done' : '') + '">' +
                        '<div class="k-invite__reward-tier-main">' +
                        '<p class="k-invite__reward-count">' + escHtml(invFill(invT('inv_reward_tier_tpl', '邀请满 {n} 人'), { n: need })) + '</p>' +
                        '<p class="k-invite__reward-gift">' + escHtml(gifts.join(sep)) + '</p>' +
                        '</div><span class="k-invite__reward-state">' + escHtml(state) + '</span></div>';
                }).join('');
            }
            card.hidden = false;
        }
        function applyList(box, items) {
            var list = box.querySelector('[data-k-invite-list]');
            var empty = box.querySelector('[data-k-invite-empty]');
            if (!list) return;
            var rows = Array.isArray(items) ? items : [];
            if (!rows.length) {
                list.innerHTML = '';
                list.hidden = true;
                if (empty) empty.hidden = false;
                return;
            }
            if (empty) empty.hidden = true;
            list.hidden = false;
            list.innerHTML = rows.map(function (it) {
                var id = it.id || it.user_id || '';
                // 与 SSR 邀请页一致：只认昵称，账号名不外露；无昵称（或两者皆空）显示「会员」。
                var nick = String(it.nick_name == null ? '' : it.nick_name).trim();
                var who = nick || window.__kanjuT('inv_member');
                var when = it.created_at || it.user_reg_time || '';
                var meta = '';
                if (it.invite_count != null || it.sub_count != null || it.sub_invitees_count != null) {
                    meta = '<span class="k-invite__meta">' +
                        window.__kanjuT('inv_count') + ' ' + (it.invite_count || 0) +
                        ' · ' + window.__kanjuT('inv_sub') + ' ' + (it.sub_count || it.sub_invitees_count || 0) +
                        '</span>';
                }
                return '<li class="k-invite__item">' +
                    '<span class="k-invite__who"><strong>' + escHtml(String(who)) + '</strong>' +
                    (id ? '<em>UID ' + escHtml(String(id)) + '</em>' : '') + '</span>' +
                    meta +
                    (when ? '<time class="k-invite__time">' + escHtml(String(when)) + '</time>' : '') +
                    '</li>';
            }).join('');
        }
        function bindBox(box) {
            if (box.hasAttribute('data-k-bound')) return;
            box.setAttribute('data-k-bound', '1');
            var seedUid = box.getAttribute('data-k-invite-uid') || '';
            if (seedUid) applyUid(box, seedUid);

            box.addEventListener('click', function (e) {
                var t = e.target;
                if (!t || !t.closest) return;
                var copyBtn = t.closest('[data-k-invite-copy]');
                if (copyBtn) {
                    e.preventDefault();
                    var kind = copyBtn.getAttribute('data-k-invite-copy');
                    var a = box.querySelector(kind === 'code' ? '[data-k-invite-code-link]' : '[data-k-invite-uid-link]');
                    if (!a) return;
                    copyText(absHref(a.getAttribute('href') || a.textContent || ''));
                    return;
                }
                var genBtn = t.closest('[data-k-invite-gen]');
                if (genBtn) {
                    e.preventDefault();
                    var bearer = ensureBearer();
                    if (!bearer) {
                        kanjuToast(window.__kanjuT('inv_need_login'));
                        if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                        return;
                    }
                    genBtn.disabled = true;
                    genBtn.textContent = window.__kanjuT('inv_genning');
                    fetch('/api/user/invite-code', {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + bearer },
                        credentials: 'same-origin',
                        body: '{}'
                    }).then(function (r) {
                        return r.json().then(function (j) { return { ok: r.ok, j: j }; });
                    }).then(function (res) {
                        var code = res.ok && res.j && res.j.data ? String(res.j.data.invite_code || '').trim() : '';
                        if (code) { applyCode(box, code); return; }
                        genBtn.disabled = false;
                        genBtn.textContent = window.__kanjuT('inv_gen');
                        genBtn.hidden = false;
                        kanjuToast((res.j && res.j.message) || window.__kanjuT('inv_gen_fail'));
                    }).catch(function () {
                        genBtn.disabled = false;
                        genBtn.textContent = window.__kanjuT('inv_gen');
                        genBtn.hidden = false;
                        kanjuToast(window.__kanjuT('inv_gen_fail'));
                    });
                }
            });

            // 整页邀请：空码自动尝试生成一次（有 Bearer 时）
            if (!box.closest('[data-k-ov="invite"]')) {
                var codeNow = (box.querySelector('[data-k-invite-code]') || {}).textContent || '';
                if ((!codeNow || codeNow === '—') && ensureBearer()) {
                    var auto = box.querySelector('[data-k-invite-gen]');
                    if (auto && !auto.hidden) auto.click();
                }
                if (ensureBearer()) {
                    fetch('/api.php/user/get_invite_list?page=1&limit=20', {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json', Authorization: 'Bearer ' + ensureBearer() }
                    }).then(function (r) { return r.json(); }).then(function (j) {
                        if (j && j.code === 1 && j.info) applyRewards(box, j.info.rules);
                    }).catch(function () {});
                }
            }
        }

        function hydrateInviteOverlay() {
            var ov = document.querySelector('[data-k-ov="invite"]');
            if (!ov) return;
            var box = ov.querySelector('[data-k-invite]');
            if (!box) return;
            bindBox(box);
            var bearer = ensureBearer();
            if (!bearer) return;
            var headers = { 'Accept': 'application/json', 'Authorization': 'Bearer ' + bearer };
            function jget(url) {
                return fetch(url, { credentials: 'same-origin', headers: headers })
                    .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); });
            }
            Promise.all([
                jget('/api.php/user/get_invite_list?page=1&limit=20'),
                jget('/api/user/invite/summary'),
                jget('/api/user/invitees?level=1&per_page=20'),
                box.getAttribute('data-k-invite-uid') ? Promise.resolve(null) : jget('/api/auth/me')
            ]).then(function (parts) {
                var legacyRes = parts[0];
                var sumRes = parts[1];
                var listRes = parts[2];
                var meRes = parts[3];
                if (meRes && meRes.ok && meRes.j && meRes.j.data) {
                    var me = meRes.j.data;
                    applyUid(box, me.id || me.user_id || 0);
                }
                if (legacyRes && legacyRes.ok && legacyRes.j && legacyRes.j.code === 1 && legacyRes.j.info) {
                    applyRewards(box, legacyRes.j.info.rules);
                }
                if (sumRes && sumRes.ok && sumRes.j && sumRes.j.data) {
                    var sum = sumRes.j.data;
                    var code = String(sum.invite_code || '').trim();
                    if (code) applyCode(box, code);
                    else {
                        var gen = box.querySelector('[data-k-invite-gen]');
                        if (gen && !gen.hidden) gen.click();
                    }
                    var total = (sum.milestone && sum.milestone.invite_count != null)
                        ? sum.milestone.invite_count
                        : ((sum.invitees && sum.invitees.level_1) || 0);
                    applyTotal(box, total);
                }
                if (listRes && listRes.ok && listRes.j) {
                    var data = listRes.j.data || listRes.j;
                    var items = (data && data.items) || [];
                    var tot = (data && data.pagination && data.pagination.total != null)
                        ? data.pagination.total
                        : ((data && data.total != null) ? data.total : items.length);
                    if (sumRes && sumRes.ok && sumRes.j && sumRes.j.data) { /* total already set */ }
                    else applyTotal(box, tot);
                    applyList(box, items);
                }
            }).catch(function () { /* 保留空态 */ });
        }

        for (var i = 0; i < boxes.length; i++) bindBox(boxes[i]);
        window.kanjuInvite = { hydrate: hydrateInviteOverlay };
    }

    function initDynamicsSessions(root) {
        var scope = root || document;
        var page = scope.querySelector('[data-k-dynamics-sessions]');
        if (!page || page.getAttribute('data-k-dyn-bound')) return;
        page.setAttribute('data-k-dyn-bound', '1');
        var bearer = ensureBearer();
        var listHost = page.querySelector('[data-k-sess-panel]');
        var emptyEl = page.querySelector('[data-k-sess-empty]');
        var countEl = page.querySelector('[data-k-sess-count], .k-lib__count');
        var clearBtn = page.querySelector('[data-k-sess-clear]');

        function esc(s) {
            return String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
        }
        function fmtTime(iso) {
            if (!iso) return '';
            try {
                var d = new Date(iso);
                if (isNaN(d.getTime())) return String(iso);
                return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
            } catch (e) { return String(iso); }
        }
        function render(list) {
            if (!list.length) {
                if (listHost) {
                    listHost.innerHTML = '';
                    listHost.setAttribute('hidden', '');
                }
                if (emptyEl) emptyEl.removeAttribute('hidden');
                if (countEl) countEl.textContent = '0';
                return;
            }
            if (emptyEl) emptyEl.setAttribute('hidden', '');
            if (countEl) countEl.textContent = String(list.length);
            if (!listHost) return;
            listHost.removeAttribute('hidden');
            listHost.className = 'k-sess__list';
            listHost.innerHTML = list.map(function (it) {
                var id = it.id;
                var title = it.title || window.__kanjuT('sess_untitled') || '新对话';
                var t = fmtTime(it.updated_at || it.created_at || '');
                return '<a class="k-sess__item" href="' + kanjuContentPath('/ai-chat/' + encodeURIComponent(id)) + '">'
                    + '<span class="k-sess__item-ico" aria-hidden="true">' + kanjuIconSvg('chat', 18) + '</span>'
                    + '<span class="k-sess__item-body">'
                    + '<strong data-k-sess-name="' + esc(title) + '">' + esc(title) + '</strong>'
                    + '<em>' + esc(t) + '</em></span>'
                    + '<span class="k-sess__item-chev" aria-hidden="true">' + kanjuIconSvg('chevronR', 16) + '</span></a>';
            }).join('');
        }
        var sessHeaders = { Accept: 'application/json', 'X-Client-Id': kanjuClientId() };
        if (bearer) sessHeaders.Authorization = 'Bearer ' + bearer;
        fetch('/api/ai/threads', {
            credentials: 'same-origin',
            headers: sessHeaders
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || j.status !== 'ok') return;
            var list = (j.data && j.data.items) || [];
            render(list);
            page.__kanjuSessions = list;
        }).catch(function () { /* 保留空态 */ });

        if (clearBtn && !clearBtn.hasAttribute('data-k-dyn-clear-bound')) {
            clearBtn.setAttribute('data-k-dyn-clear-bound', '1');
            clearBtn.addEventListener('click', function () {
                var confirmMsg = window.__kanjuT('confirm_sess_clear') || '确定清空全部 AI 会话？';
                if (!window.confirm(confirmMsg)) return;
                fetch('/api/ai/threads', {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer, 'X-Client-Id': kanjuClientId() }
                }).then(function (r) { return r.json(); }).then(function (j) {
                    var list = (j && j.data && j.data.items) || [];
                    if (!list.length) {
                        render([]);
                        if (window.kanjuToast) window.kanjuToast(window.__kanjuT('toast_sess_clear'));
                        return;
                    }
                    return Promise.all(list.map(function (it) {
                        return fetch('/api/ai/threads/' + encodeURIComponent(it.id), {
                            method: 'DELETE',
                            credentials: 'same-origin',
                            headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer, 'X-Client-Id': kanjuClientId() }
                        });
                    })).then(function () {
                        render([]);
                        if (window.kanjuToast) window.kanjuToast(window.__kanjuT('toast_sess_clear'));
                    });
                }).catch(function () {
                    if (window.kanjuToast) window.kanjuToast(window.__kanjuT('act_failed'));
                });
            });
        }
    }

    function initSessFilter(root) {
        var scope = root || document;
        var input = scope.querySelector('[data-k-sess-filter]');
        if (!input || input.hasAttribute('data-k-bound')) return;
        input.setAttribute('data-k-bound', '1');
        var panel = scope.querySelector('[data-k-sess-panel]');
        var nomatch = scope.querySelector('[data-k-sess-nomatch]');
        input.addEventListener('input', function () {
            var q = (input.value || '').trim().toLowerCase();
            var items = panel ? panel.querySelectorAll('.k-sess__item') : [];
            var hit = 0;
            for (var i = 0; i < items.length; i++) {
                var strong = items[i].querySelector('[data-k-sess-name]');
                var name = strong ? (strong.getAttribute('data-k-sess-name') || '').toLowerCase() : '';
                var on = !q || name.indexOf(q) !== -1;
                items[i].hidden = !on;
                if (on) hit++;
            }
            if (nomatch) nomatch.hidden = !(q && hit === 0 && items.length);
        });
    }

    /** 播放准备弹层：参照在「点播放后、真正起播前」展示。
        本主题的播放器是主题侧占位（无真实解析接口），故进度为**模拟**：
        走到 100% 自动关闭；点「立即换源」或 Esc 也关。 */
    function initPrepare(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('.k-player__play:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () { runPrepare(); });
        }
    }

    function runPrepare() {
        if (!window.kanjuOverlay) return;
        window.kanjuOverlay.open('prepare');
        var fill = document.querySelector('[data-k-prep-fill]');
        var eta = document.querySelector('[data-k-prep-eta]');
        if (!fill) return;
        var pct = 6;
        fill.style.width = pct + '%';
        var timer = setInterval(function () {
            pct += 7;
            if (pct >= 100) {
                pct = 100;
                clearInterval(timer);
                if (eta) eta.textContent = window.__kanjuT('prep_done');
                setTimeout(function () { window.kanjuOverlay.close(); }, 420);
            } else if (eta) {
                eta.textContent = window.__kanjuT('prep_eta');
            }
            fill.style.width = pct + '%';
        }, 260);
    }

    /** ：历史页空壳 → Bearer 拉合并预览接口填列表（与侧栏同源，避 CDN SSR 串号）。 */
    var pendingHistApi = new WeakMap();
    function refreshRailHistory() {
        document.body.removeAttribute('data-k-raildata');
        initRailData(document);
    }

    function histPageFrom(root, selector) {
        var scope = root || document;
        if (scope.matches && scope.matches(selector)) return scope;
        return scope.querySelector ? scope.querySelector(selector) : null;
    }

    function loadHistFromApi(root) {
        var scope = root || document;
        var page = histPageFrom(scope, '[data-k-hist-api="1"]');
        if (!page || !page.isConnected) return Promise.resolve();
        var bearer = ensureBearer();
        if (!bearer) {
            var st = page.querySelector('[data-k-hist-loading]');
            if (st) st.textContent = window.__kanjuT('login_required');
            return Promise.resolve();
        }
        if (pendingHistApi.get(page) === bearer) return Promise.resolve();
        pendingHistApi.set(page, bearer);

        var mid = parseInt(page.getAttribute('data-k-hist-mid'), 10) || 0;
        var pageN = parseInt(page.getAttribute('data-k-hist-page-n'), 10) || 1;
        var perPage = parseInt(page.getAttribute('data-k-hist-per-page'), 10) || 20;
        var qs = new URLSearchParams();
        qs.set('page', String(pageN));
        qs.set('per_page', String(perPage));
        if (mid > 0) qs.set('mid', String(mid));

        function esc(t) {
            // 属性上下文必须转义双引号（DOM textContent→innerHTML 只转 &<> 不转 "），
            // 否则片名/分类名里带引号会把 data-k-hist-* 属性截断成注入点。
            var s = t == null ? '' : String(t);
            return s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        }
        function fmtDur(sec) {
            var n = Math.max(0, parseInt(sec, 10) || 0);
            var h = Math.floor(n / 3600);
            var m = Math.floor((n % 3600) / 60);
            var s = n % 60;
            var pad = function (x) { return (x < 10 ? '0' : '') + x; };
            return h > 0 ? (h + ':' + pad(m) + ':' + pad(s)) : (m + ':' + pad(s));
        }
        function dayKey(iso) {
            var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(iso || '');
            return m ? m[1] + '-' + m[2] + '-' + m[3] : '';
        }
        function friendlyDay(iso) {
            var key = dayKey(iso);
            if (!key) return '';
            var today = new Date();
            var y = today.getFullYear();
            var mo = today.getMonth() + 1;
            var d = today.getDate();
            var tkey = y + '-' + (mo < 10 ? '0' : '') + mo + '-' + (d < 10 ? '0' : '') + d;
            if (key === tkey) return window.__kanjuLabel ? window.__kanjuLabel('hist_just_now', '刚刚') : '刚刚';
            return key;
        }
        function vodMeta(rid) {
            return fetch('/api/vods/' + encodeURIComponent(rid), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    var typeName = '';
                    if (d.type && typeof d.type === 'object') {
                        typeName = d.type.type_name || d.type.name || '';
                    } else if (typeof d.type_name === 'string') {
                        typeName = d.type_name;
                    }
                    return {
                        name: d.name || d.name_fallback || ('#' + rid),
                        pic: d.pic || d.pic_thumb || '',
                        remarks: d.remarks || '',
                        typeName: typeName || '',
                        link: kanjuContentPath('/play/' + rid + '/1/1')
                    };
                })
                .catch(function () {
                    return { name: '#' + rid, pic: '', remarks: '', typeName: '', link: kanjuContentPath('/play/' + rid + '/1/1') };
                });
        }
        function artMeta(rid, it) {
            var page = it.nid > 0 ? it.nid : 0;
            var link = page > 0 ? ('/art/' + rid + '/' + page) : ('/art/' + rid);
            return fetch('/api/arts/' + encodeURIComponent(rid), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    return {
                        name: d.name || ('#' + rid),
                        pic: d.pic || d.pic_thumb || '',
                        remarks: d.remarks || '',
                        typeName: '',
                        link: kanjuContentPath(link)
                    };
                })
                .catch(function () {
                    return { name: '#' + rid, pic: '', remarks: '', typeName: '', link: kanjuContentPath(link) };
                });
        }
        function mangaMeta(rid, it) {
            var sid = it.sid > 0 ? it.sid : 0;
            var nid = it.nid > 0 ? it.nid : 0;
            var link = (sid > 0 && nid > 0) ? ('/manga/' + rid + '/' + sid + '/' + nid) : ('/manga/' + rid);
            return fetch('/api/mangas/' + encodeURIComponent(rid), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var d = (j && j.data) || {};
                    return {
                        name: d.name || ('#' + rid),
                        pic: d.pic || d.pic_thumb || '',
                        remarks: d.remarks || '',
                        typeName: '',
                        link: kanjuContentPath(link)
                    };
                })
                .catch(function () {
                    return { name: '#' + rid, pic: '', remarks: '', typeName: '', link: kanjuContentPath(link) };
                });
        }

        return fetch('/api/user/play-history-preview?' + qs.toString(), {
            headers: { Authorization: 'Bearer ' + bearer, Accept: 'application/json' },
            credentials: 'same-origin',
            cache: 'no-store'
        }).then(function (r) {
            if (r.status === 401) throw new Error('login_required');
            if (!r.ok) throw new Error('act_failed');
            return r.json();
        }).then(function (j) {
            if (!page.isConnected || bearer !== ensureBearer()) return;
            if (!j || j.status !== 'ok' || !j.data) throw new Error('act_failed');
            var total = j.data.total || 0;
            var items = j.data.items || [];
            var countEl = page.querySelector('[data-k-hist-count]');
            if (countEl) countEl.textContent = String(total);

            var panel = page.querySelector('[data-k-hist-panel]');
            if (!panel) return;

            if (!items.length) {
                panel.innerHTML = '<p class="k-lib__empty">' + esc(window.__kanjuT('hist_empty')) + '</p>';
                var filtersEmpty = page.querySelector('[data-k-hist-filters]');
                if (filtersEmpty) filtersEmpty.hidden = true;
                return;
            }

            return Promise.all(items.map(function (it) {
                var rid = it.rid;
                if (it.mid === 1) {
                    return vodMeta(rid).then(function (v) {
                        return { it: it, v: v };
                    });
                }
                if (it.mid === 2) {
                    return artMeta(rid, it).then(function (v) {
                        return { it: it, v: v };
                    });
                }
                if (it.mid === 12) {
                    return mangaMeta(rid, it).then(function (v) {
                        return { it: it, v: v };
                    });
                }
                // 其余 mid 不落 type=4 播放记录（topic/actor 等），保守回退成不跳转。
                return Promise.resolve({ it: it, v: { name: '#' + rid, pic: '', remarks: '', typeName: '', link: '#' } });
            })).then(function (rows) {
                if (!page.isConnected || bearer !== ensureBearer()) return;
                var dateCounts = {};
                rows.forEach(function (row) {
                    var dk = dayKey(row.it.created_at) || '_';
                    dateCounts[dk] = (dateCounts[dk] || 0) + 1;
                });
                var typeSet = [];
                var html = '';
                var lastDate = '';
                var ph = '/theme/kanju/asset/images/placeholder/poster-1.svg';
                rows.forEach(function (row) {
                    var it = row.it;
                    var v = row.v;
                    var sid = it.sid > 0 ? it.sid : 1;
                    var nid = it.nid > 0 ? it.nid : 1;
                    if (it.mid === 1) {
                        v.link = kanjuContentPath('/play/' + it.rid + '/' + sid + '/' + nid);
                    }
                    var pct = it.duration > 0 ? (it.percent || 0) : 0;
                    if (pct > 100) pct = 100;
                    var metaBits = [];
                    if (it.mid === 1 && nid > 1) {
                        metaBits.push((window.__kanjuLabel
                            ? window.__kanjuLabel('rail_ep_n', '第{n}集')
                            : '第{n}集').replace('{n}', String(nid)));
                    }
                    if (it.position > 0) metaBits.push(fmtDur(it.position));
                    if (pct > 0) metaBits.push(pct + '%');
                    var subtitle = metaBits.length
                        ? metaBits.join(' · ')
                        : (window.__kanjuLabel ? window.__kanjuLabel('sec_resume', '继续观看') : '继续观看');
                    var pctLabel = pct > 0
                        ? (pct + '%')
                        : (window.__kanjuLabel ? window.__kanjuLabel('hist_last_watched', '上次观看') : '上次观看');
                    var typeName = v.typeName || '';
                    if (typeName && typeSet.indexOf(typeName) < 0) typeSet.push(typeName);
                    var gids = Array.isArray(it.group_ids) ? it.group_ids.filter(Boolean) : [];
                    var dk = dayKey(it.created_at);
                    if (dk && dk !== lastDate) {
                        html += '<h2 class="k-hist__date" data-k-hist-date>' + esc(friendlyDay(it.created_at))
                            + ' <span class="k-hist__date-n">' + (dateCounts[dk] || 0) + '</span></h2>';
                        lastDate = dk;
                    }
                    html += '<div class="k-hist__row" data-k-hist-row'
                        + ' data-k-hist-name="' + esc(v.name) + '"'
                        + ' data-k-hist-type="' + esc(typeName) + '"'
                        + ' data-ulog-id="' + esc(String(it.id || 0)) + '"'
                        + (gids.length > 1 ? (' data-ulog-ids="' + esc(gids.join(',')) + '"') : '')
                        + '>'
                        + '<a class="k-hist__item" href="' + esc(v.link) + '">'
                        + '<span class="k-hist__cover-wrap"><img class="k-hist__cover" src="'
                        + esc(v.pic || ph) + '" alt="' + esc(v.name) + '" loading="lazy" decoding="async"></span>'
                        + '<span class="k-hist__body"><strong class="k-hist__name">' + esc(v.name) + '</strong>'
                        + (v.remarks ? ('<span class="k-hist__ep">' + esc(v.remarks) + '</span>') : '')
                        + '<span class="k-hist__meta">' + esc(subtitle) + '</span>'
                        + '<span class="k-hist__foot"><span class="k-hist__type">'
                        + esc(typeName || '—') + '</span><span class="k-hist__pct">' + esc(pctLabel)
                        + '</span></span>'
                        + '<span class="k-hist__prog" aria-hidden="true"><span class="k-hist__prog-track"><i style="width: '
                        + pct + '%"></i></span></span></span></a>'
                        + '<button type="button" class="k-hist__check" data-k-hist-check aria-pressed="false" aria-label="'
                        + esc(window.__kanjuT('hist_select')) + '"><span class="k-hist__check-mark" aria-hidden="true"></span></button>'
                        + '</div>';
                });
                panel.innerHTML = html;

                var filters = page.querySelector('[data-k-hist-filters]');
                if (filters) {
                    if (!typeSet.length) {
                        filters.hidden = true;
                        filters.innerHTML = '';
                    } else {
                        var allLabel = window.__kanjuLabel
                            ? window.__kanjuLabel('hist_filter_all', '全部')
                            : '全部';
                        var chips = '<button type="button" class="k-hist__chip is-active" data-k-hist-type="" aria-pressed="true">'
                            + esc(allLabel) + '</button>';
                        typeSet.forEach(function (tn) {
                            chips += '<button type="button" class="k-hist__chip" data-k-hist-type="'
                                + esc(tn) + '" aria-pressed="false">' + esc(tn) + '</button>';
                        });
                        filters.innerHTML = chips;
                        filters.hidden = false;
                    }
                }

                // 只重绑筛选（chip 会重建）；管理态事件委托在 page/toggle 上，重渲染不得重跑 initHistManage。
                page.removeAttribute('data-k-hist-filter-bound');
                initHistFilter(page);
            });
        }).catch(function (err) {
            if (!page.isConnected || bearer !== ensureBearer()) return;
            var tip = page.querySelector('[data-k-hist-loading]') || page.querySelector('[data-k-hist-panel]');
            if (tip) {
                tip.textContent = window.__kanjuT(err && err.message === 'login_required' ? 'login_required' : 'act_failed');
            }
        }).finally(function () {
            if (pendingHistApi.get(page) === bearer) pendingHistApi.delete(page);
        });
    }

    // 首次整页或 boost 请求没带页面 Cookie 时，SSR 没查历史。只替换游客正文，
    // 不把空会员误当成游客，也不靠整页 reload（Cookie 被拦截时会循环）。
    var pendingHistory = new WeakMap();
    function restoreGuestHistory(root) {
        var guest = (root || document).querySelector('[data-k-hist-guest]');
        if (!guest) return;
        var bearer = ensureBearer();
        if (!bearer || pendingHistory.get(guest) === bearer) return;
        pendingHistory.set(guest, bearer);
        var status = guest.querySelector('[data-k-hist-status]');
        status.textContent = window.__kanjuT('rail_ai_quota_loading');
        var query = new URLSearchParams(window.location.search);
        query.set('_khtmx', '1');
        // CDN 缓存键只认 URL：这里绕过 htmx 直接 fetch，也要带每请求唯一的 _kn，
        // 否则会命中 CDN 已缓存的游客片段，会员正文永远补不回来。
        query.set('_kn', String(Date.now()) + '-' + Math.random().toString(36).slice(2, 8));
        return fetch('/user/plays?' + query, {
            headers: { Authorization: 'Bearer ' + bearer, 'HX-Request': 'true' },
            credentials: 'same-origin', cache: 'no-store', redirect: 'error'
        }).then(function (r) {
            if (!r.ok) throw new Error('history');
            return r.text();
        }).then(function (html) {
            if (!guest.isConnected || bearer !== ensureBearer()) return;
            var page = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-k-hist-page]');
            if (!page) throw new Error('guest history');
            var parent = guest.parentNode;
            guest.replaceWith(page);
            if (window.htmx && window.htmx.process) window.htmx.process(page);
            initTheme(parent);
        }).catch(function () {
            if (guest.isConnected && bearer === ensureBearer()) status.textContent = window.__kanjuT('act_failed');
        }).finally(function () {
            if (pendingHistory.get(guest) === bearer) pendingHistory.delete(guest);
        });
    }

    /** 播放历史：搜索 + 分类 chip 客户端过滤 */
    function initHistFilter(root) {
        var scope = root || document;
        var page = histPageFrom(scope, '[data-k-hist-page]');
        if (!page || page.getAttribute('data-k-hist-filter-bound') === '1') return;
        var input = page.querySelector('[data-k-hist-filter]');
        var panel = page.querySelector('[data-k-hist-panel]');
        if (!input || !panel) return;
        page.setAttribute('data-k-hist-filter-bound', '1');

        function activeType() {
            var chip = page.querySelector('.k-hist__chip.is-active');
            return chip ? (chip.getAttribute('data-k-hist-type') || '') : '';
        }

        function syncDates() {
            var dates = panel.querySelectorAll('[data-k-hist-date]');
            for (var d = 0; d < dates.length; d++) {
                var shown = false;
                var el = dates[d].nextElementSibling;
                while (el && !el.matches('[data-k-hist-date]')) {
                    if (el.matches('[data-k-hist-row]') && el.style.display !== 'none') {
                        shown = true;
                        break;
                    }
                    el = el.nextElementSibling;
                }
                dates[d].style.display = shown ? '' : 'none';
            }
        }

        function apply() {
            var q = input.value.trim().toLowerCase();
            var typeQ = activeType().toLowerCase();
            var rows = panel.querySelectorAll('[data-k-hist-row]');
            var shown = 0;
            for (var i = 0; i < rows.length; i++) {
                var name = (rows[i].getAttribute('data-k-hist-name') || '').toLowerCase();
                var type = (rows[i].getAttribute('data-k-hist-type') || '').toLowerCase();
                var hitType = !typeQ || type === typeQ;
                var hitQ = !q || name.indexOf(q) !== -1 || type.indexOf(q) !== -1;
                var hit = hitType && hitQ;
                rows[i].style.display = hit ? '' : 'none';
                if (hit) shown++;
            }
            syncDates();
            var tip = panel.querySelector('.k-hist__nomatch');
            if (shown === 0 && rows.length > 0) {
                if (!tip) {
                    tip = document.createElement('p');
                    tip.className = 'k-hist__nomatch k-lib__empty';
                    panel.appendChild(tip);
                }
                tip.textContent = window.__kanjuT('hist_nomatch');
                tip.style.display = '';
            } else if (tip) {
                tip.style.display = 'none';
            }
        }

        if (input.getAttribute('data-k-hist-input-bound') !== '1') {
            input.setAttribute('data-k-hist-input-bound', '1');
            input.addEventListener('input', apply);
        }
        var chips = page.querySelectorAll('[data-k-hist-type]');
        for (var c = 0; c < chips.length; c++) {
            (function (chip) {
                chip.addEventListener('click', function () {
                    var all = page.querySelectorAll('.k-hist__chip');
                    for (var j = 0; j < all.length; j++) {
                        var on = all[j] === chip;
                        all[j].classList.toggle('is-active', on);
                        all[j].setAttribute('aria-pressed', on ? 'true' : 'false');
                    }
                    apply();
                });
            })(chips[c]);
        }
    }

    /** 播放历史：管理态（圆选 + 删除已选）对照源站 library/history */
    function initHistManage(root) {
        var scope = root || document;
        var page = histPageFrom(scope, '[data-k-hist-page]');
        if (!page || page.getAttribute('data-k-hist-manage-bound') === '1') return;
        var toggle = page.querySelector('[data-k-hist-manage]');
        if (!toggle) return;
        page.setAttribute('data-k-hist-manage-bound', '1');
        var manageLabel = toggle.textContent || '';
        var doneLabel = toggle.getAttribute('data-k-done-label') || '';
        var bulkBtn = page.querySelector('[data-k-hist-bulk]');
        var bulkN = page.querySelector('[data-k-hist-bulk-n]');

        function rowIds(row) {
            var groupRaw = row.getAttribute('data-ulog-ids') || '';
            if (groupRaw) {
                return groupRaw.split(',').map(function (s) { return String(s).trim(); }).filter(function (s) { return s !== ''; });
            }
            return [String(row.getAttribute('data-ulog-id') || '').trim()].filter(function (s) { return s !== '' && s !== '0'; });
        }

        function selectedRows() {
            return page.querySelectorAll('[data-k-hist-row].is-selected');
        }

        function syncBulk() {
            if (!bulkBtn) return;
            var n = selectedRows().length;
            if (bulkN) bulkN.textContent = n > 0 ? (' ' + n) : '';
            bulkBtn.disabled = n === 0;
            /* 源站：未选时不渲染「删除已选」；管理态且 n>0 才显示 */
            bulkBtn.hidden = !(page.classList.contains('is-managing') && n > 0);
        }

        function clearSelection() {
            var rows = page.querySelectorAll('[data-k-hist-row].is-selected');
            for (var i = 0; i < rows.length; i++) {
                rows[i].classList.remove('is-selected');
                var ck = rows[i].querySelector('[data-k-hist-check]');
                if (ck) ck.setAttribute('aria-pressed', 'false');
            }
            syncBulk();
        }

        function setRowSelected(row, on) {
            row.classList.toggle('is-selected', on);
            var ck = row.querySelector('[data-k-hist-check]');
            if (ck) ck.setAttribute('aria-pressed', on ? 'true' : 'false');
            syncBulk();
        }

        function setItemNav(onManaging) {
            var items = page.querySelectorAll('.k-hist__item');
            for (var i = 0; i < items.length; i++) {
                if (onManaging) {
                    /* body hx-boost:inherited 下只 preventDefault 挡不住；关掉单链 boost */
                    items[i].setAttribute('hx-boost', 'false');
                    items[i].setAttribute('tabindex', '-1');
                    items[i].setAttribute('aria-hidden', 'true');
                } else {
                    items[i].removeAttribute('hx-boost');
                    items[i].removeAttribute('tabindex');
                    items[i].removeAttribute('aria-hidden');
                }
            }
        }

        function setManaging(on) {
            page.classList.toggle('is-managing', on);
            toggle.setAttribute('aria-pressed', on ? 'true' : 'false');
            if (doneLabel) toggle.textContent = on ? doneLabel : manageLabel;
            setItemNav(on);
            if (!on) clearSelection();
            else syncBulk();
        }

        toggle.addEventListener('click', function () {
            setManaging(!page.classList.contains('is-managing'));
        });

        /* capture：抢在 htmx boost 之前拦下行点击 */
        page.addEventListener('click', function (ev) {
            if (!page.classList.contains('is-managing')) return;

            var checkBtn = ev.target.closest('[data-k-hist-check]');
            var item = ev.target.closest('.k-hist__item');
            var row = (checkBtn || item) ? (checkBtn || item).closest('[data-k-hist-row]') : null;
            if (row && page.contains(row)) {
                ev.preventDefault();
                ev.stopPropagation();
                if (ev.stopImmediatePropagation) ev.stopImmediatePropagation();
                setRowSelected(row, !row.classList.contains('is-selected'));
                return;
            }

            var bulk = ev.target.closest('[data-k-hist-bulk]');
            if (!bulk || !page.contains(bulk) || bulk.disabled) return;
            ev.preventDefault();
            var rows = selectedRows();
            if (!rows.length) return;
            if (!window.confirm(window.__kanjuT('confirm_hist_del_bulk'))) return;
            var bearer = ensureBearer();
            if (!bearer) {
                window.alert(window.__kanjuT('login_required'));
                return;
            }
            var ids = [];
            for (var r = 0; r < rows.length; r++) {
                ids = ids.concat(rowIds(rows[r]));
            }
            if (!ids.length) return;
            bulk.disabled = true;
            var chain = Promise.resolve();
            ids.forEach(function (id) {
                chain = chain.then(function () {
                    return fetch('/api/user/records/' + encodeURIComponent(id), {
                        method: 'DELETE',
                        headers: { Authorization: 'Bearer ' + bearer },
                        credentials: 'same-origin'
                    }).then(function (resp) {
                        if (!resp.ok) throw new Error('delete failed');
                    });
                });
            });
            chain.catch(function () {
                window.alert(window.__kanjuT('act_failed'));
            }).then(function () {
                // 含部分成功：重拉 API + 侧栏，不整页 reload（避免再吃 CDN 脏 HTML）。
                setManaging(false);
                pendingHistApi.delete(page);
                return loadHistFromApi(page).then(function () { refreshRailHistory(); });
            });
        }, true);
    }

    function initHistClear(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-hist-clear]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () {
                var t = window.__kanjuBearer;
                if (!t) { window.alert(window.__kanjuT('login_required')); return; }
                if (!window.confirm(window.__kanjuT('confirm_clear'))) return;
                var self = this;
                self.disabled = true;
                // 清空类型由按钮的 data 值给（播放/浏览=1、下载=5，契约只放行这两个）
                var tp = this.getAttribute('data-k-hist-clear') || '1';
                fetch('/api/user/records?type=' + encodeURIComponent(tp), {
                    method: 'DELETE',
                    headers: { 'Authorization': 'Bearer ' + t },
                    credentials: 'same-origin'
                }).then(function (r) {
                    if (r.ok) {
                        var histPage = document.querySelector('[data-k-hist-api="1"]');
                        if (histPage) {
                            pendingHistApi.delete(histPage);
                            return loadHistFromApi(histPage).then(function () {
                                refreshRailHistory();
                                self.disabled = false;
                            });
                        }
                        window.location.reload();
                        return;
                    }
                    self.disabled = false;
                    window.alert(window.__kanjuT('act_failed') + '：HTTP ' + r.status);
                }).catch(function () {
                    self.disabled = false;
                    window.alert(window.__kanjuT('act_failed'));
                });
            });
        }
    }


    /** 广告 flip：点「返回」去掉 data-flipped，只露简介动作面；避免双面叠层。 */
    function initAdFlip(root) {
        var scope = root || document;
        var flips = scope.querySelectorAll ? scope.querySelectorAll('[data-k-flip]') : [];
        if (!flips.length && scope.getAttribute && scope.getAttribute('data-k-flip') != null) flips = [scope];
        for (var i = 0; i < flips.length; i++) {
            var flip = flips[i];
            if (flip.getAttribute('data-k-flip-bound') === '1') continue;
            flip.setAttribute('data-k-flip-bound', '1');
            var backs = flip.querySelectorAll('[data-k-flip-back-btn]');
            for (var j = 0; j < backs.length; j++) {
                backs[j].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var box = this.closest('[data-k-flip]');
                    if (!box) return;
                    box.removeAttribute('data-flipped');
                    // 确保详情面板不残留
                    var aside = box.closest('.k-aside');
                    if (aside && aside.getAttribute('data-k-panel') === 'info') {
                        aside.removeAttribute('data-k-panel');
                        var info = aside.querySelector('[data-k-info]');
                        if (info) { info.hidden = true; info.setAttribute('hidden', ''); }
                    }
                });
            }
            var mores = flip.querySelectorAll('[data-k-flip-more]');
            for (var k = 0; k < mores.length; k++) {
                mores[k].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    var box = this.closest('[data-k-flip]');
                    if (!box) return;
                    box.setAttribute('data-flipped', '1');
                });
            }
        }
    }

    /** 取 ArtPlayer 实例（主题挂在 host.__kanjuArt）。 */
    function kanjuArt() {
        var host = document.querySelector('[data-k-artplayer]');
        return host && host.__kanjuArt ? host.__kanjuArt : null;
    }

    /** 选集网格里找上一集/下一集链接。 */
    function kanjuEpSibling(dir) {
        var grid = document.querySelector('[data-k-eps-grid]');
        if (!grid) return null;
        var cur = grid.querySelector('[aria-current="page"]');
        if (!cur) return null;
        var links = grid.querySelectorAll('a[href]');
        var idx = -1;
        for (var i = 0; i < links.length; i++) {
            if (links[i] === cur) { idx = i; break; }
        }
        if (idx < 0) return null;
        var next = links[idx + (dir < 0 ? -1 : 1)];
        return next || null;
    }

    /** 内容偏好「自动连播下一集」：与编辑资料弹层共用 k_ep_prefs。 */
    function kanjuAutoplayNextPreference() {
        try {
            var saved = JSON.parse(localStorage.getItem('k_ep_prefs') || '{}') || {};
            return saved.autoplay === true;
        } catch (e) {
            return false;
        }
    }

    /** 播放自然结束后跳下一集；偏好关闭或已是最后一集时保持不动。 */
    function kanjuNavigateNextEpisode() {
        if (!kanjuAutoplayNextPreference()) return false;
        var link = kanjuEpSibling(1);
        if (!link || !link.href) return false;
        window.location.href = link.href;
        return true;
    }
    window.kanjuNavigateNextEpisode = kanjuNavigateNextEpisode;

    /** 快捷操作菜单：对照源站 support-menu；关闭不刷新；不含投屏。 */
    function initQuickMenu(root) {
        var scope = root || document;
        var boxes = scope.querySelectorAll ? scope.querySelectorAll('[data-k-quick]') : [];
        if (!boxes.length && scope.classList && scope.classList.contains('k-quick')) boxes = [scope];
        for (var bi = 0; bi < boxes.length; bi++) {
            var box = boxes[bi];
            if (box.getAttribute('data-k-quick-bound') === '1') continue;
            box.setAttribute('data-k-quick-bound', '1');
            var menu = box.querySelector('.k-quick__menu');
            var backdrop = box.querySelector('.k-quick__backdrop');
            var openBtn = box.querySelector('[data-k-quick-open]');
            if (!menu || !openBtn) continue;

            function setOpen(on) {
                if (on) {
                    box.classList.add('is-open');
                    menu.hidden = false;
                    menu.removeAttribute('hidden');
                    if (backdrop) { backdrop.hidden = false; backdrop.removeAttribute('hidden'); }
                    openBtn.setAttribute('aria-expanded', 'true');
                    // 刷新播放/暂停文案
                    var art = kanjuArt();
                    var lab = menu.querySelector('[data-k-quick-toggle-label]');
                    if (lab) {
                        try {
                            var playing = art && art.playing;
                            lab.textContent = playing ? '暂停' : '播放';
                        } catch (e) { lab.textContent = '播放'; }
                    }
                } else {
                    box.classList.remove('is-open');
                    menu.hidden = true;
                    menu.setAttribute('hidden', '');
                    if (backdrop) { backdrop.hidden = true; backdrop.setAttribute('hidden', ''); }
                    openBtn.setAttribute('aria-expanded', 'false');
                }
            }

            openBtn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                setOpen(!box.classList.contains('is-open'));
            });

            var closers = box.querySelectorAll('[data-k-quick-close]');
            for (var ci = 0; ci < closers.length; ci++) {
                closers[ci].addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    setOpen(false);
                });
            }

            // Esc 关闭
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && box.classList.contains('is-open')) {
                    setOpen(false);
                }
            });

            menu.addEventListener('click', function (e) {
                var actEl = e.target.closest('[data-k-quick-act]');
                if (!actEl || !menu.contains(actEl)) return;
                var act = actEl.getAttribute('data-k-quick-act');
                if (!act) return;

                if (act === 'download') {
                    // 真链接，关菜单后放行
                    setOpen(false);
                    return;
                }
                e.preventDefault();
                e.stopPropagation();

                if (act === 'prev' || act === 'next') {
                    var link = kanjuEpSibling(act === 'prev' ? -1 : 1);
                    setOpen(false);
                    if (link && link.href) { window.location.href = link.href; }
                    else if (window.kanjuToast) kanjuToast(act === 'prev' ? '没有上一集' : '没有下一集');
                    return;
                }
                if (act === 'toggle') {
                    var art = kanjuArt();
                    try {
                        if (art) {
                            if (art.playing) art.pause(); else art.play();
                            var lab = menu.querySelector('[data-k-quick-toggle-label]');
                            if (lab) lab.textContent = art.playing ? '暂停' : '播放';
                        }
                    } catch (err) {}
                    return;
                }
                if (act === 'fwd30') {
                    var art2 = kanjuArt();
                    try {
                        if (art2 && typeof art2.currentTime === 'number') {
                            art2.currentTime = Math.min((art2.duration || 1e9), art2.currentTime + 30);
                        }
                    } catch (err2) {}
                    return;
                }
                if (act === 'skip-intro') {
                    setOpen(false);
                    if (typeof window.kanjuSkipIntroNow === 'function') {
                        window.kanjuSkipIntroNow().then(function (ok) {
                            if (!ok && window.kanjuToast) kanjuToast(window.__kanjuT('act_failed'));
                        });
                    }
                    return;
                }
                if (act === 'source') {
                    setOpen(false);
                    var badge = document.querySelector('[data-k-source]');
                    if (badge) badge.click();
                    else if (window.kanjuOverlay) window.kanjuOverlay.open('source');
                    return;
                }
                if (act === 'share') {
                    setOpen(false);
                    if (typeof fillShareUrl === 'function') try { fillShareUrl(); } catch (e3) {}
                    if (window.kanjuOverlay) window.kanjuOverlay.open('share');
                    return;
                }
                if (act === 'playlist') {
                    setOpen(false);
                    // data-k-open=playlist-picker 由 overlay 绑定；手动触发一次
                    if (window.kanjuOverlay) window.kanjuOverlay.open('playlist-picker');
                    return;
                }
                if (act === 'fav') {
                    // 留给 data-k-toggle=fav 的全局绑定；这里不拦冒泡给 toggle
                    // 但上面已经 preventDefault——手动点一下同页 fav 钮
                    setOpen(false);
                    var favBtn = document.querySelector('.k-watch__tools [data-k-toggle="fav"]');
                    if (favBtn) favBtn.click();
                    return;
                }
                if (act === 'episodes') {
                    setOpen(false);
                    var aside = document.querySelector('.k-aside');
                    if (aside) {
                        if (typeof asideRemoveExtraPanels === 'function') asideRemoveExtraPanels(aside);
                        aside.removeAttribute('data-k-panel');
                        var epsTab = aside.querySelector('[data-k-eps-tab]');
                        if (epsTab) {
                            var nav = aside.querySelector('.k-aside__tabs');
                            if (nav) {
                                var all = nav.querySelectorAll('a');
                                for (var j = 0; j < all.length; j++) all[j].removeAttribute('aria-current');
                            }
                            epsTab.setAttribute('aria-current', 'page');
                        }
                        // 翻回简介面
                        var flip = aside.querySelector('[data-k-flip]');
                        if (flip) flip.removeAttribute('data-flipped');
                        var grid = document.querySelector('[data-k-eps-grid]');
                        if (grid) try { grid.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
                    }
                    return;
                }
            });
        }

        // 简介动作行：换源 / 分享（片单走 data-k-open，下载是链接）
        var blurbActs = (scope.querySelectorAll ? scope.querySelectorAll('.k-blurb__act[data-k-quick-act]') : []);
        for (var ai = 0; ai < blurbActs.length; ai++) {
            if (blurbActs[ai].getAttribute('data-k-blurb-act-bound') === '1') continue;
            blurbActs[ai].setAttribute('data-k-blurb-act-bound', '1');
            blurbActs[ai].addEventListener('click', function (e) {
                var act = this.getAttribute('data-k-quick-act');
                if (act === 'download' || act === 'playlist') return; // 链接 / overlay 自绑
                e.preventDefault();
                e.stopPropagation();
                if (act === 'source') {
                    var badge = document.querySelector('[data-k-source]');
                    if (badge) badge.click();
                    else if (window.kanjuOverlay) window.kanjuOverlay.open('source');
                    return;
                }
                if (act === 'share') {
                    if (typeof fillShareUrl === 'function') try { fillShareUrl(); } catch (err) {}
                    if (window.kanjuOverlay) window.kanjuOverlay.open('share');
                }
            });
        }
    }

    /** 侧栏简介/详情：摘要点开切到 .k-info，返回切回选集。幂等。 */
    function initInfoPanel(root) {
        var scope = root || document;
        var aside = scope.querySelector ? scope.querySelector('.k-aside') : null;
        if (!aside && scope.classList && scope.classList.contains('k-aside')) aside = scope;
        if (!aside) aside = document.querySelector('.k-aside');
        if (!aside || aside.getAttribute('data-k-info-bound') === '1') return;
        var info = aside.querySelector('[data-k-info]');
        if (!info) return;
        aside.setAttribute('data-k-info-bound', '1');

        function openInfo(e) {
            if (e) e.preventDefault();
            if (typeof asideRemoveExtraPanels === 'function') asideRemoveExtraPanels(aside);
            else {
                var cast = aside.querySelector('[data-k-cast-panel]');
                if (cast) { cast.hidden = true; cast.setAttribute('hidden', ''); }
            }
            // 打开详情前先翻到简介面，避免广告面叠层
            var flip = aside.querySelector('[data-k-flip]');
            if (flip) flip.removeAttribute('data-flipped');
            aside.setAttribute('data-k-panel', 'info');
            info.hidden = false;
            info.removeAttribute('hidden');
            try { info.scrollIntoView({ block: 'nearest' }); } catch (err) { /* ignore */ }
        }
        function closeInfo(e) {
            if (e) e.preventDefault();
            aside.removeAttribute('data-k-panel');
            info.hidden = true;
            info.setAttribute('hidden', '');
            // 返回选集：保持简介面（不自动翻回广告），清理叠层
            var flip = aside.querySelector('[data-k-flip]');
            if (flip) flip.removeAttribute('data-flipped');
        }

        var opens = aside.querySelectorAll('[data-k-info-open]');
        for (var i = 0; i < opens.length; i++) {
            opens[i].addEventListener('click', openInfo);
        }
        var closes = aside.querySelectorAll('[data-k-info-close]');
        for (var j = 0; j < closes.length; j++) {
            closes[j].addEventListener('click', closeInfo);
        }
    }

    /** 「展开选集 / 收起」：移动默认 1 行、桌面默认 4 行；点按钮 toggle data-expanded。 */
    function initEpsExpand(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-eps-expand]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var g = document.querySelector('[data-k-eps-grid]');
                if (!g) return;
                var open = g.hasAttribute('data-expanded');
                if (open) g.removeAttribute('data-expanded'); else g.setAttribute('data-expanded', '1');
                var lab = this.getAttribute('data-k-label-expand') || '展开选集';
                var col = this.getAttribute('data-k-label-collapse') || '收起选集';
                var labelEl = this.querySelector('[data-k-eps-expand-label]');
                if (labelEl) labelEl.textContent = open ? lab : col;
                else this.childNodes[0] && (this.childNodes[0].textContent = (open ? lab : col));
                this.setAttribute('aria-expanded', open ? 'false' : 'true');
                this.classList.toggle('is-expanded', !open);
            });
        }
        // 「最近更新」：展开并滚到最后一集
        var latests = scope.querySelectorAll('[data-k-eps-latest]:not([data-k-bound])');
        for (var j = 0; j < latests.length; j++) {
            latests[j].setAttribute('data-k-bound', '1');
            latests[j].addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var g = document.querySelector('[data-k-eps-grid]');
                if (!g) return;
                g.setAttribute('data-expanded', '1');
                var expandBtn = document.querySelector('[data-k-eps-expand]');
                if (expandBtn) {
                    var col = expandBtn.getAttribute('data-k-label-collapse') || '收起选集';
                    var labelEl = expandBtn.querySelector('[data-k-eps-expand-label]');
                    if (labelEl) labelEl.textContent = col;
                    expandBtn.setAttribute('aria-expanded', 'true');
                    expandBtn.classList.add('is-expanded');
                }
                var items = g.querySelectorAll('a.k-eps__item, a');
                var last = items.length ? items[items.length - 1] : null;
                if (last) try { last.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (ex) {}
            });
        }
    }

    /** 提示页的「重新读取」：就地刷新。加钩子时若不接线就是个死按钮（踩过几次）。 */
    /** 可靠返回：有可回退的站内历史则 back；否则走 href。
     * history.length>1 仍可能是同页重复状态（如播放 failover 后 htmx 快照），
     * 短超时后若 URL 没变，改走上一有效页或 href，避免「点了像没返回」。 */
    function safeBackFallback(el) {
        var href = el.getAttribute('href') || '/';
        if (!href || href === '#' || href.indexOf('javascript:') === 0) return '/';
        return href;
    }

    function kanjuPlayVodId(pathname) {
        var m = String(pathname || '').match(/^\/play\/(\d+)/);
        return m ? m[1] : '';
    }

    function isKanjuPlayPath(pathname) {
        return !!kanjuPlayVodId(pathname);
    }

    function previousInSiteUrl() {
        var here = location.pathname + location.search;
        var onPlay = isKanjuPlayPath(location.pathname);
        var curVod = onPlay ? kanjuPlayVodId(location.pathname) : '';
        try {
            if (window.navigation && typeof navigation.entries === 'function') {
                var entries = navigation.entries();
                var cur = navigation.currentEntry;
                var idx = cur ? cur.index : -1;
                for (var i = idx - 1; i >= 0; i--) {
                    if (!entries[i]) continue;
                    var u = new URL(entries[i].url, location.href);
                    if ((u.protocol !== 'http:' && u.protocol !== 'https:') || u.origin !== location.origin) continue;
                    var there = u.pathname + u.search;
                    if (there === here) continue;
                    if (onPlay && curVod && kanjuPlayVodId(u.pathname) === curVod) continue;
                    return u.href;
                }
                return null;
            }
        } catch (err) {}
        // 无 Navigation API 时：新标签直达通常是 about:blank + 本页（length 为 2），不能 history.back()。
        if (history.length <= 2) return null;
        if (!document.referrer) return null;
        try {
            var r = new URL(document.referrer);
            if (r.origin !== location.origin) return null;
            if ((r.pathname + r.search) === here) return null;
            return r.href;
        } catch (err2) {}
        return null;
    }

    function initSafeBack(root) {
        var scope = root || document;
        var els = scope.querySelectorAll('[data-k-safe-back]:not([data-k-bound])');
        for (var i = 0; i < els.length; i++) {
            els[i].setAttribute('data-k-bound', '1');
            els[i].addEventListener('click', function (e) {
                var el = e.currentTarget;
                var fallback = safeBackFallback(el);
                var prev = previousInSiteUrl();
                if (isKanjuPlayPath(location.pathname)) {
                    e.preventDefault();
                    e.stopPropagation();
                    var leave = fallback;
                    if (prev) {
                        try {
                            var pu = new URL(prev, location.href);
                            if (!isKanjuPlayPath(pu.pathname)) leave = prev;
                        } catch (exLeave) { /* keep fallback */ }
                    }
                    location.assign(leave);
                    return;
                }
                if (!prev) {
                    if ((el.getAttribute('href') || '').indexOf('javascript:') === 0) {
                        e.preventDefault();
                        e.stopPropagation();
                        location.assign(fallback);
                    }
                    return;
                }
                e.preventDefault();
                e.stopPropagation();
                var start = location.pathname + location.search;
                var done = false;
                var finish = function () {
                    if (done) return;
                    done = true;
                    var stuck = location.pathname + location.search === start
                        || location.href === 'about:blank'
                        || location.protocol === 'about:';
                    if (!stuck) return;
                    location.assign(prev || fallback);
                };
                var tid = setTimeout(finish, 250);
                window.addEventListener('popstate', function onPop() {
                    window.removeEventListener('popstate', onPop);
                    clearTimeout(tid);
                    setTimeout(finish, 0);
                });
                history.back();
            });
        }
    }

    function initReload(root) {
        var scope = root || document;
        var btns = scope.querySelectorAll('[data-k-reload]:not([data-k-bound])');
        for (var i = 0; i < btns.length; i++) {
            btns[i].setAttribute('data-k-bound', '1');
            btns[i].addEventListener('click', function () { window.location.reload(); });
        }
    }

    function onReady(fn) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', fn);
        } else {
            fn();
        }
    }

    // 地址提醒要等 overlay.js 就绪：deferred 脚本执行时 readyState 已是 interactive，
    // 所以 onReady 会**立即**执行（此时 overlay.js 还没跑、window.kanjuOverlay 还没建）。
    // DOMContentLoaded 在**所有** deferred 脚本之后才触发，挂它才稳（实测踩过：弹层不出）。
    document.addEventListener('click', rememberAuthNextFromClick, true);

    document.addEventListener('DOMContentLoaded', function () {
        maybeShowAddressReminder();
        maybeOpenAutoOverlay();
        maybeOpenAuthGate();
        maybeOpenInviteRegister();
    });

    onReady(function () {
        // 恢复侧栏折叠（head 内联只做了标记，这里落到 #k-shell；defer 脚本先于首帧渲染）
        if (document.documentElement.getAttribute('data-rail-collapsed-init') === '1') {
            var shell0 = document.getElementById('k-shell');
            if (shell0) shell0.setAttribute('data-rail-collapsed', '1');
        }
        if (!window.__kanjuBearer) {
            var tok0 = getMacUserToken();
            if (tok0) window.__kanjuBearer = tok0;
        }
        // localStorage 有 token 时同步脚本 Cookie，避免仅内存/LS 登录后会员页 302 闸门。
        if (window.__kanjuBearer && !cookieGet(MAC_TOKEN_KEY)) {
            setMacUserToken(window.__kanjuBearer, 30 * 86400);
        }
        // 须先于 initTheme：壳不完整时后续 init 可能抛错，播放页返回键不能再漏绑。
        initSafeBack(document);
        initTheme(document);
        bootstrapAuthFromCookie();
        trackPageView();

        // htmx 未加载时到此为止（降级为普通整页跳转）
        if (!window.htmx) return;

        // htmx 4 的事件名是**冒号分隔**的（htmx 3 是驼峰）。
        // 两套都监听：实际生效的是 htmx 4 的 `htmx:after:swap`（实测：只写 afterSwap 完全不触发）。
        var EV_SWAP = ['htmx:after:swap', 'htmx:afterSwap'];
        var EV_ERR = ['htmx:response:error', 'htmx:responseError'];

        // 换入新内容后：先 ensure 路由包，再重初始化 + 上报；壳层节点不动（2.9）
        EV_SWAP.forEach(function (name) {
        document.body.addEventListener(name, function (evt) {
            var target = evt.detail && evt.detail.target;
            function afterAssets() {
                setDrawer(false);   // 换页后收起抽屉，否则新页面被侧栏盖住
                syncShellLayout(target);
                maybeShowAddressReminder();
                maybeOpenAutoOverlay();
                maybeOpenAuthGate();
                maybeOpenInviteRegister();
                initTheme(target || document);
                trackPageView();
                // 标题由 htmx 合并 head 处理；这里兜底确保与文档标题一致
                var t = document.querySelector('.k-page__bar-title, .k-watch__title, h1.k-hero__title');
                if (t && document.title.indexOf(t.textContent.trim()) === -1) {
                    document.title = t.textContent.trim() + ' - ' + (window.__kanjuSiteName || document.title);
                }
            }
            if (window.KanjuAssets && typeof window.KanjuAssets.ensureForLocation === 'function') {
                window.KanjuAssets.ensureForLocation().then(afterAssets).catch(afterAssets);
            } else {
                afterAssets();
            }
        });

        });

        // 导航失败（4xx/5xx）时提示，避免"点了没反应"
        EV_ERR.forEach(function (name) {
            document.body.addEventListener(name, function () {
                window.dispatchEvent(new CustomEvent('kanju:naverror'));
            });
        });
    });
})();

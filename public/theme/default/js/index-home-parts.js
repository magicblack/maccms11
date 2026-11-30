// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function ($) {
    'use strict';
    if (!$) {
        return;
    }

    
    var API_MAP = {
        banner: 'vod/get_banner',
        homeMenu: 'type/get_nav_types',
        homeTypes: 'vod/get_latest_by_type',
        manga: 'manga/get_latest',
        art: 'art/get_latest',
        actor: 'actor/get_recommend',
        topic: 'topic/get_recommend',
        rank: 'vod/get_rank',
        links: 'link/get_list',
        live: 'live/get_list'
    };

    var loaded = {};
    var loading = {};
    var coolDown = {};
    var FAIL_COOLDOWN_MS = 1600;
    var MAX_PARALLEL_REQUESTS = 1;
    var queue = [];
    var queueActiveCount = 0;
    var enqueued = {};
    var REFRESH_PAGE_SPAN = 6;

    function escHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function coverSubOn() {
        var M = window.MacHomeCardRender;
        if (M && typeof M.coverSubOn === 'function') {
            return M.coverSubOn();
        }
        return true;
    }

    
    function buildTodayNewMetaHtml(rawCount) {
        var c = parseInt(rawCount, 10);
        if (isNaN(c) || c <= 0) {
            return '';
        }
        return '<span class="hu-section-today-new" role="status" aria-live="polite">'
            + '<span class="hu-section-today-new__label" data-lang="string_home_today_new">' + _L('string_home_today_new', '最近更新') + '</span>'
            + '<span class="hu-section-today-new__badge">' + escHtml(String(c)) + '</span>'
            + '</span>';
    }

    function syncTodayNewInSectionHead($head, rawCount) {
        if (!$head || !$head.length) {
            return;
        }
        $head.find('.hu-section-today-new').remove();
        var html = buildTodayNewMetaHtml(rawCount);
        if (html) {
            $head.find('h2').first().after(html);
        }
    }

    

    function apiPreparedPic(raw) {
        return String(raw == null ? '' : raw).trim();
    }

    
    function livePicUrl(raw) {
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.normalizePicUrl === 'function') {
            return window.MacCatalogMedia.normalizePicUrl(raw);
        }
        return apiPreparedPic(raw);
    }

    function parseJsonById(id, fallback) {
        var el = document.getElementById(id);
        if (!el) {
            return fallback;
        }
        try {
            var parsed = JSON.parse(el.textContent || el.innerText || 'null');
            return parsed == null ? fallback : parsed;
        } catch (e) {
            return fallback;
        }
    }

    function getApiBase() {
        var $cfg = $('#js-home-api-config');
        var base = ($cfg.data('apiBase') || '').toString();
        if (!base) {
            base = String((window.maccms && maccms.path) || '').replace(/\/+$/, '') + '/api.php';
        }
        return base.replace(/\/+$/, '');
    }

    function makeApiUrl(action) {
        return getApiBase() + '/' + String(action || '').replace(/^\/+/, '');
    }

    function siteBase() {
        return (((window.maccms && maccms.path) || '/').toString()).replace(/\/+$/, '');
    }

    function buildDetailUrl(module, id) {
        var n = parseInt(id, 10) || 0;
        if (n <= 0) {
            return '#';
        }
        var base = siteBase();
        return (base ? base + '/' : '/') + 'index.php/' + module + '/detail/id/' + n + '.html';
    }

    function buildPlayUrl(module, id, sid, nid) {
        var n = parseInt(id, 10) || 0;
        if (n <= 0) {
            return '#';
        }
        var s = parseInt(sid, 10) || 1;
        var nd = parseInt(nid, 10) || 1;
        var base = siteBase();
        return (base ? base + '/' : '/') + 'index.php/' + module + '/play/id/' + n + '/sid/' + s + '/nid/' + nd + '.html';
    }

    function buildLivePlayUrl(id) {
        var n = parseInt(id, 10) || 0;
        if (n <= 0) {
            return '#';
        }
        var base = siteBase();
        return (base ? base + '/' : '/') + 'index.php/live/play/id/' + n + '.html';
    }

    function homeVodPlaylinkOn() {
        if (typeof window.maccms !== 'undefined' && Object.prototype.hasOwnProperty.call(maccms, 'vodPlaylink')) {
            return maccms.vodPlaylink === true || maccms.vodPlaylink === 1 || String(maccms.vodPlaylink) === '1';
        }
        var el = document.getElementById('js-home-api-config');
        if (!el) {
            return false;
        }
        return String(el.getAttribute('data-vod-playlink') || '') === '1';
    }

    
    function homeVodCardHref(item) {
        item = item || {};
        var id = item.vod_id != null ? item.vod_id : item.id;
        if (homeVodPlaylinkOn()) {
            var sid = item.sid != null ? item.sid : 1;
            return buildPlayUrl('vod', id, sid, 1);
        }
        return item.vod_link || buildDetailUrl('vod', id);
    }

    function triggerLazyLoad($scope) {
        var el = $scope && $scope[0] ? $scope[0] : document;
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.triggerLazyload === 'function') {
            window.MacCatalogMedia.triggerLazyload(el);
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(function () {
                    window.MacCatalogMedia.triggerLazyload(el);
                    try {
                        $(window).trigger('scroll');
                    } catch (e0) {  }
                });
            }
            return;
        }
        if (typeof window.macVanillaLazyUpdate === 'function') {
            window.macVanillaLazyUpdate();
            try {
                $(window).trigger('scroll');
            } catch (e1) {  }
            return;
        }
        var $targets = $scope.find('.lazyload');
        if ($targets.length === 0) {
            return;
        }
        if ($.fn && typeof $.fn.lazyload === 'function') {
            $targets.lazyload({
                effect: 'fadeIn',
                threshold: 200,
                failurelimit: 20,
                placeholder: (typeof maccms !== 'undefined' ? maccms.lazyImg : '')
            });
            $(window).trigger('scroll');
            return;
        }
        if (window.tplconfig && tplconfig.images && typeof tplconfig.images.lazyload === 'function') {
            tplconfig.images.lazyload();
            setTimeout(function () {
                $(window).trigger('scroll');
            }, 80);
        }
    }

    function apiGet(action, params) {
        return $.getJSON(makeApiUrl(action), params || {});
    }

    
    function getHomeNotemptyInnerHtml() {
        var el = document.getElementById('js-home-notempty-tpl');
        if (el) {
            var raw = el.innerHTML || '';
            if (String(raw).replace(/\s/g, '') !== '') {
                return raw;
            }
        }
        return '<div class="no-data"><div class="nodata-img"></div><p class="nodata-txt" data-lang="string_zwnr">' + _L('ui_d627754e79', '暂无内容~~') + '</p></div>';
    }

    function emptyListItemHtml(extraClass) {
        var cls = 'home-csr-empty ' + String(extraClass || 'vodlist_item');
        return '<li class="' + escHtml(cls.trim()) + '">' + getHomeNotemptyInnerHtml() + '</li>';
    }

    function buildSkeletonHtml(section, $el) {
        if (section === 'home-banner') {
            return '<li class="home-skeleton-banner-item swiper-slide"></li><li class="home-skeleton-banner-item swiper-slide"></li><li class="home-skeleton-banner-item swiper-slide"></li>';
        }
        if (section === 'home-menu') {
            return '<li class="home-skeleton-menu-item"></li><li class="home-skeleton-menu-item"></li><li class="home-skeleton-menu-item"></li><li class="home-skeleton-menu-item"></li><li class="home-skeleton-menu-item"></li>';
        }
        if (section === 'home-types') {
            var count = parseInt($el.data('skeletonCount'), 10) || 2;
            var blockHtml = '';
            for (var i = 0; i < count; i++) {
                blockHtml += '<div class="home-skeleton-type-box"><div class="home-skeleton-line w220"></div><div class="home-skeleton-grid">';
                for (var j = 0; j < 6; j++) {
                    blockHtml += '<div class="home-skeleton-card"><div class="thumb"></div><div class="line w90"></div><div class="line w70"></div></div>';
                }
                blockHtml += '</div></div>';
            }
            return blockHtml;
        }
        if (section === 'home-rank') {
            var rankHtml = '';
            for (var k = 0; k < 3; k++) {
                rankHtml += '<div class="home-skeleton-rank-box"><div class="home-skeleton-line w140"></div><div class="home-skeleton-line w200"></div><div class="home-skeleton-line w180"></div><div class="home-skeleton-line w160"></div></div>';
            }
            return rankHtml;
        }
        if (section === 'friend-links') {
            return '<li class="home-skeleton-link-item"></li><li class="home-skeleton-link-item"></li><li class="home-skeleton-link-item"></li><li class="home-skeleton-link-item"></li><li class="home-skeleton-link-item"></li>';
        }
        
        var cardCount = parseInt($el.data('num'), 10) || 6;
        var html = '';
        for (var m = 0; m < Math.min(cardCount, 8); m++) {
            html += '<li class="home-skeleton-card"><div class="thumb"></div><div class="line w90"></div><div class="line w70"></div></li>';
        }
        return html;
    }

    function applySkeleton($el) {
        if (!$el || !$el.length) {
            return;
        }
        var section = String($el.data('section') || '');
        if (section === 'home-banner') {
            return;
        }
        if (!section || $el.data('skeletonApplied') === 1) {
            return;
        }
        $el.addClass('home-skeleton');
        
        if ($.trim($el.html()) === '') {
            $el.html(buildSkeletonHtml(section, $el));
        }
        $el.data('skeletonApplied', 1);
    }

    function clearSkeleton($el) {
        if (!$el || !$el.length) {
            return;
        }
        $el.removeClass('home-skeleton');
    }

    function canLoad(key) {
        if (loaded[key] || loading[key]) {
            return false;
        }
        var now = Date.now();
        if (coolDown[key] && (now - coolDown[key] < FAIL_COOLDOWN_MS)) {
            return false;
        }
        loading[key] = true;
        coolDown[key] = now;
        return true;
    }

    function doneLoad(key, ok) {
        loading[key] = false;
        if (ok) {
            loaded[key] = true;
        }
    }

    
    function refreshStepNum($el) {
        var section = String($el.data('section') || '');
        var fromAttr = parseInt($el.attr('data-num'), 10);
        if (!isNaN(fromAttr) && fromAttr > 0) {
            return fromAttr;
        }
        var fromData = parseInt($el.data('num'), 10);
        if (!isNaN(fromData) && fromData > 0) {
            return fromData;
        }
        if (section === 'home-types') {
            return 12;
        }
        if (section === 'home-actor') {
            return 8;
        }
        if (section === 'home-topic') {
            return 5;
        }
        if (section === 'friend-links') {
            var lim = parseInt($el.attr('data-limit'), 10);
            if (!isNaN(lim) && lim > 0) {
                return lim;
            }
            var lim2 = parseInt($el.data('limit'), 10);
            if (!isNaN(lim2) && lim2 > 0) {
                return lim2;
            }
            return 50;
        }
        return 6;
    }

    function readStart($el) {
        var s = parseInt($el.attr('data-start'), 10);
        if (!isNaN(s)) {
            return s;
        }
        return parseInt($el.data('start'), 10) || 0;
    }

    function nextStart($el) {
        var num = refreshStepNum($el);
        var current = readStart($el);
        var next = current + num;
        var max = num * REFRESH_PAGE_SPAN;
        if (next >= max) {
            next = 0;
        }
        $el.attr('data-start', next).data('start', next);
        return next;
    }

    // 懒加载占位图 URL（不含 style 包装，供 <img src> 使用）
    function lazyPlaceholderUrl() {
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
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.normalizePicUrl === 'function') {
            raw = window.MacCatalogMedia.normalizePicUrl(raw);
        }
        return raw || '';
    }

    function lazyThumbPlaceholderAttr() {
        if (window.MacHomeCardRender && typeof window.MacHomeCardRender.lazyBgPlaceholderAttr === 'function') {
            return window.MacHomeCardRender.lazyBgPlaceholderAttr();
        }
        var u = lazyPlaceholderUrl();
        if (!u) {
            return '';
        }
        return ' style="background-image:url(\'' + u.replace(/'/g, '\\\'') + '\')"';
    }

    function renderVodList(items) {
        if (!items || items.length === 0) {
            return emptyListItemHtml('vodlist_item');
        }
        var ph = lazyThumbPlaceholderAttr();
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            var link = homeVodCardHref(item);
            var subText = String(item.vod_sub || '').trim();
            var picVod = apiPreparedPic(item.vod_pic || '');
            html += '<li class="vodlist_item num_' + (i + 1) + '">';
            html += '<a class="vodlist_thumb lazyload" href="' + escHtml(link) + '" title="' + escHtml(item.vod_name || '') + '" data-original="' + escHtml(picVod) + '"' + ph + '>';
            html += window.MacHomeCardRender.renderTopRightBadge(item, 'vod');
            html += window.MacHomeCardRender.renderBottomRightBadge(item, 'vod');
            html += '</a>';
            html += '<div class="vodlist_titbox">';
            html += '<p class="vodlist_title"><a href="' + escHtml(link) + '" title="' + escHtml(item.vod_name || '') + '">' + escHtml(item.vod_name || '') + '</a></p>';
            if (subText && coverSubOn()) {
                html += '<p class="vodlist_sub">' + escHtml(subText) + '</p>';
            }
            html += '</div>';
            var overlayItem = $.extend({}, item, { vod_link: link });
            html += window.MacHomeCardRender.renderVodInfoOverlay(overlayItem, i);
            html += '</li>';
        }
        return html;
    }

    function renderMangaList(items) {
        if (!items || items.length === 0) {
            return emptyListItemHtml('vodlist_item');
        }
        var ph = lazyThumbPlaceholderAttr();
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            html += '<li class="vodlist_item num_' + (i + 1) + '">';
            var mangaLink = item.manga_link || buildDetailUrl('manga', item.manga_id || item.id);
            html += '<a class="vodlist_thumb lazyload" href="' + escHtml(mangaLink) + '" title="' + escHtml(item.manga_name || '') + '" data-original="' + escHtml(apiPreparedPic(item.manga_pic || '')) + '"' + ph + '>';
            html += window.MacHomeCardRender.renderTopRightBadge(item, 'manga');
            html += window.MacHomeCardRender.renderBottomRightBadge(item, 'manga');
            html += '</a>';
            html += '<div class="vodlist_titbox">';
            html += '<p class="vodlist_title"><a href="' + escHtml(mangaLink) + '" title="' + escHtml(item.manga_name || '') + '">' + escHtml(item.manga_name || '') + '</a></p>';
            if (coverSubOn()) {
                html += '<p class="vodlist_sub">' + escHtml(item.manga_remarks || _L('string_lianzai', '连载中')) + '</p>';
            }
            html += '</div></li>';
        }
        return html;
    }

    function renderArtList(items) {
        if (!items || items.length === 0) {
            return emptyListItemHtml('vodlist_item');
        }
        var ph = lazyThumbPlaceholderAttr();
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            var link = item.art_link || buildDetailUrl('art', item.art_id || item.id);
            var artAuthor = item.art_actor || item.art_author || '';
            html += '<li class="vodlist_item num_' + (i + 1) + ' zixun">';
            html += '<a class="vodlist_thumb zixun_img lazyload" href="' + escHtml(link) + '" data-original="' + escHtml(apiPreparedPic(item.art_pic || '')) + '"' + ph + '>';
            html += window.MacHomeCardRender.renderTopRightBadge(item, 'art');
            html += window.MacHomeCardRender.renderBottomRightBadge(item, 'art');
            html += '</a>';
            html += '<h5 class="show-pc"><a href="' + escHtml(link) + '" title="' + escHtml(item.art_name || '') + '">' + escHtml(item.art_name || '') + '</a></h5>';
            if (coverSubOn()) {
                html += '<p class="actor show-pc">' + escHtml(artAuthor) + '</p>';
            }
            html += '<div class="vodlist_titbox show-mobile">';
            html += '<p class="vodlist_title"><a href="' + escHtml(link) + '">' + escHtml(item.art_name || '') + '</a></p>';
            if (coverSubOn()) {
                html += '<p class="vodlist_sub">' + escHtml(artAuthor) + '</p>';
            }
            html += '</div></li>';
        }
        return html;
    }

    function renderLiveList(items) {
        if (!items || items.length === 0) {
            return emptyListItemHtml('vodlist_item');
        }
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            var link = buildLivePlayUrl(item.live_id || item.id);
            var sub = (item.live_sub && String(item.live_sub).trim()) ? item.live_sub : (item.cate_name || _L('js_7bbe8e2fc7', '直播'));
            html += '<li class="vodlist_item num_' + (i + 1) + '">';
            // 直播封面按原始比例完整展示：img 自然高度，不用比例盒子裁切
            html += '<a class="vodlist_thumb live-natural" href="' + escHtml(link) + '" title="' + escHtml(item.live_name || '') + '">';
            html += '<img class="lazyload" src="' + escHtml(lazyPlaceholderUrl()) + '" data-original="' + escHtml(livePicUrl(item.live_pic || '')) + '" alt="">';
            html += '<span class="live-home-badge" data-lang="live/now_playing">' + _L('live/now_playing', '正在播放') + '</span>';
            html += '</a>';
            html += '<div class="vodlist_titbox">';
            html += '<p class="vodlist_title"><a href="' + escHtml(link) + '" title="' + escHtml(item.live_name || '') + '">' + escHtml(item.live_name || '') + '</a></p>';
            if (coverSubOn()) {
                html += '<p class="vodlist_sub">' + escHtml(sub) + '</p>';
            }
            html += '</div></li>';
        }
        return html;
    }

    function renderActorList(items) {
        if (!items || items.length === 0) {
            return emptyListItemHtml('topiclist_item');
        }
        var ph = lazyThumbPlaceholderAttr();
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            html += '<li class="topiclist_item num_' + (i + 1) + '">';
            var actorLink = item.actor_link || buildDetailUrl('actor', item.actor_id || item.id);
            html += '<a class="topiclist_thumb lazyload" href="' + escHtml(actorLink) + '" data-original="' + escHtml(apiPreparedPic(item.actor_pic || '')) + '"' + ph + '></a>';
            html += '<a href="' + escHtml(actorLink) + '"><p>' + escHtml(item.actor_name || '') + '</p></a>';
            html += '</li>';
        }
        return html;
    }

    function topicHomeR1Subline(item) {
        item = item || {};
        var s = String(item.topic_sub || '').replace(/\s+/g, ' ').trim();
        if (s) {
            return s;
        }
        var h = parseInt(item.topic_hits, 10);
        if (!isNaN(h) && h > 0) {
            if (h >= 10000) {
                if (!/^zh/i.test(document.documentElement.getAttribute('lang') || 'zh')) {
                    return _L('js_views_count', '{n}次浏览', {n: (Math.round(h / 100) / 10) + 'K'});
                }
                return _L('js_views_wan', '{n}万人浏览', {n: (Math.round((h / 10000) * 10) / 10).toFixed(1)});
            }
            return _L('js_views_count', '{n}次浏览', {n: h});
        }
        return '';
    }

    
    function homeTopicRecommendIdsParam() {
        var cells = parseJsonById('js-home-topic-cards-json', []);
        var parts = [];
        for (var i = 0; i < 5; i++) {
            var c = (cells[i] && typeof cells[i] === 'object') ? cells[i] : {};
            var tid = parseInt(c.topic_id, 10);
            if (isNaN(tid) || tid < 0) {
                tid = 0;
            }
            parts.push(tid > 0 ? String(tid) : '0');
        }
        return parts.join(',');
    }

    function topicRowIsEmpty(item) {
        item = item || {};
        if (item.topic_empty === 1 || item.topic_empty === '1' || item.topic_empty === true) {
            return true;
        }
        return false;
    }

    
    function homeTopicTangramViewportNarrow() {
        if (typeof window === 'undefined' || !window.matchMedia) {
            return false;
        }
        return window.matchMedia('(max-width:820px)').matches;
    }

    function renderTopicList(items) {
        if (!items || items.length === 0) {
            return emptyListItemHtml('topiclist_item');
        }
        var cellsCfg = parseJsonById('js-home-topic-cards-json', []);
        var slots = ['tl', 'tr', 'bl', 'bm', 'br'];
        var rows = items.slice(0, 5);
        var html = '';
        for (var i = 0; i < rows.length; i++) {
            var item = rows[i] || {};
            var slot = slots[i];
            var cell = (cellsCfg[i] && typeof cellsCfg[i] === 'object') ? cellsCfg[i] : {};
            var cfgTitle = String(cell.title == null ? '' : cell.title).replace(/\s+/g, ' ').trim();
            var cfgSub = String(cell.sub == null ? '' : cell.sub).replace(/\s+/g, ' ').trim();
            var isPh = topicRowIsEmpty(item);
            var topicName = String(item.topic_name || '');
            var displayTitle = isPh ? (cfgTitle || _L('string_topic_feed_empty', '暂无专题')) : (cfgTitle || topicName);
            html += '<li class="topiclist_item tangram-cell tangram-cell--' + slot + ' num_' + (i + 1) + (isPh ? ' is-topic-placeholder' : '') + '">';
            if (isPh) {
                html += '<span class="topiclist_thumb tangram-tile home-topic-tile--placeholder" tabindex="-1" aria-disabled="true" role="img" aria-label="' + escHtml(displayTitle) + '">';
            } else {
                html += '<a class="topiclist_thumb tangram-tile" href="' + escHtml(item.topic_link || '#') + '" title="' + escHtml(displayTitle) + '">';
            }
            if (slot === 'tl') {
                html += '<span class="home-topic-deco" aria-hidden="true"></span>';
            }
            var nameEsc = escHtml(displayTitle);
            if (i < 2) {
                var subRaw = '';
                if (slot !== 'tr') {
                    subRaw = isPh ? cfgSub : (cfgSub || topicHomeR1Subline(item));
                }
                var subBlock = subRaw ? '<span class="home-topic-r1-sub">' + escHtml(subRaw) + '</span>' : '';
                
                var sub2Raw = (!isPh && slot === 'tr') ? (cfgSub || _L('js_ddbdcc6785', '分享与发现')) : '';
                var sub2Block = sub2Raw ? '<span class="home-topic-r1-sub2">' + escHtml(sub2Raw) + '</span>' : '';
                html += '<span class="pic_text text_right home-topic-r1-pic"><span class="home-topic-r1-stack"><span class="home-topic-top-line"><span class="home-topic-top-line__text">' + nameEsc + '</span>' + (isPh ? '' : '<span class="home-topic-arrow-inline" aria-hidden="true"></span>') + '</span>' + subBlock + sub2Block + '</span></span>';
            } else {
                
                var r2Sub = cfgSub;
                if (isPh && !r2Sub) {
                    r2Sub = '—';
                }
                var r2TopicStr = isPh ? String(displayTitle) : (String(topicName || '').trim() || String(displayTitle));
                var r2TopicEsc = escHtml(r2TopicStr);
                var r2RankText = cfgTitle;
                var rankSpan = r2RankText ? '<span class="home-topic-r2-rank">' + escHtml(r2RankText) + '</span>' : '';
                var subHtml = r2Sub ? '<span class="home-topic-r2-sub">' + escHtml(r2Sub) + '</span>' : '';
                var ic = '<span class="home-topic-inline-ic" aria-hidden="true"></span>';
                if (homeTopicTangramViewportNarrow()) {
                    html += '<span class="pic_text text_right home-topic-r2-pic"><span class="home-topic-r2-cluster home-topic-r2-cluster--narrow"><span class="pic_bg"><span class="home-topic-r2-head">' + ic + '<span class="home-topic-r2-topic">' + r2TopicEsc + '</span>' + rankSpan + '</span>' + subHtml + '</span></span></span>';
                } else {
                    html += '<span class="pic_text text_right home-topic-r2-pic"><span class="home-topic-r2-cluster home-topic-r2-cluster--wide">' + ic + '<span class="pic_bg"><span class="home-topic-r2-topic">' + r2TopicEsc + '</span>' + rankSpan + subHtml + '</span></span></span>';
                }
            }
            html += isPh ? '</span>' : '</a>';
            html += '</li>';
        }
        return html;
    }

    function renderBannerList(items, ads) {
        var adRows = Array.isArray(ads) ? ads : [];
        if (!items || items.length === 0) {
            return '<li class="balist_item swiper-slide home-banner-empty"><div class="banstem_empty_slot">' + getHomeNotemptyInnerHtml() + '</div></li>';
        }
        var html = '';
        var adIdx = 0;
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            var link = homeVodPlaylinkOn() ? homeVodCardHref(item) : (item.vod_link || '#');
            var desc = item.vod_blurb || item.vod_sub || item.vod_remarks || "<span data-lang='string_no_have'>" + _L('no_string_vod_jj', '暂无简介') + "</span>";
            html += '<li class="balist_item swiper-slide">';
            html += '<div class="balist_thumb swiper-lazy" title="' + escHtml(item.vod_name || '') + '" data-background="' + escHtml(item.vod_pic || '') + '">';
            html += '<a class="banstem_full_link" href="' + escHtml(link) + '" aria-label="' + escHtml(item.vod_name || '') + '"></a>';
            html += '<div class="banstem_info">';
            html += '<div class="banstem_scoreline"><span class="banstem_star">★</span><span class="banstem_score_num">' + escHtml(item.vod_score || '7.0') + '</span></div>';
            html += '<h2 class="banstem_title">' + escHtml(item.vod_name || '') + '</h2>';
            html += '<p class="banstem_desc">' + escHtml(desc) + '</p>';
            html += '<div class="banstem_actions">';
            html += '<a class="banstem_btn banstem_btn_play" href="' + escHtml(link) + '"><i class="iconfont banstem_btn_icon" aria-hidden="true">&#xe659;</i><span>' + _L('string_vod_bofang', '播放') + '</span></a>';
            if (Number(item.is_fav || 0) === 1) {
                html += '<div class="banstem_btn banstem_btn_fav mac_ulog is_fav" data-type="2" data-mid="1" data-id="' + escHtml(item.vod_id || 0) + '" data-uid="' + escHtml(item.fav_uid || 0) + '" role="button" tabindex="0">';
                html += '<i class="mac_fav_star banstem_btn_icon" aria-hidden="true">★</i><span data-lang="string_isfav">' + _L('string_isfav', '已收藏') + '</span></div>';
            } else {
                html += '<div class="banstem_btn banstem_btn_fav mac_ulog" data-type="2" data-mid="1" data-id="' + escHtml(item.vod_id || 0) + '" data-uid="" role="button" tabindex="0">';
                html += '<i class="mac_fav_star banstem_btn_icon" aria-hidden="true">☆</i><span data-lang="string_fav">' + _L('string_fav', '收藏') + '</span></div>';
            }
            html += '</div>';
            html += '</div></div></li>';

            if ((i + 1) % 3 === 0 && adIdx < adRows.length) {
                var ad = adRows[adIdx++] || {};
                if (ad.url && ad.image) {
                    html += '<li class="balist_item swiper-slide balist_item_ad">';
                    html += '<a class="balist_thumb banstem_ad_thumb" href="' + escHtml(ad.url) + '" target="_blank" rel="nofollow noopener" title="' + escHtml(ad.note || _L('ui_d7ed40ba4a', '轮播广告')) + '" data-background="' + escHtml(ad.image) + '">';
                    html += '<span class="banstem_ad_badge">' + _L('string_ads_gg', '广告') + '</span>';
                    html += '<div class="banstem_info banstem_ad_info"><h2 class="banstem_title">' + escHtml(ad.note || _L('ui_d7ed40ba4a', '轮播广告')) + '</h2>';
                    if (ad.text) {
                        html += '<p class="banstem_desc">' + escHtml(ad.text) + '</p>';
                    }
                    html += '<div class="banstem_actions"><span class="banstem_btn banstem_btn_play"><i class="iconfont banstem_btn_icon" aria-hidden="true">&#xe623;</i><span>' + _L('ui_607e7a4f37', '查看') + '</span></span></div>';
                    html += '</div></a></li>';
                }
            }
        }
        return html;
    }

    function renderRankRows(items) {
        if (!items || items.length === 0) {
            return '<li class="home-csr-empty home-rank-empty">' + getHomeNotemptyInnerHtml() + '</li>';
        }
        var ph = lazyThumbPlaceholderAttr();
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var item = items[i] || {};
            var rank = Number(item.rank || (i + 1));
            var rowLink = homeVodCardHref(item);
            if (i === 0) {
                html += '<li class="ranklist_item">';
                html += '<a title="' + escHtml(item.vod_name || '') + '" href="' + escHtml(rowLink) + '">';
                html += '<div class="ranklist_img"><div class="ranklist_thumb lazyload" data-original="' + escHtml(apiPreparedPic(item.vod_pic || '')) + '"' + ph + '>';
                html += window.MacHomeCardRender.renderTopRightBadge(item, 'vod');
                html += window.MacHomeCardRender.renderBottomRightBadge(item, 'vod');
                html += '<span class="play hidden_xs"></span>';
                html += '<span class="part_nums part_num' + rank + '">' + rank + '</span>';
                html += '</div></div>';
                html += '<div class="ranklist_txt"><div class="pannel_head clearfix">';
                html += '<span class="text_muted pull_right">' + escHtml(item.vod_score || '') + '<span data-lang="string_fen">' + _L('string_fen', '分') + '</span></span>';
                html += '<h4 class="title">' + escHtml(item.vod_name || '') + '</h4></div>';
                html += '<p class="vodlist_sub">';
                html += (item.vod_year ? escHtml(item.vod_year) : "<span data-lang='string_no_have'>" + _L('string_no_have', '暂无') + "</span>");
                html += '&nbsp;/&nbsp;';
                html += (item.vod_area ? escHtml(item.vod_area) : "<span data-lang='string_no_have'>" + _L('string_no_have', '暂无') + "</span>");
                html += '&nbsp;/&nbsp;';
                html += (item.vod_class ? escHtml(item.vod_class) : "<span data-lang='string_no_have'>" + _L('string_no_have', '暂无') + "</span>");
                html += '</p>';
                html += '<p><span class="vodlist_sub"><span data-lang="string_vod_status">' + _L('ui_95ae6b6b01', '状态：：') + '</span>';
                if (item.vod_remarks) {
                    html += escHtml(item.vod_remarks);
                } else {
                    html += Number(item.vod_isend || 0) === 1 ? '<span data-lang="string_vod_close">' + _L('string_vod_close', '已完结') + '</span>' : '<span data-lang="string_lianzai">' + _L('string_lianzai', '连载中') + '</span>';
                }
                html += '</span></p></div></a></li>';
            } else {
                html += '<li class="part_eone">';
                html += '<a href="' + escHtml(rowLink) + '"><span class="part_nums part_num' + rank + '">' + rank + '</span>';
                html += '<span class="text_muted pull_right renqi">' + escHtml(item.vod_score || '') + '<span data-lang="string_fen">' + _L('string_fen', '分') + '</span></span>';
                html += escHtml(item.vod_name || '') + '</a></li>';
            }
        }
        return html;
    }

    function initBannerAfterRender() {
        if (window.Swiper && window.tplconfig && typeof tplconfig.initBanstemSwipers === 'function') {
            tplconfig.initBanstemSwipers();
        }
    }

    function loadBannerSection($el) {
        var key = 'home-banner';
        if (!canLoad(key)) {
            return;
        }
        var prevHtml = $el.html();
        apiGet(API_MAP.banner, {
            num: refreshStepNum($el),
            level: String($el.attr('data-level') != null ? $el.attr('data-level') : ($el.data('level') || '9'))
        }).done(function (res) {
            var rows = (res && res.info && Array.isArray(res.info.rows)) ? res.info.rows : [];
            var ads = parseJsonById('js-home-banner-ads-json', []);
            if (rows.length === 0 && (!ads || !ads.length) && prevHtml && prevHtml.indexOf('home-banner-empty') === -1 && $.trim(prevHtml) !== '') {
                doneLoad(key, true);
                return;
            }
            $el.html(renderBannerList(rows, ads));
            triggerLazyLoad($el.closest('.banstem'));
            initBannerAfterRender();
            doneLoad(key, true);
        }).fail(function () {
            doneLoad(key, false);
        });
    }

    function loadHomeMenu($el) {
        var key = 'home-menu';
        if (!canLoad(key)) {
            return;
        }
        var fixedItems = parseJsonById('js-home-menu-items-json', []);
        if (Array.isArray(fixedItems) && fixedItems.length > 0) {
            var fixedHtml = '';
            for (var i = 0; i < fixedItems.length; i++) {
                var row = fixedItems[i] || {};
                fixedHtml += '<li><a class="mob_btn mob_btn' + (i + 1) + '" href="' + escHtml(row.url || '#') + '">';
                if (row.icon) {
                    fixedHtml += '<img class="icon-img" src="' + escHtml(row.icon) + '" alt="' + escHtml(row.name || '') + '">';
                }
                fixedHtml += '<span class="mob_font">' + escHtml(row.name || '') + '</span></a></li>';
            }
            clearSkeleton($el);
            $el.html(fixedHtml || ('<li class="hom_mob_list_empty home-csr-empty">' + getHomeNotemptyInnerHtml() + '</li>'));
            doneLoad(key, true);
            return;
        }
        apiGet(API_MAP.homeMenu, {
            parent: parseInt($el.data('parent'), 10) || 1,
            mid: parseInt($el.data('mid'), 10) || 1,
            num: parseInt($el.data('num'), 10) || 5
        }).done(function (res) {
            var rows = (res && res.info && Array.isArray(res.info.rows)) ? res.info.rows : [];
            var html = '';
            for (var i = 0; i < rows.length; i++) {
                var item = rows[i] || {};
                html += '<li><a class="mob_btn mob_btn' + (i + 1) + '" href="' + escHtml(item.type_link || '#') + '">';
                html += '<span class="mob_font">' + escHtml(item.type_name || '') + '</span></a></li>';
            }
            if (!html) {
                html = '<li class="hom_mob_list_empty home-csr-empty">' + getHomeNotemptyInnerHtml() + '</li>';
            }
            clearSkeleton($el);
            $el.html(html);
            doneLoad(key, true);
        }).fail(function () {
            doneLoad(key, false);
        });
    }

    
    function loadHomeTypeOneBox($box) {
        var key = String($box.data('section') || '');
        if (key.indexOf('home-type-b-') !== 0) {
            return;
        }
        if (!canLoad(key)) {
            return;
        }
        var typeId = parseInt($box.attr('data-type-id'), 10) || parseInt($box.data('typeId'), 10) || 0;
        var num = refreshStepNum($box);
        function runOne(isEmptyRetry) {
            var start = readStart($box);
            var $ul = $box.find('.latest-item ul.img-list').first();
            var prevHtml = $ul.length ? $ul.html() : '';
            apiGet(API_MAP.homeTypes, {
                type_id: typeId,
                num: num,
                start: start
            }).done(function (res) {
                var list = (res && res.info && Array.isArray(res.info.rows)) ? res.info.rows : [];
                if (list.length === 0 && start > 0 && !isEmptyRetry) {
                    $box.attr('data-start', 0).data('start', 0);
                    runOne(true);
                    return;
                }
                if (list.length === 0 && prevHtml && prevHtml.indexOf('home-csr-empty') === -1 && $.trim(prevHtml) !== '') {
                    doneLoad(key, true);
                    return;
                }
                if ($ul.length) {
                    $ul.html(renderVodList(list));
                }
                var todayN = res && res.info ? res.info.today_new_count : 0;
                syncTodayNewInSectionHead($box.find('.hu-section-head').first(), todayN);
                triggerLazyLoad($box);
                doneLoad(key, true);
            }).fail(function () {
                doneLoad(key, false);
            });
        }
        runOne(false);
    }

    
    function loadHomeTypeSections($el) {
        var key = 'home-types';
        if (!canLoad(key)) {
            return;
        }
        var rows = parseJsonById('js-home-type-rows-json', []);
        if (!Array.isArray(rows) || rows.length === 0) {
            doneLoad(key, true);
            return;
        }
        var numNow = refreshStepNum($el);
        var reqs = [];
        for (var i = 0; i < rows.length; i++) {
            (function (idx) {
                var row = rows[idx] || {};
                reqs.push(
                    apiGet(API_MAP.homeTypes, {
                        type_id: row.type_id_block || 0,
                        num: numNow,
                        start: 0
                    }).then(function (res) {
                        var list = (res && res.info && Array.isArray(res.info.rows)) ? res.info.rows : [];
                        var todayNew = res && res.info ? res.info.today_new_count : 0;
                        return { row: row, list: list, idx: idx, todayNewCount: todayNew };
                    })
                );
            })(i);
        }
        Promise.all(reqs).then(function (blocks) {
            var html = '';
            for (var i = 0; i < blocks.length; i++) {
                var block = blocks[i] || {};
                var row = block.row || {};
                var posterClass = row.cover === 'h' ? 'mac-poster--h' : 'mac-poster--v';
                var blockId = 'js-home-type-block-' + i;
                var sectionSlot = 'home-type-b-' + i;
                html += '<div class="box latest-tab-box ' + posterClass + '" id="' + escHtml(blockId) + '" data-section="' + escHtml(sectionSlot) + '" data-type-id="' + escHtml(row.type_id_block || 0) + '" data-num="' + escHtml(numNow) + '" data-start="0">';
                html += '<div class="title home-unified-section-head hu-section-head">';
                html += '<img class="laset_new_img hl_icon_light" src="' + escHtml(row.icon_l || '') + '">';
                html += '<img class="laset_new_img hl_icon_black" src="' + escHtml(row.icon_b || '') + '">';
                html += '<h2><span data-lang="string_zuixin">' + _L('string_zuixin', '最新') + '</span><span>' + escHtml(row.home_name || '') + '</span></h2>';
                html += buildTodayNewMetaHtml(block.todayNewCount);
                html += '<a class="pc_more" href="' + escHtml(row.more_url || '#') + '"><span data-lang="string_type_more2">' + _L('string_type_more2', '更多') + '</span> <i class="iconfont more_i">&#xe623;</i></a>';
                html += '</div><div class="latest-item cbox_list"><ul class="img-list dis vodlist home-unified-vlist hu-vlist">';
                html += renderVodList(block.list || []);
                html += '</ul></div>';
                html += '<div class="home-refresh-wrap"><button type="button" class="home-refresh-btn" data-target="#' + escHtml(blockId) + '"><i class="iconfont" aria-hidden="true">&#xe62a;</i><span>' + _L('content_guess_refresh', '换一换') + '</span></button></div>';
                html += '</div>';
            }
            clearSkeleton($el);
            $el.html(html);
            triggerLazyLoad($el);
            doneLoad(key, true);
        }).catch(function () {
            doneLoad(key, false);
        });
    }

    function loadSimpleList($el, key, action, paramsBuilder, renderer) {
        if (!canLoad(key)) {
            return;
        }
        function startFromParams(p) {
            if (p && Object.prototype.hasOwnProperty.call(p, 'start')) {
                return parseInt(p.start, 10) || 0;
            }
            if (p && Object.prototype.hasOwnProperty.call(p, 'offset')) {
                return parseInt(p.offset, 10) || 0;
            }
            return readStart($el);
        }
        function runList(isEmptyRetry) {
            var params = paramsBuilder($el);
            var reqStart = startFromParams(params);
            var prevHtml = $el.html();
            apiGet(action, params).done(function (res) {
                var rows = (res && res.info && Array.isArray(res.info.rows)) ? res.info.rows : [];
                if (rows.length === 0 && reqStart > 0 && !isEmptyRetry) {
                    $el.attr('data-start', 0).data('start', 0);
                    runList(true);
                    return;
                }
                /* 换一换不得清空：回绕后仍空则保留旧内容 */
                if (rows.length === 0 && prevHtml && prevHtml.indexOf('home-csr-empty') === -1 && $.trim(prevHtml) !== '') {
                    doneLoad(key, true);
                    return;
                }
                clearSkeleton($el);
                if (key === 'home-topic') {
                    $el.addClass('home-topic-tangram');
                }
                $el.html(renderer(rows));
                triggerLazyLoad($el);
                doneLoad(key, true);
            }).fail(function () {
                doneLoad(key, false);
            });
        }
        runList(false);
    }

    
    function loadLiveList($el, key, action, paramsBuilder, renderer) {
        if (!canLoad(key)) {
            return;
        }
        function offsetFromParams(p) {
            if (p && Object.prototype.hasOwnProperty.call(p, 'offset')) {
                return parseInt(p.offset, 10) || 0;
            }
            return readStart($el);
        }
        function runList(isEmptyRetry) {
            var params = paramsBuilder($el);
            var reqOffset = offsetFromParams(params);
            var prevHtml = $el.html();
            apiGet(action, params).done(function (res) {
                var rows = (res && Array.isArray(res.list)) ? res.list : [];
                if (rows.length === 0 && reqOffset > 0 && !isEmptyRetry) {
                    $el.attr('data-start', 0).data('start', 0);
                    runList(true);
                    return;
                }
                if (rows.length === 0 && prevHtml && prevHtml.indexOf('home-csr-empty') === -1 && $.trim(prevHtml) !== '') {
                    doneLoad(key, true);
                    return;
                }
                clearSkeleton($el);
                $el.html(renderer(rows));
                triggerLazyLoad($el);
                doneLoad(key, true);
            }).fail(function () {
                doneLoad(key, false);
            });
        }
        runList(false);
    }

    function renderArtSubTypes() {
        var data = parseJsonById('js-home-art-home-json', {});
        var children = (data && Array.isArray(data.children)) ? data.children : [];
        var html = '';
        for (var i = 0; i < children.length; i++) {
            var child = children[i] || {};
            html += '<dd><a href="' + escHtml(child.type_link || '#') + '">' + escHtml(child.type_name || '') + '</a></dd>';
        }
        $('#js-home-art-subtypes').html(html);
    }

    function loadRankSection($root) {
        var key = 'home-rank';
        if (!canLoad(key)) {
            return;
        }
        var $pcList = $('#js-home-rank-pc-list');
        if ($pcList.length === 0) {
            doneLoad(key, false);
            return;
        }
        var rankTypes = parseJsonById('js-home-rank-types-json', []);
        if (!Array.isArray(rankTypes) || rankTypes.length === 0) {
            doneLoad(key, true);
            return;
        }
        var by = (window.tplconfig && tplconfig.theme && tplconfig.theme.rank && tplconfig.theme.rank.hby) || '';
        var rankBy = by === 'week' ? 'hits_week' : (by === 'month' ? 'hits_month' : 'hits');
        var rankNum = 5;
        if (window.tplconfig && tplconfig.theme && tplconfig.theme.rank && tplconfig.theme.rank.num) {
            rankNum = parseInt(tplconfig.theme.rank.num, 10) || 5;
        }
        function buildRankReqs(startVal) {
            return rankTypes.map(function (typeRow) {
                return apiGet(API_MAP.rank, {
                    type_id: typeRow.type_id || 0,
                    num: rankNum,
                    by: rankBy,
                    start: startVal
                }).then(function (res) {
                    var rows = (res && res.info && Array.isArray(res.info.rows)) ? res.info.rows : [];
                    return { typeRow: typeRow, rows: rows };
                });
            });
        }
        function runRank(isEmptyRetry) {
            var startUsed = readStart($root);
            Promise.all(buildRankReqs(startUsed)).then(function (allRows) {
                var allEmpty = true;
                for (var k = 0; k < allRows.length; k++) {
                    var r = (allRows[k] && allRows[k].rows) ? allRows[k].rows : [];
                    if (r.length > 0) {
                        allEmpty = false;
                        break;
                    }
                }
                if (allEmpty && startUsed > 0 && !isEmptyRetry) {
                    $root.attr('data-start', 0).data('start', 0);
                    runRank(true);
                    return;
                }
                var pcHtml = '';
                var navHtml = '';
                var contentHtml = '';
                for (var i = 0; i < allRows.length; i++) {
                    var block = allRows[i] || {};
                    var typeRow = block.typeRow || {};
                    pcHtml += '<div class="rank_info"><div class="list_info"><div class="pannel_head clearfix"><h3 class="title">' + escHtml(typeRow.type_name || '') + (window.tplconfig && tplconfig.theme && tplconfig.theme.rank && tplconfig.theme.rank.title ? escHtml(tplconfig.theme.rank.title) : _L('string_paihangb', '排行榜')) + '</h3></div><ul class="part_rows">';
                    pcHtml += renderRankRows(block.rows || []);
                    pcHtml += '</ul></div></div>';

                    navHtml += '<div class="swiper-slide" data-rank-type-id="' + escHtml(typeRow.type_id || '') + '"><button type="button" class="hu-rank-nav-item' + (i === 0 ? ' is-active' : '') + '">' + escHtml(typeRow.type_name || '') + '</button></div>';
                    contentHtml += '<div class="swiper-slide hu-rank-slide" data-rank-type-id="' + escHtml(typeRow.type_id || '') + '"><div class="rank_info rank_mobile_list"><div class="list_info"><div class="pannel_head"><h3 class="title rank_t_m">' + escHtml(typeRow.type_name || '') + '</h3></div><ul class="part_rows">';
                    contentHtml += renderRankRows(block.rows || []);
                    contentHtml += '</ul></div></div></div>';
                }
                $pcList.html(pcHtml);
                $('#js-home-rank-mobile-nav').html(navHtml);
                $('#js-home-rank-mobile-content').html(contentHtml);
                clearSkeleton($root);
                clearSkeleton($pcList);
                triggerLazyLoad($root.closest('.rank_waterfall'));
                if (typeof window.initHomeRankSwiper === 'function') {
                    window.initHomeRankSwiper();
                }
                $(document).trigger('homeRankReload');
                doneLoad(key, true);
            }).catch(function () {
                doneLoad(key, false);
            });
        }
        runRank(false);
    }

    function loadBySection($el) {
        var section = String($el.data('section') || '');
        if (!section) {
            return;
        }
        if (section === 'home-banner') {
            loadBannerSection($el);
            return;
        }
        if (section === 'home-menu') {
            loadHomeMenu($el);
            return;
        }
        if (section.indexOf('home-type-b-') === 0) {
            loadHomeTypeOneBox($el);
            return;
        }
        if (section === 'home-types') {
            loadHomeTypeSections($el);
            return;
        }
        if (section === 'home-manga') {
            loadSimpleList($el, section, API_MAP.manga, function ($node) {
                return {
                    num: refreshStepNum($node),
                    start: readStart($node)
                };
            }, renderMangaList);
            return;
        }
        if (section === 'home-live') {
            loadLiveList($el, section, API_MAP.live, function ($node) {
                return {
                    limit: refreshStepNum($node),
                    orderby: 'hits',
                    offset: readStart($node)
                };
            }, renderLiveList);
            return;
        }
        if (section === 'home-art') {
            loadSimpleList($el, section, API_MAP.art, function ($node) {
                return {
                    num: refreshStepNum($node),
                    type_id: parseInt($node.attr('data-type-id'), 10) || parseInt($node.data('typeId'), 10) || 0,
                    start: readStart($node)
                };
            }, renderArtList);
            return;
        }
        if (section === 'home-actor') {
            loadSimpleList($el, section, API_MAP.actor, function ($node) {
                return {
                    num: refreshStepNum($node),
                    ids: String($node.attr('data-ids') != null ? $node.attr('data-ids') : ($node.data('ids') || '')),
                    start: readStart($node)
                };
            }, renderActorList);
            return;
        }
        if (section === 'home-topic') {
            loadSimpleList($el, section, API_MAP.topic, function ($node) {
                return {
                    num: refreshStepNum($node),
                    ids: homeTopicRecommendIdsParam(),
                    start: readStart($node)
                };
            }, renderTopicList);
            return;
        }
        if (section === 'friend-links') {
            loadSimpleList($el, section, API_MAP.links, function ($node) {
                return {
                    limit: refreshStepNum($node),
                    offset: readStart($node),
                    orderby: 'id'
                };
            }, function (rows) {
                var html = '';
                for (var i = 0; i < rows.length; i++) {
                    var item = rows[i] || {};
                    html += '<li><a href="' + escHtml(item.link_url || '#') + '" target="_blank">' + escHtml(item.link_name || '') + '</a></li>';
                }
                html += '<div class="clear"></div>';
                return html;
            });
            return;
        }
        if (section === 'home-rank') {
            loadRankSection($el);
        }
    }

    function runQueuedSection($el) {
        var section = String($el.data('section') || '');
        if (!section) {
            return Promise.resolve();
        }
        loadBySection($el);
        return new Promise(function (resolve) {
            var startedAt = Date.now();
            var timer = setInterval(function () {
                if (!loading[section]) {
                    clearInterval(timer);
                    resolve();
                    return;
                }
                if (Date.now() - startedAt > 20000) {
                    clearInterval(timer);
                    resolve();
                }
            }, 80);
        });
    }

    function processQueue() {
        if (queueActiveCount >= MAX_PARALLEL_REQUESTS) {
            return;
        }
        var nextEl = queue.shift();
        if (!nextEl) {
            return;
        }
        queueActiveCount++;
        runQueuedSection(nextEl).finally(function () {
            queueActiveCount--;
            processQueue();
        });
    }

    function enqueueSection($el) {
        var section = String($el.data('section') || '');
        if (!section || loaded[section] || enqueued[section]) {
            return;
        }
        enqueued[section] = true;
        queue.push($el);
        processQueue();
    }

    function initObserver() {
        var $targets = $('.js-home-lazy-section');
        if ($targets.length === 0) {
            return;
        }
        if (!('IntersectionObserver' in window)) {
            $targets.each(function () {
                var $node = $(this);
                applySkeleton($node);
                enqueueSection($node);
            });
            return;
        }
        var observer = new IntersectionObserver(function (entries) {
            for (var i = 0; i < entries.length; i++) {
                var entry = entries[i];
                if (!entry.isIntersecting) {
                    continue;
                }
                var $node = $(entry.target);
                enqueueSection($node);
                observer.unobserve(entry.target);
            }
        }, {
            root: null,
            rootMargin: '80px 0px 80px 0px',
            threshold: 0.01
        });
        $targets.each(function () {
            applySkeleton($(this));
            observer.observe(this);
        });
    }

    $(function () {
        renderArtSubTypes();
        initObserver();
        $(document).on('click', '.home-refresh-btn', function () {
            var $btn = $(this);
            var target = String($btn.data('target') || '');
            if (!target) {
                return;
            }
            var $target = $(target);
            if ($target.length === 0) {
                return;
            }
            var section = String($target.data('section') || '');
            if (!section || loading[section]) {
                return;
            }
            if (Number($btn.data('refreshSamePage') || 0) !== 1) {
                nextStart($target);
            }
            loaded[section] = false;
            enqueued[section] = false;
            coolDown[section] = 0;
            $btn.addClass('is-loading');
            loadBySection($target);
            var timer = setInterval(function () {
                if (!loading[section]) {
                    clearInterval(timer);
                    $btn.removeClass('is-loading');
                }
            }, 100);
        });
    });

    
    window.MacHomeVodLink = {
        playlinkOn: homeVodPlaylinkOn,
        vodHref: homeVodCardHref,
        buildPlayUrl: buildPlayUrl,
        buildDetailUrl: buildDetailUrl
    };
})(window.jQuery);

(function ($) {
    'use strict';
    if (!$) {
        return;
    }

    function toTabIndex(id) {
        if (!id) {
            return 0;
        }
        var num = parseInt(String(id).replace('latest', ''), 10);
        return isNaN(num) ? 0 : num;
    }

    var $focus = $('#latest-focus');
    if (!$focus.length) {
        return;
    }

    var loading = {};
    var loaded = {};
    var lastAttempt = {};
    var pendingTimer = null;
    var FAIL_COOLDOWN_MS = 1500;

    function escHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function coverSubOn() {
        var M = window.MacHomeCardRender;
        if (M && typeof M.coverSubOn === 'function') {
            return M.coverSubOn();
        }
        return !(window.maccms && window.maccms.coverSubTitle === false);
    }

    
    function hotTabVodHref(item) {
        item = item || {};
        var M = window.MacHomeVodLink;
        if (M && typeof M.vodHref === 'function') {
            return M.vodHref({
                vod_id: item.id,
                id: item.id,
                vod_link: item.link,
                sid: item.sid
            });
        }
        return item.link || '#';
    }

    function renderImageList(data) {
        var list = Array.isArray(data.img_list) ? data.img_list : [];
        var html = '<div class="silder-cnt"><ul class="img-list">';
        for (var i = 0; i < list.length; i++) {
            var item = list[i] || {};
            if (data.content_type === 'vod') {
                html += renderVodItem(item, i + 1);
                continue;
            }
            if (data.content_type === 'manga') {
                html += renderMangaHotItem(item, i + 1);
                continue;
            }
            if (data.content_type === 'art') {
                html += renderArtHotItem(item, i + 1);
                continue;
            }
            html += '<li class="vodlist_item num_' + (i + 1) + '">';
            html += '<a class="vodlist_thumb lazyload" href="' + escHtml(item.link) + '" title="' + escHtml(item.name) + '" data-original="' + escHtml(item.pic) + '"></a>';
            html += '<div class="vodlist_titbox">';
            html += '<p class="vodlist_title"><a href="' + escHtml(item.link) + '" title="' + escHtml(item.name) + '">' + escHtml(item.name) + '</a></p>';
            if (coverSubOn()) {
                html += '<p class="vodlist_sub">' + escHtml(item.sub || '') + '</p>';
            }
            html += '</div></li>';
        }
        html += '</ul></div>';
        return html;
    }

    function renderVodItem(item, idx) {
        var M = window.MacHomeCardRender;
        if (!M || !M.renderTopRightBadge) {
            return '';
        }
        item = item || {};
        var href = hotTabVodHref(item);
        var card = {
            vod_id: item.id,
            vod_link: href,
            vod_name: item.name,
            vod_class: item.vod_class,
            vod_area: item.vod_area,
            vod_year: item.vod_year,
            vod_lang: item.vod_lang,
            vod_version: item.vod_version,
            vod_state: item.vod_state,
            vod_actor: item.vod_actor,
            vod_points_play: item.points_play,
            type_is_vip_exclusive: item.type_is_vip_exclusive,
            vod_isend: item.vod_isend,
            class_badge: item.class_badge,
            is_fav: item.is_fav,
            fav_uid: item.fav_uid
        };
        var html = '<li class="vodlist_item num_' + idx + '">';
        html += '<a class="vodlist_thumb lazyload" href="' + escHtml(href) + '" title="' + escHtml(item.name) + '" data-original="' + escHtml(item.pic) + '">';
        html += M.renderTopRightBadge(card, 'vod');
        html += M.renderBottomRightBadge(card, 'vod');
        html += '</a>';
        html += '<div class="vodlist_titbox">';
        html += '<p class="vodlist_title"><a href="' + escHtml(href) + '" title="' + escHtml(item.name) + '">' + escHtml(item.name) + '</a></p>';
        if (coverSubOn()) {
            html += '<p class="vodlist_sub">' + (item.sub ? escHtml(item.sub) : "<span data-lang='string_no_have'>" + _L('string_no_have', '暂无') + "</span>") + '</p>';
        }
        html += '</div>';
        html += M.renderVodInfoOverlay(card, idx - 1);
        html += '</li>';
        return html;
    }

    function renderMangaHotItem(item, idx) {
        var M = window.MacHomeCardRender;
        item = item || {};
        var card = {
            type_is_vip_exclusive: item.type_is_vip_exclusive,
            manga_points: item.manga_points,
            manga_remarks: item.sub
        };
        var html = '<li class="vodlist_item num_' + idx + '">';
        html += '<a class="vodlist_thumb lazyload" href="' + escHtml(item.link) + '" title="' + escHtml(item.name) + '" data-original="' + escHtml(item.pic) + '">';
        if (M && M.renderTopRightBadge) {
            html += M.renderTopRightBadge(card, 'manga');
            html += M.renderBottomRightBadge(card, 'manga');
        }
        html += '</a>';
        html += '<div class="vodlist_titbox">';
        html += '<p class="vodlist_title"><a href="' + escHtml(item.link) + '" title="' + escHtml(item.name) + '">' + escHtml(item.name) + '</a></p>';
        if (coverSubOn()) {
            html += '<p class="vodlist_sub">' + escHtml(item.sub || '') + '</p>';
        }
        html += '</div></li>';
        return html;
    }

    function renderArtHotItem(item, idx) {
        var M = window.MacHomeCardRender;
        item = item || {};
        var card = {
            type_is_vip_exclusive: item.type_is_vip_exclusive,
            art_points: item.art_points,
            art_remarks: item.art_remarks
        };
        var html = '<li class="vodlist_item num_' + idx + ' zixun">';
        html += '<a class="vodlist_thumb zixun_img lazyload" href="' + escHtml(item.link) + '" data-original="' + escHtml(item.pic) + '">';
        if (M && M.renderTopRightBadge) {
            html += M.renderTopRightBadge(card, 'art');
            html += M.renderBottomRightBadge(card, 'art');
        }
        html += '</a>';
        html += '<h5 class="show-pc"><a href="' + escHtml(item.link) + '" title="' + escHtml(item.name) + '">' + escHtml(item.name) + '</a></h5>';
        if (coverSubOn()) {
            html += '<p class="actor show-pc">' + escHtml(item.sub || '') + '</p>';
        }
        html += '<div class="vodlist_titbox show-mobile">';
        html += '<p class="vodlist_title"><a href="' + escHtml(item.link) + '">' + escHtml(item.name) + '</a></p>';
        if (coverSubOn()) {
            html += '<p class="vodlist_sub">' + escHtml(item.sub || '') + '</p>';
        }
        html += '</div></li>';
        return html;
    }

    function renderTextList(data) {
        var list = Array.isArray(data.txt_list) ? data.txt_list : [];
        var appendRemarks = Number(data.append_remarks || 0) === 1;
        var contentType = data.content_type || '';
        var html = '<ul class="txt-list">';
        for (var i = 0; i < list.length; i++) {
            var item = list[i] || {};
            var txtHref = item.link || '#';
            if (contentType === 'vod') {
                txtHref = hotTabVodHref(item);
            }
            html += '<li><span>' + escHtml(item.time_md || '') + '.</span><a href="' + escHtml(txtHref) + '" title="' + escHtml(item.name) + '">' + escHtml(item.name) + '</a>';
            if (appendRemarks && item.remarks) {
                html += '/ ' + escHtml(item.remarks);
            }
            html += '</li>';
        }
        html += '</ul>';
        return html;
    }

    function renderTabHtml(data) {
        if (!data || typeof data !== 'object') {
            return '';
        }
        return renderImageList(data) + renderTextList(data);
    }

    function triggerLazyLoad($scope) {
        var el = $scope && $scope[0] ? $scope[0] : document;
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.triggerLazyload === 'function') {
            window.MacCatalogMedia.triggerLazyload(el);
            return;
        }
        if (typeof window.macVanillaLazyUpdate === 'function') {
            window.macVanillaLazyUpdate();
            try {
                $(window).trigger('scroll');
            } catch (e0) {  }
            return;
        }
        var $targets = $scope.find('.lazyload');
        if ($targets.length === 0) {
            return;
        }
        if ($.fn && typeof $.fn.lazyload === 'function') {
            $targets.lazyload({
                effect: 'fadeIn',
                threshold: 200,
                failurelimit: 20,
                placeholder: (typeof maccms !== 'undefined' ? maccms.lazyImg : '')
            });
            $(window).trigger('scroll');
            return;
        }
        if (window.tplconfig && tplconfig.images && typeof tplconfig.images.lazyload === 'function') {
            tplconfig.images.lazyload();
            setTimeout(function () {
                $(window).trigger('scroll');
            }, 80);
        }
    }

    function bindVodHover($scope) {
        if ($(window).width() < 820) {
            return;
        }
        
        $scope.off('mouseenter.hotvod mouseleave.hotvod', '.vodlist_item');
        $scope.on('mouseenter.hotvod', '.vodlist_item', function () {
            var $item = $(this);
            $item.find('.vod_info').addClass('vod_show');
            $item.find('.mac_vip_badge,.mac_jinbi_badge,.mac_badge_bottom_right').hide();
        });
        $scope.on('mouseleave.hotvod', '.vodlist_item', function () {
            var $item = $(this);
            $item.find('.vod_info').removeClass('vod_show');
            $item.find('.mac_vip_badge,.mac_jinbi_badge,.mac_badge_bottom_right').show();
        });
    }

    function loadTab(tab) {
        if ($(window).width() < 820) {
            return;
        }
        if (tab < 2) {
            return;
        }
        var $box = $('#con_latest_' + tab);
        if ($box.length === 0 || loaded[tab] || $box.data('ajaxLoaded') === 1 || loading[tab]) {
            return;
        }
        var typeId = parseInt($box.attr('data-type-id'), 10);
        if (!typeId) {
            return;
        }
        var now = Date.now();
        if (lastAttempt[tab] && (now - lastAttempt[tab] < FAIL_COOLDOWN_MS)) {
            return;
        }
        loading[tab] = true;
        lastAttempt[tab] = now;

        // ：照 v10 调 `ajax/home_hot_tab`（图 6 条 + 文字 12 条 + 收藏态），返回的 data 就是 renderTabHtml() 要的形状。
        $.getJSON('/ajax/home_hot_tab', {tab: tab})
            .done(function (res) {
                if (!res || res.code !== 1 || !res.data) {
                    return;
                }
                $box.html(renderTabHtml(res.data));
                $box.data('ajaxLoaded', 1);
                loaded[tab] = true;
                bindVodHover($box);
                triggerLazyLoad($box);
            })
            .always(function () {
                loading[tab] = false;
            });
    }

    $(function () {
        if ($(window).width() < 820) {
            return;
        }

        $('#latest-focus .nav-list li[id^="latest"]').on('mouseenter', function () {
            var tab = toTabIndex(this.id);
            if (pendingTimer) {
                clearTimeout(pendingTimer);
            }
            pendingTimer = setTimeout(function () {
                loadTab(tab);
            }, 120);
        });

        setTimeout(function () {
            var firstAjaxTab = 2;
            $('#latest-focus .nav-list li[id^="latest"]').each(function () {
                var num = toTabIndex(this.id);
                if (num >= 2) {
                    firstAjaxTab = num;
                    return false;
                }
            });
            loadTab(firstAjaxTab);
        }, 1000);
    });
})(window.jQuery);

(function ($) {
    'use strict';
    if (!$) {
        return;
    }

    var inited = false;
    var navSwiper = null;
    var contentSwiper = null;

    function isMobile() {
        return $(window).width() < 820;
    }

    function syncActive(index) {
        var $items = $('.home-unified .hu-rank-nav-item');
        $items.removeClass('is-active');
        $items.eq(index).addClass('is-active');
        if (navSwiper && typeof navSwiper.slideTo === 'function') {
            navSwiper.slideTo(index);
        }
    }

    function bindNavClick() {
        $('.home-unified')
            .off('click.rankSwiper', '.hu-rank-nav-item')
            .on('click.rankSwiper', '.hu-rank-nav-item', function () {
                if (!contentSwiper) {
                    return;
                }
                var index = $(this).closest('.swiper-slide').index();
                if (typeof index !== 'number' || index < 0) {
                    return;
                }
                contentSwiper.slideTo(index);
                syncActive(index);
            });
    }

    function refreshRankContentHeight() {
        if (!contentSwiper) {
            return;
        }
        if (typeof contentSwiper.updateAutoHeight === 'function') {
            contentSwiper.updateAutoHeight(0);
        } else if (typeof contentSwiper.update === 'function') {
            contentSwiper.update();
        }
    }

    function createSwipers() {
        var navEl = $('.home-unified .hu-rank-nav-swiper')[0];
        var contentEl = $('.home-unified .hu-rank-content-swiper')[0];
        if (!navEl || !contentEl) {
            return;
        }

        navSwiper = new Swiper(navEl, {
            slidesPerView: 'auto',
            freeMode: true,
            watchSlidesProgress: true
        });

        
        
        contentSwiper = new Swiper(contentEl, {
            slidesPerView: 1,
            autoHeight: true,
            observer: true,
            observeParents: true,
            onInit: function (sw) {
                syncActive(sw.activeIndex || 0);
                setTimeout(refreshRankContentHeight, 0);
            },
            onSlideChangeEnd: function (sw) {
                syncActive(sw.activeIndex || 0);
                refreshRankContentHeight();
            }
        });
        setTimeout(refreshRankContentHeight, 120);
    }

    function ensureSwiperReady(callback) {
        if (typeof window.Swiper !== 'undefined') {
            callback();
            return;
        }

        var basePath = (window.maccms && (maccms.path_assets || maccms.path)) || '/';
        $.getScript('/theme/default/js/stem-swiper.js', function () {
            callback();
        });
    }

    function initRankSwiper() {
        if (inited || !isMobile()) {
            return;
        }
        var slideCount = $('.home-unified .hu-rank-content-swiper .swiper-slide').length;
        if (slideCount <= 1) {
            return;
        }

        ensureSwiperReady(function () {
            if (inited || !isMobile()) {
                return;
            }
            createSwipers();
            bindNavClick();
            inited = true;
        });
    }

    function destroyRankSwiper() {
        if (contentSwiper && typeof contentSwiper.destroy === 'function') {
            contentSwiper.destroy(true, true);
        }
        if (navSwiper && typeof navSwiper.destroy === 'function') {
            navSwiper.destroy(true, true);
        }
        contentSwiper = null;
        navSwiper = null;
        inited = false;
    }

    function reloadRankSwiper() {
        destroyRankSwiper();
        initRankSwiper();
    }

    $(function () {
        initRankSwiper();
        window.initHomeRankSwiper = reloadRankSwiper;
        $(window).on('resize.rankSwiper', function () {
            if (!inited) {
                initRankSwiper();
            }
        });
        $(document).on('homeRankReload', function () {
            reloadRankSwiper();
        });
    });
})(window.jQuery);

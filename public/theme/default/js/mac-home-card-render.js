// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function (window) {
    'use strict';
    

    function lazyBgPlaceholderAttr() {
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
        var u = raw;
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.normalizePicUrl === 'function') {
            u = window.MacCatalogMedia.normalizePicUrl(raw);
        }
        if (!u) {
            return '';
        }
        return ' style="background-image:url(\'' + u.replace(/'/g, '\\\'') + '\')"';
    }

    function escHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function firstClassBadge(vodClass) {
        var cls = String(vodClass || '').trim();
        if (!cls) {
            return '';
        }
        var parts = cls.split(/[\s,，/|]+/);
        return parts.length ? String(parts[0] || '').trim() : '';
    }

    

    function renderTopRightBadge(item, type) {
        item = item || {};
        var html = '<span class="mac_badge_top_right">';
        var isVip = Number(item.type_is_vip_exclusive || 0) === 1;
        if (isVip) {
            html += '<span class="mac_vip_badge">VIP</span>';
        }
        var points = 0;
        if (type === 'vod') {
            points = Number(item.vod_points_play || 0);
        } else if (type === 'manga') {
            points = Number(item.manga_points || 0);
        } else if (type === 'art') {
            
            
            var rp = Number(item.art_read_points);
            var ap = Number(item.art_points || 0);
            var ad = Number(item.art_points_detail || 0);
            if (isFinite(rp) && rp > 0) {
                points = rp;
            } else {
                points = Math.max(isFinite(ap) ? ap : 0, isFinite(ad) ? ad : 0);
            }
        }
        if (points > 0) {
            var jinbiPt = (window.maccms && window.maccms.path_tpl) ? String(window.maccms.path_tpl).replace(/\/+$/, '') : '';
            if (!jinbiPt && window.maccms && window.maccms.path) {
                jinbiPt = String(window.maccms.path).replace(/\/+$/, '') + '/template/default';
            }
            var jinbiSrc = jinbiPt ? jinbiPt + '/images/svg/jinbi.svg' : '/theme/default/images/svg/jinbi.svg';
            html += '<span class="mac_jinbi_badge" title="' + escHtml(_L('js_points_buy', '{n}金币购买', {n: points})) + '">';
            html += '<img class="mac_jinbi_svg" src="' + escHtml(jinbiSrc) + '" alt="">';
            html += '</span>';
        }
        if (type === 'vod') {
            var pre = String(item.class_badge || '').trim();
            var clsBadge = pre || firstClassBadge(item.vod_class || '');
            if (clsBadge) {
                html += '<span class="mac_class_badge">' + escHtml(clsBadge) + '</span>';
            }
        }
        html += '</span>';
        return html;
    }

    

    function isCoverSerialBadgeEnabled() {
        if (typeof window.maccms !== 'undefined' && typeof window.maccms.coverSerialBadge === 'boolean') {
            return window.maccms.coverSerialBadge;
        }
        return true;
    }

    

    function renderBottomRightBadge(item, type) {
        if (!isCoverSerialBadgeEnabled()) {
            return '';
        }
        item = item || {};
        var ended = false;
        if (type === 'vod') {
            ended = Number(item.vod_isend || 0) === 1;
        } else if (type === 'art') {
            ended = String(item.art_remarks || '').indexOf('完结') !== -1; // i18n-ignore：按备注匹配完结状态
        } else if (type === 'manga') {
            ended = String(item.manga_remarks || '').indexOf('完结') !== -1; // i18n-ignore：按备注匹配完结状态
        }
        var html = '<span class="mac_badge_bottom_right">';
        if (ended) {
            html += '<span class="mac_badge_serial mac_badge_end"><span data-lang="string_vod_close">' + _L('string_vod_close', '已完结') + '</span></span>';
        } else {
            html += '<span class="mac_badge_serial mac_badge_ongoing"><span data-lang="string_lianzai">' + _L('string_lianzai', '连载中') + '</span></span>';
        }
        html += '</span>';
        return html;
    }

    
    function collectVodHoverTags(item) {
        if (window.MacVodHoverTags && typeof window.MacVodHoverTags.collect === 'function') {
            return window.MacVodHoverTags.collect(item);
        }
        return [];
    }

    function renderHoverTagPills(tags, noHave) {
        if (window.MacVodHoverTags && typeof window.MacVodHoverTags.renderPills === 'function') {
            return window.MacVodHoverTags.renderPills(tags, noHave);
        }
        if (!tags || !tags.length) {
            return '<span class="tag tag--empty">' + noHave + '</span>';
        }
        var html = '';
        for (var i = 0; i < tags.length; i++) {
            html += '<span class="tag">' + escHtml(tags[i]) + '</span>';
        }
        return html;
    }

    

    function coverSubOn() {
        if (typeof window.maccms !== 'undefined' && typeof window.maccms.coverSubTitle === 'boolean') {
            return window.maccms.coverSubTitle;
        }
        return true;
    }

    function renderVodInfoOverlay(item, i) {
        item = item || {};
        var link = escHtml(item.vod_link || item.link || '#');
        var name = escHtml(item.vod_name || item.name || '');
        var playSrc = escHtml('/theme/default/images/la/paly.png');
        var actor = escHtml(String(item.vod_actor || '').trim());
        var noHave = "<span data-lang='string_no_have'>" + _L('string_no_have', '暂无') + "</span>";
        var tags = collectVodHoverTags(item);
        var idx = typeof i === 'number' ? i : 0;
        var h = '';
        h += '<a class="vod_info vod_info_wrap show-pc" data-num="num_' + (idx + 1) + '" href="' + link + '">';
        h += '<img class="play_img" src="' + playSrc + '" alt="">';
        h += '<div class="detail">';
        h += '<p class="name">' + name + '</p>';
        h += '<div class="item item--tags">' + renderHoverTagPills(tags, noHave) + '</div>';
        h += '<div class="item item--actor">';
        h += '<p class="i-left"><span data-lang="string_vod_zy">' + _L('string_vod_zy', '主演：') + '</span></p>';
        h += '<p class="actor">' + (actor ? actor : noHave) + '</p>';
        h += '</div></div>';
        var vid = item.vod_id != null ? item.vod_id : item.id;
        var uid = escHtml(String(item.fav_uid != null ? item.fav_uid : ''));
        var uidAttr = uid ? ' data-uid="' + uid + '"' : '';
        if (Number(item.is_fav || 0) === 1) {
            h += '<div class="mac_ulog is_fav vod_fav" data-type="2" data-mid="1" data-id="' + escHtml(String(vid || 0)) + '"' + uidAttr + '>';
            h += '<i class="mac_fav_star" aria-hidden="true">★</i>';
            h += '<span data-lang="string_isfav">' + _L('string_isfav', '已收藏') + '</span></div>';
        } else {
            h += '<div class="mac_ulog vod_fav" data-type="2" data-mid="1" data-id="' + escHtml(String(vid || 0)) + '"' + uidAttr + '>';
            h += '<i class="mac_fav_star" aria-hidden="true">☆</i>';
            h += '<span data-lang="string_fav">' + _L('string_fav', '收藏') + '</span></div>';
        }
        h += '</a>';
        return h;
    }

    window.MacHomeCardRender = {
        escHtml: escHtml,
        lazyBgPlaceholderAttr: lazyBgPlaceholderAttr,
        firstClassBadge: firstClassBadge,
        renderTopRightBadge: renderTopRightBadge,
        renderBottomRightBadge: renderBottomRightBadge,
        renderVodInfoOverlay: renderVodInfoOverlay,
        coverSubOn: coverSubOn
    };
})(window);

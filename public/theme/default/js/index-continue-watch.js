// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function ($, window, document) {
    'use strict';
    if (!$) return;

    var LS_KEY = 'mac_vod_play_progress_v1';
    var MIN_RESUME_SEC = 3;
    var NEAR_END_RATIO = 0.95;
    var TRIGGER_RING_LEN = 182.21;
    var booted = false;
    var loading = false;
    var coverCtxCache = null;
    var coverCtxPromise = null;

    function escHtml(str) {
        return String(str || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function escAttr(str) {
        return escHtml(str);
    }

    function i18n(key, fallback) {
        if (typeof MAC !== 'undefined' && MAC.GetLang) {
            var t = MAC.GetLang(key);
            if (t && t !== key) return t;
        }
        return fallback;
    }

    function siteBase() {
        return String((window.maccms && window.maccms.path) || '/').replace(/\/+$/, '');
    }

    function apiBaseFromRoot($root) {
        // v10 旧入口 api.php（含安装目录前缀，）：本地进度靠 `vod/get_detail` 补全；会员先读 `ulog/continue_list`，
        // 它只认 v10 凭证，v11 Bearer 会员回 1401 时回落到本地进度
        var base = String($root.attr('data-api-base') || '').trim();
        return base.replace(/\/+$/, '');
    }

    function isLoggedIn() {
        if (typeof MAC !== 'undefined' && MAC.User) {
            if (Number(MAC.User.IsLogin) === 1) return true;
            if (typeof MAC.User.getAuthMe === 'function') {
                var me = MAC.User.getAuthMe();
                if (me && Number(me.is_login) === 1) return true;
            }
        }
        return false;
    }

    function isMobileView() {
        try {
            if (window.matchMedia && window.matchMedia('(max-width: 820px)').matches) {
                return true;
            }
        } catch (e) {}
        return (window.innerWidth || document.documentElement.clientWidth || 0) <= 820;
    }

    function readLocalStore() {
        try {
            var raw = window.localStorage.getItem(LS_KEY);
            if (!raw) return {};
            var data = JSON.parse(raw);
            return data && typeof data === 'object' ? data : {};
        } catch (e) {
            return {};
        }
    }

    function writeLocalStore(map) {
        try {
            window.localStorage.setItem(LS_KEY, JSON.stringify(map || {}));
        } catch (e2) {}
    }

    function calcPercent(point, duration) {
        point = Math.max(0, parseInt(point, 10) || 0);
        duration = Math.max(0, parseInt(duration, 10) || 0);
        if (duration <= 0) return 0;
        var p = Math.floor((point * 100) / duration);
        if (p > 100) p = 100;
        if (p < 0) p = 0;
        return p;
    }

    function isValidProgress(point, duration, hideFinished) {
        point = Math.max(0, parseInt(point, 10) || 0);
        duration = Math.max(0, parseInt(duration, 10) || 0);
        if (point < MIN_RESUME_SEC) return false;
        if (duration > MIN_RESUME_SEC && point >= duration * NEAR_END_RATIO) {
            return !hideFinished;
        }
        return true;
    }

    function buildPlayUrl(vodId, sid, nid) {
        var id = parseInt(vodId, 10) || 0;
        if (id <= 0) return '#';
        var s = parseInt(sid, 10) || 1;
        var n = parseInt(nid, 10) || 1;
        // v11 原生播放路由 `play/:id/:sid/:nid`（app/web/route/route.php，始终注册；出厂 url_rule.play 即此形；站长改过规则时
        // 播放页 canonical 指向规则地址）。v10 的 `index.php/vod/play/id/…` 在 v11 是 404
        return siteBase() + '/play/' + id + '/' + s + '/' + n + '.html';
    }

    function buildDetailUrl(vodId) {
        var id = parseInt(vodId, 10) || 0;
        if (id <= 0) return '#';
        // 本地进度行优先用 `get_detail` 的 `vod_link`（按站点 URL 规则），这里只是兜底：v11 原生详情路由 `vod/:id`
        return siteBase() + '/vod/' + id + '.html';
    }

    function apiPreparedPic(raw) {
        return String(raw == null ? '' : raw).trim();
    }

    function coverCtxFromDeclared(raw) {
        var coverMap = {};
        String(raw || '').split(',').forEach(function (row) {
            var parts = String(row || '').split(':');
            var id = String(parts[0] || '').trim();
            if (!id) return;
            coverMap[id] = parts[1] === 'h' ? 'h' : 'v';
        });
        return { coverMap: coverMap, typeParentMap: {} };
    }

    /**
     * 封面横竖优先读 SSR `data-cover-declared`（由 Twig mac_type_cover 拼 id:h|v）；
     * 无声明则空 map，resolve 时默认竖图。不再请求遗留 get_mctheme / get_nav_types。
     */
    function ensureCoverCtx(apiBase) {
        if (coverCtxCache) {
            return $.Deferred().resolve(coverCtxCache).promise();
        }
        if (coverCtxPromise) {
            return coverCtxPromise;
        }
        var $rail = $('#js-continue-watch-rail');
        var declared = $rail.attr('data-cover-declared');
        if (declared != null && String(declared).trim() !== '') {
            coverCtxCache = coverCtxFromDeclared(declared);
        } else {
            coverCtxCache = { coverMap: {}, typeParentMap: {} };
        }
        coverCtxPromise = $.Deferred().resolve(coverCtxCache).promise();
        return coverCtxPromise;
    }

    function resolveTypeId(item) {
        if (!item) return 0;
        if (item.type_id != null && item.type_id !== '') {
            return parseInt(item.type_id, 10) || 0;
        }
        if (item.type && item.type.type_id != null) {
            return parseInt(item.type.type_id, 10) || 0;
        }
        return 0;
    }

    function resolveVodCover(typeId, ctx) {
        ctx = ctx || coverCtxCache || { coverMap: {}, typeParentMap: {} };
        var coverMap = ctx.coverMap || {};
        var typeParentMap = ctx.typeParentMap || {};
        var tid = parseInt(typeId, 10) || 0;
        while (tid > 0) {
            if (coverMap[String(tid)]) return coverMap[String(tid)];
            tid = parseInt(typeParentMap[tid], 10) || 0;
        }
        return 'v';
    }

    function coverOrientForItem(item) {
        return resolveVodCover(resolveTypeId(item), coverCtxCache);
    }

    function localRows(hideFinished, limit) {
        var map = readLocalStore();
        var rows = [];
        Object.keys(map).forEach(function (key) {
            var row = map[key];
            if (!row) return;
            var point = parseInt(row.point, 10) || 0;
            var duration = parseInt(row.duration, 10) || 0;
            if (!isValidProgress(point, duration, hideFinished)) return;
            rows.push({
                vod_id: parseInt(row.vod_id, 10) || 0,
                sid: parseInt(row.sid, 10) || 0,
                nid: parseInt(row.nid, 10) || 0,
                point: point,
                duration: duration,
                percent: calcPercent(point, duration),
                finished: duration > 0 && point >= duration * NEAR_END_RATIO ? 1 : 0,
                updated: parseInt(row.updated, 10) || 0,
                _localKey: key,
            });
        });
        rows.sort(function (a, b) {
            return (b.updated || 0) - (a.updated || 0);
        });
        if (limit > 0 && rows.length > limit) {
            rows = rows.slice(0, limit);
        }
        return rows;
    }

    // /#1296：v11 会员持有 Bearer token（`MacUserAuth`）；`api.php/ulog/*` 只认 v10 凭证，对它回 1401
    function memberAuth() {
        var auth = window.MacUserAuth;
        return auth && typeof auth.getToken === 'function' && typeof auth.apiJson === 'function' && auth.getToken() ? auth : null;
    }

    // 服务端 `created_at` 是站点时区（config/app.php default_timezone）的墙上时间、不带时区；按模板给出的 UTC 偏移（秒）
    // 换成毫秒时间戳，才能与本机进度的 `updated`（Date.now()）比较先后——不能按浏览器时区解析
    var serverUtcOffset = 0;

    function recordTime(createdAt) {
        var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})/.exec(String(createdAt || ''));
        if (!m) return 0;
        return Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]) - serverUtcOffset * 1000;
    }

    /*
     * ：会员的服务端播放进度（v11 `GET /api/user/records?type=4&mid=1`，按 created_at 倒序 = 最近一次写入；
     * `hide_finished=1` 由服务端按 95% 口径过滤，= v10 `Ulog::continueWatchData()`）转成与 localRows() 同形的行，
     * 带 `_recordId` 供删除用。读失败返回 null（调用方回落本地进度）。
     */
    function memberRows(auth, hideFinished, limit) {
        var url = '/api/user/records?type=4&mid=1&per_page=' + Math.min(100, Math.max(1, limit)) + (hideFinished ? '&hide_finished=1' : '');
        return auth.apiJson(siteBase() + url).then(function (r) {
            var items = r && r.ok && r.body && r.body.data ? r.body.data.items : null;
            if (!Array.isArray(items)) return null;
            var rows = [];
            items.forEach(function (it) {
                var point = parseInt(it.position, 10) || 0;
                var duration = parseInt(it.duration, 10) || 0;
                if (!isValidProgress(point, duration, hideFinished)) return;
                rows.push({
                    vod_id: parseInt(it.rid, 10) || 0,
                    sid: parseInt(it.sid, 10) || 0,
                    nid: parseInt(it.nid, 10) || 0,
                    point: point,
                    duration: duration,
                    percent: calcPercent(point, duration),
                    finished: it.finished ? 1 : 0,
                    updated: recordTime(it.created_at),
                    _recordId: parseInt(it.id, 10) || 0,
                });
            });
            return rows;
        }, function () {
            return null;
        });
    }

    /* 服务端与本地合并：同一 vod/sid/nid 取进度较大的那条（另一侧的记录 ID / 本地键一并保留，删除时两边都删）。 */
    function mergeRows(serverRows, local, limit) {
        var byKey = {};
        var out = [];
        serverRows.concat(local).forEach(function (row) {
            if (!row || row.vod_id < 1) return;
            var key = row.vod_id + '_' + row.sid + '_' + row.nid;
            var prev = byKey[key];
            if (!prev) {
                byKey[key] = row;
                out.push(row);
                return;
            }
            var keep = row.point > prev.point ? row : prev;
            var other = keep === row ? prev : row;
            if (!keep._recordId && other._recordId) keep._recordId = other._recordId;
            if (!keep._localKey && other._localKey) keep._localKey = other._localKey;
            keep.updated = Math.max(keep.updated || 0, other.updated || 0);
            out[out.indexOf(prev)] = keep;
            byKey[key] = keep;
        });
        out.sort(function (a, b) {
            return (b.updated || 0) - (a.updated || 0);
        });
        return limit > 0 && out.length > limit ? out.slice(0, limit) : out;
    }

    function fetchVodDetail(apiBase, vodId) {
        return $.ajax({
            url: apiBase + '/vod/get_detail',
            data: { vod_id: vodId },
            dataType: 'json',
        }).then(function (res) {
            if (!res || Number(res.code) !== 1 || !res.info) return null;
            return res.info;
        }, function () {
            return null;
        });
    }

    function episodeNameFromVod(vod, sid, nid) {
        var s = parseInt(sid, 10) || 0;
        var n = parseInt(nid, 10) || 0;
        if (s < 1 || n < 1) return '';
        var list = vod && vod.vod_play_list;
        if (!list || !list[s - 1] || !list[s - 1].urls) return '';
        var ep = list[s - 1].urls[n - 1];
        return ep && ep.name ? String(ep.name) : '';
    }

    function enrichLocalRows(rows, apiBase) {
        var jobs = rows.map(function (row) {
            return fetchVodDetail(apiBase, row.vod_id).then(function (vod) {
                if (!vod) return null;
                var epName = episodeNameFromVod(vod, row.sid, row.nid);
                if (!epName && row.nid > 0) {
                    epName = _L('string_episode_n', '第{n}集', {n: row.nid});
                }
                return {
                    vod_id: row.vod_id,
                    vod_name: vod.vod_name || '',
                    vod_pic: apiPreparedPic(vod.vod_pic),
                    vod_remarks: vod.vod_remarks || '',
                    type_id: parseInt(vod.type_id, 10) || (vod.type && parseInt(vod.type.type_id, 10)) || 0,
                    type: vod.type || null,
                    sid: row.sid,
                    nid: row.nid,
                    point: row.point,
                    duration: row.duration,
                    percent: row.percent,
                    finished: row.finished,
                    episode_name: epName,
                    link_play: buildPlayUrl(row.vod_id, row.sid, row.nid),
                    link_detail: vod.vod_link || buildDetailUrl(row.vod_id),
                    time: row.updated ? Math.floor(row.updated / 1000) : 0,
                    _localKey: row._localKey,
                    _recordId: row._recordId || 0,
                };
            });
        });
        return $.when.apply($, jobs).then(function () {
            var args = arguments;
            var list = [];
            if (rows.length === 1) {
                args = [arguments[0]];
            }
            for (var i = 0; i < args.length; i++) {
                if (args[i]) list.push(args[i]);
            }
            return list;
        });
    }

    function metaText(item) {
        if (item.episode_name) return String(item.episode_name);
        var watched = i18n('string_continue_watch_watched', '已观看');
        return watched + ' ' + (parseInt(item.percent, 10) || 0) + '%';
    }

    function renderItemHtml(item) {
        var name = escHtml(item.vod_name || '');
        var pic = escAttr(apiPreparedPic(item.vod_pic));
        var href = escAttr(item.link_play || item.link_detail || '#');
        var percent = Math.max(0, Math.min(100, parseInt(item.percent, 10) || 0));
        var vodId = parseInt(item.vod_id, 10) || 0;
        var nid = parseInt(item.nid, 10) || 0;
        var finished = isItemFinished(item) ? 1 : 0;
        var orient = coverOrientForItem(item);
        var localKey = item._localKey ? ' data-local-key="' + escAttr(item._localKey) + '"' : '';
        if (item._recordId) localKey += ' data-record-id="' + (parseInt(item._recordId, 10) || 0) + '"';
        var meta = escHtml(metaText(item));
        return (
            '<li class="mac-cw-fab__item" data-vod-id="' + vodId + '" data-nid="' + nid + '" data-finished="' + finished + '" data-cover-orient="' + orient + '"' + localKey + '>' +
            '<a class="mac-cw-fab__row" href="' + href + '" title="' + name + '">' +
            '<span class="mac-cw-fab__thumb mac-cw-fab__thumb--' + orient + ' lazyload" data-original="' + pic + '" role="img" aria-label="' + name + '"></span>' +
            '<span class="mac-cw-fab__body">' +
            '<span class="mac-cw-fab__name">' + name + '</span>' +
            '<span class="mac-cw-fab__meta">' + meta + '</span>' +
            '<span class="mac-cw-fab__bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' + percent + '">' +
            '<span class="mac-cw-fab__bar-fill" style="width:' + percent + '%"></span>' +
            '</span>' +
            '</span>' +
            '</a>' +
            '<button type="button" class="mac-cw-fab__remove" data-vod-id="' + vodId + '" data-nid="' + nid + '"' + localKey + ' aria-label="' + escAttr(i18n('string_continue_watch_remove', '移除')) + '">×</button>' +
            '</li>'
        );
    }

    function renderSkeleton() {
        var html = '';
        var i;
        for (i = 0; i < 4; i++) {
            html += '<li class="mac-cw-fab__skel" aria-hidden="true"><span class="mac-cw-fab__skel-thumb"></span><span class="mac-cw-fab__skel-lines"></span></li>';
        }
        return html;
    }

    function ensureThumbBackground($thumb) {
        var deferred = $.Deferred();
        if (!$thumb || !$thumb.length) {
            deferred.reject();
            return deferred.promise();
        }
        var el = $thumb[0];
        if (el.classList.contains('lazyloaded')) {
            deferred.resolve();
            return deferred.promise();
        }
        var url = String($thumb.attr('data-original') || '').trim();
        if (!url) {
            deferred.reject();
            return deferred.promise();
        }
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.normalizePicUrl === 'function') {
            var normalized = window.MacCatalogMedia.normalizePicUrl(url);
            if (normalized) {
                url = normalized;
            }
        }
        var esc = url.replace(/\\/g, '\\\\').replace(/"/g, '\\"');
        var img = new Image();
        var apply = function () {
            el.style.backgroundImage = 'url("' + esc + '")';
            el.classList.add('lazyloaded');
            el.classList.remove('lazyerror');
            deferred.resolve();
        };
        img.onload = function () {
            if (img.decode && typeof img.decode === 'function') {
                img.decode().then(apply).catch(apply);
            } else {
                apply();
            }
        };
        img.onerror = function () {
            el.classList.add('lazyerror');
            deferred.reject();
        };
        img.src = url;
        return deferred.promise();
    }

    function bindLazy($list) {
        var $first = $list.find('.mac-cw-fab__thumb.lazyload').first();
        var firstReady = $first.length ? ensureThumbBackground($first) : $.Deferred().resolve().promise();
        firstReady.always(function () {
            if (typeof window.macVanillaLazyUpdate === 'function') {
                window.macVanillaLazyUpdate();
            }
        });
    }

    var LS_DISMISS_KEY = 'mac_continue_watch_panel_closed';
    var DRAG_THRESHOLD_PX = 8;

    function isItemFinished(item) {
        if (!item) return true;
        if (Number(item.finished) === 1) return true;
        var point = parseInt(item.point, 10) || 0;
        var duration = parseInt(item.duration, 10) || 0;
        if (duration > MIN_RESUME_SEC && point >= duration * NEAR_END_RATIO) return true;
        var percent = parseInt(item.percent, 10) || 0;
        return percent >= 95;
    }

    function applyTriggerCoverOrient($cover, orient) {
        orient = orient === 'h' ? 'h' : 'v';
        $cover.removeClass('mac-cw-fab__trigger-cover--h mac-cw-fab__trigger-cover--v');
        $cover.addClass('mac-cw-fab__trigger-cover--' + orient);
    }

    function clearTriggerCover($root) {
        var $cover = $root.find('#js-continue-watch-trigger-cover');
        var $ring = $root.find('#js-continue-watch-trigger-ring');
        var $trigger = $root.find('#js-continue-watch-trigger');
        if ($cover.length) {
            $cover.css('background-image', '');
            applyTriggerCoverOrient($cover, 'v');
        }
        if ($ring.length) {
            $ring.attr('stroke-dashoffset', String(TRIGGER_RING_LEN));
        }
        if ($trigger.length) {
            $trigger.attr('title', i18n('string_continue_watch', '继续观看'));
            $trigger.attr('aria-label', i18n('string_continue_watch', '继续观看'));
        }
    }

    function copyThumbBackgroundToTrigger($thumb, $cover) {
        if (!$thumb.length || !$cover.length) return false;
        var node = $thumb[0];
        var bg = node.style.backgroundImage;
        if (!bg || bg === 'none') {
            bg = window.getComputedStyle(node).backgroundImage;
        }
        if (bg && bg !== 'none') {
            var cs = window.getComputedStyle(node);
            $cover.css({
                'background-image': bg,
                'background-size': cs.backgroundSize || 'cover',
                'background-position': cs.backgroundPosition || 'center center',
                'background-repeat': cs.backgroundRepeat || 'no-repeat',
            });
            return true;
        }
        return false;
    }

    function syncTriggerFromFirstThumb($root) {
        var $cover = $root.find('#js-continue-watch-trigger-cover');
        var $ring = $root.find('#js-continue-watch-trigger-ring');
        var $trigger = $root.find('#js-continue-watch-trigger');
        var $thumb = $root.find('#js-continue-watch-list .mac-cw-fab__thumb').first();

        if (!$thumb.length) {
            clearTriggerCover($root);
            return;
        }

        var $item = $thumb.closest('.mac-cw-fab__item');
        var orient = $thumb.hasClass('mac-cw-fab__thumb--h') ? 'h' : 'v';
        applyTriggerCoverOrient($cover, orient);

        if (!copyThumbBackgroundToTrigger($thumb, $cover)) {
            $cover.css('background-image', '');
        }

        var percent = parseInt($item.find('.mac-cw-fab__bar').attr('aria-valuenow'), 10) || 0;
        var offset = TRIGGER_RING_LEN * (1 - percent / 100);
        if ($ring.length) {
            $ring.attr('stroke-dashoffset', String(offset));
        }
        if ($trigger.length) {
            var name = $item.find('.mac-cw-fab__name').text();
            var label = name ? name + ' · ' + percent + '%' : i18n('string_continue_watch', '继续观看');
            $trigger.attr('title', label);
            $trigger.attr('aria-label', label);
        }
    }

    function watchFirstThumbForTrigger($root) {
        var $thumb = $root.find('#js-continue-watch-list .mac-cw-fab__thumb').first();
        if (!$thumb.length) return;
        var el = $thumb[0];
        if (el._macCwThumbSyncObs) {
            try {
                el._macCwThumbSyncObs.disconnect();
            } catch (e0) {}
            el._macCwThumbSyncObs = null;
        }
        ensureThumbBackground($thumb).always(function () {
            syncTriggerFromFirstThumb($root);
        });
        if (typeof MutationObserver === 'undefined') {
            window.setTimeout(function () {
                syncTriggerFromFirstThumb($root);
            }, 200);
            return;
        }
        el._macCwThumbSyncObs = new MutationObserver(function () {
            syncTriggerFromFirstThumb($root);
            if ($thumb.hasClass('lazyloaded') && copyThumbBackgroundToTrigger($thumb, $root.find('#js-continue-watch-trigger-cover'))) {
                try {
                    el._macCwThumbSyncObs.disconnect();
                } catch (e1) {}
                el._macCwThumbSyncObs = null;
            }
        });
        el._macCwThumbSyncObs.observe(el, { attributes: true, attributeFilter: ['class', 'style'] });
    }

    function triggerSize($root) {
        var $trigger = $root.find('#js-continue-watch-trigger');
        var w = $trigger.outerWidth() || 58;
        var h = $trigger.outerHeight() || 58;
        return { w: w, h: h };
    }

    function clampTriggerPos(x, y, $root) {
        var size = triggerSize($root);
        var pad = 8;
        var maxX = Math.max(pad, window.innerWidth - size.w - pad);
        var maxY = Math.max(pad, window.innerHeight - size.h - pad);
        return {
            x: Math.max(pad, Math.min(maxX, x)),
            y: Math.max(pad, Math.min(maxY, y)),
        };
    }

    function resetTriggerDock($root) {
        $root.removeClass('is-docked-custom is-dragging is-panel-flip-x is-panel-flip-y');
        $root.css({ left: '', top: '', right: '', bottom: '' });
    }

    function syncPanelPlacement($root) {
        if (!isMobileView()) return;
        var rect = $root[0].getBoundingClientRect();
        var panelW = Math.min(300, window.innerWidth - 24);
        $root.toggleClass('is-panel-flip-x', rect.left + panelW > window.innerWidth - 12);
        $root.toggleClass('is-panel-flip-y', rect.top < window.innerHeight * 0.42);
    }

    function isPanelDismissed() {
        try {
            return window.sessionStorage.getItem(LS_DISMISS_KEY) === '1';
        } catch (e) {
            return false;
        }
    }

    function dismissPanel($root) {
        try {
            window.sessionStorage.setItem(LS_DISMISS_KEY, '1');
        } catch (e2) {}
        collapsePanel($root);
        showFab($root, false);
    }

    function collapsePanel($root) {
        $root.removeClass('is-expanded is-loading');
        $root.find('#js-continue-watch-trigger').attr('aria-expanded', 'false');
    }

    function expandPanel($root) {
        if (!$root.length || $root.hasClass('fn-hide')) return;
        if (isMobileView()) {
            syncPanelPlacement($root);
        }
        $root.addClass('is-expanded').removeClass('is-loading');
        $root.find('#js-continue-watch-trigger').attr('aria-expanded', 'true');
        applyLang();
    }

    function bindClose($root) {
        $root.off('click.macCwClose').on('click.macCwClose', '#js-continue-watch-close', function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (isMobileView()) {
                collapsePanel($root);
                return;
            }
            dismissPanel($root);
        });
    }

    function bindTrigger($root) {
        var $trigger = $root.find('#js-continue-watch-trigger');
        var dragState = null;

        function pointerPoint(e) {
            if (e.touches && e.touches[0]) {
                return { x: e.touches[0].clientX, y: e.touches[0].clientY };
            }
            return { x: e.clientX, y: e.clientY };
        }

        function clearDragListeners() {
            $(document).off('.macCwDrag');
        }

        function onDragMove(e) {
            if (!dragState) return;
            var pt = pointerPoint(e);
            var dx = pt.x - dragState.startX;
            var dy = pt.y - dragState.startY;
            if (!dragState.dragging) {
                if (Math.abs(dx) + Math.abs(dy) < DRAG_THRESHOLD_PX) return;
                dragState.dragging = true;
                $root.addClass('is-dragging');
            }
            e.preventDefault();
            var next = clampTriggerPos(dragState.originX + dx, dragState.originY + dy, $root);
            $root.addClass('is-docked-custom').css({
                left: next.x + 'px',
                top: next.y + 'px',
                right: 'auto',
                bottom: 'auto',
            });
            syncPanelPlacement($root);
        }

        function onDragEnd(e) {
            if (!dragState) return;
            if (dragState.dragging) {
                syncPanelPlacement($root);
                $root.data('macCwSuppressClick', 1);
                window.setTimeout(function () {
                    $root.removeData('macCwSuppressClick');
                }, 360);
                e.preventDefault();
            }
            $root.removeClass('is-dragging');
            dragState = null;
            clearDragListeners();
        }

        $trigger.off('pointerdown.macCwDrag mousedown.macCwDrag touchstart.macCwDrag')
            .on('pointerdown.macCwDrag mousedown.macCwDrag touchstart.macCwDrag', function (e) {
                if (!isMobileView() || $root.hasClass('is-expanded')) return;
                if (e.type === 'mousedown' && e.button !== 0) return;
                var pt = pointerPoint(e);
                var rect = $root[0].getBoundingClientRect();
                dragState = {
                    startX: pt.x,
                    startY: pt.y,
                    originX: rect.left,
                    originY: rect.top,
                    dragging: false,
                };
                $(document).on('pointermove.macCwDrag mousemove.macCwDrag touchmove.macCwDrag', onDragMove);
                $(document).on('pointerup.macCwDrag mouseup.macCwDrag touchend.macCwDrag pointercancel.macCwDrag touchcancel.macCwDrag', onDragEnd);
            });

        $root.off('click.macCwTrigger', '#js-continue-watch-trigger').on('click.macCwTrigger', '#js-continue-watch-trigger', function (e) {
            if ($root.data('macCwSuppressClick')) {
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            e.preventDefault();
            e.stopPropagation();
            if ($root.hasClass('is-expanded')) {
                collapsePanel($root);
                return;
            }
            expandPanel($root);
        });
        $root.off('click.macCwBackdrop', '#js-continue-watch-backdrop').on('click.macCwBackdrop', '#js-continue-watch-backdrop', function (e) {
            e.preventDefault();
            e.stopPropagation();
            collapsePanel($root);
        });
    }

    function applyLang() {
        if (typeof language_pack !== 'undefined' && language_pack.loadProperties) {
            try {
                language_pack.loadProperties(localStorage.getItem('lang'));
            } catch (e) {}
        }
    }

    function showFab($root, on) {
        if (on) {
            $root.removeClass('fn-hide').attr('aria-hidden', 'false');
        } else {
            $root.addClass('fn-hide').attr('aria-hidden', 'true');
            collapsePanel($root);
        }
    }

    function renderList($root, list) {
        var $ul = $root.find('#js-continue-watch-list');
        if (!list || !list.length) {
            showFab($root, false);
            $ul.empty();
            clearTriggerCover($root);
            return;
        }
        var html = '';
        list.forEach(function (item) {
            html += renderItemHtml(item);
        });
        $ul.html(html);
        bindLazy($ul);
        applyLang();
        $root.removeClass('is-loading');
        watchFirstThumbForTrigger($root);
        if (isPanelDismissed()) {
            showFab($root, false);
            return;
        }
        showFab($root, true);
        if (isMobileView()) {
            collapsePanel($root);
            resetTriggerDock($root);
        }
    }

    function removeLocalProgress(vodId, nid, localKey) {
        var map = readLocalStore();
        if (localKey && map[localKey]) {
            delete map[localKey];
        } else {
            Object.keys(map).forEach(function (key) {
                var row = map[key];
                if (!row) return;
                if (parseInt(row.vod_id, 10) !== parseInt(vodId, 10)) return;
                if (nid !== '' && nid != null && String(nid) !== '' && parseInt(row.nid, 10) !== parseInt(nid, 10)) return;
                delete map[key];
            });
        }
        writeLocalStore(map);
    }

    function bindRemove($root, apiBase) {
        $root.off('click.macContinueRemove').on('click.macContinueRemove', '.mac-cw-fab__remove', function (e) {
            e.preventDefault();
            e.stopPropagation();
            var $btn = $(this);
            var vodId = parseInt($btn.attr('data-vod-id'), 10) || 0;
            var nid = $btn.attr('data-nid');
            var localKey = $btn.attr('data-local-key') || '';
            var recordId = parseInt($btn.attr('data-record-id'), 10) || 0;
            if (vodId < 1) return;

            function afterRemoved() {
                $btn.closest('.mac-cw-fab__item').remove();
                var left = $root.find('.mac-cw-fab__item').length;
                if (!left) {
                    showFab($root, false);
                    clearTriggerCover($root);
                    return;
                }
                watchFirstThumbForTrigger($root);
            }

            var auth = memberAuth();
            if (auth) {
                // ：v11 会员——服务端记录（有的话）与本地进度都删
                removeLocalProgress(vodId, nid, localKey);
                if (!recordId) {
                    afterRemoved();
                    return;
                }
                auth.apiJson(siteBase() + '/api/user/records/' + recordId, { method: 'DELETE' }).then(afterRemoved, afterRemoved);
                return;
            }
            if (isLoggedIn() && apiBase) {
                // 会员列表可能是 1401 回落来的本地进度，本地这条也一并删
                removeLocalProgress(vodId, nid, localKey);
                $.ajax({
                    method: 'POST',
                    url: apiBase + '/ulog/delete_progress',
                    data: { vod_id: vodId, nid: nid },
                    dataType: 'json',
                }).always(afterRemoved);
                return;
            }
            removeLocalProgress(vodId, nid, localKey);
            afterRemoved();
        });
    }

    function loadApiList($root, apiBase, limit, hideFinished) {
        return $.ajax({
            url: apiBase + '/ulog/continue_list',
            data: {
                page: 1,
                limit: limit,
                hide_finished: hideFinished ? 1 : 0,
            },
            dataType: 'json',
        });
    }

    function loadAndRender($root) {
        if (loading) return;
        loading = true;

        var apiBase = apiBaseFromRoot($root);
        var limit = parseInt($root.attr('data-limit'), 10) || 12;
        var hideFinished = String($root.attr('data-hide-finished') || '1') === '1';
        var $ul = $root.find('#js-continue-watch-list');
        $ul.html(renderSkeleton());
        if (!isPanelDismissed()) {
            if (isMobileView()) {
                $root.removeClass('fn-hide is-expanded').addClass('is-loading').attr('aria-hidden', 'false');
            } else {
                showFab($root, true);
            }
        }

        function finish(list) {
            loading = false;
            ensureCoverCtx(apiBase).always(function () {
                renderList($root, list || []);
            });
        }

        var auth = memberAuth();
        serverUtcOffset = parseInt($root.attr('data-server-utc-offset'), 10) || 0;
        if (auth) {
            // ：v11 会员读服务端进度（换设备、清缓存后仍在），与本机进度合并；读失败只用本机进度
            memberRows(auth, hideFinished, limit).then(function (serverRows) {
                var rows = mergeRows(serverRows || [], localRows(hideFinished, 0), limit);
                enrichLocalRows(rows, apiBase).then(finish);
            });
            return;
        }

        if (isLoggedIn() && apiBase) {
            loadApiList($root, apiBase, limit, hideFinished)
                .done(function (res) {
                    if (!res || Number(res.code) === 1401) {
                        enrichLocalRows(localRows(hideFinished, limit), apiBase).then(finish);
                        return;
                    }
                    if (Number(res.code) !== 1) {
                        finish([]);
                        return;
                    }
                    finish(Array.isArray(res.list) ? res.list : []);
                })
                .fail(function () {
                    enrichLocalRows(localRows(hideFinished, limit), apiBase).then(finish);
                });
            return;
        }

        enrichLocalRows(localRows(hideFinished, limit), apiBase).then(finish);
    }

    function initRoot($root) {
        if (!$root.length || $root.data('macContinueInit')) return;
        $root.data('macContinueInit', 1);
        bindClose($root);
        bindTrigger($root);
        bindRemove($root, apiBaseFromRoot($root));
        loadAndRender($root);
    }

    function boot() {
        var $roots = $('#js-continue-watch-rail');
        if (!$roots.length) return;
        try {
            window.localStorage.removeItem('mac_continue_watch_trigger_pos_v1');
        } catch (eLs) {}
        $roots.each(function () {
            initRoot($(this));
        });
        booted = true;
    }

    function reload() {
        loading = false;
        $('#js-continue-watch-rail').each(function () {
            var $r = $(this);
            $r.removeData('macContinueInit');
            initRoot($r);
        });
    }

    $(function () {
        boot();
    });

    document.addEventListener('mac:auth-me-ready', function () {
        if (booted) reload();
        else boot();
    });
})(window.jQuery, window, document);

// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 直播播放页。
 *
 * - 线路：`.live-play__line[data-live-url]`（服务端按 `live_url.sort` 渲染），默认第一条；点击切换，`.js-live-refresh` 重载当前线路。
 * - 播放器：DPlayer；类型照 v10 判定——`.flv`/协议 flv → flv，`.mpd`/dash → dash，`magnet:` → webtorrent（非直播），
 *   `.m3u8`/hls → hls，其余 auto。加载失败显示「如加载失败请刷新」。
 * - 选台器：标签与当前分类的频道由服务端渲染；点别的分类标签用 `GET /api/lives?cate_id=&per_page=100` 换频道列表
 *   （v10 `get_list?cate_id=&limit=100&orderby=sort`）。
 * - 点击：页面加载时 `POST /api/lives/<id>/hit` 一次（v10 `get_detail` 每次访问累加）。
 */
(function (win, doc) {
    'use strict';
    var player = null;

    function detectType(url, protocol) {
        var u = String(url || '').toLowerCase();
        var p = String(protocol || '').toLowerCase();
        if (p === 'flv' || u.indexOf('.flv') > -1) return { type: 'flv', live: true };
        if (p === 'dash' || u.indexOf('.mpd') > -1) return { type: 'dash', live: true };
        if (u.indexOf('magnet:') === 0) return { type: 'webtorrent', live: false };
        if (p === 'hls' || p === 'm3u8' || u.indexOf('.m3u8') > -1) return { type: 'hls', live: true };
        return { type: 'auto', live: true };
    }

    function showFail(root, on) {
        var el = root.querySelector('.live-play__player-fail');
        if (el) el.classList.toggle('mac-hide', !on);
    }

    function destroy() {
        if (player && typeof player.destroy === 'function') {
            try { player.destroy(); } catch (e) { /* ignore */ }
        }
        player = null;
        var cnt = doc.getElementById('live_dplayer_cnt');
        if (cnt) cnt.innerHTML = '';
    }

    function play(root, line) {
        var cnt = doc.getElementById('live_dplayer_cnt');
        var url = line ? line.getAttribute('data-live-url') : '';
        if (!cnt || !url || typeof win.DPlayer !== 'function') {
            showFail(root, true);
            return;
        }
        destroy();
        showFail(root, false);
        var t = detectType(url, line.getAttribute('data-live-protocol'));
        try {
            player = new win.DPlayer({
                container: cnt,
                autoplay: true,
                screenshot: false,
                live: t.live,
                video: { url: url, type: t.type },
                contextmenu: []
            });
            player.on('error', function () { showFail(root, true); });
            player.on('canplay', function () { showFail(root, false); });
            player.on('loadeddata', function () { showFail(root, false); });
            var p = player.play();
            if (p && typeof p.catch === 'function') p.catch(function () {});
        } catch (e) {
            player = null;
            showFail(root, true);
        }
    }

    function activeLine(root) {
        return root.querySelector('.live-play__line.is-active') || root.querySelector('.live-play__line');
    }

    function initLines(root) {
        var lines = root.querySelectorAll('.live-play__line');
        lines.forEach(function (btn) {
            btn.addEventListener('click', function () {
                lines.forEach(function (b) { b.classList.toggle('is-active', b === btn); });
                play(root, btn);
            });
        });
        root.querySelectorAll('.js-live-refresh').forEach(function (btn) {
            btn.addEventListener('click', function () { play(root, activeLine(root)); });
        });
        var first = activeLine(root);
        if (first) play(root, first); else showFail(root, true);
    }

    function channelUrl(root, id) {
        return (window.macLangPath || String)((root.getAttribute('data-play-url-pattern') || '/live/__ID__').replace('__ID__', String(id)));
    }

    function renderChannels(root, items) {
        var list = root.querySelector('.live-play__channel-list');
        if (!list) return;
        var current = root.getAttribute('data-live-id');
        list.innerHTML = '';
        items.forEach(function (ch) {
            var li = doc.createElement('li');
            var isCurrent = String(ch.id) === String(current);
            li.className = 'live-play__channel' + (isCurrent ? ' is-active' : '');
            var a = doc.createElement('a');
            a.className = 'live-play__channel-btn';
            a.href = channelUrl(root, ch.id);
            a.setAttribute('data-live-id', String(ch.id));
            var logo = doc.createElement('span');
            logo.className = 'live-play__channel-logo';
            if (ch.pic) {
                var img = doc.createElement('img');
                img.src = ch.pic;
                img.alt = '';
                img.loading = 'lazy';
                logo.appendChild(img);
            }
            var name = doc.createElement('span');
            name.className = 'live-play__channel-name';
            name.textContent = ch.name || '';
            a.appendChild(logo);
            a.appendChild(name);
            if (isCurrent) {
                var badge = doc.createElement('span');
                badge.className = 'live-play__channel-badge';
                badge.textContent = _L('js_acf254fcb7', '正在播放');
                a.appendChild(badge);
            }
            li.appendChild(a);
            list.appendChild(li);
        });
    }

    function initPicker(root) {
        var tabs = root.querySelectorAll('.live-play__tab');
        tabs.forEach(function (tab) {
            tab.addEventListener('click', function () {
                tabs.forEach(function (t) { t.classList.toggle('is-active', t === tab); });
                fetch('/api/lives?cate_id=' + encodeURIComponent(tab.getAttribute('data-cate-id')) + '&per_page=100', {
                    headers: { 'Accept': 'application/json' },
                    credentials: 'same-origin'
                }).then(function (res) {
                    return res.ok ? res.json() : null;
                }).then(function (body) {
                    if (body && body.data && Array.isArray(body.data.items)) renderChannels(root, body.data.items);
                }).catch(function () {});
            });
        });
    }

    function hit(root) {
        var id = parseInt(root.getAttribute('data-live-id'), 10) || 0;
        if (id < 1) return;
        fetch('/api/lives/' + id + '/hit', {
            method: 'POST',
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).catch(function () {});
    }

    doc.addEventListener('DOMContentLoaded', function () {
        var root = doc.getElementById('live_play_page');
        if (!root) return;
        hit(root);
        initLines(root);
        initPicker(root);
    });
    win.addEventListener('pagehide', destroy);
})(window, document);

/**
 * Kanju 追剧日历：消费 /api/plugins/kanjutheme/watch-calendar*
 * 首页：summary 日条计数 + 切日重绘 .k-chans；/updates：加载更多与排序。
 */
(function () {
    'use strict';

    var API_BASE = '/api/plugins/kanjutheme/watch-calendar';
    var KIND_LABEL = {
        series: '电视剧',
        anime: '动漫',
        movie: '电影',
        variety: '综艺'
    };
    var KIND_ORDER = ['series', 'anime', 'movie', 'variety'];
    /** API 无 channels 时的现网默认四列（非唯一真源）。 */
    function defaultHomeChans() {
        return [
            { key: 'series', name: '电视剧', more: '/type/tv.html' },
            { key: 'movie', name: '电影', more: '/type/movie.html' },
            { key: 'variety', name: '综艺', more: '/type/variety.html' },
            { key: 'hits', name: '热播', more: '/vod' }
        ];
    }

    /** 壳层 SSR data-k-cal-channels 优先，否则 defaultHomeChans。 */
    function homeChanDefs(container) {
        if (container) {
            var raw = container.getAttribute('data-k-cal-channels');
            if (raw) {
                try {
                    var parsed = JSON.parse(raw);
                    if (Array.isArray(parsed) && parsed.length) return parsed;
                } catch (e) { /* ignore */ }
            }
        }
        return defaultHomeChans();
    }

    function calT(key, fallback) {
        try {
            if (window.__kanjuT) {
                var v = window.__kanjuT(key);
                if (v && v !== key) return v;
            }
        } catch (e) { /* ignore */ }
        return fallback || key;
    }

    function emptyCalendarGroups() {
        var g = {};
        KIND_ORDER.forEach(function (k) {
            g[k] = { preview: [], total: 0 };
        });
        return g;
    }

    function countForHomeColumn(key, groups) {
        if (key === 'hits') return mergeHits(groups).length;
        if (key === 'series') {
            return previewItems(groups.series).length + previewItems(groups.anime).length;
        }
        var g = groups[key];
        return g && g.total != null ? (parseInt(g.total, 10) || 0) : previewItems(g || {}).length;
    }

    function placeholderPoster() {
        var root = document.querySelector('[data-k-cal-chans]');
        if (root && root.getAttribute('data-k-ph')) return root.getAttribute('data-k-ph');
        return '/theme/kanju/asset/images/placeholder/poster-1.svg';
    }

    function unitEp() {
        try {
            if (window.__kanjuT && window.__kanjuT('unit_ep')) return window.__kanjuT('unit_ep');
        } catch (e) { /* ignore */ }
        return '部';
    }

    function apiGet(path) {
        return fetch(path, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.json(); })
            .then(function (body) {
                if (!body || body.status !== 'ok') throw new Error('calendar_api');
                return body.data;
            });
    }

    function playHref(vodId) {
        return '/play/' + encodeURIComponent(String(vodId)) + '/1/1';
    }

    function escapeHtml(s) {
        return String(s || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function previewItems(group) {
        if (!group || !group.preview) return [];
        return group.preview;
    }

    function mergeHits(groups) {
        var all = [];
        KIND_ORDER.forEach(function (k) {
            var g = groups[k];
            previewItems(g).forEach(function (it) { all.push(it); });
        });
        all.sort(function (a, b) {
            return (parseFloat(b.heat_score) || 0) - (parseFloat(a.heat_score) || 0);
        });
        return all.slice(0, 4);
    }

    function itemsForHomeColumn(key, groups) {
        if (key === 'hits') return mergeHits(groups);
        if (key === 'series') {
            return previewItems(groups.series).concat(previewItems(groups.anime)).slice(0, 4);
        }
        return previewItems(groups[key] || {}).slice(0, 4);
    }

    function renderMiniItems(items) {
        var ph = placeholderPoster();
        if (!items.length) {
            return '<span class="k-mini__title">' + escapeHtml(calT('cal_empty', '暂无内容')) + '</span>';
        }
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var it = items[i];
            var vid = it.vod_id || it.id;
            var title = it.title || '';
            var pic = it.poster_url || '';
            var sub = it.latest_episode_label || '';
            html += '<a class="k-mini" href="' + escapeHtml(playHref(vid)) + '">'
                + '<img class="k-mini__poster" src="' + escapeHtml(pic || ph) + '" alt="" loading="lazy">'
                + '<span class="k-mini__text"><span class="k-mini__title">' + escapeHtml(title)
                + '</span><span class="k-mini__sub">' + escapeHtml(sub) + '</span></span></a>';
        }
        return html;
    }

    function renderHomeChannelsFromApi(container, channels) {
        if (!container) return;
        channels = channels || [];
        /* 列名以壳层 SSR 为准（默认四列已按站点语言翻译；API 给的是 zh-Hans 原文） */
        var shellNames = {};
        var shell = homeChanDefs(container);
        for (var s = 0; s < shell.length; s++) {
            if (shell[s] && shell[s].key) shellNames[shell[s].key] = shell[s].name;
        }
        var inner = '';
        for (var i = 0; i < channels.length; i++) {
            var col = channels[i];
            var items = col.preview || [];
            var n = col.total != null ? parseInt(col.total, 10) || 0 : items.length;
            var name = shellNames[col.key] != null ? shellNames[col.key] : col.name;
            inner += '<div class="k-chan" data-k-cal-chan="' + escapeHtml(col.key) + '">'
                + '<div class="k-chan__head">'
                + '<a class="k-chan__name" href="' + escapeHtml(col.more || '/vod') + '">' + escapeHtml(name) + '</a>'
                + '<span class="k-chan__count"><b>' + n + '</b></span></div>'
                + '<div class="k-chan__items">' + renderMiniItems(items) + '</div></div>';
        }
        container.innerHTML = inner;
        container.classList.remove('k-chans--pending');
        container.removeAttribute('data-k-cal-pending');
    }

    /**
     * @param {Element} container
     * @param {Array|Object} channelsOrGroups API channels[] 优先；旧 groups 对象走兼容路径
     */
    function renderHomeChannels(container, channelsOrGroups) {
        if (!container) return;
        if (Array.isArray(channelsOrGroups)) {
            renderHomeChannelsFromApi(container, channelsOrGroups);
            return;
        }
        var groups = channelsOrGroups || emptyCalendarGroups();
        var cols = homeChanDefs(container);
        var inner = '';
        for (var c = 0; c < cols.length; c++) {
            var col = cols[c];
            var colItems = itemsForHomeColumn(col.key, groups);
            var n = countForHomeColumn(col.key, groups);
            inner += '<div class="k-chan" data-k-cal-chan="' + escapeHtml(col.key) + '"><div class="k-chan__head">'
                + '<a class="k-chan__name" href="' + escapeHtml(col.more || '/vod') + '">' + escapeHtml(col.name) + '</a>'
                + '<span class="k-chan__count"><b>' + n + '</b></span></div>'
                + '<div class="k-chan__items">' + renderMiniItems(colItems) + '</div></div>';
        }
        container.innerHTML = inner;
        container.classList.remove('k-chans--pending');
        container.removeAttribute('data-k-cal-pending');
    }

    function applySummaryCounts(calEl, days) {
        if (!calEl || !days) return;
        var unit = unitEp();
        var byDate = {};
        for (var i = 0; i < days.length; i++) {
            byDate[days[i].date] = days[i].total;
        }
        var links = calEl.querySelectorAll('.k-cal__day');
        for (var j = 0; j < links.length; j++) {
            var a = links[j];
            var d = a.getAttribute('data-k-cal-date') || '';
            var n = byDate[d];
            if (n === undefined) continue;
            var el = a.querySelector('[data-k-cal-count]');
            if (el) el.textContent = String(n);
            else {
                var b = a.querySelector('b');
                if (b) b.textContent = String(n) + unit;
            }
        }
    }

    /**
     * 切日后回写日条：优先 API day.total（= 四列 total 相加，含热播）；
     * 否则对全部频道列 total 求和（与日徽章口径一致：上面 N = 下面四列之和）。
     */
    function syncDayBarCount(date, channels, dayTotal) {
        if (!date) return;
        var cal = document.querySelector('[data-k-cal]');
        if (!cal) return;
        var total;
        if (dayTotal != null && dayTotal !== '') {
            total = parseInt(dayTotal, 10) || 0;
        } else {
            total = 0;
            var list = channels || [];
            for (var i = 0; i < list.length; i++) {
                var col = list[i];
                if (!col) continue;
                total += col.total != null ? parseInt(col.total, 10) || 0 : (col.preview || []).length;
            }
        }
        var links = cal.querySelectorAll('.k-cal__day');
        for (var k = 0; k < links.length; k++) {
            var a = links[k];
            if ((a.getAttribute('data-k-cal-date') || '') !== date) continue;
            var el = a.querySelector('[data-k-cal-count]');
            if (el) el.textContent = String(total);
            break;
        }
    }


    function currentWeekParam() {
        return 'current';
    }

    function homeCalendarChans() {
        return document.querySelector('[data-k-cal-chans]');
    }

    function isHomePath() {
        var path = (location.pathname || '/').replace(/\/+$/, '') || '/';
        return path === '/';
    }

    function setCalDaySelected(cal, date) {
        if (!cal || !date) return;
        var links = cal.querySelectorAll('.k-cal__day');
        for (var i = 0; i < links.length; i++) {
            var a = links[i];
            var d = a.getAttribute('data-k-cal-date') || '';
            if (d === date) a.setAttribute('aria-current', 'date');
            else a.removeAttribute('aria-current');
        }
    }

    function pickCalDate(cal) {
        if (!cal) return '';
        var cur = cal.querySelector('.k-cal__day[aria-current="date"]');
        if (cur) return cur.getAttribute('data-k-cal-date') || '';
        var today = cal.querySelector('[data-today]');
        if (today) return today.getAttribute('data-k-cal-date') || '';
        var first = cal.querySelector('.k-cal__day');
        return first ? (first.getAttribute('data-k-cal-date') || '') : '';
    }

    function loadHomeDay(chans, date) {
        if (!chans || !date) return Promise.resolve();
        chans.classList.add('is-cal-loading');
        var qs = '?week=' + encodeURIComponent(currentWeekParam())
            + '&date=' + encodeURIComponent(date)
            + '&kind=all&limit=4&sort=heat';
        return apiGet(API_BASE + qs).then(function (data) {
            var day = (data.days || [])[0];
            if (!day) {
                renderHomeChannels(chans, emptyCalendarGroups());
                return;
            }
            if (day.channels && Array.isArray(day.channels)) {
                renderHomeChannelsFromApi(chans, day.channels);
                syncDayBarCount(date, day.channels, day.total);
                return;
            }
            if (day.groups) {
                renderHomeChannels(chans, day.groups);
                return;
            }
            renderHomeChannels(chans, emptyCalendarGroups());
        }).finally(function () {
            chans.classList.remove('is-cal-loading');
        });
    }

    function bindCalDayListener() {
        if (window.__kanjuCalDayBound) return;
        window.__kanjuCalDayBound = true;
        window.addEventListener('kanju:cal-day', function (ev) {
            if (!isHomePath()) return;
            var date = ev.detail && ev.detail.date;
            if (!date) return;
            var chans = homeCalendarChans();
            if (!chans) return;
            var cal = document.querySelector('[data-k-cal]');
            if (cal) setCalDaySelected(cal, date);
            chans.setAttribute('data-k-cal-date', date);
            loadHomeDay(chans, date).catch(function () {
                renderHomeChannels(chans, emptyCalendarGroups());
            });
        });
    }

    function initHomeCalendar(root) {
        bindCalDayListener();
        if (!isHomePath()) return;

        var scope = root || document;
        var cal = scope.querySelector('[data-k-cal]');
        var chans = scope.querySelector('[data-k-cal-chans]');
        if (!cal) return;

        apiGet(API_BASE + '/summary?week=' + encodeURIComponent(currentWeekParam()) + '&_ts=' + Date.now())
            .then(function (data) {
                applySummaryCounts(cal, data.days || []);
            })
            .catch(function () { /* 空快照保持 twig 初值 */ });

        var initial = pickCalDate(cal);
        if (initial) {
            setCalDaySelected(cal, initial);
            if (chans) chans.setAttribute('data-k-cal-date', initial);
        }

        if (chans && !chans.getAttribute('data-k-cal-loaded')) {
            chans.setAttribute('data-k-cal-loaded', '1');
            if (initial) {
                loadHomeDay(chans, initial).catch(function () {
                    renderHomeChannels(chans, emptyCalendarGroups());
                });
            }
        }
    }

    function renderUpdGrid(items) {
        var ph = placeholderPoster();
        var html = '';
        for (var i = 0; i < items.length; i++) {
            var it = items[i];
            var vid = it.vod_id || it.id;
            var pic = it.poster_url || it.pic || '';
            var title = it.title || it.name || '';
            var meta = it.latest_episode_label || it.meta || '';
            html += '<a class="k-upd__item" href="' + escapeHtml(playHref(vid)) + '"><article class="k-upd__card">'
                + '<span class="k-upd__poster"><img src="' + escapeHtml(pic || ph) + '" alt="" loading="lazy" decoding="async"></span>'
                + '<div class="k-upd__copy"><h3>' + escapeHtml(title) + '</h3>';
            if (meta) html += '<p>' + escapeHtml(meta) + '</p>';
            html += '</div></article></a>';
        }
        return html;
    }

    function initUpdatesPage(root) {
        var scope = root || document;
        var page = scope.querySelector('.k-upd');
        if (!page || page.getAttribute('data-k-upd-api-bound')) return;
        page.setAttribute('data-k-upd-api-bound', '1');

        var week = page.getAttribute('data-k-upd-week') || 'current';
        var date = page.getAttribute('data-k-upd-date') || '';
        var sortEl = page.querySelector('[data-k-upd-sort]');
        var sort = sortEl && sortEl.value ? sortEl.value : 'heat';

        function fetchChannel(channelKey, cursor, limit) {
            var q = '?week=' + encodeURIComponent(week)
                + '&date=' + encodeURIComponent(date)
                + '&kind=all'
                + '&sort=' + encodeURIComponent(sort === 'year' ? 'year' : 'heat')
                + '&limit=' + encodeURIComponent(String(limit || 12))
                + '&channel=' + encodeURIComponent(channelKey);
            if (cursor) q += '&cursor=' + encodeURIComponent(cursor);
            return apiGet(API_BASE + q);
        }

        function findChannel(channels, key) {
            for (var i = 0; i < channels.length; i++) {
                if (channels[i] && channels[i].key === key) return channels[i];
            }
            return null;
        }

        page.querySelectorAll('[data-k-upd-more]').forEach(function (btn) {
            if (btn.getAttribute('data-k-cal-more-bound')) return;
            btn.setAttribute('data-k-cal-more-bound', '1');
            btn.addEventListener('click', function () {
                var panel = btn.closest('[data-k-upd-panel]');
                if (!panel) return;
                var channelKey = panel.getAttribute('data-k-upd-kind') || '';
                if (!channelKey) return;
                var cursor = btn.getAttribute('data-k-cal-cursor') || '';
                var grid = panel.querySelector('.k-upd__grid');
                btn.disabled = true;
                fetchChannel(channelKey, cursor, 12).then(function (data) {
                    var day = (data.days || [])[0];
                    var ch = day ? findChannel(day.channels || [], channelKey) : null;
                    if (!ch) return;
                    var items = ch.preview || [];
                    if (grid && items.length) {
                        grid.insertAdjacentHTML('beforeend', renderUpdGrid(items));
                    }
                    var next = ch.cursor || null;
                    if (next) {
                        btn.setAttribute('data-k-cal-cursor', next);
                        btn.disabled = false;
                    } else {
                        var wrap = btn.closest('.k-upd__loadmore');
                        var shownDone = panel.querySelectorAll('.k-upd__item').length;
                        if (wrap) {
                            wrap.classList.add('k-upd__loadmore--done');
                            wrap.textContent = '本频道已全部展示 · 共 ' + shownDone + ' ' + unitEp();
                        }
                    }
                    var head = panel.querySelector('.k-upd__ghead span');
                    if (head && ch.total !== undefined) {
                        var shown = panel.querySelectorAll('.k-upd__item').length;
                        head.textContent = shown + ' / ' + ch.total + ' ' + unitEp();
                    }
                }).catch(function () {
                    btn.disabled = false;
                    if (window.kanjuToast) window.kanjuToast(window.__kanjuT ? window.__kanjuT('act_failed') : '加载失败');
                });
            });
        });

        if (sortEl && !sortEl.getAttribute('data-k-cal-sort-bound')) {
            sortEl.setAttribute('data-k-cal-sort-bound', '1');
            sortEl.addEventListener('change', function () {
                try {
                    var u = new URL(window.location.href);
                    u.searchParams.set('sort', sortEl.value);
                    window.location.href = u.pathname + u.search;
                } catch (e) {
                    window.location.reload();
                }
            });
        }
    }

    function initKanjuCalendar(root) {
        initHomeCalendar(root);
        initUpdatesPage(root);
    }

    window.kanjuInitCalendar = initKanjuCalendar;

    // app.js 的 onReady 可能早于本文件执行，DOMContentLoaded 后再补一次首页/updates 绑定
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            initKanjuCalendar(document);
        });
    } else {
        initKanjuCalendar(document);
    }
})();

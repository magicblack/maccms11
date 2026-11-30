/**
 * 午夜剧场 · 动态 tab：配置分类片库竖滑 + HLS 播放 + 聊天室评论
 */
(function () {
    'use strict';

    var ICO = {
        heart: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M19 14c1.49-1.46 3-3.21 3-5.5A5.5 5.5 0 0 0 16.5 3c-1.76 0-3 .5-4.5 2-1.5-1.5-2.74-2-4.5-2A5.5 5.5 0 0 0 2 8.5c0 2.3 1.5 4.05 3 5.5l7 7Z"/></svg>',
        chat: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7.9 20A9 9 0 1 0 4 16.1L2 22Z"/></svg>',
        volume: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/></svg>',
        mute: '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M11 5 6 9H2v6h4l5 4z"/><path d="m22 9-6 6"/><path d="m16 9 6 6"/></svg>',
        play: '<svg viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" stroke="none" d="M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z"/></svg>',
    };

    function midT(key, fb) {
        if (window.__kanjuLabel) return window.__kanjuLabel(key, fb);
        var v = window.__kanjuT ? window.__kanjuT(key) : key;
        return (v && v !== key) ? v : (fb || key);
    }

    function escHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function shortApi() {
        return window.kanjuShortFeed || null;
    }

    function formatRelTime(iso) {
        var t = Date.parse(iso || '');
        if (!isFinite(t)) return '';
        var diff = Math.max(0, Date.now() - t);
        var mins = Math.floor(diff / 60000);
        if (mins < 1) return '刚刚';
        if (mins < 60) return mins + ' 分钟前';
        var h = Math.floor(mins / 60);
        if (h < 24) return h + ' 小时前';
        return Math.floor(h / 24) + ' 天前';
    }

    function guestChatName() {
        var key = 'kanju_chat_guest_name';
        try {
            var saved = localStorage.getItem(key);
            if (saved) return saved;
            var n = '观众' + String(Math.floor(1000 + Math.random() * 9000));
            localStorage.setItem(key, n);
            return n;
        } catch (e) {
            return '观众';
        }
    }

    function chatFetch(path, opts) {
        opts = opts || {};
        var headers = Object.assign({ Accept: 'application/json' }, opts.headers || {});
        if (window.__kanjuBearer) headers.Authorization = 'Bearer ' + window.__kanjuBearer;
        return fetch(path, {
            method: opts.method || 'GET',
            credentials: 'same-origin',
            headers: headers,
            body: opts.body,
        }).then(function (r) {
            return r.json().catch(function () { return null; }).then(function (body) {
                return { ok: r.ok, status: r.status, body: body };
            });
        });
    }

    function initMidnightFeed(scope) {
        var roots = (scope || document).querySelectorAll('[data-k-mid-feed]:not([data-k-mid-feed-bound])');
        for (var r = 0; r < roots.length; r++) {
            bindFeedRoot(roots[r]);
        }
    }

    function bindFeedRoot(feedRoot) {
        feedRoot.setAttribute('data-k-mid-feed-bound', '1');
        var feedPager = feedRoot.querySelector('[data-k-mid-feed-pager]');
        var feedEmpty = feedRoot.querySelector('[data-k-mid-feed-empty]');
        var feedCount = feedRoot.querySelector('[data-k-mid-feed-count]');
        var feedUrl = feedRoot.getAttribute('data-feed-url') || '';
        var feedOrder = feedRoot.getAttribute('data-feed-order') || 'time';
        var feedIdx = 0;
        var feedMuted = true;
        var chatAfterId = 0;
        var chatPollTimer = null;

        function syncFeedCount() {
            if (!feedCount || !feedPager) return;
            var n = feedPager.querySelectorAll('[data-k-mid-feed-slide]').length;
            feedCount.textContent = n ? ((feedIdx + 1) + ' / ' + n) : '0 / 0';
        }

        /** PC 左侧「接下来」：当前条之后最多 8 条封面（对齐短剧页 syncNextRail） */
        function syncNextRail() {
            var rail = feedRoot.querySelector('[data-k-mid-feed-next]');
            var list = rail && rail.querySelector('[data-k-mid-feed-next-list]');
            if (!list || !feedPager) return;
            list.textContent = '';
            var slides = feedPager.querySelectorAll('[data-k-mid-feed-slide]');
            var n = 0;
            for (var i = feedIdx + 1; i < slides.length && n < 8; i++, n++) {
                var s = slides[i];
                var pic = s.getAttribute('data-pic') || '';
                var title = s.getAttribute('data-title') || '';
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'k-mid-feed__next-item';
                btn.setAttribute('data-k-mid-feed-goto', String(i));
                btn.title = title;
                btn.setAttribute('aria-label', title || midT('short_next_up', '接下来'));
                var img = document.createElement('img');
                img.src = pic;
                img.alt = '';
                img.loading = 'lazy';
                img.decoding = 'async';
                img.draggable = false;
                img.addEventListener('load', function () {
                    btn.classList.remove('is-portrait-fallback');
                });
                img.addEventListener('error', function () {
                    btn.classList.add('is-portrait-fallback');
                });
                if (!pic) btn.classList.add('is-portrait-fallback');
                var label = document.createElement('span');
                label.textContent = title;
                btn.appendChild(img);
                btn.appendChild(label);
                list.appendChild(btn);
            }
            if (rail) rail.hidden = n === 0;
        }

        function slideHtml(it, idx, isFirst) {
            var pic = it.poster_url || it.pic || '';
            var title = it.title || it.name || '';
            var heat = it.heat || 0;
            var comments = parseInt(it.comment_count, 10);
            if (!isFinite(comments) || comments < 0) comments = 0;
            var likes = parseInt(it.like_count, 10);
            if (!isFinite(likes) || likes < 0) likes = 0;
            var vid = parseInt(it.vod_id || it.id, 10) || 0;
            var when = formatRelTime(it.published_at || '');
            var heatLine = heat
                ? ('<p class="k-midnight-feed__cap">' + midT('trend_heat', '热度') + ' ' + heat + '</p>')
                : '';
            return (
                '<section class="k-midnight-feed__slide' + (isFirst ? ' is-active' : '') + '" data-k-mid-feed-slide data-index="' + idx + '" data-vod-id="' + vid + '" data-play-url="" data-pic="' + escHtml(pic) + '" data-title="' + escHtml(title) + '" role="listitem">' +
                '<div class="k-midnight-feed__media is-cover" data-k-playing="0">' +
                '<div class="k-midnight-feed__backdrop" style="' + (pic ? ('background-image:url(\'' + escHtml(pic) + '\')') : '') + '"></div>' +
                '<img src="' + escHtml(pic) + '" alt="" draggable="false" decoding="async" onerror="this.style.opacity=.25">' +
                '<video class="k-midnight-feed__video short-drama-video" autoplay muted playsinline webkit-playsinline preload="auto" poster="' + escHtml(pic) + '" aria-label="' + escHtml(title) + '"></video>' +
                '<button type="button" class="k-midnight-feed__play" data-k-mid-feed-play aria-label="' + midT('mid_feed_play', '播放') + '">' + ICO.play + '</button>' +
                '<div class="k-midnight-feed__spinner" data-k-mid-feed-spin' + (isFirst ? '' : ' hidden') + '></div>' +
                '</div>' +
                '<div class="k-midnight-feed__progress" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">' +
                '<span class="k-midnight-feed__progress-track"><i class="k-midnight-feed__progress-fill"></i></span></div>' +
                '<div class="k-midnight-feed__content">' +
                '<header class="k-midnight-feed__author">' +
                '<img class="k-midnight-feed__av" src="' + escHtml(pic) + '" alt="" loading="lazy" onerror="this.style.opacity=.4">' +
                '<div class="k-midnight-feed__who"><strong>' + escHtml(title) + '</strong><time>' + escHtml(when) + '</time></div>' +
                '<div class="k-midnight-feed__rail">' +
                '<button type="button" class="k-midnight-feed__act" data-k-mid-feed-like aria-pressed="false" aria-label="' + midT('mid_feed_like', '点赞') + '">' +
                '<span class="k-midnight-feed__act-ico">' + ICO.heart + '</span><b data-k-mid-feed-like-n>' + likes + '</b></button>' +
                '<button type="button" class="k-midnight-feed__act" data-k-mid-feed-cmt aria-label="' + midT('mid_feed_comment', '评论') + '">' +
                '<span class="k-midnight-feed__act-ico">' + ICO.chat + '</span><b data-k-mid-feed-cmt-n>' + comments + '</b></button>' +
                '<button type="button" class="k-midnight-feed__act is-muted" data-k-mid-feed-mute aria-pressed="true" aria-label="' + midT('mid_feed_mute', '静音') + '">' +
                '<span class="k-midnight-feed__act-ico" data-k-mid-feed-mute-ico>' + ICO.mute + '</span><span data-k-mid-feed-mute-lab>' + midT('mid_feed_mute', '静音') + '</span></button>' +
                '</div></header>' +
                heatLine +
                '</div></section>'
            );
        }

        function appendSlides(items) {
            if (!feedPager || !items || !items.length) return;
            var start = feedPager.querySelectorAll('[data-k-mid-feed-slide]').length;
            var html = '';
            for (var i = 0; i < items.length; i++) {
                html += slideHtml(items[i], start + i, start === 0 && i === 0);
            }
            feedPager.insertAdjacentHTML('beforeend', html);
            syncSnapHeight();
            if (feedEmpty) feedEmpty.hidden = feedPager.children.length > 0;
            syncFeedCount();
            syncNextRail();
        }

        function resetPager() {
            if (feedPager) feedPager.innerHTML = '';
            feedRoot.setAttribute('data-feed-cursor', '');
            feedIdx = 0;
            syncNextRail();
        }

        function loadFeed(opts) {
            opts = opts || {};
            if (!feedUrl || feedRoot.__kFeedLoading) return Promise.resolve();
            feedRoot.__kFeedLoading = true;
            if (opts.reset) resetPager();
            var cursor = opts.reset ? '' : (feedRoot.getAttribute('data-feed-cursor') || '');
            if (!opts.reset && cursor === '' && feedPager && feedPager.children.length) {
                feedRoot.__kFeedLoading = false;
                return Promise.resolve();
            }
            var qs = 'limit=12&order=' + encodeURIComponent(feedOrder);
            if (cursor) qs += '&cursor=' + encodeURIComponent(cursor);
            var url = feedUrl + (feedUrl.indexOf('?') >= 0 ? '&' : '?') + qs;
            return fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    if (!j || j.status !== 'ok' || !j.data) return;
                    var d = j.data;
                    feedRoot.setAttribute('data-feed-cursor', d.next_cursor || '');
                    appendSlides(d.items || []);
                    if (opts.reset && feedPager && feedPager.querySelector('[data-k-mid-feed-slide]')) {
                        activateSlide(feedPager.querySelector('[data-k-mid-feed-slide].is-active') || feedPager.querySelector('[data-k-mid-feed-slide]'));
                    }
                })
                .catch(function (err) { console.warn('[midnight-feed]', err); })
                .then(function () { feedRoot.__kFeedLoading = false; });
        }

        function nearestSlide() {
            if (!feedPager) return null;
            var slides = feedPager.querySelectorAll('[data-k-mid-feed-slide]');
            if (!slides.length) return null;
            var mid = feedPager.scrollTop + feedPager.clientHeight / 2;
            var best = slides[0];
            var bestDist = Infinity;
            for (var i = 0; i < slides.length; i++) {
                var el = slides[i];
                var center = el.offsetTop + el.offsetHeight / 2;
                var d = Math.abs(center - mid);
                if (d < bestDist) {
                    bestDist = d;
                    best = el;
                }
            }
            return best;
        }

        function feedPanelVisible() {
            var panel = feedRoot.closest('[data-k-mid-panel]');
            return !panel || !panel.hidden;
        }

        function syncSlidePlayState(slide) {
            if (!slide) return;
            var media = slide.querySelector('.k-midnight-feed__media');
            var video = slide.querySelector('video');
            if (!media || !video) return;
            var on = !video.paused && !video.ended;
            media.classList.toggle('is-live', on);
            media.setAttribute('data-k-playing', on ? '1' : '0');
            var sp = slide.querySelector('[data-k-mid-feed-spin]');
            if (sp && on) sp.hidden = true;
        }

        function bindSlidePlayState(slide) {
            var video = slide && slide.querySelector('video');
            if (!video || video.getAttribute('data-k-mid-play-bound') === '1') return;
            video.setAttribute('data-k-mid-play-bound', '1');
            video.addEventListener('play', function () { syncSlidePlayState(slide); });
            video.addEventListener('playing', function () { syncSlidePlayState(slide); });
            video.addEventListener('pause', function () { syncSlidePlayState(slide); });
        }

        function activateSlide(slide) {
            var api = shortApi();
            if (!slide || !feedPager || !api) return;
            if (!feedPanelVisible()) return;
            var slides = feedPager.querySelectorAll('[data-k-mid-feed-slide]');
            var idx = parseInt(slide.getAttribute('data-index'), 10) || 0;
            feedIdx = idx;
            for (var i = 0; i < slides.length; i++) {
                var s = slides[i];
                var on = s === slide;
                s.classList.toggle('is-active', on);
                var sp = s.querySelector('[data-k-mid-feed-spin]');
                if (sp) sp.hidden = !on;
                if (!on) api.pauseSlide(s);
            }
            syncFeedCount();
            syncNextRail();
            var ambient = feedRoot.querySelector('[data-k-mid-feed-ambient]');
            if (ambient) {
                var pic = slide.getAttribute('data-pic') || '';
                ambient.style.backgroundImage = pic ? ('url("' + pic.replace(/"/g, '') + '")') : '';
            }
            bindSlidePlayState(slide);
            var video = slide.querySelector('video');
            if (video) {
                video.muted = !!feedMuted;
                video.defaultMuted = !!feedMuted;
                if (feedMuted) video.setAttribute('muted', '');
            }
            api.playSlide(slide, { silent: true, muted: feedMuted }).then(function () {
                if (!feedPanelVisible()) {
                    api.pauseSlide(slide);
                    syncSlidePlayState(slide);
                    return;
                }
                syncSlidePlayState(slide);
                if (video && video.paused && slide.classList.contains('is-active')) {
                    video.muted = true;
                    var retry = video.play();
                    if (retry && retry.catch) retry.catch(function () {});
                }
            });
            var cursor = feedRoot.getAttribute('data-feed-cursor') || '';
            if (cursor && idx >= slides.length - 3) loadFeed();
        }

        function syncSnapHeight() {
            if (!feedPager) return;
            var h = feedPager.clientHeight;
            if (h > 0) feedPager.style.setProperty('--k-mid-snap-h', h + 'px');
        }

        var wheelAccum = 0;
        var wheelLockUntil = 0;

        function slideCount() {
            return feedPager ? feedPager.querySelectorAll('[data-k-mid-feed-slide]').length : 0;
        }

        function clampIndex(index, count) {
            if (count <= 0) return 0;
            return Math.max(0, Math.min(count - 1, index));
        }

        function indexFromScroll() {
            var h = Math.max(1, feedPager.clientHeight || 1);
            return clampIndex(Math.round(feedPager.scrollTop / h), slideCount());
        }

        function goToIndex(index, behavior) {
            if (!feedPager) return;
            syncSnapHeight();
            var count = slideCount();
            var i = clampIndex(index, count);
            var h = Math.max(1, feedPager.clientHeight || 1);
            feedPager.scrollTo({ top: h * i, behavior: behavior || 'smooth' });
            var slides = feedPager.querySelectorAll('[data-k-mid-feed-slide]');
            if (slides[i] && !slides[i].classList.contains('is-active')) activateSlide(slides[i]);
            else {
                feedIdx = i;
                syncFeedCount();
                syncNextRail();
            }
        }

        function paintChat(panel, slide, rows) {
            if (!panel) return;
            var title = panel.querySelector('[data-k-mfc-title]');
            var list = panel.querySelector('[data-k-mfc-list]');
            var empty = panel.querySelector('[data-k-mfc-empty]');
            if (!list) return;
            var keepEmpty = empty;
            list.innerHTML = '';
            if (keepEmpty) list.appendChild(keepEmpty);
            if (!rows.length) {
                if (keepEmpty) keepEmpty.hidden = false;
            } else {
                if (keepEmpty) keepEmpty.hidden = true;
                for (var i = 0; i < rows.length; i++) {
                    var row = rows[i];
                    var name = row.user_name || '观众';
                    var item = document.createElement('div');
                    item.className = 'k-mfc__item';
                    item.innerHTML =
                        '<span class="k-mfc__av" aria-hidden="true">' + escHtml(name.charAt(0)) + '</span>' +
                        '<div class="k-mfc__body"><strong>' + escHtml(name) + '</strong>' +
                        '<time>' + escHtml(formatRelTime(row.created_at) || '刚刚') + '</time>' +
                        '<p>' + escHtml(row.content || '') + '</p></div>';
                    list.appendChild(item);
                }
            }
            if (title) title.textContent = '评论 (' + rows.length + ')';
            if (slide) {
                var cnt = slide.querySelector('[data-k-mid-feed-cmt-n]');
                if (cnt) cnt.textContent = String(rows.length);
            }
        }

        function pullChat(panel, slide, vodId, afterId) {
            var url = '/api/chatroom/messages?vod_id=' + encodeURIComponent(vodId) +
                '&after_id=' + encodeURIComponent(afterId || 0) + '&limit=80';
            return chatFetch(url).then(function (res) {
                if (!res.body || res.body.status !== 'ok') return [];
                return Array.isArray(res.body.data) ? res.body.data : [];
            }).then(function (rows) {
                if (afterId > 0) {
                    var merged = panel.__kChatRows || [];
                    var seen = {};
                    for (var i = 0; i < merged.length; i++) seen[merged[i].id] = true;
                    for (var j = 0; j < rows.length; j++) {
                        if (!seen[rows[j].id]) merged.push(rows[j]);
                    }
                    panel.__kChatRows = merged;
                } else {
                    panel.__kChatRows = rows.slice();
                }
                var all = panel.__kChatRows || [];
                for (var k = 0; k < all.length; k++) {
                    var nid = parseInt(all[k].id, 10) || 0;
                    if (nid > chatAfterId) chatAfterId = nid;
                }
                paintChat(panel, slide, all);
                return all;
            });
        }

        function stopChatPoll() {
            if (chatPollTimer) {
                clearInterval(chatPollTimer);
                chatPollTimer = null;
            }
        }

        function startChatPoll(panel, slide, vodId) {
            stopChatPoll();
            chatPollTimer = setInterval(function () {
                if (document.hidden || panel.hidden) {
                    stopChatPoll();
                    return;
                }
                pullChat(panel, slide, vodId, chatAfterId);
            }, 5000);
        }

        function openFeedComments(slide) {
            if (!slide || !window.kanjuOverlay) return;
            var vodId = parseInt(slide.getAttribute('data-vod-id'), 10) || 0;
            if (vodId <= 0) return;
            var panel = document.querySelector('[data-k-ov="midnight-feed-cmt"]');
            if (!panel) return;
            panel.setAttribute('data-k-mfc-vod', String(vodId));
            panel.__kMfcSlide = slide;
            chatAfterId = 0;
            panel.__kChatRows = [];
            pullChat(panel, slide, vodId, 0).then(function () {
                startChatPoll(panel, slide, vodId);
            });
            window.kanjuOverlay.open('midnight-feed-cmt');
            var input = panel.querySelector('[data-k-mfc-input]');
            if (input) {
                input.value = '';
                setTimeout(function () { try { input.focus({ preventScroll: true }); } catch (e) {} }, 0);
            }
            if (panel.getAttribute('data-k-mfc-bound') === '1') return;
            panel.setAttribute('data-k-mfc-bound', '1');
            var submit = panel.querySelector('[data-k-mfc-submit]');
            function doSend() {
                var curVod = parseInt(panel.getAttribute('data-k-mfc-vod'), 10) || 0;
                var text = input ? input.value.trim() : '';
                if (!curVod || !text) return;
                var payload = { vod_id: curVod, content: text };
                if (!window.__kanjuBearer) payload.name = guestChatName();
                chatFetch('/api/chatroom/messages', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                }).then(function (res) {
                    if (res.status === 401) {
                        if (window.kanjuToast) window.kanjuToast(midT('login_required', '请先登录'));
                        return;
                    }
                    if (!res.ok || !res.body || res.body.status !== 'ok') {
                        if (window.kanjuToast) window.kanjuToast((res.body && res.body.message) || midT('bind_send_fail', '发送失败'));
                        return;
                    }
                    if (input) input.value = '';
                    var curSlide = panel.__kMfcSlide ||
                        feedPager.querySelector('[data-k-mid-feed-slide][data-vod-id="' + curVod + '"]');
                    if (res.body.data) {
                        var rows = panel.__kChatRows || [];
                        rows.push(res.body.data);
                        panel.__kChatRows = rows;
                        paintChat(panel, curSlide, rows);
                        var nid = parseInt(res.body.data.id, 10) || 0;
                        if (nid > chatAfterId) chatAfterId = nid;
                    } else {
                        pullChat(panel, curSlide, curVod, chatAfterId);
                    }
                    if (window.kanjuToast) window.kanjuToast(midT('toast_comment_ok', '评论已发送'));
                });
            }
            if (submit) submit.addEventListener('click', doSend);
            if (input) input.addEventListener('keydown', function (ev) {
                if (ev.key === 'Enter') { ev.preventDefault(); doSend(); }
            });
        }

        feedRoot.addEventListener('click', function (e) {
            var goto = e.target.closest && e.target.closest('[data-k-mid-feed-goto]');
            if (!goto) return;
            e.preventDefault();
            goToIndex(parseInt(goto.getAttribute('data-k-mid-feed-goto'), 10) || 0);
        });

        loadFeed({ reset: true });

        var prev = feedRoot.querySelector('[data-k-mid-feed-prev]');
        var next = feedRoot.querySelector('[data-k-mid-feed-next]');
        if (prev) prev.addEventListener('click', function () { goToIndex(indexFromScroll() - 1); });
        if (next) next.addEventListener('click', function () { goToIndex(indexFromScroll() + 1); });

        if (feedPager) {
            syncSnapHeight();
            if (window.ResizeObserver) {
                var snapRo = new ResizeObserver(function () { syncSnapHeight(); });
                snapRo.observe(feedPager);
            } else {
                window.addEventListener('resize', syncSnapHeight);
            }
            var scrollFrame = 0;
            feedPager.addEventListener('scroll', function () {
                if (scrollFrame) return;
                scrollFrame = window.requestAnimationFrame(function () {
                    scrollFrame = 0;
                    var i = indexFromScroll();
                    var slides = feedPager.querySelectorAll('[data-k-mid-feed-slide]');
                    if (slides[i] && !slides[i].classList.contains('is-active')) activateSlide(slides[i]);
                    else {
                        feedIdx = i;
                        syncFeedCount();
                        syncNextRail();
                    }
                });
            }, { passive: true });
            var fineWheel = window.matchMedia && window.matchMedia('(min-width: 1024px) and (pointer: fine)');
            feedPager.addEventListener('wheel', function (e) {
                if (!fineWheel || !fineWheel.matches || e.ctrlKey || slideCount() <= 1) return;
                e.preventDefault();
                var now = performance.now();
                if (now < wheelLockUntil) return;
                var delta = e.deltaY;
                if (e.deltaMode === 1) delta *= 16;
                else if (e.deltaMode === 2) delta *= 800;
                wheelAccum += delta;
                if (Math.abs(wheelAccum) < 48) return;
                var cur = indexFromScroll();
                var next = clampIndex(cur + (wheelAccum > 0 ? 1 : -1), slideCount());
                wheelAccum = 0;
                if (next === cur) return;
                wheelLockUntil = now + 450;
                goToIndex(next);
            }, { passive: false });

            feedPager.addEventListener('click', function (e) {
                var playBtn = e.target.closest && e.target.closest('[data-k-mid-feed-play]');
                var media = e.target.closest && e.target.closest('.k-midnight-feed__media');
                var slide = e.target.closest && e.target.closest('[data-k-mid-feed-slide]');
                if (playBtn && slide) {
                    e.preventDefault();
                    var api = shortApi();
                    var video = slide.querySelector('video');
                    if (!api || !video) return;
                    if (!slide.__kUrl) {
                        api.playSlide(slide, { muted: feedMuted }).then(function () {
                            var m = slide.querySelector('.k-midnight-feed__media');
                            if (m && !video.paused) {
                                m.classList.add('is-live');
                                m.setAttribute('data-k-playing', '1');
                            }
                        });
                        return;
                    }
                    if (video.paused) {
                        video.muted = feedMuted;
                        var p = video.play();
                        if (p && p.catch) p.catch(function () {});
                    } else {
                        video.pause();
                        var m2 = slide.querySelector('.k-midnight-feed__media');
                        if (m2) m2.setAttribute('data-k-playing', '0');
                    }
                    return;
                }
                if (media && slide && (e.target.tagName === 'VIDEO' || e.target === media)) {
                    var v = slide.querySelector('video');
                    if (!v) return;
                    // 点视频区域在播放/暂停之间切换：播放时 pause() 会触发 syncSlidePlayState，
                    // 中央三角按钮随之重新出现；此前只有「暂停→播放」分支，播放中无法暂停。
                    if (v.paused) {
                        if (shortApi()) shortApi().playSlide(slide, { muted: feedMuted });
                    } else {
                        v.pause();
                    }
                    return;
                }

                var like = e.target.closest && e.target.closest('[data-k-mid-feed-like]');
                if (like) {
                    var slideLike = like.closest('[data-k-mid-feed-slide]');
                    var likeVid = slideLike ? (parseInt(slideLike.getAttribute('data-vod-id'), 10) || 0) : 0;
                    var nEl = like.querySelector('[data-k-mid-feed-like-n]');
                    if (!likeVid) {
                        if (window.kanjuToast) window.kanjuToast(midT('toast_like_fail', '点赞失败，请稍后重试'));
                        return;
                    }
                    // 复用核心顶踩接口（v10 同源语义：累加 + 30 秒窗口去重），不新增端点
                    if (like.getAttribute('data-busy') === '1') return;
                    like.setAttribute('data-busy', '1');
                    var likeHeaders = {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest'
                    };
                    // 登录态可能是 Bearer（同页评论/留言板请求都显式带上），
                    // 不带会被当成游客身份，`vote.unique_voter` 下会漏掉会员投票记录。
                    if (window.__kanjuBearer) likeHeaders.Authorization = 'Bearer ' + window.__kanjuBearer;
                    fetch('/api/vods/' + likeVid + '/digg', {
                        method: 'POST',
                        headers: likeHeaders,
                        credentials: 'same-origin',
                        body: JSON.stringify({ direction: 'up' })
                    }).then(function (res) {
                        if (res.status === 429) {
                            // 30 秒去重窗口内重复点赞：服务端已记过这一票，按钮保持已赞态，
                            // 不再按失败处理（否则刷新前会显示未点赞，与库里的计数相反）。
                            like.classList.add('is-on');
                            like.setAttribute('aria-pressed', 'true');
                            if (window.kanjuToast) window.kanjuToast(midT('toast_like_ok', '已点赞'));
                            return;
                        }
                        if (!res.ok) {
                            return res.json().catch(function () { return null; }).then(function (body) {
                                var err = new Error('api');
                                err.userMessage = body && typeof body.message === 'string' ? body.message : '';
                                throw err;
                            });
                        }
                        like.classList.add('is-on');
                        like.setAttribute('aria-pressed', 'true');
                        if (nEl) nEl.textContent = String((parseInt(nEl.textContent, 10) || 0) + 1);
                        if (window.kanjuToast) window.kanjuToast(midT('toast_like_ok', '已点赞'));
                    }).catch(function (err) {
                        like.classList.remove('is-on');
                        like.setAttribute('aria-pressed', 'false');
                        if (window.kanjuToast) {
                            window.kanjuToast((err && err.userMessage) || midT('toast_like_fail', '点赞失败，请稍后重试'));
                        }
                    }).then(function () {
                        like.removeAttribute('data-busy');
                    });
                    return;
                }
                var cmt = e.target.closest && e.target.closest('[data-k-mid-feed-cmt]');
                if (cmt) {
                    openFeedComments(cmt.closest('[data-k-mid-feed-slide]'));
                    return;
                }
                var mute = e.target.closest && e.target.closest('[data-k-mid-feed-mute]');
                if (mute) {
                    feedMuted = !feedMuted;
                    var lab = mute.querySelector('[data-k-mid-feed-mute-lab]');
                    var ico = mute.querySelector('[data-k-mid-feed-mute-ico]');
                    if (lab) lab.textContent = feedMuted ? midT('mid_feed_mute', '静音') : midT('mid_feed_unmute', '取消静音');
                    if (ico) ico.innerHTML = feedMuted ? ICO.mute : ICO.volume;
                    mute.classList.toggle('is-muted', feedMuted);
                    mute.setAttribute('aria-pressed', feedMuted ? 'true' : 'false');
                    var videos = feedPager.querySelectorAll('video');
                    for (var vi = 0; vi < videos.length; vi++) videos[vi].muted = feedMuted;
                    return;
                }
            });
        }

        function pauseFeed() {
            var api = shortApi();
            if (!feedPager) return;
            var slides = feedPager.querySelectorAll('[data-k-mid-feed-slide]');
            for (var i = 0; i < slides.length; i++) {
                if (api) api.pauseSlide(slides[i]);
                else {
                    var video = slides[i].querySelector('video');
                    if (video) {
                        try { video.pause(); } catch (err) {}
                    }
                }
                syncSlidePlayState(slides[i]);
            }
        }

        document.addEventListener('click', function (e) {
            var tab = e.target.closest && e.target.closest('[data-k-mid-tab]');
            if (!tab) return;
            if (tab.getAttribute('data-k-mid-tab') !== 'feed') {
                pauseFeed();
                return;
            }
            setTimeout(function () {
                var slide = feedPager && (feedPager.querySelector('[data-k-mid-feed-slide].is-active') || feedPager.querySelector('[data-k-mid-feed-slide]'));
                if (slide) activateSlide(slide);
            }, 120);
        });

        var sortBtn = document.querySelector('[data-k-mid-feed-sort]');
        if (sortBtn && !sortBtn.hasAttribute('data-k-mid-feed-sort-bound')) {
            sortBtn.setAttribute('data-k-mid-feed-sort-bound', '1');
            sortBtn.addEventListener('click', function () {
                feedOrder = feedOrder === 'time' ? 'hits' : 'time';
                feedRoot.setAttribute('data-feed-order', feedOrder);
                sortBtn.setAttribute('data-k-mid-feed-order', feedOrder);
                var lab = sortBtn.querySelector('[data-k-mid-feed-sort-lab]');
                if (lab) {
                    lab.textContent = feedOrder === 'time'
                        ? midT('mid_feed_latest', '最新')
                        : midT('mid_feed_hot', '最热');
                }
                loadFeed({ reset: true });
            });
        }
    }

    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    onReady(function () {
        initMidnightFeed(document);
        if (!window.htmx) return;
        ['htmx:after:swap', 'htmx:afterSwap'].forEach(function (name) {
            document.body.addEventListener(name, function (evt) {
                initMidnightFeed((evt.detail && evt.detail.target) || document);
            });
        });
    });

    window.kanjuMidnightFeedInit = initMidnightFeed;
})();

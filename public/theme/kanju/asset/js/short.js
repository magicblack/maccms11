/**
 * kanju 主题 · 短剧沉浸播
 * 对照 mirror：原生 <video.short-drama-video> + hls.js(m3u8) + CSS scroll-snap 竖滑。
 * ArtPlayer 只用于 /play，本文件不加载 ArtPlayer。
 */
(function () {
    'use strict';

    var ASSET = '/theme/kanju/asset';
    var RATES = [1, 1.25, 1.5, 2, 0.5, 0.75];
    var hlsLibPromise = null;
    var SHORT_SOUND_KEY = 'kanju_short_sound';

    function shortT(key, fallback) {
        if (window.__kanjuLabel) return window.__kanjuLabel(key, fallback);
        if (window.__kanjuT) {
            var v = window.__kanjuT(key);
            if (v && v !== key) return v;
        }
        return fallback || key;
    }

    function rememberSoundOn() {
        try { localStorage.setItem(SHORT_SOUND_KEY, '1'); } catch (e) {}
    }

    function userWantsSound() {
        try { return localStorage.getItem(SHORT_SOUND_KEY) === '1'; } catch (e) { return false; }
    }

    function resolveWantSound(opts) {
        opts = opts || {};
        if (opts.muted === true) return false;
        if (opts.muted === false) return true;
        return userWantsSound();
    }

    /** 自动播：优先按用户开声偏好；被拦则回落静音并保留开声提示 */
    function playVideoAutoplay(video, slide, stage, wantSound) {
        function markLive() {
            if (stage) {
                stage.classList.add('is-live');
                stage.classList.remove('is-paused');
                stage.setAttribute('data-k-playing', '1');
            }
        }
        function markBlocked() {
            if (stage) {
                stage.classList.add('is-paused');
                stage.setAttribute('data-k-playing', '0');
            }
        }
        video.muted = !wantSound;
        if (video.muted) video.setAttribute('muted', '');
        else video.removeAttribute('muted');
        syncSoundHint(slide, video);
        var p = video.play();
        if (!p || !p.then) {
            if (video.paused) markBlocked();
            else markLive();
            return Promise.resolve();
        }
        return p.then(markLive).catch(function () {
            if (!wantSound) {
                markBlocked();
                return;
            }
            video.muted = true;
            video.setAttribute('muted', '');
            syncSoundHint(slide, video);
            return video.play().then(markLive).catch(markBlocked);
        });
    }

    function soundHintSvg(size) {
        var s = size || 18;
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'
            + '<path d="M11 5 6 9H2v6h4l5 4z"/><path d="M15.5 8.5a5 5 0 0 1 0 7"/><path d="M18.5 5.5a9 9 0 0 1 0 13"/></svg>';
    }

    function ensureSoundHint(slide) {
        var stage = slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        if (!stage) return null;
        var hint = stage.querySelector('[data-k-short-sound-hint]');
        if (!hint) {
            hint = document.createElement('button');
            hint.type = 'button';
            hint.className = 'k-short__sound-hint';
            hint.setAttribute('data-k-short-sound-hint', '');
            hint.setAttribute('aria-label', shortT('short_sound_hint', '轻触开启声音'));
            hint.innerHTML = soundHintSvg(18)
                + '<span class="k-short__sound-hint-t">' + escHtml(shortT('short_sound_hint', '轻触开启声音')) + '</span>';
            stage.appendChild(hint);
            hint.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
                if (video) unmuteShortVideo(video, slide);
            });
        }
        return hint;
    }

    function syncSoundHint(slide, video) {
        var hint = ensureSoundHint(slide);
        if (!hint || !video) return;
        if (slide.__kShare) {
            hint.hidden = true;
            return;
        }
        hint.hidden = !video.muted;
    }

    function unmuteShortVideo(video, slide) {
        if (!video || (slide && slide.__kShare)) return;
        video.muted = false;
        video.removeAttribute('muted');
        rememberSoundOn();
        if (slide) syncSoundHint(slide, video);
        if (video.paused) {
            var p = video.play();
            if (p && p.catch) p.catch(function () {});
        }
    }

    function toast(msg) {
        if (window.kanjuToast) window.kanjuToast(msg);
        else try { console.warn('[short]', msg); } catch (e) {}
    }

    /** 短剧舞台 loading：采集源拉地址 / 缓冲时显示，避免用户以为卡住 */
    function ensureSlideLoadOverlay(slide) {
        var stage = slide && slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        if (!stage) return null;
        var panel = stage.querySelector('[data-k-short-load]');
        if (!panel) {
            panel = document.createElement('div');
            panel.className = 'k-short__load';
            panel.setAttribute('data-k-short-load', '');
            panel.setAttribute('hidden', '');
            panel.innerHTML =
                '<span class="k-short__load-spin" aria-hidden="true"></span>'
                + '<p class="k-short__load-t" data-k-short-load-t></p>';
            stage.appendChild(panel);
        }
        return {
            stage: stage,
            panel: panel,
            text: panel.querySelector('[data-k-short-load-t]'),
        };
    }

    function syncSlideLoadOverlay(slide) {
        if (!slide) return;
        slide.__kLoadActive = slide.__kLoadActive || { fetch: false, buffer: false };
        var ui = ensureSlideLoadOverlay(slide);
        if (!ui) return;
        var active = slide.__kLoadActive.fetch || slide.__kLoadActive.buffer;
        if (active) {
            var msg = slide.__kLoadActive.fetch
                ? shortT('short_fetching', '正在获取播放地址…')
                : shortT('short_buffering', '正在缓冲播放…');
            if (ui.text) ui.text.textContent = msg;
            ui.panel.removeAttribute('hidden');
            ui.stage.classList.add('is-loading');
            ui.stage.setAttribute('aria-busy', 'true');
        } else {
            ui.panel.setAttribute('hidden', '');
            ui.stage.classList.remove('is-loading');
            ui.stage.removeAttribute('aria-busy');
        }
    }

    function setSlideLoadState(slide, key, on) {
        if (!slide) return;
        slide.__kLoadActive = slide.__kLoadActive || { fetch: false, buffer: false };
        if (key === 'fetch' || key === 'buffer') slide.__kLoadActive[key] = !!on;
        syncSlideLoadOverlay(slide);
    }

    function clearSlideLoadState(slide) {
        if (!slide) return;
        slide.__kLoadActive = { fetch: false, buffer: false };
        syncSlideLoadOverlay(slide);
    }

    function loadScript(src) {
        return new Promise(function (resolve, reject) {
            var existed = document.querySelector('script[data-k-short-src="' + src + '"]');
            if (existed) {
                if (existed.getAttribute('data-loaded') === '1') return resolve();
                existed.addEventListener('load', function () { resolve(); });
                existed.addEventListener('error', function () { reject(new Error(src)); });
                return;
            }
            var s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.setAttribute('data-k-short-src', src);
            s.onload = function () { s.setAttribute('data-loaded', '1'); resolve(); };
            s.onerror = function () { reject(new Error(src)); };
            document.head.appendChild(s);
        });
    }

    function ensureHlsLib() {
        if (window.Hls) return Promise.resolve();
        if (hlsLibPromise) return hlsLibPromise;
        hlsLibPromise = loadScript(ASSET + '/js/vendor/hls.min.js').catch(function (e) {
            hlsLibPromise = null;
            throw e;
        });
        return hlsLibPromise;
    }

    function macUnescape(s) {
        return String(s)
            .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
            .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
    }

    function decodePlayUrl(url, mode) {
        if (!url) return '';
        var m = Number(mode) || 0;
        try {
            if (m === 1) return macUnescape(url);
            if (m === 2) return macUnescape(atob(url));
        } catch (e) {}
        return url;
    }

    function parseBaseFor(aaaa, config) {
        var list = (config && config.player_list) || {};
        var row = list[aaaa.from] || {};
        if (String(row.ps || '0') === '1' && row.parse) return String(row.parse);
        return null;
    }

    function resolveViaParse(parseBase, url) {
        if (!parseBase) return Promise.resolve(url);
        return fetch(parseBase + encodeURIComponent(url), { credentials: 'omit' })
            .then(function (r) { return r.json(); })
            .then(function (j) { return (j && (j.url || j.data)) || url; })
            .catch(function () { return url; });
    }

    function attrJsonFromHtml(html, name) {
        var re1 = new RegExp(name + "='([^']*)'");
        var re2 = new RegExp(name + '="([^"]*)"');
        var m = html.match(re1) || html.match(re2);
        if (!m) return null;
        var raw = m[1]
            .replace(/&quot;/g, '"')
            .replace(/&#039;/g, "'")
            .replace(/&amp;/g, '&')
            .replace(/&#x2F;/gi, '/')
            .replace(/&#(\d+);/g, function (_, n) { return String.fromCharCode(parseInt(n, 10)); });
        try { return JSON.parse(raw); } catch (e) { return null; }
    }

    /** vodId → { url, aaaa, sources, config }（短剧换源复用，） */
    var playMetaCache = Object.create(null);

    function sourceName(row, config) {
        return row.show_name || ((config.player_list || {})[row.flag] || {}).show || row.flag || '';
    }

    function sourceParse(row, config) {
        if (String(row.is_parse) === '1' && row.parse_url) return String(row.parse_url);
        var cfg = (config.player_list || {})[row.flag] || {};
        if (String(cfg.ps || '0') === '1' && cfg.parse) return String(cfg.parse);
        return null;
    }

    function escHtml(t) {
        var d = document.createElement('span');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    function urlFromSourceRow(row, nid) {
        var rows = (row && row.urls) || [];
        var want = String(nid || 1);
        for (var i = 0; i < rows.length; i++) {
            if (String(rows[i].nid) === want) return rows[i].url || '';
        }
        return rows[0] ? (rows[0].url || '') : '';
    }

    function fetchPlayMeta(vodId) {
        var id = parseInt(vodId, 10) || 0;
        if (!id) return Promise.reject(new Error('no id'));
        var cacheKey = String(id);
        if (playMetaCache[cacheKey]) {
            return Promise.resolve(playMetaCache[cacheKey]);
        }
        var href = '/play/' + id + '/1/1.html?_khtmx=1';
        if (typeof window !== 'undefined' && typeof window.__kanjuHtmxUrl === 'function') {
            href = window.__kanjuHtmxUrl('/play/' + id + '/1/1.html');
        }
        return fetch(href, {
            credentials: 'same-origin',
            headers: { 'HX-Request': 'true', 'Accept': 'text/html' },
        }).then(function (r) {
            if (!r.ok) throw new Error('play ' + r.status);
            return r.text();
        }).then(function (html) {
            var aaaa = attrJsonFromHtml(html, 'data-k-player-aaaa');
            var config = attrJsonFromHtml(html, 'data-k-parse-config') || {};
            var sources = attrJsonFromHtml(html, 'data-k-sources');
            if (!Array.isArray(sources)) sources = [];
            if (!aaaa || !aaaa.url) throw new Error('no player_aaaa');
            var picked = preferDirectMedia(aaaa, sources, config);
            var raw = picked.url;
            var parseBase = picked.parseBase;
            aaaa = picked.aaaa || aaaa;
            return (parseBase ? resolveViaParse(parseBase, raw) : Promise.resolve(raw)).then(function (real) {
                if (!real) throw new Error('empty url');
                // 解析结果仍不是媒体时，再扫一遍其它直链线路；没有则保留原址走 iframe 嵌页
                if (!looksLikeMediaUrl(real)) {
                    var again = preferDirectMedia(
                        Object.assign({}, aaaa, { url: real }),
                        sources,
                        config
                    );
                    if (again.url && looksLikeMediaUrl(again.url) && again.url !== real) {
                        real = again.url;
                        aaaa = again.aaaa || aaaa;
                    }
                }
                if (!looksLikeMediaUrl(real) && !isEmbeddablePlayUrl(real)) {
                    throw new Error('no playable url');
                }
                var meta = {
                    url: real,
                    aaaa: aaaa,
                    sources: sources,
                    config: config,
                    embed: !looksLikeMediaUrl(real),
                };
                playMetaCache[cacheKey] = meta;
                return meta;
            });
        });
    }

    function fetchPlayUrl(vodId) {
        return fetchPlayMeta(vodId).then(function (meta) {
            return { url: meta.url, aaaa: meta.aaaa };
        });
    }

    function activeShortSlide() {
        return document.querySelector('[data-k-short-slide].is-active')
            || document.querySelector('[data-k-sd] [data-k-short-slide]');
    }

    /** 短剧「换源」：按真实 play_sources 填 #k-ov-source */
    function syncSourceOverlay() {
        // 只管短剧页：普通 /play 的换源列表由 player.js openSourceOverlay 填，这里不能覆盖
        if (!document.querySelector('[data-k-sd]')) return;
        var list = document.querySelector('#k-ov-source .k-srclist, #k-ov-source [data-k-srclist]');
        if (!list) return;
        var slide = activeShortSlide();
        var vodId = slide ? (parseInt(slide.getAttribute('data-vod-id'), 10) || 0) : 0;
        if (!vodId) {
            var root = document.querySelector('[data-k-sd][data-short-id]');
            vodId = root ? (parseInt(root.getAttribute('data-short-id'), 10) || 0) : 0;
        }
        list.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('short_src_loading', '加载线路…')) + '</p>';
        if (!vodId) {
            list.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('short_src_none', '暂无线路')) + '</p>';
            return;
        }
        fetchPlayMeta(vodId).then(function (meta) {
            var sources = meta.sources || [];
            var config = meta.config || {};
            var curSid = slide && slide.__kSid != null
                ? slide.__kSid
                : (meta.aaaa && meta.aaaa.sid != null ? meta.aaaa.sid : 1);
            list.innerHTML = '';
            if (!sources.length) {
                var empty = document.createElement('p');
                empty.className = 'k-rail-empty';
                empty.textContent = shortT('short_src_single', '本片只有一条线路');
                list.appendChild(empty);
                return;
            }
            for (var i = 0; i < sources.length; i++) {
                (function (row) {
                    var isCur = String(row.sid) === String(curSid);
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'k-src' + (isCur ? ' is-current' : '');
                    if (isCur) b.disabled = true;
                    var label = sourceName(row, config) || shortT('short_src_n', '线路 {n}').replace('{n}', String(row.sid));
                    var curTxt = shortT('src_current', '当前');
                    var okTxt = shortT('src_usable', '可用');
                    b.innerHTML = '<span>' + escHtml(label) + '</span><em>' + (isCur ? curTxt : okTxt) + '</em>';
                    if (!isCur) {
                        b.addEventListener('click', function () {
                            switchShortSource(slide, row, meta);
                        });
                    }
                    list.appendChild(b);
                })(sources[i]);
            }
        }).catch(function () {
            list.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('short_src_load_fail', '线路加载失败')) + '</p>';
        });
    }

    function activeSourceRow(meta, slide) {
        var sources = (meta && meta.sources) || [];
        var curSid = slide && slide.__kSid != null
            ? slide.__kSid
            : (meta && meta.aaaa && meta.aaaa.sid != null ? meta.aaaa.sid : 1);
        for (var i = 0; i < sources.length; i++) {
            if (String(sources[i].sid) === String(curSid)) return sources[i];
        }
        return sources[0] || null;
    }

    /** 仅从「第 N 集」单行文案解析集号；「更新至第16集」等备注不算当前集 */
    function parseEpisodeNidFromLabel(text) {
        var t = String(text || '').trim();
        var m = t.match(/^第\s*0*(\d+)\s*集$/);
        if (!m) return 0;
        var n = parseInt(m[1], 10);
        return n > 0 ? n : 0;
    }

    /** 当前 slide 正在播的集号（选集高亮以这个为准，不只用 /play/…/1/1 里的 aaaa） */
    function slideEpisodeNid(slide) {
        if (!slide) return 0;
        var attr = slide.getAttribute('data-k-ep-nid');
        if (attr) {
            var fromAttr = parseInt(attr, 10);
            if (fromAttr > 0) return fromAttr;
        }
        if (slide.__kAaaa && slide.__kAaaa.nid != null) {
            var fromAaaa = parseInt(slide.__kAaaa.nid, 10);
            if (fromAaaa > 0) return fromAaaa;
        }
        var epEl = slide.querySelector('.k-sd__ep, .k-short__ep');
        if (epEl) {
            var fromLabel = parseEpisodeNidFromLabel(epEl.textContent);
            if (fromLabel > 0) return fromLabel;
        }
        return 0;
    }

    function currentEpisodeNid(slide, meta) {
        var fromSlide = slideEpisodeNid(slide);
        if (fromSlide > 0) return fromSlide;
        return (meta && meta.aaaa && meta.aaaa.nid) || 1;
    }

    function episodeLabel(row, fallbackNid) {
        var name = row && row.name != null ? String(row.name).trim() : '';
        var nid = row && row.nid != null ? row.nid : fallbackNid;
        if (name) return name;
        return shortT('ep_n', '第{n}集').replace('{n}', String(nid));
    }

    function paintSlideEpisode(slide, label, nid) {
        if (!slide || !label) return;
        slide.setAttribute('data-ep', label);
        if (nid != null && nid !== '') {
            slide.setAttribute('data-k-ep-nid', String(nid));
        } else {
            var parsed = parseEpisodeNidFromLabel(label);
            if (parsed > 0) slide.setAttribute('data-k-ep-nid', String(parsed));
        }
        var epEl = slide.querySelector('.k-sd__ep, .k-short__ep');
        if (epEl) epEl.textContent = label;
    }

    /** 短剧「选集」：按 play_sources 当前线路的 urls 填 #k-ov-episodes */
    function syncEpisodesOverlay() {
        if (!document.querySelector('[data-k-sd]')) return;
        var panel = document.getElementById('k-ov-episodes');
        var grid = panel && panel.querySelector('.k-epgrid');
        var titleEl = panel && (panel.querySelector('.k-ov__title') || panel.querySelector('#k-ov-ep-t'));
        if (!grid) return;
        var slide = activeShortSlide();
        var vodId = slide ? (parseInt(slide.getAttribute('data-vod-id'), 10) || 0) : 0;
        if (!vodId) {
            var root = document.querySelector('[data-k-sd][data-short-id]');
            vodId = root ? (parseInt(root.getAttribute('data-short-id'), 10) || 0) : 0;
        }
        grid.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('short_src_loading', '加载线路…')) + '</p>';
        if (!vodId) {
            grid.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('short_no_src', '暂无播放源')) + '</p>';
            return;
        }
        fetchPlayMeta(vodId).then(function (meta) {
            slide = activeShortSlide() || slide;
            var row = activeSourceRow(meta, slide);
            var urls = (row && row.urls) || [];
            var curNid = currentEpisodeNid(slide, meta);
            grid.innerHTML = '';
            if (!urls.length) {
                grid.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('short_no_src', '暂无播放源')) + '</p>';
                return;
            }
            if (titleEl) {
                var titleTpl = shortT('episodes_count', '选集 ({n})');
                titleEl.textContent = titleTpl.replace('{n}', String(urls.length));
            }
            for (var j = 0; j < urls.length; j++) {
                (function (urlRow, idx) {
                    var nid = urlRow.nid != null ? urlRow.nid : (idx + 1);
                    var label = episodeLabel(urlRow, nid);
                    var isCur = String(nid) === String(curNid);
                    var btn = document.createElement('button');
                    btn.type = 'button';
                    btn.className = 'k-ep' + (isCur ? ' is-current' : '');
                    btn.setAttribute('data-k-ep-nid', String(nid));
                    btn.textContent = label;
                    if (!isCur) {
                        btn.addEventListener('click', function () {
                            switchShortEpisode(slide, nid, meta, label);
                        });
                    }
                    grid.appendChild(btn);
                })(urls[j], j);
            }
        }).catch(function () {
            grid.innerHTML = '<p class="k-rail-empty">' + escHtml(shortT('act_failed', '操作失败')) + '</p>';
        });
    }

    function switchShortEpisode(slide, nid, meta, epLabel) {
        if (!slide || !nid) return;
        nid = parseInt(nid, 10) || 1;
        var aaaa0 = slide.__kAaaa || (meta && meta.aaaa) || {};
        if (String(aaaa0.nid) === String(nid) && slide.__kUrl) {
            if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
            return;
        }
        if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });

        function apply(meta2) {
            var row = activeSourceRow(meta2, slide);
            if (!row) {
                toast(shortT('short_no_src', '暂无播放源'));
                return;
            }
            var config = meta2.config || {};
            var srcUrl = urlFromSourceRow(row, nid);
            if (!srcUrl) {
                toast(shortT('short_no_src_avail', '暂无可用播放源'));
                return;
            }
            slide.__kSid = row.sid != null ? row.sid : slide.__kSid;
            slide.__kAaaa = Object.assign({}, aaaa0, {
                sid: row.sid != null ? row.sid : aaaa0.sid,
                from: row.flag || aaaa0.from,
                nid: nid,
            });
            slide.__kUrl = '';
            destroySlideMedia(slide);
            setSlideLoadState(slide, 'fetch', true);
            paintSlideEpisode(slide, epLabel || episodeLabel({ nid: nid }, nid), nid);

            function go(realUrl) {
                if (!realUrl) {
                    setSlideLoadState(slide, 'fetch', false);
                    toast(shortT('act_failed', '操作失败'));
                    return;
                }
                attachUrlToVideo(slide, realUrl).then(function () {
                    slide.__kUrl = realUrl;
                    var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
                    var stage = slide.querySelector('.k-short__stage, .k-sd__frame');
                    if (video) {
                        var wantSound = resolveWantSound({});
                        return playVideoAutoplay(video, slide, stage, wantSound);
                    }
                }).catch(function () {
                    clearSlideLoadState(slide);
                    toast(shortT('short_play_fail', '播放失败，请重试或换源'));
                }).then(function () {
                    setSlideLoadState(slide, 'fetch', false);
                });
            }
            var parseBase = sourceParse(row, config);
            if (parseBase) resolveViaParse(parseBase, srcUrl).then(go);
            else go(srcUrl);
        }

        if (meta) apply(meta);
        else {
            var vodId = slide.getAttribute('data-vod-id');
            fetchPlayMeta(vodId).then(apply).catch(function () {
                toast(shortT('act_failed', '操作失败'));
            });
        }
    }

    function switchShortSource(slide, row, meta) {
        if (!slide || !row) return;
        var aaaa0 = (slide.__kAaaa) || (meta && meta.aaaa) || {};
        var nid = aaaa0.nid || 1;
        var srcUrl = urlFromSourceRow(row, nid);
        var config = (meta && meta.config) || {};
        function go(realUrl) {
            if (!realUrl) {
                toast(shortT('act_failed', '操作失败'));
                return;
            }
            if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
            var t = 0;
            var video0 = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
            try { t = (video0 && video0.currentTime) || 0; } catch (e) {}
            slide.__kSid = row.sid;
            slide.__kAaaa = Object.assign({}, aaaa0, { sid: row.sid, from: row.flag });
            slide.__kUrl = '';
            destroySlideMedia(slide);
            setSlideLoadState(slide, 'fetch', true);
            attachUrlToVideo(slide, realUrl).then(function () {
                slide.__kUrl = realUrl;
                var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
                if (video) {
                    try {
                        if (t > 0) video.currentTime = t;
                        var p = video.play();
                        if (p && p.catch) p.catch(function () {});
                    } catch (e2) {}
                }
                var stage = slide.querySelector('.k-short__stage, .k-sd__frame');
                if (stage) {
                    stage.classList.add('is-live');
                    stage.classList.remove('is-paused');
                    stage.setAttribute('data-k-playing', '1');
                }
            }).catch(function () {
                clearSlideLoadState(slide);
                toast(shortT('short_src_fail', '换源失败'));
            }).then(function () {
                setSlideLoadState(slide, 'fetch', false);
            });
        }
        var parseBase = sourceParse(row, config);
        if (parseBase) resolveViaParse(parseBase, srcUrl).then(go);
        else go(srcUrl);
    }

    function isHlsUrl(url) {
        return /\.m3u8(\?|#|$)/i.test(url || '');
    }

    /** 原生 <video>/hls.js 能直接吃的地址；分享页 / HTML 壳（如 lzv /share/）不算 */
    function looksLikeMediaUrl(url) {
        var u = String(url || '');
        if (!u) return false;
        if (/^(blob:|data:video)/i.test(u)) return true;
        if (/\.(m3u8|mp4|webm|ogg|m4v|mov|mkv|flv|ts)(\?|#|$)/i.test(u)) return true;
        return false;
    }

    /**
     * 非直链可播：对齐 public/static/player/dplayer.html（/share/ → iframe）
     * 与 iframe.js（任意 http(s) 外链页嵌 iframe）。
     */
    function isHtmlSharePlayUrl(url) {
        var u = String(url || '');
        if (!u || looksLikeMediaUrl(u) || /^magnet:/i.test(u)) return false;
        return /\/share\/[A-Za-z0-9_-]+/i.test(u);
    }

    function isEmbeddablePlayUrl(url) {
        var u = String(url || '');
        if (!u || looksLikeMediaUrl(u) || /^magnet:/i.test(u)) return false;
        if (isHtmlSharePlayUrl(u)) return true;
        return /^https?:\/\//i.test(u);
    }

    function iconSvg(name, size) {
        if (typeof window.kanjuIconSvg === 'function') return window.kanjuIconSvg(name, size || 18);
        return '';
    }

    function setPlayBtnState(playBtn, playing) {
        if (!playBtn) return;
        playBtn.setAttribute('aria-label', playing
            ? shortT('short_pause', '暂停')
            : shortT('mid_feed_play', '播放'));
        var svg = iconSvg(playing ? 'pause' : 'play', 36);
        if (svg) playBtn.innerHTML = svg;
    }

    /**
     * 短剧 feed 默认 /play/{id}/1/1 常落在「播放器壳」线路（ps=0 的 share/iframe），
     * 原生 video 播不了。同片若有 m3u8/mp4 直链线路（如 lzm3u8），改走那条。
     */
    function preferDirectMedia(aaaa, sources, config) {
        var raw = decodePlayUrl(aaaa && aaaa.url, aaaa && aaaa.encrypt);
        var nid = (aaaa && aaaa.nid) || 1;
        if (looksLikeMediaUrl(raw)) {
            return {
                url: raw,
                aaaa: aaaa,
                parseBase: parseBaseFor(aaaa, config),
            };
        }
        var list = Array.isArray(sources) ? sources : [];
        for (var i = 0; i < list.length; i++) {
            var row = list[i];
            var u = urlFromSourceRow(row, nid);
            if (!looksLikeMediaUrl(u)) continue;
            var next = Object.assign({}, aaaa || {}, {
                url: u,
                sid: row.sid,
                from: row.flag,
                flag: row.flag,
            });
            return {
                url: u,
                aaaa: next,
                parseBase: sourceParse(row, config),
            };
        }
        return {
            url: raw,
            aaaa: aaaa,
            parseBase: parseBaseFor(aaaa, config),
        };
    }

    function destroySlideMedia(slide) {
        if (!slide) return;
        var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
        var hls = slide.__kHls;
        if (hls) {
            try { hls.destroy(); } catch (e) {}
            slide.__kHls = null;
        }
        if (video) {
            try {
                video.pause();
                video.removeAttribute('src');
                video.removeAttribute('hidden');
                video.load();
            } catch (e) {}
        }
        var frame = slide.querySelector('iframe.k-short__share, iframe.k-sd__share');
        if (frame) {
            try { frame.remove(); } catch (e2) {}
        }
        slide.__kUrl = '';
        slide.__kShare = false;
        slide.__kLoading = false;
        clearSlideLoadState(slide);
        var stage = slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        if (stage) {
            stage.classList.remove('is-live', 'is-paused', 'is-share');
            stage.removeAttribute('data-k-playing');
        }
        var playBtn = slide.querySelector('[data-k-short-play]');
        if (playBtn) playBtn.hidden = false;
        var fill = slide.querySelector('.k-short__progress-fill, .k-sd__progress-fill, .k-midnight-feed__progress-fill');
        if (fill) fill.style.width = '0%';
    }

    /** 非直链：iframe 嵌源站页（同 dplayer.html embedSharePage / iframe.js） */
    function attachShareIframe(slide, url) {
        var stage = slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        if (!stage || !url) return Promise.reject(new Error('no stage'));

        if (slide.__kHls) {
            try { slide.__kHls.destroy(); } catch (e) {}
            slide.__kHls = null;
        }
        var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
        if (video) {
            try {
                video.pause();
                video.removeAttribute('src');
                video.load();
                video.setAttribute('hidden', '');
            } catch (e2) {}
        }
        var old = stage.querySelector('iframe.k-short__share, iframe.k-sd__share');
        if (old) old.remove();

        var frame = document.createElement('iframe');
        frame.className = stage.classList.contains('k-sd__frame') ? 'k-sd__share' : 'k-short__share';
        frame.setAttribute('frameborder', '0');
        frame.setAttribute('scrolling', 'no');
        frame.setAttribute('allowfullscreen', 'true');
        frame.setAttribute('allow', 'fullscreen; autoplay; encrypted-media');
        frame.setAttribute(
            'sandbox',
            'allow-same-origin allow-forms allow-scripts allow-presentation allow-popups'
        );
        frame.title = shortT('short_iframe_title', '短剧播放');
        frame.src = url;
        stage.appendChild(frame);

        slide.__kShare = true;
        slide.__kUrl = url;
        setSlideLoadState(slide, 'fetch', true);
        frame.addEventListener('load', function () {
            setSlideLoadState(slide, 'fetch', false);
        });
        stage.classList.add('is-live', 'is-share');
        stage.classList.remove('is-paused');
        stage.setAttribute('data-k-playing', '1');
        var playBtn = stage.querySelector('[data-k-short-play]');
        if (playBtn) {
            playBtn.hidden = true;
            setPlayBtnState(playBtn, true);
        }
        return Promise.resolve(frame);
    }

    function attachUrlToVideo(slide, url) {
        if (!slide || !url) return Promise.reject(new Error('no video'));

        // 非直链：走 iframe（分享页 / 外链播放页），不再塞进 <video>
        if (isEmbeddablePlayUrl(url) && !looksLikeMediaUrl(url)) {
            return attachShareIframe(slide, url);
        }

        var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
        if (!video) return Promise.reject(new Error('no video'));

        // 切回直链时清掉旧 iframe
        var oldFrame = slide.querySelector('iframe.k-short__share, iframe.k-sd__share');
        if (oldFrame) oldFrame.remove();
        slide.__kShare = false;
        video.removeAttribute('hidden');
        var stage0 = slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        if (stage0) stage0.classList.remove('is-share');
        var playBtn0 = slide.querySelector('[data-k-short-play]');
        if (playBtn0) playBtn0.hidden = false;

        // 销毁旧 hls
        if (slide.__kHls) {
            try { slide.__kHls.destroy(); } catch (e) {}
            slide.__kHls = null;
        }

        if (!isHlsUrl(url) && !looksLikeMediaUrl(url)) {
            return Promise.reject(new Error('not a media url'));
        }

        var hadFetch = slide.__kLoadActive && slide.__kLoadActive.fetch;
        if (!hadFetch) setSlideLoadState(slide, 'fetch', true);
        return ensureHlsLib().then(function () {
            if (isHlsUrl(url) && window.Hls && window.Hls.isSupported()) {
                var hls = new window.Hls({
                    enableWorker: true,
                    lowLatencyMode: false,
                });
                slide.__kHls = hls;
                hls.loadSource(url);
                hls.attachMedia(video);
                return new Promise(function (resolve, reject) {
                    var done = false;
                    var ok = function () {
                        if (done) return;
                        done = true;
                        resolve(video);
                    };
                    var fail = function (ev) {
                        if (done) return;
                        done = true;
                        reject(ev);
                    };
                    hls.on(window.Hls.Events.MANIFEST_PARSED, ok);
                    hls.on(window.Hls.Events.ERROR, function (_, data) {
                        if (data && data.fatal) fail(data);
                    });
                    // 兜底：部分环境已能 play
                    setTimeout(ok, 2500);
                });
            }
            // Safari 原生 HLS 或非 m3u8
            video.src = url;
            return Promise.resolve(video);
        }).catch(function (err) {
            if (!hadFetch) setSlideLoadState(slide, 'fetch', false);
            throw err;
        });
    }

    function bindVideoUi(slide) {
        if (slide.getAttribute('data-k-video-ui') === '1') return;
        slide.setAttribute('data-k-video-ui', '1');
        var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
        var stage = slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        var fill = slide.querySelector('.k-short__progress-fill, .k-sd__progress-fill, .k-midnight-feed__progress-fill');
        var bar = slide.querySelector('.k-short__progress, .k-sd__progress, .k-midnight-feed__progress');
        var playBtn = slide.querySelector('[data-k-short-play]');
        if (!video) return;

        video.addEventListener('loadedmetadata', function () {
            if (!video.videoWidth || !video.videoHeight) return;
            video.setAttribute('data-orientation', video.videoWidth >= video.videoHeight ? 'landscape' : 'portrait');
        });
        video.addEventListener('timeupdate', function () {
            if (!fill) return;
            var dur = video.duration || 0;
            var cur = video.currentTime || 0;
            var pct = dur > 0 ? Math.min(100, (cur / dur) * 100) : 0;
            fill.style.width = pct + '%';
            if (bar) bar.setAttribute('aria-valuenow', String(Math.round(pct)));
        });
        video.addEventListener('waiting', function () {
            if (!slide.__kUrl) return;
            setSlideLoadState(slide, 'buffer', true);
        });
        video.addEventListener('playing', function () {
            setSlideLoadState(slide, 'buffer', false);
            setSlideLoadState(slide, 'fetch', false);
        });
        video.addEventListener('canplay', function () {
            setSlideLoadState(slide, 'buffer', false);
        });
        video.addEventListener('play', function () {
            if (stage) {
                stage.classList.add('is-live');
                stage.classList.remove('is-paused');
                stage.setAttribute('data-k-playing', '1');
            }
            setPlayBtnState(playBtn, true);
            syncSoundHint(slide, video);
        });
        video.addEventListener('pause', function () {
            if (stage) {
                stage.classList.add('is-paused');
                stage.setAttribute('data-k-playing', '0');
            }
            setPlayBtnState(playBtn, false);
        });
        video.addEventListener('ended', function () {
            if (stage) {
                stage.classList.add('is-paused');
                stage.setAttribute('data-k-playing', '0');
            }
            setPlayBtnState(playBtn, false);
        });
        video.addEventListener('error', function () {
            // 坏地址（分享页等）塞进 video 后：清掉缓存，下次点播放重新选直链
            slide.__kUrl = '';
            if (playMetaCache && slide.getAttribute('data-vod-id')) {
                delete playMetaCache[String(slide.getAttribute('data-vod-id'))];
            }
            if (stage) {
                stage.classList.add('is-paused');
                stage.setAttribute('data-k-playing', '0');
            }
            setPlayBtnState(playBtn, false);
            clearSlideLoadState(slide);
            toast(shortT('short_play_fail', '播放失败，请重试或换源'));
        });
        setPlayBtnState(playBtn, !video.paused);
        syncSoundHint(slide, video);
        video.addEventListener('volumechange', function () {
            syncSoundHint(slide, video);
        });

        if (bar && !bar.getAttribute('data-k-seek')) {
            bar.setAttribute('data-k-seek', '1');
            bar.addEventListener('click', function (e) {
                var r = bar.getBoundingClientRect();
                if (!r.width || !video.duration) return;
                var pct = Math.max(0, Math.min(1, (e.clientX - r.left) / r.width));
                try { video.currentTime = pct * video.duration; } catch (err) {}
            });
        }
    }

    function playSlide(slide, opts) {
        opts = opts || {};
        if (!slide) return Promise.resolve();
        bindVideoUi(slide);
        var vodId = slide.getAttribute('data-vod-id');
        var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
        var stage = slide.querySelector('.k-short__stage, .k-sd__frame, .k-midnight-feed__media');
        if (!video || !vodId) {
            toast(shortT('short_no_src', '暂无播放源'));
            return Promise.resolve();
        }

        function applyMute() {
            if (opts.muted == null) video.muted = true;
            else video.muted = !!opts.muted;
            if (video.muted) video.setAttribute('muted', '');
            else video.removeAttribute('muted');
            syncSoundHint(slide, video);
        }

        // 已有源：直链继续 play；分享 iframe 已在播，无需再调 video
        if (slide.__kUrl && !opts.forceReload) {
            if (slide.__kShare) {
                if (stage) {
                    stage.classList.add('is-live', 'is-share');
                    stage.classList.remove('is-paused');
                    stage.setAttribute('data-k-playing', '1');
                }
                return Promise.resolve();
            }
            return playVideoAutoplay(video, slide, stage, resolveWantSound(opts));
        }

        if (slide.__kLoading) return Promise.resolve();
        slide.__kLoading = true;
        setSlideLoadState(slide, 'fetch', true);

        return fetchPlayMeta(vodId)
            .then(function (payload) {
                /* 未在选集里切过集时默认第 1 集（勿用备注「更新至第 N 集」） */
                var wantNid = slideEpisodeNid(slide);
                if (wantNid < 1) wantNid = 1;
                slide.__kAaaa = payload.aaaa || null;
                if (slide.__kSid == null && payload.aaaa && payload.aaaa.sid != null) {
                    slide.__kSid = payload.aaaa.sid;
                }
                if (slide.__kAaaa && wantNid > 0) {
                    slide.__kAaaa = Object.assign({}, slide.__kAaaa, { nid: wantNid });
                }
                var playUrl = payload.url;
                if (wantNid > 1 && payload.sources && payload.sources.length) {
                    var row = activeSourceRow(payload, slide);
                    var epUrl = row ? urlFromSourceRow(row, wantNid) : '';
                    if (epUrl) playUrl = epUrl;
                }
                return attachUrlToVideo(slide, playUrl).then(function () {
                    slide.__kUrl = playUrl;
                    return payload;
                });
            })
            .then(function (payload) {
                if (slide.__kShare || (payload && payload.embed)) {
                    return;
                }
                var wantSound = resolveWantSound(opts);
                var rate = opts.rate;
                if (rate && isFinite(rate)) {
                    try { video.playbackRate = rate; } catch (e) {}
                }
                return playVideoAutoplay(video, slide, stage, wantSound);
            })
            .catch(function (err) {
                console.warn('[short]', err);
                clearSlideLoadState(slide);
                toast(shortT('short_no_src_avail', '暂无可用播放源'));
                destroySlideMedia(slide);
            })
            .then(function () {
                slide.__kLoading = false;
            });
    }

    function pauseSlide(slide) {
        if (!slide) return;
        var video = slide.querySelector('video.short-drama-video, video.k-short__video, video.k-sd__video');
        if (video) {
            try { video.pause(); } catch (e) {}
        }
    }

    function escapeAttr(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;');
    }

    function appendFeedSlides(pager, box, items) {
        if (!pager || !items || !items.length) return;
        var ph = box.getAttribute('data-k-asset-base') || '';
        if (ph && ph.slice(-1) !== '/') ph += '/';
        var start = pager.querySelectorAll('[data-k-short-slide]').length;
        for (var i = 0; i < items.length; i++) {
            var it = items[i];
            var vid = parseInt(it.vod_id || it.id, 10) || 0;
            var pic = it.poster_url || it.pic || '';
            var src = pic || (ph + 'poster-1.svg');
            var title = it.title || it.name || '';
            var ep = it.ep || '';
            var heat = it.heat || 0;
            var href = it.href || ('/short-drama/' + vid);
            var cc = parseInt(it.comment_count, 10);
            if (!isFinite(cc) || cc < 0) cc = 0;
            var sec = document.createElement('section');
            sec.className = 'k-short__slide';
            sec.setAttribute('data-k-short-slide', '');
            sec.setAttribute('data-vod-id', String(vid));
            sec.setAttribute('data-index', String(start + i));
            sec.setAttribute('data-title', title);
            sec.setAttribute('data-ep', ep);
            sec.setAttribute('data-heat', String(heat));
            sec.setAttribute('data-comment-count', String(cc));
            sec.setAttribute('data-href', href);
            sec.innerHTML =
                '<div class="k-short__bg" style="background-image:url(\'' + escapeAttr(src) + '\')" aria-hidden="true"></div>' +
                '<div class="k-short__stage">' +
                '<img class="k-short__media" src="' + escapeAttr(src) + '" alt="' + escapeAttr(title) + '" decoding="async" draggable="false">' +
                '<video class="k-short__video short-drama-video" playsinline webkit-playsinline preload="metadata" poster="' + escapeAttr(src) + '" aria-label="' + escapeAttr(shortT('short_video_aria', '短剧视频')) + '"></video>' +
                '<button type="button" class="k-short__play" data-k-short-play aria-label="' + escapeAttr(shortT('mid_feed_play', '播放')) + '"></button>' +
                '<div class="k-short__info"><h1 class="k-short__title">' + escapeAttr(title) + '</h1>' +
                '<p class="k-short__ep">' + escapeAttr(ep) + '</p>' +
                '<span class="k-short__heat">' + escapeAttr(shortT('trend_heat', '热度')) + ' <span>' + heat + '</span></span></div>' +
                '<div class="k-short__actions">' +
                '<a class="k-short__btn k-short__btn--primary" href="' + escapeAttr(href) + '">' + escapeAttr(shortT('sec_more', '查看更多')) + '</a></div>' +
                '<div class="k-short__progress" role="progressbar" aria-label="' + escapeAttr(shortT('short_progress_aria', '播放进度')) + '" aria-valuenow="0">' +
                '<span class="k-short__progress-fill"></span></div></div>';
            pager.appendChild(sec);
        }
        box.setAttribute('data-total', String(start + items.length));
    }

    function loadMoreFeed(root, pager) {
        var url = root.getAttribute('data-feed-url');
        if (!url || root.__kFeedLoading) return;
        var cursor = root.getAttribute('data-feed-cursor') || '';
        if (!cursor) return;
        root.__kFeedLoading = true;
        var qs = 'limit=12&cursor=' + encodeURIComponent(cursor);
        fetch(url + (url.indexOf('?') >= 0 ? '&' : '?') + qs, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (j) {
                if (!j || j.status !== 'ok' || !j.data) return;
                var d = j.data;
                var next = d.next_cursor || '';
                root.setAttribute('data-feed-cursor', next);
                appendFeedSlides(pager, root, d.items || []);
            })
            .catch(function (err) { console.warn('[short] feed', err); })
            .then(function () { root.__kFeedLoading = false; });
    }

    /* show 页 PC：封面左侧「接下来」——取当前之后至多 8 条 slide 的封面/标题（feed 追加后同样生效） */
    function syncNextRail(root, slides, idx) {
        var rail = root.querySelector('[data-k-sd-next]');
        var list = rail && rail.querySelector('[data-k-sd-next-list]');
        if (!list) return;
        list.textContent = '';
        var n = 0;
        for (var i = idx + 1; i < slides.length && n < 8; i++, n++) {
            var s = slides[i];
            var media = s.querySelector('.k-sd__media, .k-short__media');
            var title = s.getAttribute('data-title') || '';
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'k-sd__next-item';
            btn.setAttribute('data-k-short-goto', String(i));
            btn.title = title;
            btn.setAttribute('aria-label', title);
            var img = document.createElement('img');
            img.src = media ? (media.getAttribute('src') || '') : '';
            img.alt = '';
            img.loading = 'lazy';
            img.decoding = 'async';
            img.draggable = false;
            var label = document.createElement('span');
            label.textContent = title;
            btn.appendChild(img);
            btn.appendChild(label);
            list.appendChild(btn);
        }
        rail.hidden = n === 0;
    }

    function activateSlide(root, slide) {
        if (!root || !slide) return;
        var slides = root.querySelectorAll('[data-k-short-slide]');
        var idx = parseInt(slide.getAttribute('data-index'), 10) || 0;
        for (var i = 0; i < slides.length; i++) {
            var s = slides[i];
            if (s === slide) {
                s.classList.add('is-active');
            } else {
                s.classList.remove('is-active');
                pauseSlide(s);
                // 非邻接条销毁源，省内存；邻接保留可选——简单起见非当前都卸
                if (Math.abs((parseInt(s.getAttribute('data-index'), 10) || 0) - idx) > 1) {
                    destroySlideMedia(s);
                }
            }
        }
        root.setAttribute('data-index', String(idx));
        var count = root.querySelector('[data-k-short-count]');
        if (count) count.textContent = (idx + 1) + ' / ' + slides.length;
        syncNextRail(root, slides, idx);

        // 工具栏评论角标（show 页）：与真评论条数对齐，0 则隐藏
        var badge = root.querySelector('[data-k-sd-badge]');
        var cc = slide.getAttribute('data-comment-count');
        if (badge && cc != null) {
            var n = parseInt(cc, 10);
            if (!isFinite(n) || n < 0) n = 0;
            badge.textContent = String(n);
            badge.hidden = n <= 0;
            var btn = root.querySelector('[data-k-sd-comment-count]');
            if (btn) {
                btn.setAttribute('data-k-sd-comment-count', String(n));
                var cmtLab = shortT('short_comments_n', '评论 · {n} 条').replace('{n}', String(n));
                btn.setAttribute('aria-label', cmtLab);
                btn.setAttribute('title', cmtLab);
            }
            // 同步评论弹层 rid，下次打开拉对片
            var ov = document.getElementById('k-ov-comment');
            var vid = parseInt(slide.getAttribute('data-vod-id'), 10) || 0;
            if (ov && vid > 0) ov.setAttribute('data-k-cm-rid', String(vid));
        }

        var rateLabel = root.querySelector('[data-k-sd-rate-label]');
        var rate = 1;
        if (rateLabel) {
            var n = parseFloat(String(rateLabel.textContent || '1').replace(/X$/i, ''));
            if (isFinite(n) && n > 0) rate = n;
        }
        playSlide(slide, { silent: true, muted: !userWantsSound(), rate: rate });

        if (root.getAttribute('data-feed-url') && idx >= slides.length - 3) {
            var pager = root.querySelector('[data-k-short-pager]');
            if (pager) loadMoreFeed(root, pager);
        }
    }

    function nearestSlide(pager) {
        if (!pager) return null;
        var slides = pager.querySelectorAll('[data-k-short-slide]');
        if (!slides.length) return null;
        var mid = pager.scrollTop + pager.clientHeight / 2;
        var best = slides[0];
        var bestDist = Infinity;
        for (var i = 0; i < slides.length; i++) {
            var el = slides[i];
            var top = el.offsetTop;
            var center = top + el.offsetHeight / 2;
            var d = Math.abs(center - mid);
            if (d < bestDist) {
                bestDist = d;
                best = el;
            }
        }
        return best;
    }

    function scrollToIndex(pager, index) {
        var slides = pager.querySelectorAll('[data-k-short-slide]');
        var el = slides[index];
        if (!el) return;
        pager.scrollTo({ top: el.offsetTop, behavior: 'smooth' });
    }

    function initFeed(root) {
        var boxes = (root || document).querySelectorAll('[data-k-short]:not([data-k-snap-bound])');
        for (var b = 0; b < boxes.length; b++) {
            (function (box) {
                box.setAttribute('data-k-snap-bound', '1');
                var pager = box.querySelector('[data-k-short-pager]');
                if (!pager) return;

                var lock = false;
                var onSettle = function () {
                    if (lock) return;
                    lock = true;
                    requestAnimationFrame(function () {
                        var slide = nearestSlide(pager);
                        if (slide && !slide.classList.contains('is-active')) {
                            activateSlide(box, slide);
                        } else if (slide && slide.classList.contains('is-active')) {
                            // 首次进入
                            var video = slide.querySelector('video');
                            if (video && video.paused && !slide.__kUrl) {
                                activateSlide(box, slide);
                            }
                        }
                        lock = false;
                    });
                };

                pager.addEventListener('scroll', function () {
                    if (pager.__kScrollTimer) clearTimeout(pager.__kScrollTimer);
                    pager.__kScrollTimer = setTimeout(onSettle, 80);
                }, { passive: true });

                // 初始：定位到 data-index，再起播
                var startIdx = parseInt(box.getAttribute('data-index'), 10) || 0;
                var slides = pager.querySelectorAll('[data-k-short-slide]');
                if (slides[startIdx]) {
                    pager.scrollTop = slides[startIdx].offsetTop;
                    activateSlide(box, slides[startIdx]);
                } else if (slides[0]) {
                    activateSlide(box, slides[0]);
                }

                // 播放 / 暂停
                box.addEventListener('click', function (e) {
                    var playBtn = e.target.closest && e.target.closest('[data-k-short-play]');
                    var stage = e.target.closest && e.target.closest('.k-short__stage, .k-sd__frame');
                    var slide = e.target.closest && e.target.closest('[data-k-short-slide]');
                    if (!slide) return;

                    if (playBtn || (stage && e.target === stage) || (e.target && e.target.tagName === 'VIDEO')) {
                        if (playBtn) {
                            e.preventDefault();
                            e.stopPropagation();
                        }
                        var video = slide.querySelector('video');
                        if (!video) return;
                        // 分享页 iframe：控件在第三方页内，短剧壳只负责嵌上
                        if (slide.__kShare) {
                            if (playBtn) {
                                e.preventDefault();
                                e.stopPropagation();
                            }
                            return;
                        }
                        // 无地址 / 上次 Format error：重新拉（优先直链，否则 iframe）
                        if (!slide.__kUrl || video.error) {
                            playSlide(slide, { muted: false, forceReload: !!video.error });
                            return;
                        }
                        // 静音自动播中：点画面/视频先开声，不要求「先暂停再播放」
                        if (!playBtn && !video.paused && video.muted) {
                            e.preventDefault();
                            e.stopPropagation();
                            unmuteShortVideo(video, slide);
                            return;
                        }
                        if (video.paused) {
                            video.muted = false;
                            rememberSoundOn();
                            syncSoundHint(slide, video);
                            var p = video.play();
                            if (p && p.catch) {
                                p.catch(function () {
                                    playSlide(slide, { muted: false, forceReload: true });
                                });
                            }
                        } else {
                            video.pause();
                            if (stage) {
                                stage.classList.add('is-paused');
                                stage.setAttribute('data-k-playing', '0');
                            }
                            setPlayBtnState(playBtn || slide.querySelector('[data-k-short-play]'), false);
                        }
                    }
                });

                // 全屏
                box.addEventListener('click', function (e) {
                    var fs = e.target.closest && e.target.closest('[data-k-short-fullscreen]');
                    if (!fs) return;
                    e.preventDefault();
                    var slide = fs.closest('[data-k-short-slide]');
                    var video = slide && slide.querySelector('video');
                    var stage = slide && slide.querySelector('.k-short__stage, .k-sd__frame');
                    var target = video || stage;
                    if (!target) return;
                    var req = target.requestFullscreen || target.webkitRequestFullscreen || target.webkitEnterFullscreen;
                    if (req) {
                        try { req.call(target); } catch (err) {}
                    }
                });

                // 上下按钮
                var prev = box.querySelector('[data-k-short-prev]');
                var next = box.querySelector('[data-k-short-next]');
                function step(delta) {
                    var cur = parseInt(box.getAttribute('data-index'), 10) || 0;
                    var all = pager.querySelectorAll('[data-k-short-slide]');
                    var total = all.length;
                    var ni = (cur + delta + total) % total;
                    scrollToIndex(pager, ni);
                }
                box.addEventListener('click', function (e) {
                    var go = e.target.closest && e.target.closest('[data-k-short-goto]');
                    if (!go) return;
                    var gi = parseInt(go.getAttribute('data-k-short-goto'), 10);
                    if (isFinite(gi) && gi >= 0) scrollToIndex(pager, gi);
                });
                if (prev) prev.addEventListener('click', function () { step(-1); });
                if (next) next.addEventListener('click', function () { step(1); });

                // 倍速（show 页）
                var rateBtn = box.querySelector('[data-k-sd-rate]');
                var rateLabel = box.querySelector('[data-k-sd-rate-label]');
                var rateIdx = 0;
                if (rateBtn && rateLabel) {
                    rateBtn.addEventListener('click', function () {
                        rateIdx = (rateIdx + 1) % RATES.length;
                        var r = RATES[rateIdx];
                        rateLabel.textContent = r.toFixed(r % 1 ? 2 : 1).replace(/\.00$/, '.0') + 'X';
                        if (rateLabel.textContent === '1.00X') rateLabel.textContent = '1.0X';
                        var active = box.querySelector('[data-k-short-slide].is-active video');
                        if (active) {
                            try { active.playbackRate = r; } catch (e) {}
                        }
                    });
                }

            })(boxes[b]);
        }
    }

    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    window.kanjuShortFeed = {
        fetchPlayUrl: fetchPlayUrl,
        fetchPlayMeta: fetchPlayMeta,
        syncSourceOverlay: syncSourceOverlay,
        syncEpisodesOverlay: syncEpisodesOverlay,
        switchShortEpisode: switchShortEpisode,
        playSlide: playSlide,
        pauseSlide: pauseSlide,
        destroySlideMedia: destroySlideMedia,
    };

    onReady(function () {
        initFeed(document);
        if (!window.htmx) return;
        ['htmx:after:swap', 'htmx:afterSwap'].forEach(function (name) {
            document.body.addEventListener(name, function (evt) {
                initFeed((evt.detail && evt.detail.target) || document);
            });
        });
    });
})();

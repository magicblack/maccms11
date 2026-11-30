/**
 * lulu 主题 · 短视频专页
 * 对照 07-shorts：原生 video + hls.js + scroll-snap 竖滑（short-video-page DOM）。
 * UX-P0 2026-11-09：静音跨条、封面不抢点、切条跟播、unmute 隐藏。
 * Actions-P0 2026-11-10：右侧互动栏 like/comment/favorite/share 可点。
 * Actions-P1 2026-11-11：移除右侧栏顶部头像入口及对应占位交互。
 * Play-P1 2026-11-11: multi-source failover; poster/video cover fill.
 * 兼容旧 .k-short / .k-sd 选择器（show.twig）。
 */
(function () {
    'use strict';

    var ASSET = '/theme/lulu/asset';
    var RATES = [1, 1.25, 1.5, 2, 0.5, 0.75];
    var hlsLibPromise = null;

    var SEL_VIDEO = 'video.short-drama-video, video.vv-short-video-player__media, video.k-short__video, video.k-sd__video';
    var SEL_STAGE = '.short-video-page__media-stage, .k-short__stage, .k-sd__frame, .k-midnight-feed__media';
    var SEL_PLAYER = '.vv-short-video-player, .short-video-page__player';
    var SEL_PROGRESS_FILL = '.k-short__progress-fill, .k-sd__progress-fill, .k-midnight-feed__progress-fill';
    var SEL_PROGRESS_BAR = '.short-video-page__progress, .k-short__progress, .k-sd__progress, .k-midnight-feed__progress';


    function toast(msg) {
        if (window.luluToast) window.luluToast(msg);
        else if (window.kanjuToast) window.kanjuToast(msg);
        else try { console.warn('[short]', msg); } catch (e) {}
    }

    function pageFeedback(root, msg) {
        var text = String(msg || '').trim();
        if (!text) return;
        toast(text);
        var stage = null;
        if (root && root.querySelector) {
            var slide = root.querySelector('[data-k-short-slide].is-active') || root.querySelector('[data-k-short-slide]');
            stage = (slide && slide.querySelector('.short-video-page__media-stage')) || root.querySelector('.short-video-page__media-stage');
        }
        if (!stage) return;
        var el = stage.querySelector('.short-video-page__feedback');
        if (!el) {
            el = document.createElement('div');
            el.className = 'short-video-page__feedback';
            el.setAttribute('role', 'status');
            stage.appendChild(el);
        }
        el.hidden = false;
        el.textContent = text;
        if (el.__kFbTimer) clearTimeout(el.__kFbTimer);
        el.__kFbTimer = setTimeout(function () {
            el.hidden = true;
        }, 1400);
    }

    function parseCountLabel(raw) {
        var s = String(raw || '').trim().replace(/,/g, '');
        if (!s) return 0;
        var m = s.match(/^([\d.]+)\s*([万wW万])?$/);
        if (!m) {
            var n = parseInt(s, 10);
            return isFinite(n) ? n : 0;
        }
        var base = parseFloat(m[1]);
        if (!isFinite(base)) return 0;
        if (m[2]) return Math.round(base * 10000);
        return Math.round(base);
    }

    function formatCountLabel(n) {
        n = Math.max(0, Math.floor(Number(n) || 0));
        if (n >= 10000) {
            var v = n / 10000;
            var t = (v >= 10) ? String(Math.round(v)) : (Math.round(v * 10) / 10).toFixed(1).replace(/\.0$/, '');
            return t + '万';
        }
        return String(n);
    }

    function toggleActionCount(btn, delta) {
        var small = btn && btn.querySelector('small');
        if (!small) return;
        var cur = parseCountLabel(small.textContent);
        small.textContent = formatCountLabel(cur + delta);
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
        return fetch(href, {
            credentials: 'same-origin',
            headers: { 'HX-Request': 'true', 'Accept': 'text/html' },
        }).then(function (r) {
            if (!r.ok) throw new Error('play ' + r.status);
            return r.text();
        }).then(function (html) {
            var aaaa = attrJsonFromHtml(html, 'data-k-player-aaaa') || {};
            var config = attrJsonFromHtml(html, 'data-k-parse-config') || {};
            var sources = attrJsonFromHtml(html, 'data-k-sources');
            if (!Array.isArray(sources)) sources = [];
            if ((!aaaa || !aaaa.url) && !sources.length) throw new Error('no player_aaaa');
            var picked = preferDirectMedia(aaaa, sources, config);
            var meta = {
                url: picked.url || '',
                aaaa: picked.aaaa || aaaa,
                sources: sources,
                config: config,
                embed: !looksLikeMediaUrl(picked.url || ''),
            };
            playMetaCache[cacheKey] = meta;
            return meta;
        });
    }

    function fetchPlayUrl(vodId) {
        return fetchPlayMeta(vodId).then(function (meta) {
            return { url: meta.url, aaaa: meta.aaaa };
        });
    }

    function listSourceCandidates(meta) {
        var aaaa = (meta && meta.aaaa) || {};
        var sources = (meta && Array.isArray(meta.sources)) ? meta.sources : [];
        var config = (meta && meta.config) || {};
        var nid = aaaa.nid || 1;
        var seen = Object.create(null);
        var list = [];
        function add(row, url, parseBase, sid, flag) {
            var u = String(url || '');
            if (!u) return;
            var key = String(sid == null ? '' : sid) + '|' + u;
            if (seen[key]) return;
            seen[key] = 1;
            list.push({
                url: u,
                parseBase: parseBase || null,
                sid: sid,
                flag: flag || (row && row.flag) || '',
                row: row || null
            });
        }
        for (var i = 0; i < sources.length; i++) {
            var row = sources[i];
            add(row, urlFromSourceRow(row, nid), sourceParse(row, config), row.sid, row.flag);
        }
        if (!list.length) {
            var raw = decodePlayUrl(aaaa.url, aaaa.encrypt);
            add(null, raw, parseBaseFor(aaaa, config), aaaa.sid, aaaa.from);
        }
        var direct = [];
        var rest = [];
        for (var j = 0; j < list.length; j++) {
            if (looksLikeMediaUrl(list[j].url)) direct.push(list[j]);
            else rest.push(list[j]);
        }
        return direct.concat(rest);
    }

    function resolveCandidate(cand) {
        if (!cand || !cand.url) return Promise.reject(new Error('empty url'));
        return (cand.parseBase ? resolveViaParse(cand.parseBase, cand.url) : Promise.resolve(cand.url)).then(function (real) {
            if (!real) throw new Error('empty url');
            if (!looksLikeMediaUrl(real) && !isEmbeddablePlayUrl(real)) throw new Error('no playable url');
            return real;
        });
    }

    function showSlidePoster(slide, show) {
        if (!slide) return;
        var poster = slide.querySelector('.short-video-page__poster, .short-video-page__poster-placeholder');
        if (!poster) return;
        if (show) {
            poster.style.opacity = '';
            poster.style.visibility = '';
            poster.style.pointerEvents = 'none';
            poster.removeAttribute('data-k-poster-hidden');
        } else {
            poster.style.opacity = '0';
            poster.style.pointerEvents = 'none';
            poster.setAttribute('data-k-poster-hidden', '1');
        }
    }

    function videoHasFrame(video) {
        return !!(video && video.videoWidth > 0 && video.readyState >= 2);
    }

    function syncPosterVisibility(slide) {
        if (!slide) return;
        // 只有原生 video 真正出画才收封面；iframe/失败/待切源都留封面，避免大块黑底
        var video = slide.querySelector(SEL_VIDEO);
        if (video && !video.paused && videoHasFrame(video)) showSlidePoster(slide, false);
        else showSlidePoster(slide, true);
    }

    function clearVideoSrcKeepPoster(slide) {
        if (!slide) return;
        slide.__kDestroying = true;
        var video = slide.querySelector(SEL_VIDEO);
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
            } catch (e2) {}
        }
        var frame = slide.querySelector('iframe.k-short__share, iframe.k-sd__share');
        if (frame) {
            try { frame.remove(); } catch (e3) {}
        }
        slide.__kUrl = '';
        slide.__kShare = false;
        slide.__kDestroying = false;
        showSlidePoster(slide, true);
    }

    function bumpPlayGen(slide) {
        slide.__kPlayGen = (slide.__kPlayGen || 0) + 1;
        return slide.__kPlayGen;
    }

    function toastNoSourceOnce(slide) {
        if (!slide || !slide.classList.contains('is-active')) return;
        if (slide.__kNoSourceToasted) return;
        slide.__kNoSourceToasted = true;
        toast('\u6682\u65e0\u53ef\u7528\u64ad\u653e\u6e90');
    }

    function trySourcesFrom(slide, list, index, gen, opts) {
        opts = opts || {};
        if (!slide || slide.__kPlayGen !== gen) return Promise.resolve();
        try {
            slide.setAttribute('data-k-source-count', String((list && list.length) || 0));
            slide.setAttribute('data-k-source-index', String(index));
        } catch (e0) {}
        if (!list || index >= list.length) {
            slide.__kTriedAll = true;
            slide.__kLoading = false;
            toastNoSourceOnce(slide);
            clearVideoSrcKeepPoster(slide);
            var stageDone = slide.querySelector(SEL_STAGE);
            if (stageDone) {
                stageDone.classList.add('is-paused');
                stageDone.setAttribute('data-k-playing', '0');
            }
            return Promise.resolve();
        }
        var cand = list[index];
        slide.__kSourceIndex = index;
        showSlidePoster(slide, true);
        return resolveCandidate(cand).then(function (real) {
            if (slide.__kPlayGen !== gen) return null;
            return attachUrlToVideo(slide, real).then(function () {
                if (slide.__kPlayGen !== gen) return null;
                return real;
            });
        }).then(function (real) {
            if (real == null || slide.__kPlayGen !== gen) return;
            slide.__kUrl = real;
            slide.__kSid = cand.sid;
            slide.__kTriedAll = false;
            var aaaa0 = slide.__kAaaa || (opts.meta && opts.meta.aaaa) || {};
            slide.__kAaaa = Object.assign({}, aaaa0, { sid: cand.sid, from: cand.flag });
            var video = slide.querySelector(SEL_VIDEO);
            var stage = slide.querySelector(SEL_STAGE);
            if (slide.__kShare) {
                if (stage) {
                    stage.classList.add('is-live', 'is-share');
                    stage.classList.remove('is-paused');
                    stage.setAttribute('data-k-playing', '1');
                }
                showSlidePoster(slide, true);
                return;
            }
            if (video) {
                if (opts.muted == null) video.muted = true;
                else video.muted = !!opts.muted;
                if (video.muted) video.setAttribute('muted', '');
                else video.removeAttribute('muted');
                if (opts.rate && isFinite(opts.rate)) {
                    try { video.playbackRate = opts.rate; } catch (e) {}
                }
                return video.play().then(function () {
                    if (slide.__kPlayGen !== gen) return;
                    if (stage) {
                        stage.classList.add('is-live');
                        stage.classList.remove('is-paused');
                        stage.setAttribute('data-k-playing', '1');
                    }
                    syncPosterVisibility(slide);
                }).catch(function (err) {
                    if (slide.__kPlayGen !== gen) return;
                    var name = (err && (err.name || err.message)) || '';
                    if (/AbortError|NotAllowedError|interrupted/i.test(String(name))) {
                        if (stage) {
                            stage.classList.add('is-paused');
                            stage.setAttribute('data-k-playing', '0');
                        }
                        showSlidePoster(slide, !videoHasFrame(video));
                        return;
                    }
                    return trySourcesFrom(slide, list, index + 1, gen, opts);
                });
            }
        }).catch(function (err) {
            if (slide.__kPlayGen !== gen) return;
            try { console.warn('[short] source', index, err && (err.message || err)); } catch (e) {}
            return trySourcesFrom(slide, list, index + 1, gen, opts);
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
        list.innerHTML = '<p class="k-rail-empty">加载线路…</p>';
        if (!vodId) {
            list.innerHTML = '<p class="k-rail-empty">暂无线路</p>';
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
                empty.textContent = '本片只有一条线路';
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
                    var label = sourceName(row, config) || ('线路 ' + row.sid);
                    var curTxt = (window.__kanjuT && window.__kanjuT('src_current')) || '当前';
                    var okTxt = (window.__kanjuT && window.__kanjuT('src_usable')) || '可用';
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
            list.innerHTML = '<p class="k-rail-empty">线路加载失败</p>';
        });
    }

    function switchShortSource(slide, row, meta) {
        if (!slide || !row) return;
        var aaaa0 = (slide.__kAaaa) || (meta && meta.aaaa) || {};
        var nid = aaaa0.nid || 1;
        var srcUrl = urlFromSourceRow(row, nid);
        var config = (meta && meta.config) || {};
        function go(realUrl) {
            if (!realUrl) {
                toast((window.__kanjuT && window.__kanjuT('act_failed')) || '操作失败');
                return;
            }
            if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
            var t = 0;
            var video0 = slide.querySelector(SEL_VIDEO);
            try { t = (video0 && video0.currentTime) || 0; } catch (e) {}
            slide.__kSid = row.sid;
            slide.__kAaaa = Object.assign({}, aaaa0, { sid: row.sid, from: row.flag });
            slide.__kUrl = '';
            destroySlideMedia(slide);
            attachUrlToVideo(slide, realUrl).then(function () {
                slide.__kUrl = realUrl;
                var video = slide.querySelector(SEL_VIDEO);
                if (video) {
                    try {
                        if (t > 0) video.currentTime = t;
                        var p = video.play();
                        if (p && p.catch) p.catch(function () {});
                    } catch (e2) {}
                }
                var stage = slide.querySelector(SEL_STAGE);
                if (stage) {
                    stage.classList.add('is-live');
                    stage.classList.remove('is-paused');
                    stage.setAttribute('data-k-playing', '1');
                }
            }).catch(function () {
                toast('换源失败');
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
        playBtn.setAttribute('aria-label', playing ? '暂停' : '播放');
        var svg = iconSvg(playing ? 'pause' : 'play', 18);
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
        slide.__kDestroying = true;
        slide.__kPlayGen = (slide.__kPlayGen || 0) + 1;
        var video = slide.querySelector(SEL_VIDEO);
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
        var stage = slide.querySelector(SEL_STAGE);
        if (stage) {
            stage.classList.remove('is-live', 'is-paused', 'is-share');
            stage.removeAttribute('data-k-playing');
        }
        var playBtn = slide.querySelector('[data-k-short-play]');
        if (playBtn) playBtn.hidden = false;
        var fill = slide.querySelector(SEL_PROGRESS_FILL);
        if (fill) fill.style.width = '0%';
        slide.__kSourceIndex = 0;
        slide.__kTriedAll = false;
        slide.__kNoSourceToasted = false;
        slide.__kDestroying = false;
        showSlidePoster(slide, true);
    }

    /** 非直链：iframe 嵌源站页（同 dplayer.html embedSharePage / iframe.js） */
    function attachShareIframe(slide, url) {
        var stage = slide.querySelector(SEL_STAGE);
        if (!stage || !url) return Promise.reject(new Error('no stage'));

        if (slide.__kHls) {
            try { slide.__kHls.destroy(); } catch (e) {}
            slide.__kHls = null;
        }
        var video = slide.querySelector(SEL_VIDEO);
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
        frame.title = '短剧播放';
        stage.appendChild(frame);
        return fetch(url, { method: 'GET', mode: 'no-cors', cache: 'no-store', credentials: 'omit' }).catch(function (e) {
            try { frame.remove(); } catch (e0) {}
            slide.__kShare = false;
            return Promise.reject(e || new Error('iframe unreachable'));
        }).then(function () {
        return new Promise(function (resolve, reject) {
            var done = false;
            var timer = setTimeout(function () { finish(new Error('iframe timeout')); }, 8000);
            function finish(err) {
                if (done) return;
                done = true;
                clearTimeout(timer);
                frame.removeEventListener('load', onLoad);
                frame.removeEventListener('error', onErr);
                if (err) {
                    try { frame.remove(); } catch (e0) {}
                    slide.__kShare = false;
                    reject(err);
                    return;
                }
                slide.__kShare = true;
                slide.__kUrl = url;
                stage.classList.add('is-live', 'is-share');
                stage.classList.remove('is-paused');
                stage.setAttribute('data-k-playing', '1');
                var playBtn = stage.querySelector('[data-k-short-play]');
                if (playBtn) {
                    playBtn.hidden = true;
                    setPlayBtnState(playBtn, true);
                }
                resolve(frame);
            }
            function onLoad() { finish(); }
            function onErr() { finish(new Error('iframe error')); }
            frame.addEventListener('load', onLoad);
            frame.addEventListener('error', onErr);
            frame.src = url;
        });
        });
    }

    function attachUrlToVideo(slide, url) {
        if (!slide || !url) return Promise.reject(new Error('no video'));

        // 非直链：走 iframe（分享页 / 外链播放页），不再塞进 <video>
        if (isEmbeddablePlayUrl(url) && !looksLikeMediaUrl(url)) {
            return attachShareIframe(slide, url);
        }

        var video = slide.querySelector(SEL_VIDEO);
        if (!video) return Promise.reject(new Error('no video'));

        // 切回直链时清掉旧 iframe
        var oldFrame = slide.querySelector('iframe.k-short__share, iframe.k-sd__share');
        if (oldFrame) oldFrame.remove();
        slide.__kShare = false;
        video.removeAttribute('hidden');
        var stage0 = slide.querySelector(SEL_STAGE);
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

        slide.__kAttaching = true;
        return ensureHlsLib().then(function () {
            function waitForMedia() {
                return new Promise(function (resolve, reject) {
                    var done = false;
                    var timer = setTimeout(function () {
                        finish(new Error('media timeout'));
                    }, 8000);
                    function finish(err) {
                        if (done) return;
                        done = true;
                        clearTimeout(timer);
                        video.removeEventListener('canplay', onOk);
                        video.removeEventListener('loadeddata', onOk);
                        video.removeEventListener('error', onErr);
                        if (err) reject(err);
                        else resolve(video);
                    }
                    function onOk() {
                        if (video.readyState >= 2 || videoHasFrame(video)) finish();
                    }
                    function onErr() { finish(new Error('video error')); }
                    video.addEventListener('canplay', onOk);
                    video.addEventListener('loadeddata', onOk);
                    video.addEventListener('error', onErr);
                    if (video.readyState >= 2 || videoHasFrame(video)) finish();
                }).finally(function () {
                    slide.__kAttaching = false;
                });
            }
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
                    var timer = setTimeout(function () {
                        finish(new Error('hls timeout'));
                    }, 8000);
                    function finish(err) {
                        if (done) return;
                        done = true;
                        clearTimeout(timer);
                        if (err) reject(err);
                        else resolve(video);
                    }
                    hls.on(window.Hls.Events.MANIFEST_PARSED, function () { finish(); });
                    hls.on(window.Hls.Events.ERROR, function (_, data) {
                        if (data && data.fatal) finish(data);
                    });
                    var onOk = function () {
                        if (video.readyState >= 2 || videoHasFrame(video)) finish();
                    };
                    video.addEventListener('canplay', onOk);
                    video.addEventListener('loadeddata', onOk);
                    video.addEventListener('error', function () { finish(new Error('video error')); });
                }).finally(function () {
                    slide.__kAttaching = false;
                });
            }
            video.src = url;
            try { video.load(); } catch (eLoad) {}
            return waitForMedia();
        }).catch(function (err) {
            slide.__kAttaching = false;
            throw err;
        });
    }

    function bindVideoUi(slide) {
        if (slide.getAttribute('data-k-video-ui') === '1') return;
        slide.setAttribute('data-k-video-ui', '1');
        var video = slide.querySelector(SEL_VIDEO);
        var stage = slide.querySelector(SEL_STAGE);
        var fill = slide.querySelector(SEL_PROGRESS_FILL);
        var bar = slide.querySelector(SEL_PROGRESS_BAR);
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
        video.addEventListener('play', function () {
            if (stage) {
                stage.classList.add('is-live');
                stage.classList.remove('is-paused');
                stage.setAttribute('data-k-playing', '1');
            }
            setPlayBtnState(playBtn, true);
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
            if (slide.__kDestroying || slide.__kAttaching) return;
            if (!video.getAttribute('src') && !video.currentSrc) return;
            slide.__kUrl = '';
            if (stage) {
                stage.classList.add('is-paused');
                stage.setAttribute('data-k-playing', '0');
            }
            setPlayBtnState(playBtn, false);
            showSlidePoster(slide, true);
            if (!slide.__kLoading) {
                playSlide(slide, { silent: true, forceReload: true, muted: video.muted });
            }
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
        var video = slide.querySelector(SEL_VIDEO);
        var stage = slide.querySelector(SEL_STAGE);
        if (!video || !vodId) {
            toastNoSourceOnce(slide);
            return Promise.resolve();
        }

        function applyMute() {
            if (opts.muted == null) video.muted = true;
            else video.muted = !!opts.muted;
            if (video.muted) video.setAttribute('muted', '');
            else video.removeAttribute('muted');
        }

        // 已有源：直链继续 play；分享 iframe 已在播，无需再调 video
        if (slide.__kUrl && !opts.forceReload && !video.error) {
            if (slide.__kShare) {
                if (stage) {
                    stage.classList.add('is-live', 'is-share');
                    stage.classList.remove('is-paused');
                    stage.setAttribute('data-k-playing', '1');
                }
                return Promise.resolve();
            }
            applyMute();
            var p = video.play();
            if (p && p.then) {
                p.then(function () {
                    if (stage) {
                        stage.classList.add('is-live');
                        stage.classList.remove('is-paused');
                        stage.setAttribute('data-k-playing', '1');
                    }
                }).catch(function () {
                    if (stage) stage.setAttribute('data-k-playing', '0');
                });
            }
            return Promise.resolve();
        }

        if (slide.__kTriedAll && !opts.forceReload) return Promise.resolve();
        if (slide.__kLoading) return Promise.resolve();
        slide.__kLoading = true;

        var startIndex = 0;
        if (opts.forceReload) {
            if (slide.__kNoSourceToasted) {
                slide.__kNoSourceToasted = false;
                slide.__kTriedAll = false;
                startIndex = 0;
            } else if (slide.__kSourceIndex != null && (video.error || !slide.__kUrl)) {
                startIndex = (slide.__kSourceIndex || 0) + 1;
                slide.__kTriedAll = false;
            }
        }

        var gen = bumpPlayGen(slide);
        showSlidePoster(slide, true);

        return fetchPlayMeta(vodId)
            .then(function (payload) {
                if (slide.__kPlayGen !== gen) return;
                slide.__kAaaa = payload.aaaa || slide.__kAaaa || null;
                var list = listSourceCandidates(payload);
                slide.__kSourceList = list;
                try {
                    slide.setAttribute('data-k-source-count', String(list.length));
                    slide.setAttribute('data-k-source-index', String(startIndex));
                } catch (eAttr) {}
                return trySourcesFrom(slide, list, startIndex, gen, Object.assign({}, opts, { meta: payload }));
            })
            .catch(function (err) {
                if (slide.__kPlayGen !== gen) return;
                try { console.warn('[short]', err); } catch (e) {}
                slide.__kTriedAll = true;
                toastNoSourceOnce(slide);
                clearVideoSrcKeepPoster(slide);
            })
            .then(function () {
                if (slide.__kPlayGen === gen) slide.__kLoading = false;
            });
    }

    function pauseSlide(slide) {
        if (!slide) return;
        var video = slide.querySelector(SEL_VIDEO);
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
        var useNew = !!(box.classList && box.classList.contains('short-video-page'));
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
            var like = it.like_count != null ? it.like_count : heat;
            var fav = it.favorite_count || 0;
            var author = it.author || '';

            if (useNew) {
                var art = document.createElement('article');
                art.className = 'short-video-page__slide';
                art.setAttribute('data-k-short-slide', '');
                art.setAttribute('data-vod-id', String(vid));
                art.setAttribute('data-index', String(start + i));
                art.setAttribute('data-title', title);
                art.setAttribute('data-ep', ep);
                art.setAttribute('data-heat', String(heat));
                art.setAttribute('data-comment-count', String(cc));
                art.setAttribute('data-href', href);
                art.setAttribute('aria-hidden', 'true');
                art.setAttribute('inert', '');
                art.innerHTML =
                    '<div class="short-video-page__media-stage">' +
                    '<div class="vv-short-video-player short-video-page__player is-cover is-paused">' +
                    '<video class="vv-short-video-player__media short-drama-video" poster="' + escapeAttr(src) + '" loop preload="metadata" playsinline webkit-playsinline="true" aria-label="短视频"></video>' +
                    '<button class="vv-short-video-player__play" type="button" data-k-short-play aria-label="播放短视频"></button>' +
                    '</div>' +
                    (pic
                        ? '<span class="vv-image short-video-page__poster" data-state="loaded"><img class="vv-image__element" src="' + escapeAttr(src) + '" alt="' + escapeAttr(title) + '" loading="lazy" style="object-fit: cover;"></span>'
                        : '<div class="short-video-page__poster-placeholder" aria-hidden="true"></div>') +
                    '<div class="short-video-page__shade" aria-hidden="true"></div>' +
                    '<div class="short-video-page__info">' +
                    (author ? '<strong>@' + escapeAttr(author) + '</strong>' : '') +
                    '<div class="short-video-page__title"><p>' + escapeAttr(title) + '</p></div>' +
                    '</div></div>';
                pager.appendChild(art);
            } else {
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
                    '<video class="k-short__video short-drama-video" playsinline webkit-playsinline preload="metadata" poster="' + escapeAttr(src) + '" aria-label="短剧视频"></video>' +
                    '<button type="button" class="k-short__play" data-k-short-play aria-label="播放"></button>' +
                    '<div class="k-short__info"><h1 class="k-short__title">' + escapeAttr(title) + '</h1>' +
                    '<p class="k-short__ep">' + escapeAttr(ep) + '</p>' +
                    '<span class="k-short__heat">热度 <span>' + heat + '</span></span></div>' +
                    '<div class="k-short__actions">' +
                    '<a class="k-short__btn k-short__btn--primary" href="' + escapeAttr(href) + '">查看更多</a></div>' +
                    '<div class="k-short__progress" role="progressbar" aria-label="播放进度" aria-valuenow="0">' +
                    '<span class="k-short__progress-fill"></span></div></div>';
                pager.appendChild(sec);
            }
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

    function activateSlide(root, slide) {
        if (!root || !slide) return;
        var slides = root.querySelectorAll('[data-k-short-slide]');
        var idx = parseInt(slide.getAttribute('data-index'), 10) || 0;
        for (var i = 0; i < slides.length; i++) {
            var s = slides[i];
            if (s === slide) {
                s.classList.add('is-active');
                s.removeAttribute('aria-hidden');
                s.removeAttribute('inert');
                s.setAttribute('aria-current', 'true');
            } else {
                s.classList.remove('is-active');
                s.setAttribute('aria-hidden', 'true');
                s.setAttribute('inert', '');
                s.removeAttribute('aria-current');
                pauseSlide(s);
                if (s.__kLoading) {
                    s.__kPlayGen = (s.__kPlayGen || 0) + 1;
                    s.__kLoading = false;
                }
                // 非邻接条销毁源，省内存；邻接保留可选——简单起见非当前都卸
                if (Math.abs((parseInt(s.getAttribute('data-index'), 10) || 0) - idx) > 1) {
                    destroySlideMedia(s);
                }
            }
        }
        root.setAttribute('data-index', String(idx));
        var count = root.querySelector('[data-k-short-count]');
        if (count) count.textContent = (idx + 1) + ' / ' + slides.length;
        var pos = root.querySelector('[data-k-short-position]');
        if (pos) {
            var t = slide.getAttribute('data-title') || '';
            pos.textContent = '第 ' + (idx + 1) + ' 条' + (t ? '：' + t : '');
        }
        var prevBtn = root.querySelector('[data-k-short-prev]');
        var nextBtn = root.querySelector('[data-k-short-next]');
        if (prevBtn) prevBtn.disabled = idx <= 0;
        if (nextBtn) nextBtn.disabled = idx >= slides.length - 1 && !root.getAttribute('data-feed-cursor');

        // 把右侧操作栏 / 进度条 / unmute 挂到当前 slide（模板只在首条渲染一份）
        relocateChrome(root, slide);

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
                btn.setAttribute('aria-label', '评论 · ' + n + ' 条');
                btn.setAttribute('title', '评论 · ' + n + ' 条');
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
        var mutedPref = preferMuted(root);
        playSlide(slide, { silent: true, muted: mutedPref, rate: rate });
        setMutedUI(root, mutedPref);

        if (root.getAttribute('data-feed-url') && idx >= slides.length - 3) {
            var pager = root.querySelector('[data-k-short-pager]');
            if (pager) loadMoreFeed(root, pager);
        }

        // 切条后若仍暂停，短暂重试一次（自动播被策略打断 / 源未就绪）
        setTimeout(function () {
            if (!slide.classList.contains('is-active')) return;
            var v = slide.querySelector(SEL_VIDEO);
            if (v && v.paused && !slide.__kShare && !slide.__kTriedAll && !slide.__kLoading) {
                playSlide(slide, { silent: true, muted: preferMuted(root), rate: rate });
            }
            updateProgressUI(slide, root);
        }, 220);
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

    function formatClock(sec) {
        sec = Math.max(0, Math.floor(Number(sec) || 0));
        var m = Math.floor(sec / 60);
        var s = sec % 60;
        return m + ':' + (s < 10 ? '0' : '') + s;
    }

    function relocateChrome(root, slide) {
        if (!root || !slide || !root.classList.contains('short-video-page')) return;
        var stage = slide.querySelector('.short-video-page__media-stage');
        if (!stage) return;
        var actions = root.querySelector('.short-video-actions');
        var progress = root.querySelector('.short-video-page__progress');
        var unmute = root.querySelector('.short-video-page__unmute');
        var floating = root.querySelector('[data-k-short-floating-ad]');
        if (actions && actions.parentElement !== stage) stage.appendChild(actions);
        if (progress && progress.parentElement !== stage) stage.appendChild(progress);
        if (unmute && unmute.parentElement !== stage) stage.appendChild(unmute);
        if (floating && floating.parentElement !== stage) stage.appendChild(floating);

        // 更新计数
        var heat = slide.getAttribute('data-heat') || '0';
        var likeSmall = actions && actions.querySelector('[data-k-short-action="like"] small');
        if (likeSmall) likeSmall.textContent = heat;
    }

    function updateProgressUI(slide, root) {
        var video = slide && slide.querySelector(SEL_VIDEO);
        var box = root || (slide && slide.closest('[data-k-short]'));
        if (!video || !box) return;
        var dur = video.duration;
        var cur = video.currentTime || 0;
        var ratio = (isFinite(dur) && dur > 0) ? Math.min(1, Math.max(0, cur / dur)) : 0;
        var fill = slide.querySelector(SEL_PROGRESS_FILL);
        if (fill) fill.style.width = (ratio * 100) + '%';
        var bar = box.querySelector('[data-k-short-progress]') || slide.querySelector(SEL_PROGRESS_BAR);
        if (bar) {
            bar.style.setProperty('--short-video-progress', (ratio * 100) + '%');
            var range = bar.querySelector('[data-k-short-progress-range], input[type="range"]');
            if (range && document.activeElement !== range) {
                range.value = String(Math.round(ratio * 1000));
                range.style.setProperty('--short-video-progress', (ratio * 100) + '%');
            }
            var timeEl = bar.querySelector('[data-k-short-progress-time], .short-video-page__progress-time');
            if (timeEl) {
                timeEl.textContent = formatClock(cur) + ' / ' + formatClock(isFinite(dur) ? dur : 0);
            }
        }
        // 同步播放器暂停态 class
        var player = slide.querySelector(SEL_PLAYER);
        if (player) {
            if (video.paused) player.classList.add('is-paused');
            else player.classList.remove('is-paused');
        }
        syncPosterVisibility(slide);
    }

    function setMutedUI(root, muted) {
        muted = !!muted;
        root.__kMuted = muted;
        try { root.setAttribute('data-k-muted', muted ? '1' : '0'); } catch (e) {}
        var btn = root.querySelector('[data-k-short-mute]');
        if (btn) {
            btn.setAttribute('aria-pressed', muted ? 'true' : 'false');
            btn.setAttribute('aria-label', muted ? '打开声音' : '静音');
        }
        var unmute = root.querySelector('.short-video-page__unmute');
        if (unmute) {
            unmute.hidden = !muted;
            unmute.setAttribute('aria-hidden', muted ? 'false' : 'true');
            unmute.style.display = muted ? '' : 'none';
        }
        var slide = root.querySelector('[data-k-short-slide].is-active');
        var video = slide && slide.querySelector(SEL_VIDEO);
        if (video) video.muted = muted;
    }

    function preferMuted(root) {
        if (!root) return true;
        if (root.__kMuted != null) return !!root.__kMuted;
        var attr = root.getAttribute('data-k-muted');
        if (attr === '0') return false;
        if (attr === '1') return true;
        return true;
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
                    if (e.target.closest && e.target.closest('.short-video-actions, .short-video-page__actions')) return;
                    var playBtn = e.target.closest && e.target.closest('[data-k-short-play]');
                    var stage = e.target.closest && e.target.closest(SEL_STAGE);
                    var slide = e.target.closest && e.target.closest('[data-k-short-slide]');
                    if (!slide) return;

                    var onPoster = e.target.closest && e.target.closest('.short-video-page__poster, .short-video-page__poster-placeholder, .short-video-page__shade, .short-video-page__media-stage, .vv-short-video-player, .vv-short-video-player__media');
                    var onChrome = e.target.closest && e.target.closest('.short-video-page__topbar, .short-video-actions, .short-video-page__progress, .short-video-page__unmute, .floating-ad-pair, .vv-ad-slot, [data-k-short-mute], a');
                    if (playBtn || (stage && e.target === stage) || (e.target && e.target.tagName === 'VIDEO') || (onPoster && !onChrome && !playBtn)) {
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
                        if (video.paused) {
                            video.muted = false;
                            var p = video.play();
                            if (p && p.catch) {
                                p.catch(function () {
                                    playSlide(slide, { muted: false, forceReload: true });
                                });
                            }
                        } else {
                            video.pause();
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
                    var stage = slide && slide.querySelector(SEL_STAGE);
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
                if (prev) prev.addEventListener('click', function () { step(-1); });
                if (next) next.addEventListener('click', function () { step(1); });

                // 短视频专页：静音 / 开启声音 / 隐藏控件 / 完整 / 进度 / 广告关闭
                setMutedUI(box, true);

                var muteBtn = box.querySelector('[data-k-short-mute]');
                if (muteBtn && !muteBtn.getAttribute('data-k-bound')) {
                    muteBtn.setAttribute('data-k-bound', '1');
                    muteBtn.addEventListener('click', function () {
                        setMutedUI(box, !preferMuted(box));
                        var active = box.querySelector('[data-k-short-slide].is-active video');
                        if (active && !preferMuted(box)) {
                            var p = active.play();
                            if (p && p.catch) {
                                p.catch(function (err) {
                                    var name = (err && (err.name || err.message)) || '';
                                    if (/AbortError|interrupted|The play\(\) request was interrupted/i.test(String(name))) return;
                                });
                            }
                        }
                    });
                }
                box.addEventListener('click', function (e) {
                    var um = e.target.closest && e.target.closest('[data-k-short-unmute]');
                    if (!um) return;
                    e.preventDefault();
                    e.stopPropagation();
                    setMutedUI(box, false);
                    var active = box.querySelector('[data-k-short-slide].is-active video');
                    if (active) {
                        var p = active.play();
                        if (p && p.catch) {
                            p.catch(function (err) {
                                // 切条 pause/load 会 abort play；不能因此把全局静音偏好打回 true
                                var name = (err && (err.name || err.message)) || '';
                                if (/AbortError|interrupted|The play\(\) request was interrupted/i.test(String(name))) return;
                                if (preferMuted(box) === false && box.querySelector('[data-k-short-slide].is-active video') === active) {
                                    // 仍在同条且浏览器拒有声：回退静音提示
                                    setMutedUI(box, true);
                                    toast('浏览器阻止了有声播放，请再次点击开启声音');
                                }
                            });
                        }
                    }
                });
                // 右侧互动栏统一委托（like/comment/favorite/share/hide/fit）
                box.addEventListener('click', function (e) {
                    var actionsRoot = e.target.closest && e.target.closest('.short-video-actions, .short-video-page__actions');
                    if (!actionsRoot) return;

                    var hide = e.target.closest && e.target.closest('[data-k-short-hide-ui]');
                    if (hide) {
                        e.preventDefault();
                        e.stopPropagation();
                        var actions = box.querySelector('.short-video-actions');
                        var pressed = hide.getAttribute('aria-pressed') === 'true';
                        var nextHide = !pressed;
                        hide.setAttribute('aria-pressed', nextHide ? 'true' : 'false');
                        if (actions) actions.classList.toggle('is-controls-hidden', nextHide);
                        var info = box.querySelector('[data-k-short-slide].is-active .short-video-page__info');
                        var topbar = box.querySelector('.short-video-page__topbar');
                        var progress = box.querySelector('.short-video-page__progress');
                        if (info) info.style.opacity = nextHide ? '0' : '';
                        if (topbar) topbar.style.opacity = nextHide ? '0' : '';
                        if (progress) progress.style.opacity = nextHide ? '0' : '';
                        pageFeedback(box, nextHide ? '已隐藏控件' : '已显示控件');
                        return;
                    }

                    var fit = e.target.closest && e.target.closest('[data-k-short-fit]');
                    if (fit) {
                        e.preventDefault();
                        e.stopPropagation();
                        var slideFit = box.querySelector('[data-k-short-slide].is-active');
                        var player = slideFit && slideFit.querySelector('.short-video-page__player');
                        if (!player) return;
                        var contain = player.classList.contains('is-contain');
                        if (contain) {
                            player.classList.remove('is-contain');
                            player.classList.add('is-cover');
                            fit.setAttribute('aria-pressed', 'false');
                            pageFeedback(box, '已切换铺满');
                        } else {
                            player.classList.remove('is-cover');
                            player.classList.add('is-contain');
                            fit.setAttribute('aria-pressed', 'true');
                            pageFeedback(box, '已完整显示');
                        }
                        return;
                    }

                    var actionBtn = e.target.closest && e.target.closest('[data-k-short-action]');
                    if (!actionBtn) return;
                    e.preventDefault();
                    e.stopPropagation();
                    var action = actionBtn.getAttribute('data-k-short-action') || '';

                    if (action === 'like' || action === 'favorite') {
                        var on = actionBtn.classList.toggle('is-active');
                        actionBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
                        toggleActionCount(actionBtn, on ? 1 : -1);
                        if (action === 'like') pageFeedback(box, on ? '已点赞' : '已取消点赞');
                        else pageFeedback(box, on ? '已收藏' : '已取消收藏');
                        return;
                    }

                    if (action === 'comment') {
                        var slideCm = box.querySelector('[data-k-short-slide].is-active') || actionBtn.closest('[data-k-short-slide]');
                        var vid = slideCm ? (parseInt(slideCm.getAttribute('data-vod-id'), 10) || 0) : 0;
                        var ov = document.getElementById('k-ov-comment');
                        if (ov && vid > 0) ov.setAttribute('data-k-cm-rid', String(vid));
                        if (window.kanjuOverlay && typeof window.kanjuOverlay.open === 'function') {
                            window.kanjuOverlay.open('comment', undefined, actionBtn);
                        } else {
                            pageFeedback(box, '评论暂不可用');
                        }
                        return;
                    }

                    if (action === 'share') {
                        var shareUrl = location.href;
                        var shareTitle = document.title || '短视频';
                        var done = function (msg) { pageFeedback(box, msg); };
                        if (navigator.share) {
                            navigator.share({ title: shareTitle, url: shareUrl }).then(function () {
                                done('已分享');
                            }).catch(function (err) {
                                if (err && (err.name === 'AbortError' || /abort/i.test(String(err.message || '')))) return;
                                if (navigator.clipboard && navigator.clipboard.writeText) {
                                    navigator.clipboard.writeText(shareUrl).then(function () { done('链接已复制'); }).catch(function () { done('无法分享'); });
                                } else {
                                    done('无法分享');
                                }
                            });
                        } else if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(shareUrl).then(function () { done('链接已复制'); }).catch(function () { done('无法分享'); });
                        } else {
                            done('无法分享');
                        }
                        return;
                    }
                });
                box.addEventListener('click', function (e) {
                    var closeAd = e.target.closest && e.target.closest('[data-k-short-ad-close]');
                    if (!closeAd) return;
                    e.preventDefault();
                    e.stopPropagation();
                    var item = closeAd.closest('.floating-ad-pair__item');
                    if (item) item.remove();
                });
                var popupClose = document.querySelector('[data-k-short-popup-close]');
                if (popupClose && !popupClose.getAttribute('data-k-bound')) {
                    popupClose.setAttribute('data-k-bound', '1');
                    popupClose.addEventListener('click', function () {
                        var slot = document.querySelector('[data-k-short-popup-ad]');
                        if (slot) {
                            slot.classList.remove('is-visible');
                            var card = slot.querySelector('.vv-ad-slot__card');
                            if (card) card.remove();
                        }
                    });
                }
                var range = box.querySelector('[data-k-short-progress-range]');
                if (range && !range.getAttribute('data-k-bound')) {
                    range.setAttribute('data-k-bound', '1');
                    var bar = range.closest('.short-video-page__progress');
                    range.addEventListener('pointerdown', function () {
                        if (bar) bar.classList.add('is-seeking');
                    });
                    var endSeek = function () { if (bar) bar.classList.remove('is-seeking'); };
                    range.addEventListener('pointerup', endSeek);
                    range.addEventListener('pointercancel', endSeek);
                    range.addEventListener('blur', endSeek);
                    range.addEventListener('input', function () {
                        var slide = box.querySelector('[data-k-short-slide].is-active');
                        var video = slide && slide.querySelector(SEL_VIDEO);
                        if (!video || !isFinite(video.duration) || video.duration <= 0) return;
                        var ratio = (parseInt(range.value, 10) || 0) / 1000;
                        video.currentTime = ratio * video.duration;
                        range.style.setProperty('--short-video-progress', (ratio * 100) + '%');
                        if (bar) bar.style.setProperty('--short-video-progress', (ratio * 100) + '%');
                    });
                }

                // 播放进度同步（新 DOM range + 旧 fill）
                pager.addEventListener('timeupdate', function () {}, true);
                box.addEventListener('timeupdate', function (e) {
                    if (!e.target || e.target.tagName !== 'VIDEO') return;
                    var slide = e.target.closest('[data-k-short-slide]');
                    if (slide) updateProgressUI(slide, box);
                }, true);
                box.addEventListener('play', function (e) {
                    if (!e.target || e.target.tagName !== 'VIDEO') return;
                    var slide = e.target.closest('[data-k-short-slide]');
                    if (slide) updateProgressUI(slide, box);
                }, true);
                box.addEventListener('pause', function (e) {
                    if (!e.target || e.target.tagName !== 'VIDEO') return;
                    var slide = e.target.closest('[data-k-short-slide]');
                    if (slide) updateProgressUI(slide, box);
                }, true);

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

                // 选集 overlay：点集数仅更新文案（真集源属 /play，本页竖滑切条）
                var epBtns = document.querySelectorAll('#k-ov-episodes .k-ep');
                for (var i = 0; i < epBtns.length; i++) {
                    (function (btn) {
                        if (btn.getAttribute('data-k-bound')) return;
                        btn.setAttribute('data-k-bound', '1');
                        btn.addEventListener('click', function () {
                            document.querySelectorAll('#k-ov-episodes .k-ep').forEach(function (x) {
                                x.classList.remove('is-current');
                            });
                            btn.classList.add('is-current');
                            var active = box.querySelector('[data-k-short-slide].is-active .k-sd__ep, [data-k-short-slide].is-active .k-short__ep');
                            if (active) active.textContent = btn.textContent.trim();
                            if (window.kanjuOverlay) window.kanjuOverlay.close();
                        });
                    })(epBtns[i]);
                }
            })(boxes[b]);
        }
    }

    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    window.kanjuShortFeed = window.luluShortFeed = {
        fetchPlayUrl: fetchPlayUrl,
        fetchPlayMeta: fetchPlayMeta,
        syncSourceOverlay: syncSourceOverlay,
        playSlide: playSlide,
        pauseSlide: pauseSlide,
        destroySlideMedia: destroySlideMedia,
        updateProgressUI: updateProgressUI,
        setMutedUI: setMutedUI,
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

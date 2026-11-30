/**
 * kanju 主题 · 播放器驱动（任务 5 / design 决策 13 方案 A）
 *
 * 方案 A 的要点：**旁路 MacPlayer**，服务端零改动 —— 直接消费 `player_aaaa` 构造 ArtPlayer。
 *
 * 1. encrypt 逆变换：`PlayUrlEncoder::encode()` 的 JS 逆运算
 *      0 = 原文 / 1 = mac_escape（%uXXXX 形式）/ 2 = base64(mac_escape)
 * 2. ps=1 解析分支：`player_config.player_list[from].ps === '1'` 时先请求 `parse + url` 拿真实地址
 * 3. HLS：m3u8 交给 artplayer 自带的 hls 支持（本地已 vendored hls.min.js）
 * 4. 弹幕：artplayer-plugin-danmuku，消费 `/api/danmaku/dplayer`（DPlayer 定长 5 元素数组）
 * 5. 切集重建：v11 播放页已 htmx 化，片段替换后必须重建实例（否则旧实例挂在已移除的节点上）
 * 6. 全屏职责：ArtPlayer 自带全屏，主题侧不再做全屏（避免双重处理）
 */
(function () {
    'use strict';
    if (window.__kanjuPlayerBoot) return;
    window.__kanjuPlayerBoot = 1;

    /** v10 `mac_escape()` 的 JS 逆运算：`%uXXXX` → 字符、`%XX` → 字符 */
    function macUnescape(s) {
        return String(s)
            .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
            .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
    }

    /** 按 `player_aaaa.encrypt` 还原播放地址 */
    function decodePlayUrl(url, mode) {
        if (!url) return '';
        var m = Number(mode) || 0;
        try {
            if (m === 1) return macUnescape(url);
            if (m === 2) return macUnescape(atob(url));
        } catch (e) {
            // 解码失败按原文用，至少不白屏
        }
        return url;
    }

    /** ps=1 的解析分支：请求 `parse + url`，约定返回 { url } 或纯文本地址 */
    function resolveViaParse(parseBase, url) {
        if (!parseBase) return Promise.resolve(url);
        var target = parseBase + encodeURIComponent(url);
        return fetch(target, { credentials: 'omit' })
            .then(function (r) { return r.json(); })
            .then(function (j) { return (j && (j.url || j.data)) || url; })
            .catch(function () { return url; });
    }

    /** 按 from + player_config 判断该线路是否需要解析 */
    function parseBaseFor(aaaa, config) {
        var list = (config && config.player_list) || {};
        var row = list[aaaa.from] || {};
        if (String(row.ps || '0') === '1' && row.parse) return String(row.parse);
        return null;
    }

    function isDirectMediaUrl(url) {
        return /\.(m3u8|mp4|webm|mov|mkv|flv|ts|mpd)(\?|#|$)/i.test(url || '');
    }

    function isHlsUrl(url) {
        return /\.m3u8(\?|#|$)/i.test(url || '');
    }

    /**
     * player_aaaa.url 对 lzm3u8 等线路有时仍是 /share/… HTML 壳页，
     * 而 data-k-sources 里同 sid/nid 已是可播的 m3u8/mp4。优先直链，避免把 HTML 喂给 <video>。
     */
    function preferPlayableUrl(host, aaaa, raw) {
        if (isDirectMediaUrl(raw)) return raw;
        var sources = readSources(host);
        var sid = aaaa && aaaa.sid;
        var nid = aaaa && aaaa.nid;
        var i, u, picked = null;
        for (i = 0; i < sources.length; i++) {
            if (String(sources[i].sid) !== String(sid)) continue;
            u = episodeUrlForRow(sources[i], nid);
            if (isDirectMediaUrl(u)) return u;
        }
        /* 可跨 sid：默认 liangzi 常是 /share/ 壳，同集 lzm3u8 才是可播直链。
           已失败的 sid 不再跳回去，避免换到 share 后又被拉回同一条直链死循环。 */
        var tried = {};
        var fo = host && host.__kanjuFailover;
        if (fo && fo.triedSids) {
            for (i = 0; i < fo.triedSids.length; i++) tried[String(fo.triedSids[i])] = 1;
        }
        for (i = 0; i < sources.length; i++) {
            if (String(sources[i].sid) === String(sid)) continue;
            if (tried[String(sources[i].sid)]) continue;
            u = episodeUrlForRow(sources[i], nid);
            if (!isDirectMediaUrl(u)) continue;
            picked = sources[i];
            aaaa.sid = picked.sid;
            aaaa.from = picked.flag || aaaa.from;
            try { host.setAttribute('data-k-player-aaaa', JSON.stringify(aaaa)); } catch (e) {}
            var badge = host.querySelector('[data-k-source]');
            if (badge) {
                badge.textContent = sourceName(picked, readJsonAttr(host, 'data-k-parse-config')) || badge.textContent;
            }
            return u;
        }
        return raw;
    }

    function isSharePageUrl(url) {
        return /\/share\/[0-9a-fA-F]{8,}/.test(url || '') && !isDirectMediaUrl(url);
    }

    function findSharePageUrl(host, aaaa) {
        var nid = aaaa && aaaa.nid;
        var sid = aaaa && aaaa.sid;
        var raw = decodePlayUrl(aaaa && aaaa.url, aaaa && aaaa.encrypt);
        if (isSharePageUrl(raw)) return raw;
        var sources = readSources(host);
        var i, u, fallback = '';
        for (i = 0; i < sources.length; i++) {
            u = episodeUrlForRow(sources[i], nid);
            if (!isSharePageUrl(u)) continue;
            if (String(sources[i].sid) === String(sid)) return u;
            if (!fallback) fallback = u;
        }
        return fallback;
    }

    function shareIframeStub() {
        return { isShareIframe: true, destroy: function () {}, on: function () {}, resize: function () {} };
    }

    /**
     * 直链 m3u8 在部分浏览器/预览源上会被 CORS/WAF 拦下（curl 能拿到 ACAO，
     * 页内 fetch 却失败）。源站 /share/ 页无 X-Frame-Options，回退为 iframe 播出。
     */
    function mountShareIframe(host, shareUrl) {
        if (!host || !shareUrl) return null;
        if (host.getAttribute('data-k-share-iframe') === '1') return shareIframeStub();
        var mount = host.querySelector('.k-apt__mount');
        if (!mount) return null;
        var inst = host.__kanjuArt || host.__art;
        if (inst && inst.destroy && !inst.isShareIframe) {
            try { inst.destroy(false); } catch (e) {}
        }
        host.__kanjuArt = null;
        host.__art = null;
        mount.innerHTML = '';
        var iframe = document.createElement('iframe');
        iframe.src = shareUrl;
        iframe.setAttribute('title', '播放器');
        iframe.setAttribute('allow', 'autoplay; fullscreen; encrypted-media; picture-in-picture');
        iframe.setAttribute('referrerpolicy', 'no-referrer');
        iframe.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;border:0;background:#000;';
        mount.appendChild(iframe);
        host.setAttribute('data-k-share-iframe', '1');
        host.setAttribute('data-k-share-iframe-attempted', '1');
        var fo = ensureFailoverState(host);
        fo.gaveUp = false;
        fo.switching = false;
        if (fo.canplayTimer) { clearTimeout(fo.canplayTimer); fo.canplayTimer = null; }
        var stub = shareIframeStub();
        host.__kanjuArt = stub;
        host.__art = stub;
        var failed = false;
        var markShareFail = function () {
            if (failed) return;
            failed = true;
            try { if (iframe.parentNode) iframe.parentNode.removeChild(iframe); } catch (e) {}
            host.removeAttribute('data-k-share-iframe');
            if (typeof host.__kShareIframeFail === 'function') host.__kShareIframeFail();
        };
        var inspect = function () {
            var cur = '';
            try { cur = String(iframe.src || ''); } catch (e) { cur = ''; }
            if (/data-2919|table\.html|Page Not Found|\/404(?:\?|$)/i.test(cur)) markShareFail();
        };
        iframe.addEventListener('load', inspect);
        iframe.addEventListener('error', markShareFail);
        setTimeout(inspect, 800);
        setTimeout(inspect, 2500);
        return stub;
    }

    function tryShareIframe(host) {
        if (!host) return null;
        if (host.getAttribute('data-k-share-iframe') === '1') return shareIframeStub();
        var aaaa = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (e) {}
        var share = findSharePageUrl(host, aaaa);
        if (!share) return null;
        return mountShareIframe(host, share);
    }

    /**
     * 直链 HLS 与同源代理都失败后，由浏览器直接挂 share iframe。
     * 不用服务端 media-proxy check 做门禁：容器出口可能被地理限制打 404，
     * 而用户浏览器（国内出口）仍可能播。iframe 失败、探测到 404 文档或超时后再 toast。
     */
    var SHARE_IFRAME_TIMEOUT_MS = 12000;

    function shareIframeLooksFailed(iframe, shareUrl) {
        var cur = '';
        try { cur = String(iframe.src || ''); } catch (e) { cur = ''; }
        if (/data-2919|table\.html|Page Not Found|\/404(?:\?|$)/i.test(cur)) return true;
        try {
            var entries = performance.getEntriesByType('resource') || [];
            var i, name, st;
            for (i = 0; i < entries.length; i++) {
                name = entries[i].name || '';
                if (shareUrl && name.indexOf('/share/') === -1 && name.indexOf(shareUrl) === -1) continue;
                st = entries[i].responseStatus;
                if (st && st >= 400) return true;
            }
        } catch (e) {}
        return false;
    }

    function mountShareIframeInBrowser(host, onFail) {
        var aaaa = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (e) {}
        var share = findSharePageUrl(host, aaaa);
        if (!share) { if (onFail) onFail(); return; }
        host.__kShareIframeFail = onFail;
        host.setAttribute('data-k-share-iframe-attempted', '1');
        var stub = tryShareIframe(host);
        if (!stub) { if (onFail) onFail(); return; }
        var iframe = host.querySelector('.k-apt__mount iframe, iframe');
        if (!iframe) { if (onFail) onFail(); return; }
        var settled = false;
        var finishFail = function () {
            if (settled) return;
            settled = true;
            if (typeof host.__kShareIframeFail === 'function') {
                var fn = host.__kShareIframeFail;
                host.__kShareIframeFail = null;
                fn();
            }
        };
        var timer = setTimeout(function () {
            if (settled) return;
            finishFail();
        }, SHARE_IFRAME_TIMEOUT_MS);
        iframe.addEventListener('load', function () {
            if (shareIframeLooksFailed(iframe, share)) {
                clearTimeout(timer);
                finishFail();
            } else {
                settled = true;
                clearTimeout(timer);
                host.__kShareIframeFail = null;
            }
        });
        iframe.addEventListener('error', function () {
            clearTimeout(timer);
            finishFail();
        });
        var poll = setInterval(function () {
            if (settled) { clearInterval(poll); return; }
            if (shareIframeLooksFailed(iframe, share)) {
                clearInterval(poll);
                clearTimeout(timer);
                finishFail();
            }
        }, 400);
        setTimeout(function () { clearInterval(poll); }, SHARE_IFRAME_TIMEOUT_MS + 200);
    }

    var MEDIA_PROXY = '/api/media-proxy?u=';

    function proxiedMediaUrl(url) {
        if (!url) return url;
        if (url.indexOf('/api/media-proxy') !== -1) return url;
        return MEDIA_PROXY + encodeURIComponent(url);
    }

    function isAlreadyProxied(url) {
        return !!url && url.indexOf('/api/media-proxy') !== -1;
    }

    /** 本包 artplayer.js 无内置 HLS；必须经 customType 接入已加载的 hls.min.js。 */
    function attachHls(video, url, art) {
        function bindDestroy() {
            if (art._kHlsDestroyBound) return;
            art._kHlsDestroyBound = 1;
            art.on('destroy', function () {
                if (art._kHls) {
                    try { art._kHls.destroy(); } catch (e) {}
                    art._kHls = null;
                }
            });
        }
        function start(src, viaProxy) {
            if (art._kHls) {
                try { art._kHls.destroy(); } catch (e) {}
                art._kHls = null;
            }
            if (window.Hls && window.Hls.isSupported()) {
                var hls = new window.Hls();
                art._kHls = hls;
                hls.on(window.Hls.Events.ERROR, function (_ev, data) {
                    if (!data || !data.fatal) return;
                    try { hls.destroy(); } catch (e) {}
                    art._kHls = null;
                    if (!viaProxy && url && !isAlreadyProxied(url)) {
                        start(proxiedMediaUrl(url), true);
                        return;
                    }
                    try { video.dispatchEvent(new Event('error')); } catch (e2) {}
                });
                hls.loadSource(src);
                hls.attachMedia(video);
                bindDestroy();
                return;
            }
            video.src = src;
        }
        start(url, isAlreadyProxied(url));
    }


    /** H5≤760：网页全屏会把播放器挪到 body + fixed 铺满，横片上下大黑边。 */
    function isH5PlayerShell() {
        try {
            return !!(window.matchMedia && window.matchMedia('(max-width: 760px)').matches);
        } catch (e) {
            return false;
        }
    }

    function buildInstance(host, restoreTime) {
        var aaaa = {};
        var config = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (e) {}
        try { config = JSON.parse(host.getAttribute('data-k-parse-config') || '{}') || {}; } catch (e) {}

        if (!window.Artplayer) {
            host.querySelector('.k-apt__mount').innerHTML =
                '<p class="k-apt__fallback">播放器库未加载（artplayer）。</p>';
            return null;
        }

        // 换源重建（任务 3.2）：data-k-url-override 是**已解析的真实地址**，跳过 encrypt 逆变换
        var overridden = host.getAttribute('data-k-url-override');
        var raw = overridden || decodePlayUrl(aaaa.url, aaaa.encrypt);
        raw = preferPlayableUrl(host, aaaa, raw);
        var parseBase = overridden ? null : parseBaseFor(aaaa, config);

        var mount = host.querySelector('.k-apt__mount');
        var api = host.getAttribute('data-k-danmaku-api') || '/api/danmaku/dplayer';
        var danmakuUrl = api + '?vod_id=' + encodeURIComponent(aaaa.id || '')
            + '&sid=' + encodeURIComponent(aaaa.sid || '')
            + '&nid=' + encodeURIComponent(aaaa.nid || '');

        // 弹幕插件：三模式 / 防重叠 / 字号 12–36 / 发送框；数据按集异步拉取
        var plugins = [];
        if (window.artplayerPluginDanmuku) {
            plugins.push(window.artplayerPluginDanmuku({
                /**
                 * 弹幕数据：v11 的 `/api/danmaku/dplayer` 返回 **DPlayer 定长 5 元素数组**
                 * `[play_time, type, color(十进制 int), author, text]`；
                 * 而本插件 `load()` 会逐条 `emit(e)`，`emit` 校验的是**对象**
                 * `{text,time,mode,color,id,...}` —— 直接喂数组会抛
                 * `'option' require 'object' type, but got 'array'`（实测踩过）。
                 * 这里做一层格式转换。
                 */
                danmuku: function () {
                    return fetch(danmakuUrl, { credentials: 'omit' })
                        .then(function (r) { return r.json(); })
                        .then(function (j) {
                            var rows = (j && j.data) || [];
                            return rows.map(function (row) {
                                var t = Number(row[0]) || 0;
                                var mode = Number(row[1]) || 0;
                                var dec = Number(row[2]);
                                var color = isFinite(dec)
                                    ? '#' + ('000000' + (dec >>> 0).toString(16)).slice(-6)
                                    : '#FFFFFF';
                                return {
                                    time: t,
                                    mode: mode,          // 0 滚动 / 1 顶部 / 2 底部
                                    color: color,
                                    id: String(row[3] || ''),   // author
                                    text: String(row[4] || ''),
                                };
                            }).filter(function (d) { return d.text !== ''; });
                        })
                        .catch(function () { return []; });
                },
                speed: 5,          // 滚动速度
                margin: [10, '25%'],
                opacity: 1,        // 不透明度
                fontSize: 18,      // 默认字号（参照站默认 18px）
                /**
                 * 设置面板的档位：插件默认 `FONT_SIZE {min:12,max:120}`，
                 * 与参照站的 **12–36px、步长 2**（实测参照站面板 aria-valuetext="18px"、
                 * slider min=12 max=36 step=2）不一致 —— 这里显式对齐。
                 * 注：不能照抄插件文档，得看它 getter 里的默认区间。
                 */
                FONT_SIZE: { min: 12, max: 36 },
                color: '#FFFFFF',
                mode: 0,           // 0 滚动 / 1 顶部 / 2 底部
                antiOverlap: true, // 防重叠
                visible: true,
                emitter: true,     // 发送框（对照 mirror：仅控制条内 apd-input）
                /**
                 * 发送走插件自带输入框；beforeEmit 必须严格返回 true 才会上屏。
                 * 这里 POST /api/danmaku，成功才放行（替代已删除的绿色 .k-apt__send）。
                 */
                beforeEmit: function (danmu) {
                    return postDanmaku(host, danmu && danmu.text, Math.floor((danmu && danmu.time) || 0));
                },
                // 插件自带设置面板：字号 / 速度 / 不透明度 / 显示区域 / 防重叠 / 类型开关
            }));
        }

        var options = {
            container: mount,
            url: raw,
            autoplay: false,
            theme: '#16e09d',
            volume: 0.8,
            setting: true,
            fullscreen: true,      // 全屏归 ArtPlayer（见文件头第 6 条）
            /* H5≤760：网页全屏会 position:fixed;inset:0 把横片拉成竖条黑边；
               对照源站 / ai-chat pip —— 窄屏只用原生全屏，桌面保留网页全屏。 */
            fullscreenWeb: !isH5PlayerShell(),
            pip: true,
            airplay: false,        // 投屏暂下：关掉 AirPlay 入口
            cast: false,
            plugins: plugins,
            /* 勿设 crossOrigin=anonymous：跨站媒体无 ACAO 时 <video> 会被 CORS 卡死。
               截图/画布读像素再按需开启。本包 ArtPlayer 无内置 HLS，见 attachHls。 */
            customType: { m3u8: attachHls },
        };

        /** 备用地址：`url_next`（下一集/备用线路）。主地址 404/解析失败时切过去，避免停在 Reconnect。 */
        var fallbackUrl = decodePlayUrl(aaaa.url_next, aaaa.encrypt);

        function create(url) {
            /* 即使 aaaa.url 是 /share/ 壳，也先走 preferPlayableUrl 后的直链；
               仅当没有任何 m3u8/mp4 可试时才进 share iframe。 */
            if (isSharePageUrl(url) && !isDirectMediaUrl(url)) {
                mountShareIframeInBrowser(host, function () {
                    var m = host.querySelector('.k-apt__mount');
                    if (m && !m.querySelector('iframe, .art-video-player, .k-apt__fallback')) {
                        m.innerHTML = '<p class="k-apt__fallback">当前线路无法播放，请稍后再试。</p>';
                    }
                });
                var stub = shareIframeStub();
                initSourceSwitcher(host, stub);
                return stub;
            }
            options.url = url;
            if (isHlsUrl(url)) options.type = 'm3u8';
            else delete options.type;
            var inst;
            try {
                inst = new window.Artplayer(options);
            } catch (e) {
                mount.innerHTML = '<p class="k-apt__fallback">播放器初始化失败：' + String(e.message || e) + '</p>';
                return null;
            }
            host.__art = inst;
            host.__kanjuArt = inst;
            scheduleResize(inst);
            // H5：即使外部把 fullscreenWeb 打开，立刻退回（勿自动转原生全屏：
            // ArtPlayer 移动端原生全屏常是 CSS fake fullscreen，仍会竖条黑边）
            if (isH5PlayerShell()) {
                inst.on('fullscreenWeb', function (state) {
                    if (!state) return;
                    try { inst.fullscreenWeb = false; } catch (e) {}
                });
            }
            bindPlayFailover(host, inst, {
                initialUrl: url,
                fallbackUrl: fallbackUrl,
            });
            // 换源续播（任务 3.2）：尽量恢复切换前的时间点（ready 与 canplay 双时机，只落一次）
            if (restoreTime > 0) {
                var seeked = false;
                var seek = function () {
                    if (seeked) return;
                    seeked = true;
                    try { inst.currentTime = restoreTime; } catch (e) {}
                };
                inst.on('ready', seek);
                inst.on('video:canplay', seek);
            }
            initSourceSwitcher(host, inst);
            bindPlaybackProgress(host, inst);
            bindSkipSettings(host, inst);
            return inst;
        }

        if (parseBase) {
            // 解析型线路：先解析再建实例
            var placeholder = create('');
            if (placeholder) placeholder.notice.show = '正在解析线路…';
            resolveViaParse(parseBase, raw).then(function (real) {
                if (placeholder) { placeholder.destroy(false); }
                create(real);
            });
            return placeholder;
        }

        return create(raw);
    }

    /** 片头/片尾跳过：GET skip-settings；起播应用 intro；手动 seek 上报 report。 */
    function bindSkipSettings(host, inst) {
        var bearer = window.__kanjuBearer || '';
        try {
            if (!bearer && typeof getMacUserToken === 'function') bearer = getMacUserToken() || '';
        } catch (e) { /* ignore */ }
        if (!bearer) return;
        var aaaa = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (ex) {}
        var rid = parseInt(aaaa.id, 10) || 0;
        if (!rid) return;
        var skip = { intro: 0, outro: 0, introApplied: false };
        host.__kanjuSkip = skip;
        fetch('/api/plugins/kanjutheme/playback/skip-settings?vod_id=' + encodeURIComponent(rid), {
            headers: { Accept: 'application/json', Authorization: 'Bearer ' + bearer },
            credentials: 'same-origin'
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (!j || j.status !== 'ok' || !j.data) return;
            skip.intro = Math.max(0, parseInt(j.data.intro_end_sec, 10) || 0);
            skip.outro = Math.max(0, parseInt(j.data.outro_start_sec, 10) || 0);
        }).catch(function () { /* 静默 */ });

        function applyIntroOnce() {
            if (skip.introApplied || skip.intro <= 0) return;
            var t = Number(inst.currentTime) || 0;
            if (t >= skip.intro - 0.25) return;
            skip.introApplied = true;
            try {
                inst.currentTime = skip.intro;
                if (inst.notice && inst.notice.show) inst.notice.show = '已跳过片头';
            } catch (err) { /* ignore */ }
        }
        inst.on('video:play', applyIntroOnce);
        inst.on('video:timeupdate', function () {
            if (skip.outro <= 0) return;
            var t = Number(inst.currentTime) || 0;
            if (t >= skip.outro && !host.__kanjuOutroHint) {
                host.__kanjuOutroHint = 1;
                try {
                    if (inst.notice && inst.notice.show) inst.notice.show = '片尾区域';
                } catch (e2) { /* ignore */ }
            }
        });
    }

    /** 供快捷菜单「跳过片头」：seek + POST report */
    window.kanjuSkipIntroNow = function () {
        var host = document.querySelector('[data-k-artplayer][data-k-art-ready]');
        var inst = host && (host.__kanjuArt || host.__art);
        if (!host || !inst) return Promise.resolve(false);
        var bearer = window.__kanjuBearer || '';
        try {
            if (!bearer && typeof getMacUserToken === 'function') bearer = getMacUserToken() || '';
        } catch (e) { /* ignore */ }
        if (!bearer) return Promise.resolve(false);
        var aaaa = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (ex) {}
        var rid = parseInt(aaaa.id, 10) || 0;
        if (!rid) return Promise.resolve(false);
        var skip = host.__kanjuSkip || { intro: 0, outro: 0 };
        var target = skip.intro > 0 ? skip.intro : 90;
        try {
            var dur = Number(inst.duration) || 0;
            if (dur > 0) target = Math.min(target, Math.max(0, dur - 5));
            inst.currentTime = target;
            if (inst.notice && inst.notice.show) inst.notice.show = '已跳过片头';
        } catch (err) { /* ignore */ }
        var outro = skip.outro > 0 ? skip.outro : 0;
        return fetch('/api/plugins/kanjutheme/playback/skip-settings/report', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                Authorization: 'Bearer ' + bearer
            },
            credentials: 'same-origin',
            body: JSON.stringify({ vod_id: rid, intro_end_sec: target, outro_start_sec: outro })
        }).then(function (r) { return r.json(); }).then(function (j) {
            if (j && j.status === 'ok' && j.data) {
                skip.intro = parseInt(j.data.intro_end_sec, 10) || target;
                skip.outro = parseInt(j.data.outro_start_sec, 10) || outro;
                skip.introApplied = true;
                host.__kanjuSkip = skip;
            }
            return true;
        }).catch(function () { return false; });
    };

    /** G29：登录态定时上报播放进度 → POST /api/user/records type=4 */
    function bindPlaybackProgress(host, inst) {
        var bearer = window.__kanjuBearer || '';
        try {
            if (!bearer && typeof getMacUserToken === 'function') bearer = getMacUserToken() || '';
        } catch (e) { /* ignore */ }
        if (!bearer) return;
        var aaaa = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (ex) {}
        var rid = parseInt(aaaa.id, 10) || 0;
        if (!rid) return;
        var sid = parseInt(aaaa.sid, 10) || 1;
        var nid = parseInt(aaaa.nid, 10) || 1;
        var lastSent = -1;
        var lastAt = 0;
        function report(force) {
            var pos = Math.floor(Number(inst.currentTime) || 0);
            var dur = Math.floor(Number(inst.duration) || 0);
            // 未开播（pos<=0）一律不写：pause / pagehide 若带 position:0，
            // 服务端会按「显式回零」覆盖续播进度，历史页就全是 0%。
            if (pos <= 0) return;
            var now = Date.now();
            if (!force && lastSent >= 0 && Math.abs(pos - lastSent) < 8 && (now - lastAt) < 12000) return;
            lastSent = pos;
            lastAt = now;
            fetch('/api/user/records', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'Authorization': 'Bearer ' + bearer
                },
                credentials: 'same-origin',
                body: JSON.stringify({
                    mid: 1,
                    type: 4,
                    rid: rid,
                    sid: sid,
                    nid: nid,
                    position: pos,
                    duration: dur > 0 ? dur : undefined
                })
            }).catch(function () { /* 静默 */ });
        }
        inst.on('video:timeupdate', function () { report(false); });
        inst.on('pause', function () { report(true); });
        inst.on('video:ended', function () { report(true); });
        window.addEventListener('pagehide', function () { report(true); });
    }

    /** 弹幕发送（任务 5.3）：供 artplayer-plugin-danmuku beforeEmit 调用。
     * POST /api/danmaku；必须 resolve(true) 插件才会上屏。401 开登录弹层。 */
    function postDanmaku(host, text, playTime) {
        text = (text || '').trim();
        if (!text) return Promise.resolve(false);
        var aaaa = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}'); } catch (ex) {}
        return fetch('/api/danmaku', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + (window.__kanjuBearer || '') },
            credentials: 'same-origin',
            body: JSON.stringify({
                vod_id: parseInt(aaaa.id, 10) || 0,
                sid: parseInt(aaaa.sid, 10) || 1,
                nid: parseInt(aaaa.nid, 10) || 1,
                play_time: playTime || 0,
                type: 0,
                color: '#FFFFFF',
                text: text
            })
        }).then(function (r) {
            return r.json().then(function (j) { return { ok: r.ok, code: r.status, j: j }; });
        }).then(function (res) {
            if (res.ok) return true;
            if (res.code === 401) {
                if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                return false;
            }
            try {
                var msg = (res.j && res.j.message) ? res.j.message : (window.__kanjuT && window.__kanjuT('dm_bad'));
                if (msg && window.Artplayer && host.__art) host.__art.notice.show = msg;
            } catch (e) {}
            return false;
        }).catch(function () { return false; });
    }

    var FAIL_COOLDOWN_MS = 2500;
    var CANPLAY_TIMEOUT_MS = 15000;

    function fillKanjuT(key, fallback, vars) {
        var tpl = (window.__kanjuT && window.__kanjuT(key)) || fallback || key;
        if (tpl === key && fallback) tpl = fallback;
        if (vars) {
            Object.keys(vars).forEach(function (k) {
                tpl = tpl.replace(new RegExp('\\{' + k + '\\}', 'g'), String(vars[k]));
            });
        }
        return tpl;
    }

    function ensureFailoverState(host) {
        if (!host.__kanjuFailover) {
            host.__kanjuFailover = {
                triedFallback: false,
                switching: false,
                lastFailAt: 0,
                triedSids: [],
                gaveUp: false,      /* 本集线路都试过了：停下来，等用户手动换源或换集 */
                canplayTimer: null,
                instToken: 0,
            };
        }
        return host.__kanjuFailover;
    }

    function readSources(host) {
        try { return JSON.parse(host.getAttribute('data-k-sources') || '[]') || []; } catch (e) { return []; }
    }

    function episodeUrlForRow(row, nid) {
        var rows = (row && row.urls) || [];
        for (var i = 0; i < rows.length; i++) {
            if (String(rows[i].nid) === String(nid)) return rows[i].url || '';
        }
        return '';
    }

    function pickNextSourceRow(sources, triedSids, nid) {
        var tried = {};
        for (var t = 0; t < triedSids.length; t++) tried[parseInt(triedSids[t], 10)] = 1;
        /* 自动换线只走仍有直链的线路；纯 /share/ 壳放到最后由浏览器直接挂 iframe，失败或超时再 toast */
        for (var i = 0; i < sources.length; i++) {
            var sid = parseInt(sources[i].sid, 10) || 0;
            if (!sid || tried[sid]) continue;
            if (isDirectMediaUrl(episodeUrlForRow(sources[i], nid))) return sources[i];
        }
        return null;
    }

    function reportPlaySourceFail(aaaa, sid, switched) {
        var payload = {
            vod_id: parseInt(aaaa.id, 10) || 0,
            sid: parseInt(sid, 10) || 0,
            nid: parseInt(aaaa.nid, 10) || 0,
            event: switched ? 'switch' : 'fail',
        };
        fetch('/api/play-fails', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(payload),
            keepalive: true,
        }).catch(function () {});
    }

    /** 播放失败：先 url_next，再按 play_sources 顺序自动换线路（对齐 default vod-play-failover）。 */
    function bindPlayFailover(host, inst, ctx) {
        var state = ensureFailoverState(host);
        var myToken = ++state.instToken;
        // 新实例单独计冷却：上一条线路的 error 不能挡住下一条立刻失败
        state.lastFailAt = 0;
        var config = readJsonAttr(host, 'data-k-parse-config');
        var sources = readSources(host);
        /* 本实例已经换走或放弃后，ArtPlayer 自己的重连还会再报 video:error，计时器也可能到点，一律不再处理 */
        var instDone = false;

        function clearCanplayTimer() {
            if (!state.canplayTimer) return;
            clearTimeout(state.canplayTimer);
            state.canplayTimer = null;
        }

        function markPlayOk() {
            if (state.instToken !== myToken) return;
            clearCanplayTimer();
            state.triedSids = [];
            state.gaveUp = false;
        }

        function armCanplayTimer() {
            if (state.instToken !== myToken) return;
            clearCanplayTimer();
            state.canplayTimer = setTimeout(function () {
                if (state.instToken !== myToken) return;
                if (!host.isConnected) return;   // 页面已换走（换集 / 返回），不在新页面上弹旧片的提示
                onPlayFail('timeout');
            }, CANPLAY_TIMEOUT_MS);
        }

        function onPlayFail(reason) {
            if (state.instToken !== myToken) return;
            if (instDone || state.gaveUp) return;
            if (state.switching) return;
            var now = Date.now();
            if (now - state.lastFailAt < FAIL_COOLDOWN_MS) return;
            state.lastFailAt = now;

            var aaaa = readJsonAttr(host, 'data-k-player-aaaa');
            var curSid = parseInt(aaaa.sid, 10) || 0;
            var fb = ctx.fallbackUrl;
            if (!state.triedFallback && fb && fb !== ctx.initialUrl) {
                state.triedFallback = true;
                try {
                    inst.url = fb;
                    armCanplayTimer();
                    return;
                } catch (e) { /* 继续走线路 failover */ }
            }

            if (state.triedSids.indexOf(curSid) === -1) state.triedSids.push(curSid);

            var nextRow = pickNextSourceRow(sources, state.triedSids, aaaa.nid);
            var willSwitch = sources.length >= 2 && nextRow && episodeUrlForRow(nextRow, aaaa.nid);
            reportPlaySourceFail(aaaa, curSid, !!willSwitch);

            instDone = true;
            clearCanplayTimer();
            if (!willSwitch) {
                var giveUpToast = function () {
                    state.gaveUp = true;
                    if (window.kanjuToast) {
                        window.kanjuToast(
                            sources.length < 2
                                ? fillKanjuT('play_failover_single', '当前线路无法播放，请稍后再试')
                                : fillKanjuT('play_failover_all', '所有线路均无法播放，请稍后再试或更换集数')
                        );
                    }
                };
                instDone = true;
                clearCanplayTimer();
                mountShareIframeInBrowser(host, giveUpToast);
                return;
            }

            var curRow = null;
            for (var i = 0; i < sources.length; i++) {
                if (String(sources[i].sid) === String(curSid)) { curRow = sources[i]; break; }
            }
            state.switching = true;
            var fromName = sourceName(curRow, config);
            var toName = sourceName(nextRow, config);
            if (window.kanjuToast) {
                window.kanjuToast(fillKanjuT('play_failover_switched', '{from} 失效，已切换到 {to}', {
                    from: fromName,
                    to: toName,
                }));
            }
            window.setTimeout(function () {
                state.switching = false;
                switchSource(host, nextRow, false);
            }, 120);
            void reason;
        }

        inst.on('video:error', function () { onPlayFail('error'); });
        inst.on('video:canplay', markPlayOk);
        inst.on('video:playing', markPlayOk);
        armCanplayTimer();
    }

    /** ── 换源（任务 3.1 / 3.2）────────────────────────────────
     * 数据：data-k-sources（vod.play_sources 原样 JSON：{sid, flag, urls:[{nid,url}]}）
     *      + data-k-parse-config.player_list[flag]（show/ps/parse）。
     * 对照源站：播放器底栏 line-select + vv-player-dropdown；
     * 无 ArtPlayer（分享 iframe / 失败页）时用右下角同款控件。不再用 kanju 右上角胶囊 + #k-ov-source。
     * 选择后以该线路当前集的地址重建 ArtPlayer，尽量恢复 currentTime；ps=1 复用 resolveViaParse。 */
    var LINE_ARROW = '<svg class="vv-player-control__arrow-icon" width="1em" height="1em" viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M16.293 9.29303L12 13.586L7.70703 9.29303L6.29303 10.707L12 16.414L17.707 10.707L16.293 9.29303Z" fill="currentColor"></path></svg>';

    function escHtml(t) {
        var d = document.createElement('span');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    function readJsonAttr(host, name) {
        try { return JSON.parse(host.getAttribute(name) || '{}') || {}; } catch (e) { return {}; }
    }

    function lineFrame(host) {
        return host.closest('.vv-video-player') || host;
    }

    function lineControlHtml(label) {
        return '<span class="vv-player-control vv-player-control--line">'
            + '<span class="vv-player-control__label">' + escHtml(label) + '</span>'
            + '<span class="vv-player-control__arrow">' + LINE_ARROW + '</span>'
            + '</span>';
    }

    function currentLineMeta(host) {
        var aaaa = readJsonAttr(host, 'data-k-player-aaaa');
        var sources = [];
        try { sources = JSON.parse(host.getAttribute('data-k-sources') || '[]') || []; } catch (e) {}
        var config = readJsonAttr(host, 'data-k-parse-config');
        var idx = 0;
        var cur = sources[0] || null;
        for (var i = 0; i < sources.length; i++) {
            if (String(sources[i].sid) === String(aaaa.sid)) { cur = sources[i]; idx = i; break; }
        }
        var label = (cur && sourceName(cur, config)) || ('线路 ' + (idx + 1));
        return { sources: sources, config: config, aaaa: aaaa, idx: idx, cur: cur, label: label };
    }

    function setLineOpenState(host, open) {
        host.__lineOpen = open;
        var inst = host.__art;
        var els = [];
        try {
            if (inst && inst.controls && inst.controls['line-select']) els.push(inst.controls['line-select']);
        } catch (e) {}
        var fb = lineFrame(host).querySelector('[data-lulu-line-fallback]');
        if (fb) els.push(fb);
        for (var i = 0; i < els.length; i++) {
            var arrow = els[i].querySelector('.vv-player-control__arrow');
            if (arrow) arrow.classList.toggle('is-open', open);
            els[i].classList.toggle('art-control-active', open);
            els[i].classList.toggle('is-open', open);
        }
    }

    function closeLineDropdown(host) {
        var drop = host.__lineDrop;
        if (drop) drop.hidden = true;
        setLineOpenState(host, false);
    }

    function positionLineDropdown(frame, control, drop) {
        var ht = frame.getBoundingClientRect();
        var Fe = control.getBoundingClientRect();
        var Ye = drop.offsetWidth || 148;
        var On = drop.offsetHeight || 120;
        var left = Math.min(Math.max(8, Fe.right - ht.left - Ye), Math.max(8, ht.width - Ye - 8));
        var spaceBelow = ht.bottom - Fe.bottom;
        var placeBelow = (Fe.top - ht.top) < (ht.height / 2) && spaceBelow >= Math.min(On + 8, 80);
        drop.style.left = left + 'px';
        if (placeBelow) {
            drop.style.top = Math.round(Fe.bottom - ht.top + 8) + 'px';
            drop.style.bottom = 'auto';
        } else {
            drop.style.top = 'auto';
            drop.style.bottom = Math.min(Math.max(52, ht.bottom - Fe.top + 8), Math.max(52, ht.height - On - 8)) + 'px';
        }
    }

    function lineControlEl(host, prefer) {
        if (prefer && prefer.closest) {
            var fromClick = prefer.closest('[data-lulu-line-fallback], .art-control-line-select');
            if (fromClick) return fromClick;
        }
        var fb = lineFrame(host).querySelector('[data-lulu-line-fallback]');
        if (fb && !fb.hidden && fb.offsetParent !== null) return fb;
        var inst = host.__art;
        try {
            if (inst && inst.controls && inst.controls['line-select']) return inst.controls['line-select'];
        } catch (e) {}
        return fb;
    }

    function fillLineDropdown(host, drop, meta) {
        drop.innerHTML = '';
        if (!meta.sources.length) {
            var empty = document.createElement('button');
            empty.type = 'button';
            empty.className = 'vv-player-dropdown__item is-active';
            empty.textContent = '本片只有一条线路';
            drop.appendChild(empty);
            return;
        }
        meta.sources.forEach(function (row, i) {
            var isCur = String(row.sid) === String(meta.aaaa.sid);
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'vv-player-dropdown__item' + (isCur ? ' is-active' : '');
            b.textContent = sourceName(row, meta.config) || ('线路 ' + (i + 1));
            if (isCur) {
                b.disabled = true;
            } else {
                b.addEventListener('click', function (ev) {
                    ev.preventDefault();
                    ev.stopPropagation();
                    closeLineDropdown(host);
                    switchSource(host, row, true);
                });
            }
            drop.appendChild(b);
        });
    }

    function ensureLineDropdown(host) {
        var frame = lineFrame(host);
        var drop = host.__lineDrop;
        if (!drop || !drop.isConnected) {
            drop = document.createElement('div');
            drop.className = 'vv-player-dropdown';
            drop.setAttribute('data-lulu-line', '1');
            drop.hidden = true;
            frame.appendChild(drop);
            host.__lineDrop = drop;
        }
        return drop;
    }

    function toggleLineDropdown(host, ev) {
        if (ev) ev.stopPropagation();
        var frame = lineFrame(host);
        var drop = ensureLineDropdown(host);
        var opening = !host.__lineOpen;
        if (!opening) {
            closeLineDropdown(host);
            return;
        }
        var meta = currentLineMeta(host);
        fillLineDropdown(host, drop, meta);
        drop.hidden = false;
        setLineOpenState(host, true);
        var prefer = ev && ev.target;
        var control = lineControlEl(host, prefer);
        requestAnimationFrame(function () {
            if (control) positionLineDropdown(frame, control, drop);
        });
    }

    function bindLineDocClose(host) {
        if (host.__lineDocBound) return;
        host.__lineDocBound = true;
        document.addEventListener('click', function (ev) {
            if (!host.__lineOpen) return;
            var t = ev.target;
            if (!(t instanceof Node)) { closeLineDropdown(host); return; }
            var control = lineControlEl(host);
            var drop = host.__lineDrop;
            if ((control && control.contains(t)) || (drop && drop.contains(t))) return;
            closeLineDropdown(host);
        }, true);
    }

    function ensureLineFallback(host, label, visible) {
        var frame = lineFrame(host);
        var fb = frame.querySelector('[data-lulu-line-fallback]');
        if (!fb) {
            fb = document.createElement('button');
            fb.type = 'button';
            fb.className = 'vv-player-control vv-player-control--line lulu-line-fallback';
            fb.setAttribute('data-lulu-line-fallback', '1');
            fb.setAttribute('aria-label', '切换线路');
            fb.addEventListener('click', function (ev) { toggleLineDropdown(host, ev); });
            frame.appendChild(fb);
        }
        fb.innerHTML = '<span class="vv-player-control__label">' + escHtml(label) + '</span>'
            + '<span class="vv-player-control__arrow">' + LINE_ARROW + '</span>';
        fb.hidden = !visible;
        return fb;
    }

    function hasArtControls(inst) {
        return !!(inst && inst.controls && typeof inst.controls.add === 'function');
    }

    function initSourceSwitcher(host, inst) {
        var meta = currentLineMeta(host);
        if (meta.sources.length < 1) {
            var leftover = lineFrame(host).querySelector('[data-lulu-line-fallback]');
            if (leftover) leftover.hidden = true;
            return;
        }
        bindLineDocClose(host);

        var usedArt = false;
        if (hasArtControls(inst)) {
            try {
                if (inst.controls['line-select']) inst.controls.remove('line-select');
            } catch (e) {}
            try {
                inst.controls.add({
                    name: 'line-select',
                    position: 'right',
                    index: 4,
                    html: lineControlHtml(meta.label),
                    click: function (view, ev) {
                        var e = ev || view;
                        if (e && e.stopPropagation) e.stopPropagation();
                        toggleLineDropdown(host, e);
                    }
                });
                usedArt = true;
            } catch (e) {
                usedArt = false;
            }
            if (usedArt) {
                inst.on('video:error', function () {
                    ensureLineFallback(host, currentLineMeta(host).label, true);
                });
            }
        }
        // 只在没有底栏 line-select 时（分享 iframe / 初始化失败）显示备用入口
        ensureLineFallback(host, meta.label, !usedArt);
    }

    /** 线路显示名：行内 show_name 优先，回落 player_config.player_list[flag].show / flag */
    function sourceName(row, config) {
        return row.show_name || ((config.player_list || {})[row.flag] || {}).show || row.flag || '';
    }

    /** 线路是否解析型：行内 is_parse/parse_url 优先，回落 player_config */
    function sourceParse(row, config) {
        if (String(row.is_parse) === '1' && row.parse_url) return String(row.parse_url);
        var cfg = (config.player_list || {})[row.flag] || {};
        if (String(cfg.ps || '0') === '1' && cfg.parse) return String(cfg.parse);
        return null;
    }

    function openSourceOverlay(host, sources, currentSid) {
        var list = document.querySelector('#k-ov-source .k-srclist');
        if (!list) return;
        list.innerHTML = '';
        var config = readJsonAttr(host, 'data-k-parse-config');
        if (!sources.length) {
            var empty = document.createElement('p');
            empty.className = 'k-rail-empty';
            empty.textContent = '本片只有一条线路';
            list.appendChild(empty);
        }
        for (var i = 0; i < sources.length; i++) {
            var row = sources[i];
            var isCur = String(row.sid) === String(currentSid);
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'k-src' + (isCur ? ' is-current' : '');
            if (isCur) b.disabled = true;
            b.innerHTML = '<span>' + escHtml(sourceName(row, config) || ('线路 ' + row.sid)) + '</span>'
                + '<em>' + (isCur ? window.__kanjuT('src_current') : window.__kanjuT('src_usable')) + '</em>';
            if (!isCur) {
                (function (row0) {
                    b.addEventListener('click', function () { switchSource(host, row0, true); });
                })(row);
            }
            list.appendChild(b);
        }
        if (window.kanjuOverlay) window.kanjuOverlay.open('source');
    }

    function switchSource(host, row, manual) {
        // skipHistory：默认关闭会 history.back()，hx-boost 页面上 htmx 随即按快照恢复 #app-main，刚换的线路被冲回原样
        if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
        var fo = host.__kanjuFailover;
        if (fo) {
            fo.triedFallback = false;
            fo.switching = false;
            if (manual) {
                fo.triedSids = [];
                fo.gaveUp = false;
            }
        }
        var old = host.__kanjuArt;
        var t = 0;
        try { t = (old && old.currentTime) || 0; } catch (e) {}

        // 目标线路里**当前集**的地址：线路行是 {sid, flag, urls:[{nid,url}]}，按当前 nid 取
        var aaaa0 = readJsonAttr(host, 'data-k-player-aaaa');
        var srcUrl = '';
        var rows = row.urls || [];
        for (var i = 0; i < rows.length; i++) {
            if (String(rows[i].nid) === String(aaaa0.nid)) { srcUrl = rows[i].url; break; }
        }

        function go(realUrl) {
            if (!realUrl) {
                if (window.kanjuToast) window.kanjuToast(window.__kanjuT('act_failed'));
                return;
            }
            var aaaa = readJsonAttr(host, 'data-k-player-aaaa');
            aaaa.sid = row.sid;
            aaaa.from = row.flag;
            host.setAttribute('data-k-player-aaaa', JSON.stringify(aaaa));
            host.setAttribute('data-k-url-override', String(realUrl));
            closeLineDropdown(host);
            if (old && old.destroy) { try { old.destroy(false); } catch (e) {} }
            host.removeAttribute('data-k-art-ready');
            host.__kanjuArt = null;
            var next = buildInstance(host, t);   // 重建并续播时间点（任务 3.2）
            if (next) {
                host.__kanjuArt = next;
                host.setAttribute('data-k-art-ready', '1');   // destroyAll 靠它销毁，别让重建后的实例漏掉
            }
        }

        var parseBase = sourceParse(row, readJsonAttr(host, 'data-k-parse-config'));
        if (parseBase) resolveViaParse(parseBase, srcUrl).then(go);
        else go(srcUrl);
    }

    var ASSET = '/theme/kanju/asset';
    var _libsPromise = null;

    /** boost 软进播放页时 head 不会换，page_css 的 player-art.css 不会进；这里兜底注入。 */
    function ensureCss() {
        var href = ASSET + '/css/player-art.css?v=1791877300';
        if (document.querySelector('link[href*="player-art.css"]')) return;
        if (document.querySelector('link[data-k-player-css="player-art"]')) return;
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        link.setAttribute('data-k-player-css', 'player-art');
        document.head.appendChild(link);
    }

    /** 该 src 对应的全局是否已就绪（勿仅凭 DOM 里有 <script src> 判断） */
    function libReadyFor(src) {
        if (src.indexOf('artplayer-plugin-danmuku') >= 0) return !!window.artplayerPluginDanmuku;
        if (src.indexOf('artplayer.js') >= 0) return !!window.Artplayer;
        if (src.indexOf('hls.min.js') >= 0) return !!window.Hls;
        return false;
    }

    function loadScript(src) {
        return new Promise(function (resolve, reject) {
            if (libReadyFor(src)) return resolve();

            var existed = document.querySelector('script[data-k-player-src="' + src + '"]');
            if (existed) {
                if (existed.getAttribute('data-loaded') === '1') {
                    if (libReadyFor(src)) return resolve();
                    // 标记已加载却无全局：去掉标记，下面重新注入
                    try { existed.parentNode && existed.parentNode.removeChild(existed); } catch (e) {}
                } else {
                    existed.addEventListener('load', function () {
                        if (libReadyFor(src)) resolve();
                        else reject(new Error('no global after load ' + src));
                    });
                    existed.addEventListener('error', function () { reject(new Error('load fail ' + src)); });
                    return;
                }
            }

            // 整页 play.twig defer：仅在 document 仍 loading 时等待 bare 的 load。
            // hx-boost 换入的同 src 标签不会执行，若当已加载会 setTimeout(0) 空 resolve →「播放器库未加载」。
            var bare = document.querySelector('script[src="' + src + '"]:not([data-k-player-inert])');
            if (bare && document.readyState === 'loading') {
                bare.addEventListener('load', function () {
                    if (libReadyFor(src)) resolve();
                    else reject(new Error('no global after bare load ' + src));
                });
                bare.addEventListener('error', function () { reject(new Error('load fail ' + src)); });
                return;
            }
            if (bare) bare.setAttribute('data-k-player-inert', '1');

            var s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.setAttribute('data-k-player-src', src);
            s.onload = function () {
                s.setAttribute('data-loaded', '1');
                if (libReadyFor(src)) resolve();
                else reject(new Error('no global after inject ' + src));
            };
            s.onerror = function () { reject(new Error('load fail ' + src)); };
            document.head.appendChild(s);
        });
    }

    /** ArtPlayer 约 800KB：仅在有挂载点时拉；整页已 defer 时复用。 */
    function ensureLibs() {
        ensureCss();
        if (window.Artplayer) return Promise.resolve();
        if (_libsPromise) return _libsPromise;
        _libsPromise = loadScript(ASSET + '/js/vendor/hls.min.js')
            .then(function () { return loadScript(ASSET + '/js/vendor/artplayer.js'); })
            .then(function () { return loadScript(ASSET + '/js/vendor/artplayer-plugin-danmuku.js'); })
            .catch(function (e) {
                _libsPromise = null;
                throw e;
            });
        return _libsPromise;
    }

    /** 容器 flex 高度有时晚于 new Artplayer；多时机 resize 避免塌成一条。 */
    function scheduleResize(inst) {
        if (!inst || typeof inst.resize !== 'function') return;
        var go = function () { try { inst.resize(); } catch (e) {} };
        go();
        if (typeof requestAnimationFrame === 'function') {
            requestAnimationFrame(function () { requestAnimationFrame(go); });
        }
        setTimeout(go, 50);
        setTimeout(go, 250);
        try { inst.on('ready', go); } catch (e) {}
        try { inst.on('video:canplay', go); } catch (e) {}
    }

    function resizeAll(root) {
        var hosts = (root || document).querySelectorAll('[data-k-art-ready]');
        for (var i = 0; i < hosts.length; i++) {
            scheduleResize(hosts[i].__kanjuArt || hosts[i].__art);
        }
    }

    function mountOne(host) {
        if (host.getAttribute('data-k-art-ready') === '1' && host.__kanjuArt) return;
        host.setAttribute('data-k-art-ready', '1');
        var inst = buildInstance(host);
        if (inst) {
            host.__kanjuArt = inst;
            scheduleResize(inst);
        } else {
            // 库未就绪时清标记，便于 libs 到位后重试
            host.removeAttribute('data-k-art-ready');
        }
    }

    function initAll(root) {
        var scope = root || document;
        var hosts = scope.querySelectorAll('[data-k-artplayer]:not([data-k-art-ready])');
        if (!hosts.length) {
            // 已挂载实例在 swap/settle 后仍可能高度为 0 → 再算一次
            resizeAll(scope);
            return;
        }
        ensureLibs().then(function () {
            for (var i = 0; i < hosts.length; i++) mountOne(hosts[i]);
            resizeAll(scope);
        }).catch(function () {
            for (var j = 0; j < hosts.length; j++) {
                var m = hosts[j].querySelector('.k-apt__mount');
                if (m && !m.querySelector('.art-video-player, .k-apt__fallback')) {
                    m.innerHTML = '<p class="k-apt__fallback">播放器库加载失败。</p>';
                }
            }
        });
    }

    function destroyAll(root) {
        var hosts = (root || document).querySelectorAll('[data-k-art-ready]');
        for (var i = 0; i < hosts.length; i++) {
            var inst = hosts[i].__kanjuArt;
            if (inst && inst.destroy) { try { inst.destroy(false); } catch (e) {} }
            hosts[i].removeAttribute('data-k-art-ready');
            hosts[i].__kanjuArt = null;
            var fo = hosts[i].__kanjuFailover;
            if (fo && fo.canplayTimer) {
                clearTimeout(fo.canplayTimer);
                fo.canplayTimer = null;
            }
        }
    }

    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    onReady(function () {
        initAll(document);

        if (!window.htmx) return;
        // 切集：htmx 换入新片段后，旧实例挂在已移除的节点上 → 先销毁再重建（决策 13 第 3 条）
        ['htmx:before:swap', 'htmx:beforeSwap'].forEach(function (n) {
            document.body.addEventListener(n, function (e) { destroyAll(e.detail && e.detail.target || document); });
        });
        ['htmx:after:swap', 'htmx:afterSwap'].forEach(function (n) {
            document.body.addEventListener(n, function (e) { initAll(e.detail && e.detail.target || document); });
        });
        // settle 后布局已稳，再 resize 一次（修偶发塌陷）
        ['htmx:after:settle', 'htmx:afterSettle'].forEach(function (n) {
            document.body.addEventListener(n, function (e) { resizeAll(e.detail && e.detail.target || document); });
        });
        // 视口变化（旋转 / 侧栏）也重算
        window.addEventListener('resize', function () { resizeAll(document); });
    });
})();

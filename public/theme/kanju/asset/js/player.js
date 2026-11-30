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


    /** H5≤760：网页全屏会把播放器挪到 body + fixed 铺满，横片上下大黑边。 */
    function isH5PlayerShell() {
        try {
            return !!(window.matchMedia && window.matchMedia('(max-width: 760px)').matches);
        } catch (e) {
            return false;
        }
    }

    var ROTATE_HINT_KEY = 'kanju_player_rotate_hint_dismiss';

    function playerT(key, fallback) {
        if (window.__kanjuLabel) return window.__kanjuLabel(key, fallback);
        if (window.__kanjuT) {
            var v = window.__kanjuT(key);
            if (v && v !== key) return v;
        }
        return fallback || key;
    }

    function escAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;');
    }

    function isPortraitViewport() {
        try {
            if (window.screen && window.screen.orientation && window.screen.orientation.type) {
                return window.screen.orientation.type.indexOf('portrait') === 0;
            }
        } catch (e) { /* ignore */ }
        return window.innerHeight > window.innerWidth;
    }

    function isTouchishPlayerShell() {
        try {
            return !!(window.matchMedia && window.matchMedia('(max-width: 1023.98px)').matches);
        } catch (e) {
            return isH5PlayerShell();
        }
    }

    function artPlayerRoot(inst) {
        try {
            if (inst.template && inst.template.$player) return inst.template.$player;
        } catch (e) { /* ignore */ }
        var onBody = document.querySelector('body > .art-video-player.art-fullscreen-web, body > .art-video-player.art-fullscreen');
        if (onBody) return onBody;
        return document.querySelector('.k-apt__mount .art-video-player');
    }

    /** 全屏竖屏横屏引导（对照 kanju18 顶栏提示 + 可关闭） */
    function bindFullscreenRotateHint(inst) {
        if (!inst || !inst.on || !isTouchishPlayerShell()) return;
        var dismissed = false;
        try { dismissed = sessionStorage.getItem(ROTATE_HINT_KEY) === '1'; } catch (e) {}
        var hintEl = null;
        var resizeTimer = null;

        function isFullscreenActive() {
            var web = false;
            var native = false;
            try { web = !!inst.fullscreenWeb; } catch (e) {}
            try { native = !!inst.fullscreen; } catch (e2) {}
            return web || native;
        }

        function ensureHint() {
            var root = artPlayerRoot(inst);
            if (!root) return null;
            if (hintEl && hintEl.parentNode && hintEl.parentNode !== root) {
                hintEl.parentNode.removeChild(hintEl);
                hintEl = null;
            }
            if (!hintEl) {
                hintEl = document.createElement('div');
                hintEl.className = 'k-player__rotate-hint';
                hintEl.setAttribute('role', 'status');
                var closeLab = playerT('player_rotate_close', '关闭提示');
                hintEl.innerHTML =
                    '<p class="k-player__rotate-hint-t"></p>'
                    + '<button type="button" class="k-player__rotate-hint-close" aria-label="'
                    + escAttr(closeLab) + '"><span aria-hidden="true">×</span></button>';
                hintEl.querySelector('.k-player__rotate-hint-t').textContent = playerT('player_rotate_hint',
                    '请横放设备；如果没有旋转，请关闭控制中心的竖排方向锁定。');
                hintEl.querySelector('.k-player__rotate-hint-close').addEventListener('click', function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    dismissed = true;
                    try { sessionStorage.setItem(ROTATE_HINT_KEY, '1'); } catch (err) {}
                    updateHint();
                });
                root.appendChild(hintEl);
            }
            return hintEl;
        }

        function updateHint() {
            var el = ensureHint();
            if (!el) return;
            var show = isFullscreenActive() && isPortraitViewport() && !dismissed;
            el.hidden = !show;
        }

        function onLayout() {
            if (resizeTimer) clearTimeout(resizeTimer);
            resizeTimer = setTimeout(updateHint, 80);
        }

        inst.on('fullscreenWeb', updateHint);
        inst.on('fullscreen', updateHint);
        window.addEventListener('orientationchange', onLayout);
        window.addEventListener('resize', onLayout);
        updateHint();
    }

    /** 同步 <html data-k-art-fullscreen>，供 player-art.css 统一全屏/网页全屏皮。 */
    function bindFullscreenChrome(inst) {
        if (!inst || !inst.on) return;
        function sync() {
            var root = document.documentElement;
            var web = false;
            var native = false;
            try { web = !!inst.fullscreenWeb; } catch (e) {}
            try { native = !!inst.fullscreen; } catch (e2) {}
            if (web) root.setAttribute('data-k-art-fullscreen', 'web');
            else if (native) root.setAttribute('data-k-art-fullscreen', 'native');
            else root.removeAttribute('data-k-art-fullscreen');
        }
        inst.on('fullscreenWeb', sync);
        inst.on('fullscreen', sync);
        sync();
    }

    /** 移动端全屏时提供明确的大触控「退出全屏」按钮。
     *  ArtPlayer 自带全屏按钮在 H5 上只显示一个小图标 + tooltip 文字，触屏无 hover 时容易被
     *  当成普通标签（对照反馈截图）。这里在全屏状态补一个固定角标按钮，点按即退出。 */
    function bindMobileExitFullscreen(inst) {
        if (!inst || !inst.on || !isTouchishPlayerShell()) return;

        var btn = null;
        var exitLab = playerT('player_exit_fullscreen', '退出全屏');

        function exit() {
            try {
                var doc = document;
                var fsEl = doc.fullscreenElement || doc.webkitFullscreenElement || doc.mozFullscreenElement;
                if (fsEl) {
                    var exitFn = doc.exitFullscreen || doc.webkitExitFullscreen || doc.mozCancelFullScreen;
                    if (exitFn) exitFn.call(doc);
                    return;
                }
                if (inst.fullscreenWeb) { inst.fullscreenWeb = false; return; }
                if (inst.fullscreen) { inst.fullscreen = false; }
            } catch (e) { /* ignore */ }
        }

        function ensureButton() {
            var root = artPlayerRoot(inst);
            if (!root) return null;
            if (btn && btn.parentNode === root) return btn;
            if (btn && btn.parentNode) btn.parentNode.removeChild(btn);
            btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'k-player__exit-fs';
            btn.setAttribute('aria-label', exitLab);
            btn.innerHTML = '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true">'
                + '<path d="M3 8h5V3M21 8h-5V3M3 16h5v5M21 16h-5v5"/></svg>'
                + '<span>' + escAttr(exitLab) + '</span>';
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                exit();
            });
            root.appendChild(btn);
            return btn;
        }

        function sync() {
            var web = false;
            var native = false;
            try { web = !!inst.fullscreenWeb; } catch (e) {}
            try { native = !!inst.fullscreen; } catch (e2) {}
            var el = ensureButton();
            if (el) el.hidden = !(web || native);
        }

        inst.on('fullscreenWeb', sync);
        inst.on('fullscreen', sync);
        window.addEventListener('resize', sync);
        sync();
    }

    function buildInstance(host, restoreTime) {
        var aaaa = {};
        var config = {};
        try { aaaa = JSON.parse(host.getAttribute('data-k-player-aaaa') || '{}') || {}; } catch (e) {}
        try { config = JSON.parse(host.getAttribute('data-k-parse-config') || '{}') || {}; } catch (e) {}

        if (!window.Artplayer) {
            host.querySelector('.k-apt__mount').innerHTML =
                '<p class="k-apt__fallback">' + escHtml(playerT('play_art_missing', '播放器库未加载（artplayer）。')) + '</p>';
            return null;
        }

        // 换源重建（任务 3.2）：data-k-url-override 是**已解析的真实地址**，跳过 encrypt 逆变换
        var overridden = host.getAttribute('data-k-url-override');
        var raw = overridden || decodePlayUrl(aaaa.url, aaaa.encrypt);
        var parseBase = overridden ? null : parseBaseFor(aaaa, config);

        var mount = host.querySelector('.k-apt__mount');
        var api = host.getAttribute('data-k-danmaku-api') || '/api/danmaku/dplayer';
        var danmakuUrl = api + '?vod_id=' + encodeURIComponent(aaaa.id || '')
            + '&sid=' + encodeURIComponent(aaaa.sid || '')
            + '&nid=' + encodeURIComponent(aaaa.nid || '');

        // 弹幕插件：三模式 / 防重叠 / 字号 12–36；数据按集异步拉取（对照源站：控制条无发送输入框）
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
                emitter: true,     // 横屏/桌面显示发送框；竖屏 H5 由 player-art.css 隐藏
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
            /* 设置面板当前没有可配项：options 没有 settings 数组，弹幕插件也不提供设置页，
               ArtPlayer 会渲染空面板，点齿轮看起来「没反应」。等有倍速/画质/弹幕项再打开。 */
            setting: false,
            fullscreen: true,      // 全屏归 ArtPlayer（见文件头第 6 条）
            /* H5≤760：网页全屏会 position:fixed;inset:0 把横片拉成竖条黑边；
               对照源站 / ai-chat pip —— 窄屏只用原生全屏，桌面保留网页全屏。 */
            fullscreenWeb: !isH5PlayerShell(),
            pip: true,
            airplay: false,        // 投屏暂下：关掉 AirPlay 入口
            cast: false,
            plugins: plugins,
            moreVideoAttr: {
                crossOrigin: 'anonymous',
                playsInline: true,
                'webkit-playsinline': 'true',
            },
        };

        /** 备用地址：`url_next`（下一集/备用线路）。主地址 404/解析失败时切过去，避免停在 Reconnect。 */
        var fallbackUrl = decodePlayUrl(aaaa.url_next, aaaa.encrypt);

        function create(url) {
            options.url = url;
            var inst;
            try {
                inst = new window.Artplayer(options);
            } catch (e) {
                mount.innerHTML = '<p class="k-apt__fallback">' + escHtml(playerT('play_art_init_fail', '播放器初始化失败：') + String(e.message || e)) + '</p>';
                return null;
            }
            host.__art = inst;
            host.__kanjuArt = inst;
            scheduleResize(inst);
            bindFullscreenChrome(inst);
            bindFullscreenRotateHint(inst);
            bindMobileExitFullscreen(inst);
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
            bindTryseeLimit(host, inst);
            return inst;
        }

        if (parseBase) {
            // 解析型线路：先解析再建实例
            var placeholder = create('');
            if (placeholder) placeholder.notice.show = playerT('play_resolving', '正在解析线路…');
            resolveViaParse(parseBase, raw).then(function (real) {
                if (placeholder) { placeholder.destroy(false); }
                create(real);
            });
            return placeholder;
        }

        return create(raw);
    }

    /** 试看：播放地址照常下发，到 N 分钟暂停并提示，不再跳独立播放器。 */
    function bindTryseeLimit(host, inst) {
        var minutes = parseInt(host.getAttribute('data-k-trysee'), 10) || 0;
        if (minutes <= 0) return;
        var limit = minutes * 60;
        var stopped = false;
        function stop() {
            if (stopped) return;
            stopped = true;
            try { inst.video.pause(); } catch (e) {}
            try {
                if (inst.notice && inst.notice.show) {
                    inst.notice.show = playerT('gate_trysee_ended', '试看结束，完整内容请解锁后观看。');
                }
            } catch (e2) {}
        }
        inst.on('video:timeupdate', function () {
            if ((Number(inst.currentTime) || 0) >= limit) stop();
        });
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
                if (inst.notice && inst.notice.show) inst.notice.show = playerT('play_skip_intro', '已跳过片头');
            } catch (err) { /* ignore */ }
        }
        inst.on('video:play', applyIntroOnce);
        inst.on('video:timeupdate', function () {
            if (skip.outro <= 0) return;
            var t = Number(inst.currentTime) || 0;
            if (t >= skip.outro && !host.__kanjuOutroHint) {
                host.__kanjuOutroHint = 1;
                try {
                    if (inst.notice && inst.notice.show) inst.notice.show = playerT('play_outro', '片尾区域');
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
            if (inst.notice && inst.notice.show) inst.notice.show = playerT('play_skip_intro', '已跳过片头');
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
        inst.on('video:ended', function () {
            report(true);
            if (typeof window.kanjuNavigateNextEpisode === 'function') {
                window.kanjuNavigateNextEpisode();
            }
        });
        window.addEventListener('pagehide', function () { report(true); });
    }

    /** 弹幕发送：beforeEmit / 讨论区等复用。必须 resolve(true) 插件才会上屏。 */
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
        for (var i = 0; i < sources.length; i++) {
            var sid = parseInt(sources[i].sid, 10) || 0;
            if (!sid || tried[sid]) continue;
            if (episodeUrlForRow(sources[i], nid)) return sources[i];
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
                state.gaveUp = true;
                if (window.kanjuToast) {
                    window.kanjuToast(
                        sources.length < 2
                            ? fillKanjuT('play_failover_single', '当前线路无法播放，请稍后再试')
                            : fillKanjuT('play_failover_all', '所有线路均无法播放，请稍后再试或更换集数')
                    );
                }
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
     * 点 badge → 弹 #k-ov-source 列出线路；选择后以该线路当前集的地址重建 ArtPlayer，
     * 尽量恢复 currentTime；ps=1 的解析型线路复用 resolveViaParse。 */
    function escHtml(t) {
        var d = document.createElement('span');
        d.textContent = t == null ? '' : String(t);
        return d.innerHTML;
    }

    /** 换线路后同步地址栏 sid，用 replaceState 不新增历史层（避免 back 落到失效线路快照）。 */
    function replacePlayUrlForAaaa(aaaa) {
        var id = parseInt(aaaa.id, 10) || 0;
        var sid = parseInt(aaaa.sid, 10) || 1;
        var nid = parseInt(aaaa.nid, 10) || 1;
        if (!id || !window.history || typeof window.history.replaceState !== 'function') return;
        var path = '/play/' + id + '/' + sid + '/' + nid + '.html';
        if (typeof window.kanjuContentPath === 'function') path = window.kanjuContentPath(path);
        var next = location.pathname + location.search;
        if (path === next) return;
        try {
            window.history.replaceState(window.history.state, '', path);
        } catch (e) { /* ignore */ }
    }

    function readJsonAttr(host, name) {
        try { return JSON.parse(host.getAttribute(name) || '{}') || {}; } catch (e) { return {}; }
    }

    function initSourceSwitcher(host, inst) {
        var badge = host.querySelector('[data-k-source]');
        if (!badge) return;
        var aaaa = readJsonAttr(host, 'data-k-player-aaaa');
        var sources = [];
        try { sources = JSON.parse(host.getAttribute('data-k-sources') || '[]') || []; } catch (e) {}
        if (!badge.hasAttribute('data-k-bound')) {
            badge.setAttribute('data-k-bound', '1');
            badge.addEventListener('click', function () {
                openSourceOverlay(host, sources, readJsonAttr(host, 'data-k-player-aaaa').sid);
            });
        }
        // badge 文案换成当前线路名（无线路数据时保留模板的静态占位）
        var cur = null;
        for (var i = 0; i < sources.length; i++) {
            if (String(sources[i].sid) === String(aaaa.sid)) { cur = sources[i]; break; }
        }
        if (cur) {
            badge.textContent = sourceName(cur, readJsonAttr(host, 'data-k-parse-config')) || badge.textContent;
        }
        void inst;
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
            empty.textContent = playerT('short_src_single', '本片只有一条线路');
            list.appendChild(empty);
        }
        for (var i = 0; i < sources.length; i++) {
            var row = sources[i];
            var isCur = String(row.sid) === String(currentSid);
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'k-src' + (isCur ? ' is-current' : '');
            if (isCur) b.disabled = true;
            b.innerHTML = '<span>' + escHtml(sourceName(row, config) || playerT('short_src_n', '线路 {n}').replace('{n}', String(row.sid))) + '</span>'
                + '<em>' + (isCur ? playerT('src_current', '当前') : playerT('src_usable', '可用')) + '</em>';
            if (!isCur) {
                (function (row0) {
                    b.addEventListener('click', function () { switchSource(host, row0, true); });
                })(row);
            }
            list.appendChild(b);
        }
        // 播放页换源会立刻 close(skipHistory)；若此处再 pushState，会多压一层同 URL 历史，顶栏返回先落回失效快照。
        if (window.kanjuOverlay) window.kanjuOverlay.open('source', false);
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
            var badge = host.querySelector('[data-k-source]');
            if (badge) badge.textContent = sourceName(row, readJsonAttr(host, 'data-k-parse-config')) || badge.textContent;
            if (old && old.destroy) { try { old.destroy(false); } catch (e) {} }
            host.removeAttribute('data-k-art-ready');
            host.__kanjuArt = null;
            var next = buildInstance(host, t);   // 重建并续播时间点（任务 3.2）
            if (next) {
                host.__kanjuArt = next;
                host.setAttribute('data-k-art-ready', '1');   // destroyAll 靠它销毁，别让重建后的实例漏掉
            }
            replacePlayUrlForAaaa(aaaa);
        }

        var parseBase = sourceParse(row, readJsonAttr(host, 'data-k-parse-config'));
        if (parseBase) resolveViaParse(parseBase, srcUrl).then(go);
        else go(srcUrl);
    }

    var ASSET = '/theme/kanju/asset';
    var _libsPromise = null;

    /** boost 软进播放页时 head 不会换，page_css 的 player-art.css 不会进；这里兜底注入。 */
    function ensureCss() {
        var href = ASSET + '/css/player-art.css?v=1795300000';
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
                    m.innerHTML = '<p class="k-apt__fallback">' + escHtml(playerT('play_art_load_fail', '播放器库加载失败。')) + '</p>';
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

/**
 * 前台统计 beacon。
 * 服务端浏览采集（config.analytics.server_track）打开时，由 app\web\middleware\ServerPageviewTrack 在 </body> 前注入，模板不用改。
 *
 * 分工（见 AnalyticsIngestService / StatEventFlusher）：
 *   MAC_ANA_SS === 1 —— 服务端已经记了这次浏览。这里只在页面离开时上报停留（page_leave，props.stay_ms），
 *                        落库时回填到那条浏览上。绝不再报浏览，否则同一次浏览会写两条。
 *   其它           —— 服务端没有记（例如被第三方页面直接引用），走 POST /api/pv 完整上报。
 *
 * 会话 id 读 Cookie mac_ana_sid、访客 id 读 Cookie mac_ana_vid（都由服务端种下；同源请求会自动带上 Cookie，访客 id 不放进请求体）。
 * 不依赖 jQuery / MAC 对象。window.MacAnalytics 照 v10 占位，供模板手工上报事件，并防止重复加载时双重上报。
 */
(function () {
    'use strict';

    if (window.MacAnalytics) {
        return;
    }

    var SS = (typeof window.MAC_ANA_SS !== 'undefined') ? parseInt(window.MAC_ANA_SS, 10) : 0;
    var startAt = Date.now();

    function getCookie(name) {
        var m = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/([.$?*|{}()[\]\\/+^])/g, '\\$1') + '=([^;]*)'));
        return m ? decodeURIComponent(m[1]) : '';
    }

    function sessionId() {
        var s = getCookie('mac_ana_sid');
        return /^[0-9a-f]{32}$/.test(s) ? s : undefined;
    }

    function currentPath() {
        return location.pathname + location.search;
    }

    function post(url, payload, keepalive) {
        var body = JSON.stringify(payload);
        if (keepalive && navigator.sendBeacon) {
            navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }));
            return;
        }
        var xhr = new XMLHttpRequest();
        xhr.open('POST', url, true);
        xhr.setRequestHeader('Content-Type', 'application/json; charset=UTF-8');
        xhr.send(body);
        return xhr;
    }

    function event(name, props, keepalive) {
        post('/api/events', { session_id: sessionId(), events: [{ name: name, properties: props || {} }] }, keepalive);
    }

    function reportLeave() {
        var path = currentPath();
        event('page_leave', { stay_ms: Math.max(0, Date.now() - startAt), path: path }, true);
    }

    if (SS !== 1) {
        post('/api/pv', { session_id: sessionId(), route: currentPath().slice(0, 255) }, false);
    }

    // 在场心跳（POST /api/heartbeat，见 AnalyticsIngestService::recordHeartbeat() 与 docs/contracts/api-analytics.md「在场心跳」）：
    // 访客「在场」时，距上一次上报（页面加载那次浏览或上一次心跳）满 HEARTBEAT_MS 就报一次（服务端写一条 stat_pv），
    // 让停在同一页的访客继续计入「当前在线」（MonitorBizSampler：stat_pv 近 300 秒去重访客）。
    //
    // HEARTBEAT_MS 必须明显短于 300 秒的在线窗口：心跳行先进 Valkey 缓冲，buffer:flush-all（约 60 秒一轮）落库后才被
    // 每分钟一次的采样看到。最坏 120 + 15（检查粒度）+ 60 + 60 = 255 秒 < 300 秒；周期 ≥ 300 秒时在线数会周期性少计。
    //
    // 不在场（不发心跳，最后一条浏览在 300 秒内自然滑出在线窗口，即服务端的「心跳超时」）：
    //   标签页隐藏 / 窗口最小化 / 锁屏    —— document.visibilityState !== 'visible'（画中画播放除外）
    //   窗口失焦（切到别的应用）          —— !document.hasFocus()（焦点在页内 iframe 里时仍为 true）
    //   用户闲置                          —— 连续 IDLE_MS 没有鼠标、键盘、滚动、触摸
    //   网络断开                          —— navigator.onLine === false
    //   标签页被冻结                      —— Page Lifecycle 的 freeze/resume
    //   电脑睡眠                          —— 定时器停摆，醒来后按同一规则判断（不会把睡眠期补发）
    //   关闭标签 / 浏览器、离开页面        —— pagehide（上报停留后脚本不再运行）
    //   标签页被丢弃                      —— 重新加载即是一次新的浏览，无须特别处理
    // 例外：页内有媒体正在播放、处于全屏或画中画时视为在看，不按「闲置」「失焦」判不在场（无输入看视频）。
    // 跨域 iframe 播放器的播放状态读不到：没有全屏、也没有操作时，满 IDLE_MS 按闲置处理。
    // 从不在场回到在场（有操作、切回、获得焦点、恢复联网、解冻、开始播放）时，若距上次上报已满 HEARTBEAT_MS 立即补报一次。
    var HEARTBEAT_MS = 120000;
    var IDLE_MS = 300000;
    var SESSION_IDLE_SEC = 1800; // 与 ServerPageviewTrack::SESSION_IDLE_SEC 一致
    var lastInput = Date.now();
    var lastReport = Date.now();
    var frozen = false;
    var knownSid = sessionId();

    function mediaPlaying() {
        if (!document.querySelectorAll) {
            return false;
        }
        var list = document.querySelectorAll('video, audio');
        for (var i = 0; i < list.length; i++) {
            var m = list[i];
            if (!m.paused && !m.ended && m.readyState > 2) {
                return true;
            }
        }
        return false;
    }

    function watching() {
        return !!document.fullscreenElement || !!document.pictureInPictureElement || mediaPlaying();
    }

    function present() {
        if (frozen || navigator.onLine === false) {
            return false;
        }
        if (document.visibilityState !== 'visible' && !document.pictureInPictureElement) {
            return false;
        }
        if (watching()) {
            return true;
        }
        if (typeof document.hasFocus === 'function' && !document.hasFocus()) {
            return false;
        }
        return Date.now() - lastInput < IDLE_MS;
    }

    // 会话 Cookie 由服务端在页面加载时种下、闲置 SESSION_IDLE_SEC 秒过期，心跳请求不会续它；不续的话在同一页停留超过
    // 30 分钟后每次心跳都会新开一个会话（page_count 1、记为跳出）。这里沿用已知会话 id 并在每次心跳时续期 Cookie。
    function keepSession(sid) {
        if (!/^[0-9a-f]{32}$/.test(sid || '')) {
            return;
        }
        knownSid = sid;
        document.cookie = 'mac_ana_sid=' + sid + '; path=/; max-age=' + SESSION_IDLE_SEC + '; samesite=lax'
            + (location.protocol === 'https:' ? '; secure' : '');
    }

    function beat() {
        if (Date.now() - lastReport < HEARTBEAT_MS || !present()) {
            return;
        }
        lastReport = Date.now();
        var sid = sessionId() || knownSid;
        keepSession(sid);
        var xhr = post('/api/heartbeat', { session_id: sid, route: currentPath().slice(0, 255) }, false);
        if (xhr && !sid) {
            xhr.onload = function () {
                try {
                    keepSession(JSON.parse(xhr.responseText).data.session_id);
                } catch (e) { /* 拿不到就等下一次 */ }
            };
        }
    }

    function onInput() {
        lastInput = Date.now();
        beat();
    }

    ['mousemove', 'mousedown', 'keydown', 'wheel', 'scroll', 'touchstart', 'click'].forEach(function (type) {
        // 捕获阶段：页内可滚动元素的 scroll 不冒泡到 window
        window.addEventListener(type, onInput, { capture: true, passive: true });
    });
    // 媒体事件不冒泡，捕获阶段才能在 window 上收到
    window.addEventListener('playing', beat, true);
    window.addEventListener('focus', onInput);
    window.addEventListener('online', beat);
    document.addEventListener('fullscreenchange', beat);
    document.addEventListener('freeze', function () {
        frozen = true;
    });
    document.addEventListener('resume', function () {
        frozen = false;
        beat();
    });
    window.addEventListener('pageshow', function (e) {
        if (e && e.persisted) { // 从往返缓存恢复：重新计停留
            startAt = Date.now();
            onInput();
        }
    });

    setInterval(beat, 15000);

    window.addEventListener('pagehide', reportLeave);
    document.addEventListener('visibilitychange', function () {
        if (document.visibilityState === 'hidden') {
            reportLeave();
        } else if (document.visibilityState === 'visible') {
            onInput();
        }
    });

    window.MacAnalytics = {
        event: function (code, props) {
            event(code, props, false);
        }
    };
})();

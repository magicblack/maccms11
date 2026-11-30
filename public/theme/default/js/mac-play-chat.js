// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
    'use strict';
    var MOBILE_MQ = '(max-width: 819px)';
    var BODY_LOCK_CLASS = 'mac-play-body-scroll-lock';
    var POLL_MS = 4000;
    /** 实时推送连上时的兜底补拉间隔（v10 vod-play-social.js `Z=45e3`）。 */
    var SAFETY_RESYNC_MS = 45000;
    var MSG_PARENT = 'mac-play-parent';
    var dmSending = false;

    var scrollLocked = false;
    var savedY = 0;
    var chatAfterId = 0;
    var chatSeen = {};
    var pollTimer = null;
    var safetyTimer = null;
    var realtimeOpen = false;
    var danmakuSeen = {};
    var socialCfg = null;
    var lastProgressPoint = 0;
    var lastProgressTs = 0;

    function byId(id) {
        return document.getElementById(id);
    }

    function isMobile() {
        return typeof window.matchMedia === 'function' && window.matchMedia(MOBILE_MQ).matches;
    }

    function readConfig() {
        var el = byId('vod-play-social-config');
        if (!el || !el.textContent) return null;
        try {
            return JSON.parse(el.textContent);
        } catch (e) {
            return null;
        }
    }

    function guestName() {
        if (window.maccms && window.maccms.commentName) {
            return String(window.maccms.commentName);
        }
        try {
            var saved = window.localStorage ? window.localStorage.getItem('mac_comment_name') : '';
            if (saved) return String(saved);
        } catch (e) {  }
        return _L('user_guest', '游客');
    }

    function escAttr(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/"/g, '&quot;')
            .replace(/</g, '&lt;')
            .replace(/'/g, '&#39;');
    }

    function formatTime(iso) {
        var s = String(iso || '').trim();
        if (!s) return '';
        var d = new Date(s.replace(/-/g, '/'));
        if (isNaN(d.getTime())) return s;
        var h = d.getHours();
        var m = d.getMinutes();
        return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
    }

    function lockScroll() {
        if (scrollLocked || !isMobile()) return;
        savedY = window.pageYOffset || document.documentElement.scrollTop || 0;
        document.documentElement.classList.add(BODY_LOCK_CLASS);
        document.body.style.top = '-' + savedY + 'px';
        scrollLocked = true;
    }

    function unlockScroll() {
        if (!scrollLocked) return;
        document.documentElement.classList.remove(BODY_LOCK_CLASS);
        document.body.style.top = '';
        scrollLocked = false;
        var y = savedY;
        try {
            window.scrollTo(0, y);
        } catch (e) {
            document.documentElement.scrollTop = y;
        }
    }

    function setSocialTab(tab) {
        if (!isMobile()) return;
        var panel = byId('macPlayChatPanel');
        var chatTab = byId('macPlaySocialTabChat');
        var dmTab = byId('macPlaySocialTabDm');
        var chatPane = byId('macPlaySocialPaneChat');
        var dmPane = byId('macPlaySocialPaneDm');
        var which = tab === 'dm' ? 'dm' : 'chat';

        if (panel) {
            panel.classList.remove('mac-play-chat-panel--tab-chat', 'mac-play-chat-panel--tab-dm');
            panel.classList.add(which === 'dm' ? 'mac-play-chat-panel--tab-dm' : 'mac-play-chat-panel--tab-chat');
        }
        if (chatTab) {
            chatTab.classList.toggle('is-active', which === 'chat');
            chatTab.setAttribute('aria-selected', which === 'chat' ? 'true' : 'false');
        }
        if (dmTab) {
            dmTab.classList.toggle('is-active', which === 'dm');
            dmTab.setAttribute('aria-selected', which === 'dm' ? 'true' : 'false');
        }
        if (chatPane) chatPane.classList.toggle('is-active', which === 'chat');
        if (dmPane) dmPane.classList.toggle('is-active', which === 'dm');
    }

    function focusSoon(el) {
        if (!el) return;
        window.setTimeout(function () {
            try {
                el.focus({ preventScroll: true });
            } catch (e) {
                try { el.focus(); } catch (e2) {  }
            }
        }, 40);
    }

    function openPanel(tab) {
        var chatEnabled = byId('macPlaySocialPaneChat') !== null;
        var which = (chatEnabled && tab !== 'dm') ? 'chat' : 'dm';
        var panel = byId('macPlayChatPanel');
        var backdrop = byId('macPlayChatBackdrop');

        if (panel) panel.classList.add('is-open');
        if (backdrop) backdrop.classList.add('is-open');
        if (isMobile()) lockScroll();
        setSocialTab(which);
        focusSoon(which === 'dm' ? byId('macPlayDanmakuDrawerInput') : byId('macPlayChatInput'));
        if (which === 'chat') {
            pollChat();
            startPoll();
        }
    }

    function closePanel() {
        var panel = byId('macPlayChatPanel');
        var backdrop = byId('macPlayChatBackdrop');
        if (panel) panel.classList.remove('is-open');
        if (backdrop) backdrop.classList.remove('is-open');
        unlockScroll();
        setSocialTab('chat');
    }

    function isPanelOpen() {
        var panel = byId('macPlayChatPanel');
        return !!(panel && panel.classList.contains('is-open'));
    }

    function playerIframe() {
        var wrap = document.querySelector('.player_video') || document.querySelector('.MacPlayer');
        if (!wrap) return null;
        var frames = wrap.querySelectorAll('iframe');
        var i;
        var src;
        for (i = 0; i < frames.length; i++) {
            src = frames[i].getAttribute('src') || '';
            if (src.indexOf('dplayer.html') !== -1 || src.indexOf('videojs.html') !== -1) {
                return frames[i];
            }
        }
        return frames.length ? frames[frames.length - 1] : null;
    }

    function postToPlayer(payload) {
        var iframe = playerIframe();
        if (!iframe || !iframe.contentWindow) return;
        try {
            iframe.contentWindow.postMessage(
                Object.assign({ source: MSG_PARENT }, payload),
                window.location.origin
            );
        } catch (e) {  }
    }

    function notify(text) {
        if (window.MacTheme && typeof window.MacTheme.notify === 'function') {
            window.MacTheme.notify(text);
            return;
        }
        if (window.MAC && typeof window.MAC.msg === 'function') {
            window.MAC.msg(text);
            return;
        }
        var el = document.querySelector('.mac-play-failover-toast');
        if (!el) return;
        el.hidden = false;
        el.textContent = text;
        el.classList.add('is-visible');
        window.setTimeout(function () {
            el.classList.remove('is-visible');
        }, 2800);
    }

    function clearNotice() {
        var err = byId('macPlayChatErr');
        if (err) err.textContent = '';
    }

    function goLogin() {
        var url = (socialCfg && socialCfg.loginUrl) || '/user/login';
        window.location.href = (window.macPath || String)(url);
    }

    function appendChatRows(rows) {
        var list = byId('macPlayChatList');
        if (!list || !rows || !rows.length) return;
        var myId = socialCfg ? (Number(socialCfg.userId) || 0) : 0;
        var added = 0;

        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            var id = row.id != null ? String(row.id) : '';
            if (id && chatSeen[id]) continue;
            if (id) chatSeen[id] = 1;

            var uid = Number(row.user_id) || 0;
            var self = myId > 0 && uid === myId;
            var name = String(row.user_name || '?');
            var ch = name.charAt(0) || '?';
            var meta = self
                ? formatTime(row.created_at)
                : escAttr(name) + ' · ' + formatTime(row.created_at);

            var el = document.createElement('div');
            el.className = 'mac-play-chat-msg ' + (self ? 'mac-play-chat-msg--self' : 'mac-play-chat-msg--peer');
            el.innerHTML =
                '<div class="mac-play-chat-msg__avatarWrap" data-user-card="' + escAttr(uid) +
                '" data-user-name="' + escAttr(name) + '">' +
                '<span class="mac-play-chat-msg__avatar mac-play-chat-msg__avatar--ph" aria-hidden="true">' +
                escAttr(ch) + '</span></div>' +
                '<div class="mac-play-chat-msg__col">' +
                '<div class="mac-play-chat-msg__meta">' + meta + '</div>' +
                '<div class="mac-play-chat-msg__bubble"><div class="mac-play-chat-msg__body"></div></div>' +
                '</div>';
            var body = el.querySelector('.mac-play-chat-msg__body');
            if (body) body.textContent = row.content || '';
            list.appendChild(el);
            added += 1;

            var nid = Number(row.id) || 0;
            if (nid > chatAfterId) chatAfterId = nid;
        }

        if (added) {
            list.scrollTop = list.scrollHeight;
        }
    }

    function pollChat() {
        if (!socialCfg || !socialCfg.chatEnabled) return Promise.resolve();
        var vodId = Number(socialCfg.vodId) || 0;
        if (vodId <= 0) return Promise.resolve();

        var base = String(socialCfg.apiBase || '/api').replace(/\/+$/, '');
        var url = base + '/chatroom/messages?vod_id=' + encodeURIComponent(vodId) +
            '&after_id=' + encodeURIComponent(chatAfterId) + '&limit=50';

        return fetch(url, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (res) {
            return res.json().catch(function () { return null; });
        }).then(function (body) {
            if (!body || body.status !== 'ok') return;
            var rows = Array.isArray(body.data) ? body.data : [];
            appendChatRows(rows);
        }).catch(function () {  });
    }

    function startPoll() {
        if (pollTimer || realtimeOpen || !socialCfg || !socialCfg.chatEnabled) return;
        pollTimer = window.setInterval(function () {
            if (document.visibilityState === 'hidden') return;
            pollChat();
        }, POLL_MS);
    }

    function stopPoll() {
        if (pollTimer) {
            window.clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    /**
     * ：实时推送（mac-social-realtime.js）连上 → 停 4 秒轮询、补拉一次、每 45 秒兜底补拉；断开 → 恢复轮询
     * （照 v10 vod-play-social.js `onWsSubscribed()`/`ensureChatPoll()`）。
     */
    function onRealtimeState(ev) {
        var next = ev && ev.detail ? ev.detail.state : '';
        if (next === 'open') {
            realtimeOpen = true;
            stopPoll();
            pollChat();
            if (!safetyTimer && socialCfg && socialCfg.chatEnabled) {
                safetyTimer = window.setInterval(function () {
                    if (document.visibilityState !== 'hidden') pollChat();
                }, SAFETY_RESYNC_MS);
            }
            return;
        }
        if (next === 'down') {
            realtimeOpen = false;
            if (safetyTimer) {
                window.clearInterval(safetyTimer);
                safetyTimer = null;
            }
            startPoll();
        }
    }

    /** 弹幕推送：按 `danmaku_id` 去重后注入播放器（v10 `handleDanmakuPush()`）。 */
    function handleDanmakuPush(data) {
        if (!data) return;
        var id = Number(data.danmaku_id) || 0;
        if (id && danmakuSeen[id]) return;
        if (id) danmakuSeen[id] = 1;
        postToPlayer({
            type: 'danmaku_push',
            time: Number(data.time) || 0,
            dmType: data.type != null ? data.type : 0,
            color: data.color || '#FFFFFF',
            author: data.author || '',
            text: data.text || '',
            danmaku_id: id
        });
    }

    function onRealtimeEvent(ev) {
        var d = ev && ev.detail ? ev.detail : null;
        if (!d || !socialCfg) return;
        var vodId = Number(socialCfg.vodId) || 0;
        var data = d.data || {};
        if (d.event === 'chat.message_created') {
            if (Number(data.vod_id) === vodId) appendChatRows([data]);
            return;
        }
        if (d.event === 'danmaku.created') {
            handleDanmakuPush(data);
            return;
        }
        if (d.event === 'system.resync_required') {
            pollChat();
        }
    }

    function apiPost(path, payload) {
        var base = String((socialCfg && socialCfg.apiBase) || '/api').replace(/\/+$/, '');
        var url = base + path;
        var opts = {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify(payload)
        };
        if (window.MacUserAuth && typeof window.MacUserAuth.apiFetch === 'function') {
            return window.MacUserAuth.apiFetch(url, opts).then(function (res) {
                return res.json().catch(function () { return null; }).then(function (body) {
                    return { ok: res.ok, status: res.status, body: body };
                });
            });
        }
        return fetch(url, opts).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (body) {
                return { ok: res.ok, status: res.status, body: body };
            });
        });
    }

    function roundPlayTime(sec) {
        var t = Number(sec);
        if (!isFinite(t) || t < 0) return 0;
        return Math.floor(t * 100) / 100;
    }

    function cachedPlayTime() {
        if (lastProgressTs && Date.now() - lastProgressTs < 10000) {
            return roundPlayTime(lastProgressPoint);
        }
        return 0;
    }

    /** 播放进度在 DPlayer iframe 内，父页需 postMessage 取当前时间 */
    function requestPlayTime(done) {
        var iframe = playerIframe();
        if (!iframe || !iframe.contentWindow) {
            done(cachedPlayTime());
            return;
        }
        var reqId = 'pt_' + Date.now() + '_' + Math.random().toString(36).slice(2, 8);
        // ：播放器回了 play_time 后 450ms 兜底不能再回调一次，否则一次点击发两条 POST。
        var finished = false;
        function finish(t) {
            if (finished) return;
            finished = true;
            window.removeEventListener('message', onMsg);
            done(t);
        }
        function onMsg(ev) {
            if (ev.source !== iframe.contentWindow) return;
            try {
                if (ev.origin !== window.location.origin) return;
            } catch (e) { return; }
            var data = ev.data;
            if (!data || data.source !== 'mac-player' || data.type !== 'play_time' || data.reqId !== reqId) {
                return;
            }
            finish(roundPlayTime(data.time));
        }
        window.addEventListener('message', onMsg);
        postToPlayer({ type: 'get_play_time', reqId: reqId });
        window.setTimeout(function () {
            finish(cachedPlayTime());
        }, 450);
    }

    function sendChat() {
        var input = byId('macPlayChatInput');
        var err = byId('macPlayChatErr');
        if (!input || !socialCfg) return;

        var text = (input.value || '').trim();
        if (!text) return;

        if (err) err.textContent = '';

        var vodId = Number(socialCfg.vodId) || 0;
        if (vodId <= 0) return;

        var payload = { vod_id: vodId, content: text };
        if (!(Number(socialCfg.userId) > 0)) {
            payload.name = guestName();
        }

        apiPost('/chatroom/messages', payload).then(function (result) {
            if (result.status === 401) {
                if (err) err.textContent = (socialCfg.needLoginHint) || _L('ui_8d24337bd0', '请先登录');
                goLogin();
                return;
            }
            if (result.ok && result.body && result.body.status === 'ok') {
                input.value = '';
                try {
                    input.dispatchEvent(new Event('input', { bubbles: true }));
                } catch (e) {  }
                if (result.body.data) {
                    appendChatRows([result.body.data]);
                } else {
                    pollChat();
                }
                return;
            }
            if (err) {
                err.textContent = (result.body && result.body.message) || _L('js_9ca6a3440e', '发送失败');
            }
        }).catch(function () {
            if (err) err.textContent = _L('js_44ed625b19', '网络异常');
        });
    }

    function danmakuInputs() {
        return [byId('macPlayDanmakuDrawerInput'), byId('macPlayDanmakuInput')].filter(Boolean);
    }

    /**
     * ：分享页线路（dplayer.html 改嵌第三方 /share/ 页）没有 DPlayer 弹幕层，发出去的弹幕永远显示不了。
     * 播放器 iframe 在该分支置 `__macDanmakuUnsupported` 并发 `danmaku_unsupported`；消息可能早于本脚本 init 到达，
     * 所以发送时再直接读一次 iframe 上的标记（同源）。
     */
    function playerLacksDanmaku() {
        var iframe = playerIframe();
        try {
            return !!(iframe && iframe.contentWindow && iframe.contentWindow.__macDanmakuUnsupported);
        } catch (e) {
            return false;
        }
    }

    function dmUnsupportedText() {
        try {
            var map = window.jQuery && window.jQuery.i18n && window.jQuery.i18n.map;
            if (map && map.string_play_dm_unsupported) return String(map.string_play_dm_unsupported);
        } catch (e) {  }
        return _L('string_play_dm_unsupported', '当前线路不支持弹幕');
    }

    function markDanmakuUnsupported() {
        var text = dmUnsupportedText();
        var inputs = danmakuInputs();
        for (var i = 0; i < inputs.length; i++) {
            inputs[i].disabled = true;
            inputs[i].setAttribute('placeholder', text);
            inputs[i].setAttribute('title', text);
        }
        ['macPlayDanmakuSubmit', 'macPlayDanmakuDrawerSubmit'].forEach(function (id) {
            var btn = byId(id);
            if (btn) btn.disabled = true;
        });
        var bar = document.querySelector('.mac-play-dm-toolbar');
        if (bar) bar.classList.add('is-dm-unsupported');
    }

    function sendDanmaku() {
        if (dmSending || !socialCfg) return;
        if (playerLacksDanmaku()) {
            markDanmakuUnsupported();
            notify(dmUnsupportedText());
            return;
        }
        var inputs = danmakuInputs();
        var text = '';
        for (var i = 0; i < inputs.length; i++) {
            var v = (inputs[i].value || '').trim();
            if (v) {
                text = v;
                break;
            }
        }
        if (!text) return;

        var vodId = Number(socialCfg.vodId) || 0;
        var sid = Number(socialCfg.sid) || 0;
        var nid = Number(socialCfg.nid) || 0;
        if (vodId <= 0) return;

        dmSending = true;
        clearNotice();
        requestPlayTime(function (playTime) {
            var payload = {
                vod_id: vodId,
                sid: sid,
                nid: nid,
                play_time: playTime,
                type: 0,
                text: text
            };
            var token = window.MacUserAuth && typeof window.MacUserAuth.getToken === 'function'
                ? window.MacUserAuth.getToken()
                : '';
            if (!(Number(socialCfg.userId) > 0) && !token) {
                payload.name = guestName();
            }

            apiPost('/danmaku', payload).then(function (result) {
                dmSending = false;
                if (result.status === 401) {
                    notify((socialCfg.needLoginHint) || _L('ui_8d24337bd0', '请先登录'));
                    goLogin();
                    return;
                }
                if (result.ok && result.body && result.body.status === 'ok') {
                    for (var j = 0; j < inputs.length; j++) {
                        inputs[j].value = '';
                        try {
                            inputs[j].dispatchEvent(new Event('input', { bubbles: true }));
                        } catch (e) {  }
                    }
                    notify(_L('js_a6434e5ef9', '弹幕已发送'));
                    var saved = result.body.data || {};
                    var dmTime = saved.play_time != null ? roundPlayTime(saved.play_time) : playTime;
                    // ：实时推送会把自己这条也推回来；先到的一方记入已见，另一方不再重复注入。
                    var savedId = Number(saved.id) || 0;
                    if (savedId && danmakuSeen[savedId]) return;
                    if (savedId) danmakuSeen[savedId] = 1;
                    postToPlayer({
                        type: 'danmaku_push',
                        text: text,
                        time: dmTime,
                        color: '#FFFFFF',
                        dmType: 0,
                        author: ''
                    });
                    return;
                }
                notify((result.body && result.body.message) || _L('js_8b93a9ba7d', '弹幕发送失败'));
            }).catch(function () {
                dmSending = false;
                notify(_L('js_44ed625b19', '网络异常'));
            });
        });
    }

    function bindReadyState(input, row) {
        if (!input || !row) return;
        function sync() {
            row.classList.toggle('mac-play-drawer-row--ready', (input.value || '').trim().length > 0);
        }
        input.addEventListener('input', sync);
        input.addEventListener('change', sync);
        input.addEventListener('blur', sync);
        sync();
    }

    function homeFailoverToast() {
        var toast = document.querySelector('.mac-play-failover-toast');
        var stage = document.querySelector('.player_video');
        if (!toast || !stage) return;
        if (toast.parentNode !== stage) stage.appendChild(toast);
    }

    document.addEventListener('click', function (ev) {
        var t = ev.target;
        var el = t && t.closest ? t : null;
        if (!el) return;

        var elOpen = el.closest('#macPlayChatOpenPc');
        if (elOpen) {
            ev.preventDefault();
            openPanel('chat');
            return;
        }

        var elSheet = el.closest('#macPlayDmSheetOpen');
        if (elSheet) {
            ev.preventDefault();
            openPanel('dm');
            return;
        }

        if (el.closest('#macPlayChatClose') || el.closest('#macPlayChatBackdrop')) {
            ev.preventDefault();
            closePanel();
            return;
        }

        var elTab = el.closest('[data-mac-play-social-tab]');
        if (elTab) {
            var which = elTab.getAttribute('data-mac-play-social-tab');
            if (which === 'chat' || which === 'dm') setSocialTab(which);
            return;
        }

        var elToggle = el.closest('[data-mac-play-action="toggle-danmaku"]');
        if (elToggle) {
            elToggle.classList.toggle('is-dm-on');
            postToPlayer({ type: 'danmaku_toggle', on: elToggle.classList.contains('is-dm-on') });
            return;
        }

        if (el.closest('#macPlayChatSend')) {
            ev.preventDefault();
            sendChat();
            return;
        }

        if (el.closest('#macPlayDanmakuDrawerSubmit') || el.closest('#macPlayDanmakuSubmit')) {
            ev.preventDefault();
            sendDanmaku();
        }
    });

    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && isPanelOpen()) {
            closePanel();
            return;
        }
        if (ev.key !== 'Enter' || ev.shiftKey) return;
        var t = ev.target;
        if (!t || !t.id) return;
        if (t.id === 'macPlayChatInput') {
            ev.preventDefault();
            sendChat();
            return;
        }
        if (t.id === 'macPlayDanmakuDrawerInput' || t.id === 'macPlayDanmakuInput') {
            ev.preventDefault();
            sendDanmaku();
        }
    });

    window.addEventListener('resize', function () {
        if (!isMobile()) unlockScroll();
    });

    function init() {
        socialCfg = readConfig();
        homeFailoverToast();
        bindReadyState(byId('macPlayChatInput'), document.querySelector('.mac-play-chat-panel__footRow'));
        bindReadyState(byId('macPlayDanmakuDrawerInput'), document.querySelector('.mac-play-chat-panel__dmRow'));
        ['macPlayChatInput', 'macPlayDanmakuDrawerInput', 'macPlayDanmakuInput'].forEach(function (id) {
            var input = byId(id);
            if (input) input.addEventListener('input', clearNotice);
        });
        document.body.addEventListener('htmx:afterSwap', homeFailoverToast);

        window.addEventListener('message', function (ev) {
            try {
                if (ev.origin !== window.location.origin) return;
            } catch (e) { return; }
            var data = ev.data;
            if (data && data.source === 'mac-player' && data.type === 'danmaku_unsupported') {
                markDanmakuUnsupported();
                return;
            }
            if (!data || data.source !== 'mac-player' || data.type !== 'progress') return;
            if (typeof data.point !== 'number' || !isFinite(data.point)) return;
            lastProgressPoint = data.point;
            lastProgressTs = Date.now();
        });

        document.addEventListener('mac:realtime-state', onRealtimeState);
        document.addEventListener('mac:realtime-event', onRealtimeEvent);

        if (socialCfg && socialCfg.chatEnabled && (Number(socialCfg.vodId) || 0) > 0) {
            pollChat();
            startPoll();
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

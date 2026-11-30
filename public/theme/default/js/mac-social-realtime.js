/**
 * 社交实时推送前台客户端。
 *
 * - 先请求 `GET /api/social/realtime-config`；`enabled=false`（SSE 关闭或 socialws 插件停用）就不连，页面保持各自的轮询。
 * - 一页一条连接：已登录订阅 `user:<本人>`；播放页另订阅本片聊天 `room:vod:<vod>` 与本集弹幕 `room:dm:<vod>:<sid>:<nid>`
 *   （读 `#vod-play-social-config`）。没有任何频道就不连。
 * - 用 `fetch` 读 `text/event-stream`，不用原生 `EventSource`：个人频道要带 `Authorization: Bearer`，`EventSource` 设不了请求头；
 *   重连时手动带 `Last-Event-ID`，服务端从重放窗口补发断线期间的事件。
 * - 断线（含服务端到点正常结束）→ 派发 `mac:realtime-state`（`down`），页面回落轮询；按 5 秒起、翻倍、上限 30 秒重连（照 v10）。
 * - 事件一律派发 `mac:realtime-event`（`detail = {event, id, channel, data}`）给页面脚本（播放页聊天/弹幕）；
 *   个人事件另刷新角标并派发 v10 的 `mac:social-event`（`detail = {type, room, data, event, id}`）。
 */
(function (window, document) {
  'use strict';

  if (window.MacSocialRealtime) return;

  var CONFIG_URL = '/api/social/realtime-config';
  var PM_UNREAD_URL = '/api/pm/unread-count';
  var RECONNECT_MIN = 5000;
  var RECONNECT_MAX = 30000;
  var PM_POLL_MS = 30000;

  /** v11 个人事件类型 → v10 `mac:social-event` 的 `type`（v10 socialws 的 kind；通知是 v11 新增）。 */
  var PERSONAL_KINDS = {
    'pm.received': 'pm',
    'follow.created': 'follow',
    'dynamics.created': 'dynamics',
    'notify.created': 'notify'
  };

  var Auth = window.MacUserAuth || null;
  var config = null;
  var channels = [];
  var userId = 0;
  var state = 'idle';
  var lastEventId = '';
  var controller = null;
  var reconnectTimer = null;
  var reconnectDelay = RECONNECT_MIN;
  var pmPollTimer = null;

  function apiFetch(url, options) {
    if (Auth && typeof Auth.apiFetch === 'function') return Auth.apiFetch(url, options);
    options = options || {};
    options.credentials = options.credentials || 'same-origin';
    return window.fetch(url, options);
  }

  function emit(name, detail) {
    try {
      document.dispatchEvent(new CustomEvent(name, { detail: detail }));
    } catch (e) {  }
  }

  function setState(next) {
    if (state === next) return;
    state = next;
    emit('mac:realtime-state', { state: next });
  }

  /* ── 私信角标（v10 social-unread.js：`[data-social-pm-badge]`，30 秒轮询） ── */

  function pmBadges() {
    return Array.prototype.slice.call(document.querySelectorAll('[data-social-pm-badge]'));
  }

  function setPmBadge(n) {
    var count = Math.max(0, parseInt(n, 10) || 0);
    pmBadges().forEach(function (el) {
      el.hidden = count < 1;
      el.textContent = count > 99 ? '99+' : String(count);
    });
  }

  function refreshPmBadge() {
    if (!pmBadges().length || !Auth || !Auth.getToken()) return Promise.resolve();
    return apiFetch(PM_UNREAD_URL, { headers: { Accept: 'application/json' } }).then(function (res) {
      return res.ok ? res.json() : null;
    }).then(function (body) {
      if (body && body.status === 'ok' && body.data) setPmBadge(body.data.unread);
    }).catch(function () {  });
  }

  function startPmPoll() {
    if (pmPollTimer || !pmBadges().length || !Auth || !Auth.getToken()) return;
    refreshPmBadge();
    pmPollTimer = window.setInterval(function () {
      if (document.visibilityState !== 'hidden') refreshPmBadge();
    }, PM_POLL_MS);
  }

  function refreshBadges(kind) {
    if (kind === 'notify') {
      if (window.MacNotifyBell && typeof window.MacNotifyBell.refresh === 'function') window.MacNotifyBell.refresh();
      return;
    }
    refreshPmBadge();
  }

  /* ── 事件分发 ── */

  function dispatch(evt) {
    var data = null;
    try {
      data = evt.data === '' ? null : JSON.parse(evt.data);
    } catch (e) {
      return;
    }
    if (evt.id) lastEventId = evt.id;

    emit('mac:realtime-event', { event: evt.event, id: evt.id, data: data });

    if (evt.event === 'system.resync_required') {
      refreshPmBadge();
      return;
    }

    var kind = PERSONAL_KINDS[evt.event];
    if (!kind) return;
    refreshBadges(kind);
    emit('mac:social-event', { type: kind, room: 'user_' + userId, data: data, event: evt.event, id: evt.id });
  }

  /**
   * SSE 帧解析（WHATWG「Interpreting an event stream」）：按行切分，`:` 开头是注释（心跳），空行派发一帧；
   * 字段 `id`/`event`/`data`（多行 data 以 `\n` 连接）。跨网络分片的半行留到下一块。
   */
  function makeParser(onEvent) {
    var buffer = '';
    var frame = { id: '', event: 'message', data: [] };

    function flush() {
      if (frame.data.length) {
        onEvent({ id: frame.id, event: frame.event || 'message', data: frame.data.join('\n') });
      }
      frame = { id: '', event: 'message', data: [] };
    }

    function line(text) {
      if (text === '') {
        flush();
        return;
      }
      if (text.charAt(0) === ':') return;
      var at = text.indexOf(':');
      var field = at === -1 ? text : text.slice(0, at);
      var value = at === -1 ? '' : text.slice(at + 1);
      if (value.charAt(0) === ' ') value = value.slice(1);
      if (field === 'id') frame.id = value;
      else if (field === 'event') frame.event = value;
      else if (field === 'data') frame.data.push(value);
    }

    return function (chunk) {
      buffer += chunk;
      var parts = buffer.split(/\r\n|\r|\n/);
      buffer = parts.pop();
      for (var i = 0; i < parts.length; i++) line(parts[i]);
    };
  }

  /* ── 连接与重连 ── */

  function scheduleReconnect() {
    if (reconnectTimer) return;
    var delay = reconnectDelay;
    reconnectDelay = Math.min(reconnectDelay * 2, RECONNECT_MAX);
    reconnectTimer = window.setTimeout(function () {
      reconnectTimer = null;
      connect();
    }, delay);
  }

  function down() {
    controller = null;
    setState('down');
    scheduleReconnect();
  }

  function connect() {
    if (controller || !channels.length) return;
    if (typeof window.ReadableStream === 'undefined' || typeof window.TextDecoder === 'undefined' || typeof window.AbortController === 'undefined') {
      return;
    }
    controller = new AbortController();
    var headers = { Accept: 'text/event-stream' };
    if (lastEventId) headers['Last-Event-ID'] = lastEventId;
    setState(state === 'idle' ? 'connecting' : state);

    apiFetch('/api/sse/stream?channels=' + encodeURIComponent(channels.join(',')), {
      headers: headers,
      cache: 'no-store',
      signal: controller.signal
    }).then(function (res) {
      var type = res.headers.get('Content-Type') || '';
      if (!res.ok || !res.body || type.indexOf('text/event-stream') === -1) {
        down();
        return null;
      }
      reconnectDelay = RECONNECT_MIN;
      setState('open');
      var reader = res.body.getReader();
      var decoder = new TextDecoder('utf-8');
      var feed = makeParser(dispatch);
      function pump() {
        return reader.read().then(function (step) {
          if (step.done) {
            feed(decoder.decode());
            down();
            return null;
          }
          feed(decoder.decode(step.value, { stream: true }));
          return pump();
        });
      }
      return pump();
    }).catch(function () {
      down();
    });
  }

  function playChannels() {
    var el = document.getElementById('vod-play-social-config');
    if (!el || !el.textContent) return [];
    var cfg;
    try {
      cfg = JSON.parse(el.textContent);
    } catch (e) {
      return [];
    }
    var vodId = parseInt(cfg.vodId, 10) || 0;
    if (vodId <= 0) return [];
    var list = [];
    if (cfg.chatEnabled) list.push('room:vod:' + vodId);
    list.push('room:dm:' + vodId + ':' + (parseInt(cfg.sid, 10) || 0) + ':' + (parseInt(cfg.nid, 10) || 0));
    return list;
  }

  function resolveUserId() {
    if (!Auth || !Auth.getToken()) return Promise.resolve(0);
    var me = typeof Auth.getMe === 'function' ? Auth.getMe() : null;
    if (me && me.id) return Promise.resolve(Number(me.id) || 0);
    if (typeof Auth.refreshMe !== 'function') return Promise.resolve(0);
    return Auth.refreshMe().then(function (fresh) {
      return fresh && fresh.id ? Number(fresh.id) || 0 : 0;
    }).catch(function () { return 0; });
  }

  function start() {
    startPmPoll();
    resolveUserId().then(function (uid) {
      userId = uid;
      channels = playChannels();
      if (userId > 0) channels.unshift('user:' + userId);
      if (!channels.length) return null;
      return apiFetch(CONFIG_URL, { headers: { Accept: 'application/json' } }).then(function (res) {
        return res.ok ? res.json() : null;
      }).then(function (body) {
        config = body && body.status === 'ok' && body.data ? body.data : { enabled: false };
        if (!config.enabled) {
          setState('off');
          return;
        }
        connect();
      });
    }).catch(function () {  });
  }

  document.addEventListener('visibilitychange', function () {
    if (document.visibilityState === 'visible') refreshPmBadge();
  });
  document.addEventListener('mac:social-unread-refresh', function () {
    refreshPmBadge();
  });

  window.MacSocialRealtime = {
    state: function () { return state; },
    channels: function () { return channels.slice(); },
    refreshPmBadge: refreshPmBadge
  };

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})(window, document);

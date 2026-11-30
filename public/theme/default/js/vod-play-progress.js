/**
 * 播放页续播 / 进度记忆（父页脚本）。
 *
 * postMessage 协议（与 static/player/dplayer.html、videojs.html 对齐）：
 * - 子 -> 父：{ source:'mac-player', type:'ready', player:'dplayer'|'videojs' }
 * - 子 -> 父：{ source:'mac-player', type:'progress', point:number, duration:number, checkpoint?:true }
 * - 父 -> 子：{ source:'mac-play-parent', type:'progress_seek', point:number }
 *
 * 存储：未登录只写 localStorage（mac_vod_play_progress_v1）；已登录（MacUserAuth 持有 token）另写
 * POST /api/user/records（type=4，position/duration）。进入页 GET /api/user/records 取本集服务端进度，与本地取较大值；
 * 登录后把本地比服务端更靠后的进度补写上去（v10 ulog/merge 的口径，）。
 * v11 前台登录发的是 Bearer token，不发 v10 的 Cookie 三件套，所以不能走 api.php/ulog/*（那条只认 v10 凭证）。
 */
(function (window, document) {
  'use strict';

  var MSG_CHILD = 'mac-player';
  var MSG_PARENT = 'mac-play-parent';
  var LS_KEY = 'mac_vod_play_progress_v1';
  var THROTTLE_MS = 12000;
  var LOCAL_SAVE_MS = 3000;
  var MIN_RESUME_SEC = 3;
  var NEAR_END_RATIO = 0.95;
  var MAX_LS_ENTRIES = 120;
  var TOAST_AUTO_DISMISS_MS = 12000;

  function readConfig() {
    var el = document.getElementById('vod-play-progress-config');
    if (!el || !el.textContent) return null;
    try {
      return JSON.parse(el.textContent);
    } catch (e) {
      return null;
    }
  }

  function progressKey(vodId, sid, nid) {
    return String(vodId) + '_' + String(sid) + '_' + String(nid);
  }

  function pad2(n) {
    return n < 10 ? '0' + n : String(n);
  }

  function formatTime(sec) {
    sec = Math.max(0, Math.floor(Number(sec) || 0));
    var h = Math.floor(sec / 3600);
    var m = Math.floor((sec % 3600) / 60);
    var s = sec % 60;
    if (h > 0) return h + ':' + pad2(m) + ':' + pad2(s);
    return m + ':' + pad2(s);
  }

  function readLocalStore() {
    try {
      var raw = window.localStorage.getItem(LS_KEY);
      if (!raw) return {};
      var data = JSON.parse(raw);
      return data && typeof data === 'object' ? data : {};
    } catch (e) {
      return {};
    }
  }

  function writeLocalStore(map) {
    try {
      var keys = Object.keys(map || {});
      if (keys.length > MAX_LS_ENTRIES) {
        keys.sort(function (a, b) {
          return ((map[b] && map[b].updated) || 0) - ((map[a] && map[a].updated) || 0);
        });
        var trimmed = {};
        for (var i = 0; i < MAX_LS_ENTRIES; i++) trimmed[keys[i]] = map[keys[i]];
        map = trimmed;
      }
      window.localStorage.setItem(LS_KEY, JSON.stringify(map));
    } catch (e2) {}
  }

  function normalizeProgressSec(value) {
    return Math.max(0, Math.floor(Number(value) || 0));
  }

  function saveLocalProgress(cfg, point, duration, opts) {
    opts = opts || {};
    point = normalizeProgressSec(point);
    duration = normalizeProgressSec(duration);
    var key = progressKey(cfg.vodId, cfg.sid, cfg.nid);
    var map = readLocalStore();
    var prev = map[key];
    if (prev) {
      var prevPoint = normalizeProgressSec(prev.point);
      if (point < MIN_RESUME_SEC && prevPoint >= MIN_RESUME_SEC) {
        return;
      }
    }
    if (prev && !opts.exact) {
      var prevPoint = normalizeProgressSec(prev.point);
      if (prevPoint > point) {
        point = prevPoint;
      }
      if (!duration && prev.duration) {
        duration = normalizeProgressSec(prev.duration);
      }
    }
    map[key] = {
      vod_id: cfg.vodId,
      sid: cfg.sid,
      nid: cfg.nid,
      point: point,
      duration: duration,
      updated: Date.now(),
    };
    writeLocalStore(map);
  }

  function getLocalProgress(cfg) {
    return readLocalStore()[progressKey(cfg.vodId, cfg.sid, cfg.nid)] || null;
  }

  function isValidResume(point, duration) {
    point = normalizeProgressSec(point);
    duration = normalizeProgressSec(duration);
    if (point < MIN_RESUME_SEC) return false;
    if (duration > MIN_RESUME_SEC && point >= duration * NEAR_END_RATIO) return false;
    return true;
  }

  function pickProgress(localRow, remoteRow) {
    var lp = localRow ? Number(localRow.point) || 0 : 0;
    var rp = remoteRow ? Number(remoteRow.point) || 0 : 0;
    if (rp >= lp && rp > 0) return remoteRow;
    if (lp > 0) return localRow;
    return null;
  }

  // ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
  function i18n(key, fallback, vars) {
    if (window.MAC && typeof window.MAC.L === 'function') return window.MAC.L(key, fallback, vars);
    return String(fallback).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
  }

  /** 每次调用现查：登录态由 mac-user-auth.js 的 token 决定，不信页面渲染时的值（播放页可能整页缓存）。 */
  function authApi() {
    var auth = window.MacUserAuth;
    if (auth && typeof auth.getToken === 'function' && auth.getToken() && typeof auth.apiJson === 'function') {
      return auth;
    }
    return null;
  }

  /** 本人 mid=1 type=4 的播放记录；rid 给定时只查这一部。失败返回 null。 */
  function fetchRecords(auth, rid) {
    var url = '/api/user/records?mid=1&type=4&per_page=100' + (rid ? '&rid=' + encodeURIComponent(rid) : '');
    return auth.apiJson(url)
      .then(function (r) {
        var items = r && r.ok && r.body && r.body.data && r.body.data.items;
        return Array.isArray(items) ? items : null;
      })
      .catch(function () {
        return null;
      });
  }

  function fetchRemoteProgress(cfg) {
    var auth = authApi();
    if (!auth) return Promise.resolve(null);
    return fetchRecords(auth, cfg.vodId).then(function (items) {
      if (!items) return null;
      for (var i = 0; i < items.length; i++) {
        var it = items[i];
        if (Number(it.sid) === Number(cfg.sid) && Number(it.nid) === Number(cfg.nid)) {
          return { point: Number(it.position) || 0, duration: Number(it.duration) || 0 };
        }
      }
      return null;
    });
  }

  function postRecord(auth, row, keepalive) {
    var init = {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        mid: 1,
        type: 4,
        rid: Number(row.vodId) || 0,
        sid: Number(row.sid) || 0,
        nid: Number(row.nid) || 0,
        position: normalizeProgressSec(row.point),
        duration: normalizeProgressSec(row.duration)
      })
    };
    // 离开页面时 sendBeacon 带不了 Authorization 头（会 401），改用 keepalive 的 fetch
    if (keepalive) init.keepalive = true;
    var p = auth.apiJson('/api/user/records', init);
    if (p && typeof p.catch === 'function') p.catch(function () {});
  }

  function postProgress(cfg, point, duration, useBeacon, saveOpts) {
    point = normalizeProgressSec(point);
    duration = normalizeProgressSec(duration);
    saveLocalProgress(cfg, point, duration, saveOpts);
    var auth = authApi();
    if (!auth) return;
    postRecord(auth, { vodId: cfg.vodId, sid: cfg.sid, nid: cfg.nid, point: point, duration: duration }, !!useBeacon);
  }

  var MERGE_MAX = 50;

  /** 登录后：本地进度比服务端更靠后（或服务端没有）的条目补写上去，最多 50 条（v10 ulog/merge）。 */
  function mergeLocalToServer() {
    var auth = authApi();
    if (!auth) return;
    var map = readLocalStore();
    var keys = Object.keys(map);
    if (!keys.length) return;
    fetchRecords(auth, 0).then(function (items) {
      if (!items) return;
      var server = {};
      items.forEach(function (it) {
        server[progressKey(it.rid, it.sid, it.nid)] = Number(it.position) || 0;
      });
      var sent = 0;
      keys.forEach(function (key) {
        var row = map[key];
        if (sent >= MERGE_MAX || !row || !(Number(row.vod_id) > 0)) return;
        var point = normalizeProgressSec(row.point);
        if (point <= 0 || point <= (server[key] || 0)) return;
        sent++;
        postRecord(auth, { vodId: row.vod_id, sid: row.sid, nid: row.nid, point: point, duration: row.duration }, false);
      });
    });
  }

  function MacPlayProgress(cfg) {
    this.cfg = cfg;
    this.iframe = null;
    this.playerReady = false;
    this.pendingSeek = null;
    this.lastReportAt = 0;
    this.lastLocalSaveAt = 0;
    this.lastPoint = 0;
    this.lastDuration = 0;
    this.resumePoint = 0;
    this.resumeSeekPending = false;
    this.resumeToastShown = false;
    this.resumeEl = null;
    this._boundMsg = this.onMessage.bind(this);
  }

  MacPlayProgress.prototype.findPlayerIframe = function () {
    var wrap = document.querySelector('.player_video');
    if (!wrap) return null;
    var mac = wrap.querySelector('.MacPlayer');
    if (mac) {
      var frames = mac.querySelectorAll('iframe');
      for (var m = 0; m < frames.length; m++) {
        var msrc = frames[m].getAttribute('src') || '';
        if (msrc.indexOf('dplayer.html') !== -1 || msrc.indexOf('videojs.html') !== -1) {
          return frames[m];
        }
      }
    }
    var all = wrap.querySelectorAll('iframe');
    for (var i = all.length - 1; i >= 0; i--) {
      var src = all[i].getAttribute('src') || '';
      if (src.indexOf('dplayer.html') !== -1 || src.indexOf('videojs.html') !== -1) {
        return all[i];
      }
    }
    return null;
  };

  MacPlayProgress.prototype.postToIframe = function (payload) {
    if (!this.iframe || !this.iframe.contentWindow) return;
    try {
      this.iframe.contentWindow.postMessage(
        Object.assign({ source: MSG_PARENT }, payload),
        window.location.origin
      );
    } catch (e) {}
  };

  MacPlayProgress.prototype.onMessage = function (ev) {
    if (!this.iframe || ev.source !== this.iframe.contentWindow) return;
    try {
      if (ev.origin !== window.location.origin) return;
    } catch (e2) {
      return;
    }
    var data = ev.data;
    if (!data || data.source !== MSG_CHILD) return;
    if (data.type === 'ready') {
      this.playerReady = true;
      if (this.pendingSeek != null) {
        this.seekPlayer(this.pendingSeek);
        this.pendingSeek = null;
      } else if (this.resumePoint > 0) {
        this.seekPlayer(this.resumePoint);
      }
      return;
    }
    if (data.type === 'playing') {
      if (this.resumeSeekPending && this.resumePoint > 0) {
        this.seekPlayer(this.resumePoint);
      }
      return;
    }
    if (data.type === 'progress') {
      if (this.resumeSeekPending && this.resumePoint > 0) {
        var ct = normalizeProgressSec(data.point);
        if (ct >= this.resumePoint - 1) {
          this.resumeSeekPending = false;
        }
      }
      this.handleProgress(
        Number(data.point) || 0,
        Number(data.duration) || 0,
        data.checkpoint === true
      );
    }
  };

  MacPlayProgress.prototype.flushProgress = function (useBeacon) {
    if (this.lastPoint <= 0) return;
    saveLocalProgress(this.cfg, this.lastPoint, this.lastDuration, { exact: true });
    postProgress(this.cfg, this.lastPoint, this.lastDuration, !!useBeacon, { exact: true });
  };

  MacPlayProgress.prototype.handleProgress = function (point, duration, checkpoint) {
    point = normalizeProgressSec(point);
    duration = normalizeProgressSec(duration);
    this.lastPoint = point;
    if (duration > 0) this.lastDuration = duration;
    if (checkpoint && point <= 0) return;
    var now = Date.now();
    if (checkpoint) {
      this.lastLocalSaveAt = now;
      this.lastReportAt = now;
      saveLocalProgress(this.cfg, point, duration || this.lastDuration, { exact: true });
      postProgress(this.cfg, point, duration || this.lastDuration, false, { exact: true });
      this.refreshResumeRecord(point, duration || this.lastDuration);
      return;
    }
    if (now - this.lastLocalSaveAt >= LOCAL_SAVE_MS) {
      this.lastLocalSaveAt = now;
      saveLocalProgress(this.cfg, point, duration || this.lastDuration);
    }
    if (now - this.lastReportAt < THROTTLE_MS) return;
    this.lastReportAt = now;
    postProgress(this.cfg, point, duration || this.lastDuration, false);
  };

  MacPlayProgress.prototype.seekPlayer = function (point) {
    if (!this.playerReady) {
      this.pendingSeek = point;
      return;
    }
    this.postToIframe({ type: 'progress_seek', point: point });
  };

  MacPlayProgress.prototype.refreshResumeRecord = function (point, duration) {
    point = normalizeProgressSec(point);
    duration = normalizeProgressSec(duration);
    if (!isValidResume(point, duration)) return;
    this.resumePoint = point;
    if (!this.resumeEl) return;
    var textEl = this.resumeEl.querySelector('.mac-play-resume__text');
    if (textEl) textEl.textContent = i18n('string_play_resume_hint', '上次看到 {time}，点击继续', { time: formatTime(point) });
  };

  MacPlayProgress.prototype.showResumeToast = function (point) {
    var wrap = document.querySelector('.player_video');
    if (!wrap) return;
    var self = this;
    var el = document.createElement('div');
    el.className = 'mac-play-resume';
    el.setAttribute('role', 'status');
    el.innerHTML =
      '<span class="mac-play-resume__text"></span>' +
      '<button type="button" class="mac-play-resume__btn" data-lang="string_play_resume_btn"></button>' +
      '<button type="button" class="mac-play-resume__close" aria-label="' +
      i18n('string_close', '关闭') +
      '">&times;</button>';
    el.querySelector('.mac-play-resume__text').textContent = i18n('string_play_resume_hint', '上次看到 {time}，点击继续', { time: formatTime(point) });
    el.querySelector('.mac-play-resume__btn').textContent = i18n('string_play_resume_btn', '继续播放');
    wrap.appendChild(el);
    this.resumeEl = el;

    function dismiss() {
      el.classList.remove('is-visible');
      window.setTimeout(function () {
        if (el.parentNode) el.parentNode.removeChild(el);
        if (self.resumeEl === el) self.resumeEl = null;
      }, 260);
    }

    el.querySelector('.mac-play-resume__btn').addEventListener('click', function () {
      self.seekPlayer(self.resumePoint || point);
      dismiss();
    });
    el.querySelector('.mac-play-resume__close').addEventListener('click', dismiss);
    window.requestAnimationFrame(function () {
      el.classList.add('is-visible');
    });
    window.setTimeout(dismiss, TOAST_AUTO_DISMISS_MS);
  };

  MacPlayProgress.prototype.applyResumePoint = function (point) {
    point = normalizeProgressSec(point);
    if (point < MIN_RESUME_SEC) return 0;
    this.resumePoint = point;
    this.resumeSeekPending = true;
    this.seekPlayer(point);
    return point;
  };

  MacPlayProgress.prototype.loadAndOfferResume = function () {
    var self = this;
    var localRow = getLocalProgress(this.cfg);
    if (localRow && isValidResume(localRow.point, localRow.duration)) {
      self.applyResumePoint(Number(localRow.point) || 0);
    }

    fetchRemoteProgress(this.cfg).then(function (remoteRow) {
      var latestLocal = getLocalProgress(self.cfg);
      var picked = pickProgress(latestLocal, remoteRow);
      if (!picked || !isValidResume(picked.point, picked.duration)) return;
      var point = Number(picked.point) || 0;
      if (remoteRow && Number(remoteRow.point) > Number(latestLocal && latestLocal.point)) {
        saveLocalProgress(self.cfg, remoteRow.point, remoteRow.duration || 0);
      }
      if (point > self.resumePoint) {
        self.applyResumePoint(point);
      }
      if (!self.resumeToastShown) {
        self.resumeToastShown = true;
        self.showResumeToast(point);
      }
    });
  };

  MacPlayProgress.prototype.bindLifecycle = function () {
    var self = this;
    function flush() {
      self.flushProgress(true);
    }
    window.addEventListener('pagehide', flush);
    window.addEventListener('beforeunload', flush);
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'hidden') flush();
    });
  };

  MacPlayProgress.prototype.bindRefreshFlush = function () {
    var self = this;
    document.addEventListener(
      'click',
      function (ev) {
        var el = ev.target;
        while (el && el !== document.documentElement) {
          if (el.tagName === 'A') {
            var onclick = el.getAttribute('onclick') || '';
            if (onclick.indexOf('location.reload') !== -1) {
              self.flushProgress(false);
              break;
            }
          }
          el = el.parentElement;
        }
      },
      true
    );
  };

  MacPlayProgress.prototype.bindLoginMerge = function () {
    var self = this;
    if (authApi()) {
      mergeLocalToServer();
      return;
    }
    document.addEventListener('mac:auth-me-ready', function onLogin(ev) {
      if (!ev || !ev.detail || Number(ev.detail.is_login) !== 1 || !authApi()) return;
      document.removeEventListener('mac:auth-me-ready', onLogin);
      mergeLocalToServer();
      if (self.lastPoint > 0) {
        postProgress(self.cfg, self.lastPoint, self.lastDuration, false);
      }
    });
  };

  MacPlayProgress.prototype.start = function () {
    var self = this;
    window.addEventListener('message', this._boundMsg);
    this.bindLifecycle();
    this.bindRefreshFlush();
    this.bindLoginMerge();

    function pollIframe() {
      self.iframe = self.findPlayerIframe();
      if (!self.iframe) {
        window.setTimeout(pollIframe, 400);
        return;
      }
      self.loadAndOfferResume();
    }
    pollIframe();
  };

  function boot() {
    var cfg = readConfig();
    if (!cfg || !cfg.enabled) return;
    var inst = new MacPlayProgress(cfg);
    inst.start();
    window.MacPlayProgress = inst;
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window, document);

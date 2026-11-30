/**
 * 播放页网页全屏：DPlayer 在 iframe 内 toggle web 模式时同步放大父页 .player_video。
 *
 * 子 -> 父：{ source:'mac-player', type:'web_fullscreen', on:true|false }
 * 父 -> 子：{ source:'mac-play-parent', type:'autofull' }（后台 MacPlayerConfig.autofull=1）
 *
 * autofull：进入播放页后自动网页全屏；首次 playing 再尝试浏览器原生全屏（可能被手势策略拦截）。
 */
(function (window, document) {
  'use strict';

  var MSG_CHILD = 'mac-player';
  var MSG_PARENT = 'mac-play-parent';
  var CLS_WRAP = 'is-mac-web-fullscreen';
  var CLS_BODY = 'mac-play-web-fullscreen';

  function findWrap() {
    var legacy = document.querySelector('#play_page .player_video');
    if (legacy) {
      return legacy;
    }
    return (
      document.getElementById('pbs-mac-player-host') ||
      document.querySelector('[data-component="vod_player"] .player_video')
    );
  }

  function findPlayerIframe(wrap) {
    if (!wrap) return null;
    var mac = wrap.querySelector('.MacPlayer');
    if (mac) {
      var macFrames = mac.querySelectorAll('iframe');
      for (var m = 0; m < macFrames.length; m++) {
        var msrc = macFrames[m].getAttribute('src') || '';
        if (msrc.indexOf('dplayer.html') !== -1 || msrc.indexOf('videojs.html') !== -1) {
          return macFrames[m];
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
  }

  function isAutofullEnabled() {
    try {
      var c = window.MacPlayerConfig;
      if (!c) return false;
      var v = c.autofull;
      return v === 1 || v === '1' || v === true;
    } catch (e) {
      return false;
    }
  }

  function MacPlayWebFullscreen() {
    this.iframe = null;
    this.savedPadding = { wrap: '', mac: '', wrapHeight: '', macHeight: '' };
    this._boundMsg = this.onMessage.bind(this);
    this._autofullApplied = false;
    this._nativeTried = false;
    this._userExited = false;
  }

  MacPlayWebFullscreen.prototype.apply = function (on) {
    var wrap = findWrap();
    if (!wrap) return;
    var mac = wrap.querySelector('.MacPlayer');
    if (on) {
      this.savedPadding.wrap = wrap.style.paddingBottom || '';
      this.savedPadding.wrapHeight = wrap.style.height || '';
      this.savedPadding.mac = mac ? mac.style.paddingBottom || '' : '';
      this.savedPadding.macHeight = mac ? mac.style.height || '' : '';
      wrap.classList.add(CLS_WRAP);
      document.body.classList.add(CLS_BODY);
      wrap.style.paddingBottom = '0';
      wrap.style.height = '';
      if (mac) {
        mac.style.paddingBottom = '0';
        mac.style.height = '100%';
      }
      this.syncDanmakuInset();
      return;
    }
    wrap.classList.remove(CLS_WRAP);
    document.body.classList.remove(CLS_BODY);
    wrap.style.paddingBottom = this.savedPadding.wrap;
    wrap.style.height = this.savedPadding.wrapHeight;
    if (mac) {
      mac.style.paddingBottom = this.savedPadding.mac;
      mac.style.height = this.savedPadding.macHeight;
    }
  };

  MacPlayWebFullscreen.prototype.measureDanmakuInsetTop = function () {
    var tips = document.getElementById('fd_tips');
    if (!tips) return 0;
    var rect = tips.getBoundingClientRect();
    if (!rect.height || rect.height < 1) return 0;
    var wrap = findWrap();
    if (!wrap) return 0;
    var playerRect = wrap.getBoundingClientRect();
    if (rect.bottom <= playerRect.top + 1) return 0;
    return Math.ceil(Math.min(rect.height, rect.bottom - playerRect.top));
  };

  MacPlayWebFullscreen.prototype.syncDanmakuInset = function () {
    if (!this.iframe || !this.iframe.contentWindow) return;
    var top = this.measureDanmakuInsetTop();
    try {
      this.iframe.contentWindow.postMessage(
        { source: MSG_PARENT, type: 'danmaku_inset', top: top },
        window.location.origin
      );
    } catch (e) {}
  };

  MacPlayWebFullscreen.prototype.askChildAutofull = function () {
    if (!this.iframe || !this.iframe.contentWindow) return;
    try {
      this.iframe.contentWindow.postMessage(
        { source: MSG_PARENT, type: 'autofull' },
        window.location.origin
      );
    } catch (e) {}
  };

  MacPlayWebFullscreen.prototype.requestNative = function () {
    var wrap = findWrap();
    if (!wrap) return;
    var req =
      wrap.requestFullscreen ||
      wrap.webkitRequestFullscreen ||
      wrap.webkitRequestFullScreen ||
      wrap.msRequestFullscreen;
    if (!req) return;
    try {
      var ret = req.call(wrap);
      if (ret && typeof ret.catch === 'function') {
        ret.catch(function () {});
      }
    } catch (e) {}
  };

  MacPlayWebFullscreen.prototype.tryAutofull = function () {
    if (!isAutofullEnabled() || this._userExited) return;
    var wrap = findWrap();
    if (!wrap || !wrap.querySelector('.MacPlayer')) return;
    if (!this._autofullApplied) {
      this._autofullApplied = true;
      this.apply(true);
    }
    this.askChildAutofull();
  };

  MacPlayWebFullscreen.prototype.onMessage = function (ev) {
    if (!this.iframe || ev.source !== this.iframe.contentWindow) return;
    try {
      if (ev.origin !== window.location.origin) return;
    } catch (e) {
      return;
    }
    var data = ev.data;
    if (!data || data.source !== MSG_CHILD) return;
    if (data.type === 'web_fullscreen') {
      if (data.on === false) {
        this._userExited = true;
      }
      this.apply(data.on !== false);
      this.syncDanmakuInset();
      return;
    }
    if (data.type === 'ready') {
      this.syncDanmakuInset();
      this.tryAutofull();
      return;
    }
    if (data.type === 'playing') {
      this.tryAutofull();
      if (isAutofullEnabled() && !this._userExited && !this._nativeTried) {
        this._nativeTried = true;
        this.requestNative();
      }
    }
  };

  MacPlayWebFullscreen.prototype.start = function () {
    var self = this;
    window.addEventListener('message', this._boundMsg);
    document.addEventListener('click', function (ev) {
      var t = ev.target;
      if (t && t.closest && t.closest('.close_tips')) {
        window.setTimeout(function () {
          self.syncDanmakuInset();
        }, 0);
      }
    });
    window.addEventListener('resize', function () {
      self.syncDanmakuInset();
    });
    window.addEventListener('pagehide', function () {
      self.apply(false);
    });
    (function poll() {
      var next = findPlayerIframe(findWrap());
      if (next) {
        if (self.iframe !== next) {
          self.iframe = next;
          self.syncDanmakuInset();
        }
        self.tryAutofull();
      } else {
        // MacPlayer 可能已写入但 iframe 尚未就绪：仍可先铺满父容器
        self.tryAutofull();
      }
      window.setTimeout(poll, next ? 2000 : 400);
    })();
  };

  function boot() {
    if (!findWrap()) {
      return;
    }
    var inst = new MacPlayWebFullscreen();
    inst.start();
    window.MacPlayWebFullscreen = inst;
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window, document);

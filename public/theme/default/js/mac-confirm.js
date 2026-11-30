// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function (window, $) {
  'use strict';
  window.MAC = window.MAC || {};
  MAC.Pop = MAC.Pop || {};

  var TOAST_MS = 2200;
  var TOAST_ICON_BASE = '/theme/default/images/mac-pop/';

  function inferToastType(message, explicit) {
    if (explicit === 'success' || explicit === 'error') return explicit;
    var m = String(message == null ? '' : message);
    if (/成功|已完成|已复制|已保存|Saved|success|ok[!！.]?$/i.test(m)) return 'success';
    return 'error';
  }

  /**
   * 状态 toast（对齐 login / gbook / comments 的 mac_pop_sheet）。
   * opts: { type:'success'|'error', message, autoCloseMs, hideOkButton, onClose }
   */
  MAC.Pop.StatusSheet = function (opts) {
    opts = opts || {};
    var message = opts.message == null ? '' : String(opts.message);
    if (!message) return;
    var type = opts.type === 'success' ? 'success' : 'error';
    var ms = typeof opts.autoCloseMs === 'number' && opts.autoCloseMs > 0 ? opts.autoCloseMs : TOAST_MS;

    var existing = document.querySelector('.mac_pop_sheet_overlay--toast');
    if (existing && existing.parentNode) existing.parentNode.removeChild(existing);

    var overlay = document.createElement('div');
    overlay.className = 'mac_pop_sheet_overlay mac_pop_sheet_overlay--status mac_pop_sheet_overlay--toast';
    overlay.setAttribute('role', 'presentation');
    overlay.innerHTML =
      '<div class="mac_pop_sheet_backdrop" tabindex="-1" aria-hidden="true"></div>' +
      '<div class="mac_pop_sheet_dialog mac_pop_sheet_dialog--status ' +
      (type === 'success' ? 'mac_pop_sheet_dialog--success' : 'mac_pop_sheet_dialog--error') +
      ' mac_pop_sheet_dialog--status-toast" role="status" aria-live="polite">' +
      '<div class="mac_pop_sheet_status_icon_wrap">' +
      '<img class="mac_pop_sheet_status_icon" src="' +
      TOAST_ICON_BASE +
      (type === 'success' ? 'status-success@2x.png' : 'status-fail@2x.png') +
      '" width="72" height="72" alt="" decoding="async">' +
      '</div>' +
      '<p class="mac_pop_sheet_status_msg"></p>' +
      '</div>';
    document.body.appendChild(overlay);
    var msgEl = overlay.querySelector('.mac_pop_sheet_status_msg');
    if (msgEl) msgEl.textContent = message;

    var closed = false;
    function remove() {
      if (closed) return;
      closed = true;
      window.clearTimeout(timer);
      if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
      if (typeof opts.onClose === 'function') opts.onClose();
    }
    var timer = window.setTimeout(remove, ms);
    overlay.addEventListener('click', remove);
  };

  /**
   * 轻提示。第二参可为 'success'|'error'，或 { type, duration/autoCloseMs }。
   * 未传类型时按文案粗判（含「成功」等 → success，否则 error）。
   */
  MAC.alert = function (message, typeOrOpts) {
    var type;
    var ms = TOAST_MS;
    if (typeof typeOrOpts === 'string') {
      type = typeOrOpts;
    } else if (typeOrOpts && typeof typeOrOpts === 'object') {
      type = typeOrOpts.type;
      if (typeof typeOrOpts.duration === 'number') ms = typeOrOpts.duration;
      if (typeof typeOrOpts.autoCloseMs === 'number') ms = typeOrOpts.autoCloseMs;
    }
    type = inferToastType(message, type);
    MAC.Pop.StatusSheet({
      type: type,
      message: message,
      hideOkButton: true,
      autoCloseMs: ms
    });
  };

  /** v10 兼容：MAC.Pop.Msg(width, height, msg, durationMs) */
  MAC.Pop.Msg = function (w, h, msg, duration) {
    var ms = typeof duration === 'number' && duration > 0 ? duration : 1600;
    MAC.alert(msg, { type: inferToastType(msg), duration: ms });
  };

  var popCache = {};

  MAC.Pop.Remove = function () {
    var nodes = document.querySelectorAll('.mac_pop_bg, .mac_pop');
    Array.prototype.forEach.call(nodes, function (el) {
      if (el && el.parentNode) el.parentNode.removeChild(el);
    });
  };

  MAC.Pop.Preload = function (url) {
    if (!url || popCache[url]) return;
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } })
      .then(function (r) { return r.ok ? r.text() : ''; })
      .then(function (html) { if (html) popCache[url] = html; })
      .catch(function () {});
  };

  MAC.Pop.Show = function (w, h, title, url, callback) {
    MAC.Pop.Remove();
    var isLogin = /\/user\/ajax_login/i.test(String(url || ''));
    var bg = document.createElement('div');
    bg.className = isLogin ? 'mac_pop_bg mac_pop_bg_login' : 'mac_pop_bg';
    var box = document.createElement('div');
    box.className = isLogin ? 'mac_pop mac_pop_login' : 'mac_pop mac_pop--html';
    if (!isLogin) box.style.width = (w || 400) + 'px';
    box.innerHTML =
      '<div class="pop_top"><h2></h2><span class="pop_close" role="button" tabindex="0" aria-label="' + _L('string_close', '关闭') + '"></span></div>' +
      '<div class="pop_content"></div>';
    var h2 = box.querySelector('.pop_top h2');
    if (h2) h2.textContent = title || '';
    document.body.appendChild(bg);
    document.body.appendChild(box);
    function close() { MAC.Pop.Remove(); }
    bg.addEventListener('click', close);
    var closer = box.querySelector('.pop_close');
    if (closer) closer.addEventListener('click', close);
    function paint(html) {
      var content = box.querySelector('.pop_content');
      if (!content) return;
      content.innerHTML = html || '';
      var scripts = content.querySelectorAll('script');
      Array.prototype.forEach.call(scripts, function (old) {
        var s = document.createElement('script');
        if (old.src) {
          s.src = old.src;
        } else {
          s.text = old.textContent;
        }
        old.parentNode.replaceChild(s, old);
      });
      // ：会员布局的 user-head-early.css 照 v10 有 `.mac_pop{display:none}`，内容就绪后要显式显示（v10 user-home-stack.js 的 show()/fadeIn()）
      box.style.display = 'block';
      if (typeof callback === 'function') callback(html);
    }
    if (popCache[url]) {
      paint(popCache[url]);
      return;
    }
    fetch(url, { credentials: 'same-origin', headers: { Accept: 'text/html' } })
      .then(function (r) {
        if (!r.ok) return Promise.reject();
        // v10 片段接口（如 `user/ajax_upgrade`）返回 HTML 的 JSON 字符串，取其值。
        if (/json/i.test(r.headers.get('Content-Type') || '')) {
          return r.json().then(function (v) { return typeof v === 'string' ? v : Promise.reject(); });
        }
        return r.text();
      })
      .then(function (html) {
        popCache[url] = html;
        paint(html);
      })
      .catch(function () {
        MAC.Pop.Remove();
        window.location.href = (window.macPath || String)('/user/login');
      });
  };

  if (!$ || !$.fn) return;

  MAC.confirm = function (message, onConfirm, onCancel, options) {
    options = options || {};
    var msg = message == null ? '' : String(message);
    // ：按钮文案走语言包（MAC.GetLang 由 lang-switch.js 提供），没有语言包时回退旧的中/英二选一。
    var langText = function (key, zh, en) {
      var s = typeof MAC.GetLang === 'function' ? MAC.GetLang(key) : '';
      return s || (window.lang == 1 ? en : zh);
    };
    var okText = options.okText || langText('string_mac_status_ok', '确定', 'Confirm');
    var cancelText = options.cancelText || langText('string_cancel', '取消', 'Cancel');

    $('.mac_confirm_overlay').remove();

    var html =
      '<div class="mac_confirm_overlay">' +
      '  <div class="mac_confirm_dialog" role="dialog" aria-modal="true">' +
      '    <button type="button" class="mac_confirm_close"><span aria-hidden="true">&times;</span></button>' +
      '    <div class="mac_confirm_icon" aria-hidden="true">!</div>' +
      '    <div class="mac_confirm_message"></div>' +
      '    <div class="mac_confirm_actions">' +
      '      <button type="button" class="mac_confirm_btn mac_confirm_btn_cancel"></button>' +
      '      <button type="button" class="mac_confirm_btn mac_confirm_btn_ok"></button>' +
      '    </div>' +
      '  </div>' +
      '</div>';
    $('body').append(html);

    var $overlay = $('.mac_confirm_overlay').last();
    (function () {
      var el = $overlay.get(0);
      if (!el) return;
      function applyConfirmZ() {
        if (!el || !el.parentNode) return;
        var zb = 2147483000;
        if (typeof MAC.nextOverlayZBase === 'function') {
          zb = MAC.nextOverlayZBase({ exclude: '.mac_confirm_overlay' });
        }
        if (typeof MAC.clampOverlayZAboveRecharge === 'function') {
          zb = MAC.clampOverlayZAboveRecharge(zb);
        }
        if (typeof MAC.bumpZAbovePopLayers === 'function') {
          zb = MAC.bumpZAbovePopLayers(zb);
        }
        if (typeof options.minZ === 'number' && !isNaN(options.minZ)) {
          zb = Math.max(zb, options.minZ);
        }
        if (typeof MAC.setZIndexImportant === 'function') {
          MAC.setZIndexImportant(el, zb);
        } else {
          el.style.setProperty('z-index', String(zb), 'important');
        }
      }
      applyConfirmZ();
      if (typeof requestAnimationFrame === 'function') {
        requestAnimationFrame(applyConfirmZ);
      }
    })();

    $overlay.find('.mac_confirm_message').text(msg);
    $overlay.find('.mac_confirm_btn_cancel').text(cancelText);
    $overlay.find('.mac_confirm_btn_ok').text(okText);
    var closeLbl =
      typeof MAC.GetLang === 'function' ? MAC.GetLang('string_close') : '';
    if (!closeLbl) closeLbl = window.lang == 1 ? 'Close' : _L('string_close', '关闭');
    $overlay.find('.mac_confirm_close').attr('aria-label', closeLbl).attr('title', closeLbl);

    var closed = false;
    function closeWith(result) {
      if (closed) return;
      closed = true;
      $overlay.remove();
      $(document).off('keydown.macConfirm');
      if (result) {
        if (typeof onConfirm === 'function') onConfirm();
      } else if (typeof onCancel === 'function') {
        onCancel();
      }
    }

    $overlay.on('click', '.mac_confirm_btn_ok', function () {
      closeWith(true);
    });
    $overlay.on('click', '.mac_confirm_btn_cancel', function () {
      closeWith(false);
    });
    $overlay.on('click', '.mac_confirm_close', function () {
      closeWith(false);
    });
    $overlay.on('click', function (e) {
      if (e.target === this) closeWith(false);
    });
    $(document)
      .off('keydown.macConfirm')
      .on('keydown.macConfirm', function (e) {
        if (!$overlay.length) return;
        if (e.key === 'Escape') {
          e.preventDefault();
          closeWith(false);
        } else if (e.key === 'Enter') {
          e.preventDefault();
          closeWith(true);
        }
      });
  };
})(window, window.jQuery);

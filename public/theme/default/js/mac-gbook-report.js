// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 播放页「报错」：对齐 v10 MAC.Gbook.Report —— 弹层预填描述，提交 POST /api/gbook。
 */
(function (window, document) {
  'use strict';
  window.MAC = window.MAC || {};
  MAC.Gbook = MAC.Gbook || {};

  var TOAST_MS = 2200;
  var OVERLAY_ID = 'mac-gbook-report-overlay';
  var busy = false;


  function cfg() {
    var el = document.getElementById('vod-play-gbook-config');
    var out = { login: false, verify: false, contentMaxLen: 500 };
    if (!el || !el.textContent) return out;
    try {
      var raw = JSON.parse(el.textContent);
      if (raw && typeof raw === 'object') {
        out.login = !!raw.login;
        out.verify = !!raw.verify;
        var n = parseInt(raw.content_max_len, 10);
        if (n > 0) out.contentMaxLen = n;
      }
    } catch (e) { /* ignore */ }
    return out;
  }

  function isLogin() {
    return !!(window.MAC && MAC.User && MAC.User.IsLogin === 1);
  }

  function guestName() {
    if (window.maccms && window.maccms.commentName) {
      return String(window.maccms.commentName);
    }
    try {
      var saved = window.localStorage ? window.localStorage.getItem('mac_comment_name') : '';
      if (saved) return String(saved);
    } catch (e) { /* ignore */ }
    return _L('user_guest', '游客');
  }

  function toast(message, type) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(message, type === 'success' ? 'success' : 'error');
      return;
    }
    var overlay = document.createElement('div');
    overlay.className = 'mac_pop_sheet_overlay mac_pop_sheet_overlay--status mac_pop_sheet_overlay--toast';
    overlay.setAttribute('role', 'presentation');
    overlay.innerHTML =
      '<div class="mac_pop_sheet_backdrop" tabindex="-1" aria-hidden="true"></div>' +
      '<div class="mac_pop_sheet_dialog mac_pop_sheet_dialog--status ' +
      (type === 'error' ? 'mac_pop_sheet_dialog--error' : 'mac_pop_sheet_dialog--success') +
      ' mac_pop_sheet_dialog--status-toast" role="status" aria-live="polite">' +
      '<div class="mac_pop_sheet_status_icon_wrap">' +
      '<img class="mac_pop_sheet_status_icon" src="/theme/default/images/mac-pop/' +
      (type === 'error' ? 'status-fail@2x.png' : 'status-success@2x.png') +
      '" width="72" height="72" alt="" decoding="async">' +
      '</div>' +
      '<p class="mac_pop_sheet_status_msg"></p>' +
      '</div>';
    document.body.appendChild(overlay);
    var msgEl = overlay.querySelector('.mac_pop_sheet_status_msg');
    if (msgEl) msgEl.textContent = String(message);
    var timer = window.setTimeout(remove, TOAST_MS);
    function remove() {
      window.clearTimeout(timer);
      if (overlay.parentNode) overlay.parentNode.removeChild(overlay);
    }
    overlay.addEventListener('click', remove);
  }

  function closeOverlay() {
    var el = document.getElementById(OVERLAY_ID);
    if (el && el.parentNode) el.parentNode.removeChild(el);
    document.removeEventListener('keydown', onEsc, true);
  }

  function onEsc(ev) {
    if (ev.key === 'Escape' || ev.key === 'Esc') {
      ev.preventDefault();
      closeOverlay();
    }
  }

  function loadCaptcha(form) {
    var img = form.querySelector('[data-gbook-report-captcha]');
    var idInput = form.querySelector('input[name="captcha_id"]');
    if (!img) return;
    window.fetch('/api/captcha', {
      credentials: 'same-origin',
      headers: { Accept: 'application/json' }
    }).then(function (response) {
      return response.json().catch(function () { return null; });
    }).then(function (body) {
      var data = body && body.status === 'ok' ? body.data : null;
      if (!data || !data.image) {
        img.removeAttribute('src');
        return;
      }
      img.src = data.image;
      if (idInput) idInput.value = data.captcha_id || '';
    }).catch(function () {
      img.removeAttribute('src');
    });
  }

  function apiPost(payload) {
    var headers = {
      'Content-Type': 'application/json',
      Accept: 'application/json'
    };
    var opts = {
      method: 'POST',
      credentials: 'same-origin',
      headers: headers,
      body: JSON.stringify(payload)
    };
    if (window.MacUserAuth && typeof window.MacUserAuth.apiFetch === 'function') {
      return window.MacUserAuth.apiFetch('/api/gbook', opts).then(function (response) {
        return response.json().catch(function () { return null; }).then(function (body) {
          return { ok: response.ok, body: body };
        });
      });
    }
    return window.fetch('/api/gbook', opts).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (body) {
        return { ok: response.ok, body: body };
      });
    });
  }

  function submit(form) {
    if (busy) return;
    var c = cfg();
    var textarea = form.querySelector('textarea[name="gbook_content"]');
    var content = textarea ? String(textarea.value).replace(/^\s+|\s+$/g, '') : '';
    if (!content) {
      toast(_L('js_dd847e9fb6', '请输入报错内容！'), 'error');
      return;
    }
    if (content.length > c.contentMaxLen) {
      content = content.slice(0, c.contentMaxLen);
      if (textarea) textarea.value = content;
    }

    var payload = { content: content, name: guestName() };

    if (c.verify) {
      var codeInput = form.querySelector('input[name="verify"]');
      var idInput = form.querySelector('input[name="captcha_id"]');
      var code = codeInput ? String(codeInput.value).replace(/^\s+|\s+$/g, '') : '';
      if (!code) {
        toast(_L('string_login_sryzm', '请输入验证码！'), 'error');
        return;
      }
      payload.captcha_code = code;
      payload.captcha_id = idInput ? idInput.value : '';
    }

    busy = true;
    var btn = form.querySelector('[data-gbook-report-submit]');
    if (btn) btn.disabled = true;

    apiPost(payload).then(function (result) {
      var body = result.body || {};
      if (result.ok && body.status === 'ok') {
        var pending = body.data ? parseInt(body.data.status, 10) === 0 : false;
        closeOverlay();
        toast(
          pending
            ? _L('js_159ce22eeb', '报错已提交，等待审核')
            : _L('js_1f9441a0d5', '报错提交成功'),
          'success'
        );
        return;
      }
      if (body && body.code === 'unauthenticated') {
        closeOverlay();
        if (window.MAC && MAC.User && typeof MAC.User.openLoginOrNavigate === 'function') {
          MAC.User.openLoginOrNavigate('/user/login');
        } else {
          window.location.href = (window.macPath || String)('/user/login');
        }
        return;
      }
      toast(body.message || _L('js_c79001e886', '提交失败，请稍后重试'), 'error');
      if (c.verify) loadCaptcha(form);
    }).catch(function () {
      toast(_L('js_8d2380ddc4', '网络异常，请稍后重试'), 'error');
      // ：请求可能已到服务端、验证码已被作废，网络异常同样换图
      if (c.verify) loadCaptcha(form);
    }).then(function () {
      busy = false;
      if (btn) btn.disabled = false;
    });
  }

  function openDialog(name) {
    var c = cfg();
    if (c.login && !isLogin()) {
      if (window.MAC && MAC.User && typeof MAC.User.openLoginOrNavigate === 'function') {
        MAC.User.openLoginOrNavigate('/user/login');
      } else {
        window.location.href = (window.macPath || String)('/user/login');
      }
      return;
    }

    closeOverlay();

    var text = String(name == null ? '' : name);
    if (text.length > c.contentMaxLen) {
      text = text.slice(0, c.contentMaxLen);
    }

    var overlay = document.createElement('div');
    overlay.id = OVERLAY_ID;
    overlay.className = 'mac-gbook-report-overlay';
    overlay.setAttribute('role', 'presentation');

    var captchaHtml = '';
    if (c.verify) {
      captchaHtml =
        '<div class="mac-gbook-report-captcha">' +
        '<label class="mac-gbook-report-label" for="mac-gbook-report-verify">' +
        _L('user_yanzhengma', '验证码') +
        '</label>' +
        '<div class="mac-gbook-report-captcha-row">' +
        '<input id="mac-gbook-report-verify" type="text" name="verify" class="mac-gbook-report-input" autocomplete="off" placeholder="' +
        _L('user_yanzhengma', '验证码') +
        '">' +
        '<img class="mac-gbook-report-captcha-img" data-gbook-report-captcha alt="" title="' +
        _L('string_pinglun_kan', '看不清楚? 换一张！') +
        '" width="120" height="44" decoding="async">' +
        '<input type="hidden" name="captcha_id" value="">' +
        '</div></div>';
    }

    overlay.innerHTML =
      '<div class="mac-gbook-report-backdrop" data-gbook-report-close tabindex="-1" aria-hidden="true"></div>' +
      '<div class="mac-gbook-report-dialog" role="dialog" aria-modal="true" aria-labelledby="mac-gbook-report-title">' +
      '<header class="mac-gbook-report-head">' +
      '<h2 class="mac-gbook-report-title" id="mac-gbook-report-title">' +
      _L('js_11a5b9dae9', '数据报错') +
      '</h2>' +
      '<button type="button" class="mac-gbook-report-close" data-gbook-report-close aria-label="' +
      _L('string_close', '关闭') +
      '">×</button>' +
      '</header>' +
      '<form class="mac-gbook-report-form" data-mac-gbook-report-form>' +
      '<label class="mac-gbook-report-label" for="mac-gbook-report-content">' +
      _L('js_254dd6d217', '问题描述') +
      '</label>' +
      '<textarea id="mac-gbook-report-content" name="gbook_content" class="mac-gbook-report-textarea" rows="4" required></textarea>' +
      '<div class="mac-gbook-report-meta">' +
      '<span>' +
      _L('string_gbook_hksr', '还可输入') +
      ' <em class="mac-gbook-report-remaining">' +
      String(c.contentMaxLen) +
      '</em> ' +
      _L('js_a95dbb0ea4', '字') +
      '</span></div>' +
      captchaHtml +
      '<div class="mac-gbook-report-actions">' +
      '<button type="button" class="mac-gbook-report-btn mac-gbook-report-btn--ghost" data-gbook-report-close>' +
      _L('string_cancel', '取消') +
      '</button>' +
      '<button type="submit" class="mac-gbook-report-btn" data-gbook-report-submit>' +
      _L('string_gbook_tjly', '提交留言') +
      '</button>' +
      '</div></form></div>';

    document.body.appendChild(overlay);
    document.addEventListener('keydown', onEsc, true);

    var form = overlay.querySelector('[data-mac-gbook-report-form]');
    var ta = form.querySelector('textarea[name="gbook_content"]');
    var remain = form.querySelector('.mac-gbook-report-remaining');
    ta.value = text;

    function syncRemain() {
      if (ta.value.length > c.contentMaxLen) {
        ta.value = ta.value.slice(0, c.contentMaxLen);
      }
      if (remain) remain.textContent = String(Math.max(0, c.contentMaxLen - ta.value.length));
    }
    syncRemain();
    ta.addEventListener('input', syncRemain);

    overlay.addEventListener('click', function (ev) {
      var tEl = ev.target;
      if (!tEl || !tEl.closest) return;
      if (tEl.closest('[data-gbook-report-close]')) {
        ev.preventDefault();
        closeOverlay();
        return;
      }
      if (tEl.closest('[data-gbook-report-captcha]')) {
        ev.preventDefault();
        loadCaptcha(form);
      }
    });

    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      submit(form);
    });

    if (c.verify) loadCaptcha(form);

    window.setTimeout(function () {
      ta.focus();
      try {
        ta.setSelectionRange(ta.value.length, ta.value.length);
      } catch (e) { /* ignore */ }
    }, 30);
  }

  /**
   * @param {string} name 预填正文（如「ID:1 -【名称：xxx】无法观看请检查修复」）
   * @param {number|string=} id 兼容 v10 第二参，v11 留言提交不使用
   */
  MAC.Gbook.Report = function (name, id) {
    openDialog(name);
  };

  document.addEventListener('click', function (ev) {
    var tEl = ev.target;
    if (!tEl || !tEl.closest) return;
    var btn = tEl.closest('[data-vod-play-report], a.report_click');
    if (!btn) return;
    // 仅处理播放条报错入口（有 data-vod-play-report 或带 data-report-msg）
    if (!btn.hasAttribute('data-vod-play-report') && !btn.hasAttribute('data-report-msg')) return;
    ev.preventDefault();
    openDialog(btn.getAttribute('data-report-msg') || '');
  });
})(window, document);

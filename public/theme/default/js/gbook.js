// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var TOAST_MS = 2200;
  
  var FALLBACK_MAX_LEN = 200;


  function formOf(el) {
    return el && el.closest ? el.closest('form.gbook_form') : null;
  }

  function maxLenOf(form) {
    var n = parseInt(form.getAttribute('data-max-len') || '', 10);
    return n > 0 ? n : FALLBACK_MAX_LEN;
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

  
  function toast(message, type) {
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
    overlay.querySelector('.mac_pop_sheet_status_msg').textContent = String(message);

    var timer = window.setTimeout(remove, TOAST_MS);
    function remove() {
      window.clearTimeout(timer);
      if (overlay.parentNode) {
        overlay.parentNode.removeChild(overlay);
      }
    }
    overlay.addEventListener('click', remove);
  }

  
  function loadCaptcha(form) {
    var img = form.querySelector('img[data-gbook-captcha]');
    var idInput = form.querySelector('input[name="captcha_id"]');
    if (!img) return;

    window.fetch('/api/captcha', {
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' }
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

  // ：服务端校验验证码读即作废（一次性，不论对错），提交失败后必须换新图并清空输入，否则再输原图答案也一直报错（v10 失败即 MAC.Verify.Refresh()）。
  function refreshCaptchaAfterFailure(form) {
    if (form.getAttribute('data-verify') !== '1') return;
    var codeInput = form.querySelector('input[name="verify"]');
    if (codeInput) codeInput.value = '';
    loadCaptcha(form);
  }

  function resetForm(form) {
    var textarea = form.querySelector('.gbook_content');
    if (textarea) textarea.value = '';
    var remain = form.querySelector('.gbook_remaining');
    if (remain) remain.textContent = String(maxLenOf(form));
    var zishu = form.querySelector('.is_zishu');
    if (zishu) zishu.textContent = '0';
    if (form.getAttribute('data-verify') === '1') loadCaptcha(form);
  }

  // ：「留言须登录」（表单 data-need-login="1"）时游客聚焦留言框即弹登录框（v10 public-home-stack.js:837）；
  // 提交收到 401 时同样弹框，并把已输入的内容存进 sessionStorage，登录成功整页刷新后填回。
  var DRAFT_KEY = 'mac_gbook_draft:' + ((window.location && window.location.pathname) || '');

  function isLoggedIn() {
    return !!(window.MAC && MAC.User && Number(MAC.User.IsLogin) === 1);
  }

  function popLogin() {
    if (window.MAC && MAC.User && typeof MAC.User.Login === 'function') {
      MAC.User.Login();
      return true;
    }
    return false;
  }

  function saveDraft(form) {
    var ta = form.querySelector('.gbook_content');
    try {
      if (ta && ta.value) window.sessionStorage.setItem(DRAFT_KEY, ta.value);
    } catch (e) {  }
  }

  function restoreDraft(form) {
    var ta = form.querySelector('.gbook_content');
    try {
      var draft = window.sessionStorage.getItem(DRAFT_KEY);
      if (draft === null) return;
      window.sessionStorage.removeItem(DRAFT_KEY);
      if (ta && !ta.value) ta.value = draft;
    } catch (e) {  }
  }

  function submitGbook(form, button) {
    var textarea = form.querySelector('.gbook_content');
    var content = textarea ? String(textarea.value).replace(/^\s+|\s+$/g, '') : '';
    if (!content) {
      toast(_L('js_c790e34f5c', '请输入留言内容！'), 'error');
      return;
    }

    var payload = {
      content: content,
      name: guestName()
    };

    var rid = parseInt(form.getAttribute('data-rid') || '', 10) || 0;
    if (rid > 0) payload.rid = rid;

    if (form.getAttribute('data-verify') === '1') {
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

    if (button.getAttribute('data-mac-gbook-busy') === '1') {
      return;
    }
    button.setAttribute('data-mac-gbook-busy', '1');

    var headers = { 'Content-Type': 'application/json', 'Accept': 'application/json' };
    // ：/api/* 只认 Bearer、不读 Cookie，已登录会员要带上 token，否则须登录时恒 401、不须登录时记成游客
    if (window.MAC && MAC.User && MAC.User.Token) headers.Authorization = 'Bearer ' + MAC.User.Token;
    window.fetch('/api/gbook', {
      method: 'POST',
      credentials: 'same-origin',
      headers: headers,
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return null; }).then(function (body) {
        return { ok: response.ok, status: response.status, body: body };
      });
    }).then(function (result) {
      var body = result.body || {};
      if (result.ok && body.status === 'ok') {
        var pending = body.data ? parseInt(body.data.status, 10) === 0 : false;
        toast(pending
          ? _L('js_8a93a4561a', '留言提交成功，等待审核')
          : _L('js_4d873c3b65', '留言提交成功'), 'success');
        resetForm(form);
        return;
      }
      if (result.status === 401 && popLogin()) {
        saveDraft(form);
        return;
      }
      toast(body.message || _L('js_c79001e886', '提交失败，请稍后重试'), 'error');
      refreshCaptchaAfterFailure(form);
    }).catch(function () {
      toast(_L('js_8d2380ddc4', '网络异常，请稍后重试'), 'error');
      refreshCaptchaAfterFailure(form);
    }).then(function () {
      button.removeAttribute('data-mac-gbook-busy');
    });
  }

  
  document.addEventListener('focusin', function (event) {
    var textarea = event.target;
    if (!textarea || !textarea.classList || !textarea.classList.contains('gbook_content')) return;
    var form = formOf(textarea);
    if (!form || form.getAttribute('data-need-login') !== '1' || isLoggedIn()) return;
    if (popLogin() && textarea.blur) textarea.blur();
  });

  document.addEventListener('input', function (event) {
    var textarea = event.target;
    if (!textarea || !textarea.classList || !textarea.classList.contains('gbook_content')) return;
    var form = formOf(textarea);
    if (!form) return;
    var max = maxLenOf(form);
    if (textarea.value.length > max) {
      textarea.value = textarea.value.slice(0, max);
    }
    var used = textarea.value.length;
    var remain = form.querySelector('.gbook_remaining');
    if (remain) remain.textContent = String(Math.max(0, max - used));
    var zishu = form.querySelector('.is_zishu');
    if (zishu) zishu.textContent = String(used);
  });

  
  document.addEventListener('click', function (event) {
    var img = event.target.closest ? event.target.closest('img[data-gbook-captcha]') : null;
    if (!img) return;
    var form = formOf(img);
    if (form) loadCaptcha(form);
  });

  
  document.addEventListener('click', function (event) {
    var button = event.target.closest ? event.target.closest('input.gbook_submit') : null;
    if (!button) return;
    var form = formOf(button);
    if (!form) return;
    submitGbook(form, button);
  });

  
  document.addEventListener('DOMContentLoaded', function () {
    var gbookForm = document.querySelector('form.gbook_form');
    if (gbookForm) restoreDraft(gbookForm);
    var form = document.querySelector('form.gbook_form[data-verify="1"]');
    if (form) loadCaptcha(form);
  });
})();

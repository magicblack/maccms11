/**
 * kanju 主题 · 登录外表单（留言 / 资料 / 头像 / 绑定）
 * 走 __kanjuBearer + kanjuToast，不依赖 default 主题 MacUserAuth。
 */
(function () {
  'use strict';

  function toast(msg) {
    if (typeof window.kanjuToast === 'function') {
      window.kanjuToast(msg);
      return;
    }
    try { console.log('[kanju-form]', msg); } catch (e) {}
  }

  function formT(key, fallback) {
    if (window.__kanjuLabel) return window.__kanjuLabel(key, fallback);
    if (window.__kanjuT) {
      var v = window.__kanjuT(key);
      if (v && v !== key) return v;
    }
    return fallback || key;
  }

  function bearerHeaders(extra) {
    var h = Object.assign({ Accept: 'application/json' }, extra || {});
    if (window.__kanjuBearer) {
      h.Authorization = 'Bearer ' + window.__kanjuBearer;
    }
    return h;
  }

  function show(el, msg) {
    if (!el) return;
    el.hidden = !msg;
    el.textContent = msg || '';
  }

  function apiJson(url, opts) {
    opts = opts || {};
    opts.credentials = 'same-origin';
    opts.headers = bearerHeaders(opts.headers);
    return fetch(url, opts).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (body) {
        return { ok: r.ok, status: r.status, body: body };
      });
    });
  }

  /* ---------- 留言本 ---------- */
  function initGbook(root) {
    var form = (root || document).querySelector('[data-k-gbook-form]');
    if (!form || form.getAttribute('data-k-bound') === '1') return;
    form.setAttribute('data-k-bound', '1');

    var ta = form.querySelector('.gbook_content');
    var remain = form.querySelector('.gbook_remaining');
    var maxLen = parseInt(form.getAttribute('data-max-len') || '200', 10) || 200;
    var err = form.querySelector('[data-k-gbook-err]');
    var btn = form.querySelector('[data-k-gbook-submit], .gbook_submit');

    function refreshRemain() {
      if (!ta || !remain) return;
      var left = Math.max(0, maxLen - String(ta.value || '').length);
      remain.textContent = String(left);
    }
    if (ta) {
      ta.addEventListener('input', refreshRemain);
      refreshRemain();
    }

    function loadCaptcha() {
      if (form.getAttribute('data-verify') !== '1') return;
      var img = form.querySelector('img[data-gbook-captcha]');
      var idInput = form.querySelector('input[name="captcha_id"]');
      if (!img) return;
      fetch('/api/captcha', { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return null; }); })
        .then(function (body) {
          var data = body && body.status === 'ok' ? body.data : null;
          if (!data || !data.image) { img.removeAttribute('src'); return; }
          img.src = data.image;
          if (idInput) idInput.value = data.captcha_id || '';
        })
        .catch(function () { img.removeAttribute('src'); });
    }
    loadCaptcha();
    var capImg = form.querySelector('img[data-gbook-captcha]');
    if (capImg) capImg.addEventListener('click', loadCaptcha);

    function submit() {
      show(err, '');
      if (form.getAttribute('data-need-login') === '1' && !window.__kanjuBearer) {
        var loginBtn = document.querySelector('[data-k-login]');
        if (loginBtn) loginBtn.click();
        else toast(formT('login_required', '请先登录'));
        return;
      }
      var content = ta ? String(ta.value || '').trim() : '';
      if (!content) {
        show(err, formT('gbook_need_content', '请先填写留言内容'));
        if (ta) ta.focus();
        return;
      }
      if (content.length > maxLen) {
        show(err, formT('gbook_too_long', '超出字数限制'));
        return;
      }
      var payload = {
        content: content,
        rid: parseInt(form.getAttribute('data-rid') || '0', 10) || 0
      };
      if (form.getAttribute('data-verify') === '1') {
        var v = form.querySelector('input[name="verify"]');
        var cid = form.querySelector('input[name="captcha_id"]');
        // 服务端（GbookService::store）读 captcha_code；`verify` 是 v10 表单字段名，
        // 直接提交会被 /api/gbook 的白名单判 validation_failed。
        payload.captcha_code = v ? String(v.value || '').trim() : '';
        payload.captcha_id = cid ? String(cid.value || '') : '';
      }
      if (!window.MacDebounce.lock(form)) return;
      if (btn) btn.disabled = true;
      apiJson('/api/gbook', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
      }).then(function (r) {
        if (r.ok && r.body && r.body.status === 'ok') {
          // 成功后 600ms 整页刷新：保持锁定，避免刷新前重复提交
          toast(formT('gbook_ok', '留言已提交'));
          if (ta) ta.value = '';
          refreshRemain();
          loadCaptcha();
          window.setTimeout(function () { window.location.reload(); }, 600);
          return;
        }
        window.MacDebounce.unlock(form);
        if (btn) btn.disabled = false;
        var msg = (r.body && (r.body.message || (r.body.error && r.body.error.message))) || formT('gbook_fail', '提交失败');
        show(err, msg);
        toast(msg);
        loadCaptcha();
      }).catch(function () {
        window.MacDebounce.unlock(form);
        if (btn) btn.disabled = false;
        show(err, formT('net_error', '网络错误'));
      });
    }

    if (btn) btn.addEventListener('click', function (e) { e.preventDefault(); submit(); });
    form.addEventListener('submit', function (e) { e.preventDefault(); submit(); });
  }

  /* ---------- 资料 ---------- */
  function initProfile(root) {
    var form = (root || document).querySelector('[data-k-profile-form]');
    if (!form || form.getAttribute('data-k-bound') === '1') return;
    form.setAttribute('data-k-bound', '1');

    var err = form.querySelector('[data-k-profile-err]');
    var ok = form.querySelector('[data-k-profile-ok]');
    var toggle = form.querySelector('[data-k-pwd-toggle], #pwdToggle');
    var pwdBox = form.querySelector('#pwdFields');
    if (toggle && pwdBox) {
      toggle.addEventListener('click', function () {
        pwdBox.hidden = !pwdBox.hidden;
      });
    }

    var save = form.querySelector('[data-k-profile-save], #btn_submit');
    if (!save) return;
    save.addEventListener('click', function (e) {
      e.preventDefault();
      show(err, '');
      show(ok, '');
      if (!window.__kanjuBearer) {
        toast(formT('login_required', '请先登录'));
        return;
      }
      var nick = form.querySelector('[name="nick_name"]');
      var qq = form.querySelector('[name="qq"]');
      var profile = {};
      if (nick) profile.nick_name = String(nick.value || '').trim();
      if (qq) {
        profile.qq = String(qq.value || '').trim();
        if (profile.qq && !/^\d{5,15}$/.test(profile.qq)) {
          show(err, formT('profile_qq_bad', 'QQ号须为5到15位数字'));
          qq.focus();
          return;
        }
      }
      var question = form.querySelector('[name="user_question"]');
      var answer = form.querySelector('[name="user_answer"]');
      if (question && answer && String(answer.value || '').trim()) {
        if (!String(question.value || '').trim()) {
          show(err, formT('profile_q_need', '请填写密保问题'));
          question.focus();
          return;
        }
        profile.question = String(question.value).trim();
        profile.answer = String(answer.value).trim();
      }

      var oldPwd = form.querySelector('[name="user_pwd"]');
      var newPwd = form.querySelector('[name="user_pwd1"]');
      var newPwd2 = form.querySelector('[name="user_pwd2"]');
      var wantPwd = oldPwd && newPwd && (String(oldPwd.value) || String(newPwd.value));

      save.disabled = true;
      apiJson('/api/user/profile', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(profile)
      }).then(function (r) {
        if (!(r.ok && r.body && r.body.status === 'ok')) {
          save.disabled = false;
          var msg = (r.body && r.body.message) || formT('profile_save_fail', '保存失败');
          show(err, msg);
          toast(msg);
          return null;
        }
        if (!wantPwd) {
          save.disabled = false;
          show(ok, formT('profile_save_ok', '保存成功'));
          toast(formT('profile_save_ok', '保存成功'));
          return null;
        }
        if (String(newPwd.value) !== String(newPwd2.value)) {
          save.disabled = false;
          show(err, formT('profile_pwd_mismatch', '两次输入密码不一致'));
          return null;
        }
        return apiJson('/api/user/password', {
          method: 'PUT',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            old_password: String(oldPwd.value),
            new_password: String(newPwd.value)
          })
        }).then(function (pr) {
          save.disabled = false;
          if (pr.ok && pr.body && pr.body.status === 'ok') {
            show(ok, formT('profile_pwd_updated', '资料与密码已更新'));
            toast(formT('profile_pwd_updated', '资料与密码已更新'));
            oldPwd.value = '';
            newPwd.value = '';
            newPwd2.value = '';
          } else {
            show(err, (pr.body && pr.body.message) || formT('profile_pwd_fail', '密码修改失败'));
          }
        });
      }).catch(function () {
        save.disabled = false;
        show(err, formT('net_error', '网络错误'));
      });
    });
  }

  /* ---------- 头像 ---------- */
  function initPortrait(root) {
    var page = (root || document).querySelector('[data-k-portrait-page]');
    if (!page || page.getAttribute('data-k-bound') === '1') return;
    page.setAttribute('data-k-bound', '1');
    var tip = page.querySelector('#macPortraitTip');
    var img = page.querySelector('#macPortraitPreview');
    var submit = page.querySelector('#macPortraitSubmit');
    var file = page.querySelector('#macPortraitFile');
    var remove = page.querySelector('#macPortraitRemove');
    if (!submit || !file) return;

    function done(r, fallback) {
      if (r && r.ok && r.body && r.body.status === 'ok') {
        var url = (r.body.data && r.body.data.portrait) || '';
        if (img && url) img.src = url;
        show(tip, '');
        toast(formT('portrait_ok', '头像已更新'));
        return;
      }
      var msg = (r && r.body && r.body.message) || fallback;
      show(tip, msg);
      toast(msg);
    }

    submit.addEventListener('click', function () {
      if (!window.__kanjuBearer) { toast(formT('login_required', '请先登录')); return; }
      if (!file.files || !file.files[0]) { file.click(); return; }
      var fd = new FormData();
      fd.append('file', file.files[0]);
      submit.disabled = true;
      fetch('/api/user/portrait', {
        method: 'POST',
        credentials: 'same-origin',
        headers: bearerHeaders(),
        body: fd
      }).then(function (r) {
        return r.json().catch(function () { return null; }).then(function (body) {
          return { ok: r.ok, body: body };
        });
      }).then(function (r) {
        submit.disabled = false;
        done(r, formT('portrait_upload_fail', '上传失败'));
      }).catch(function () {
        submit.disabled = false;
        show(tip, formT('net_error', '网络错误'));
      });
    });

    if (remove) {
      remove.addEventListener('click', function () {
        if (!window.__kanjuBearer) { toast(formT('login_required', '请先登录')); return; }
        if (!window.MacDebounce.lock(remove)) return;
        apiJson('/api/user/portrait', { method: 'DELETE' }).then(function (r) {
          window.MacDebounce.unlock(remove);
          done(r, formT('portrait_del_fail', '删除失败'));
        }).catch(function () {
          window.MacDebounce.unlock(remove);
          show(tip, formT('net_error', '网络错误'));
        });
      });
    }
  }

  /* ---------- 绑定 ---------- */
  function initBind(root) {
    var box = (root || document).querySelector('[data-k-bind-root]');
    if (!box || box.getAttribute('data-k-bound') === '1') return;
    box.setAttribute('data-k-bound', '1');
    if (box.getAttribute('data-readonly') === '1') return;
    var form = box.querySelector('[data-k-bind-form]');
    var err = box.querySelector('[data-k-bind-err]');
    var send = box.querySelector('[data-k-bind-send], #btn_bind_send');
    var submit = box.querySelector('[data-k-bind-submit], #btn_submit');
    if (!form) return;

    function channel() {
      var ac = form.querySelector('[name="ac"]');
      return ac && ac.value === 'phone' ? 'phone' : 'email';
    }

    if (send) {
      send.addEventListener('click', function () {
        show(err, '');
        if (!window.__kanjuBearer) { toast(formT('login_required', '请先登录')); return; }
        var to = form.querySelector('[name="to"]');
        var target = to ? String(to.value || '').trim() : '';
        if (!target) {
          show(err, formT('bind_need_target', '请先填写绑定账号'));
          return;
        }
        send.disabled = true;
        apiJson(box.getAttribute('data-url-bindmsg') || '/api/user/bind/send-code', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ channel: channel(), target: target })
        }).then(function (r) {
          send.disabled = false;
          if (r.ok && r.body && r.body.status === 'ok') {
            toast(formT('bind_code_sent', '验证码已发送'));
          } else {
            show(err, (r.body && r.body.message) || formT('bind_send_fail', '发送失败'));
          }
        }).catch(function () {
          send.disabled = false;
          show(err, formT('net_error', '网络错误'));
        });
      });
    }

    if (submit) {
      submit.addEventListener('click', function (e) {
        e.preventDefault();
        show(err, '');
        if (!window.__kanjuBearer) { toast(formT('login_required', '请先登录')); return; }
        var to = form.querySelector('[name="to"]');
        var code = form.querySelector('[name="code"]');
        var pwd = form.querySelector('[name="user_pwd"]');
        var payload = {
          channel: channel(),
          target: to ? String(to.value || '').trim() : '',
          code: code ? String(code.value || '').trim() : '',
          password: pwd ? String(pwd.value || '') : ''
        };
        if (!payload.target || !payload.code || !payload.password) {
          show(err, formT('bind_need_all', '请完整填写绑定信息'));
          return;
        }
        submit.disabled = true;
        apiJson(box.getAttribute('data-url-bind') || '/api/user/bind', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(payload)
        }).then(function (r) {
          submit.disabled = false;
          if (r.ok && r.body && r.body.status === 'ok') {
            toast(formT('bind_ok', '绑定成功'));
            window.location.href = box.getAttribute('data-url-info') || '/user/info';
          } else {
            show(err, (r.body && r.body.message) || formT('bind_fail', '绑定失败'));
          }
        }).catch(function () {
          submit.disabled = false;
          show(err, formT('net_error', '网络错误'));
        });
      });
    }
  }

  function boot(scope) {
    initGbook(scope);
    initProfile(scope);
    initPortrait(scope);
    initBind(scope);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () { boot(document); });
  } else {
    boot(document);
  }
  document.body.addEventListener('htmx:afterSwap', function (ev) {
    boot(ev && ev.target ? ev.target : document);
  });
})();

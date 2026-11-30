// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  // 防连点（上传 / 提交 / 支付）：公共模块 /static/js/mac-debounce.js，由 base.twig 先于本文件引入
  var D = window.MacDebounce;


  function toast(msg) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(msg);
    }
  }

  function apiMessage(r, fallback) {
    if (r && r.body && r.body.message) {
      return String(r.body.message);
    }
    return fallback;
  }

  function bindPwdToggle() {
    var toggle = document.getElementById('pwdToggle');
    var fields = document.getElementById('pwdFields');
    if (!toggle || !fields) {
      return;
    }
    toggle.addEventListener('click', function () {
      var open = !fields.classList.contains('show');
      fields.classList.toggle('show', open);
      toggle.classList.toggle('open', open);
    });
    fields.querySelectorAll('.auth-pwd-eye').forEach(function (eye) {
      eye.addEventListener('click', function () {
        var sel = eye.getAttribute('data-target');
        var input = sel ? document.querySelector(sel) : eye.parentNode.querySelector('input');
        if (!input) {
          return;
        }
        var isPwd = input.getAttribute('type') === 'password';
        input.setAttribute('type', isPwd ? 'text' : 'password');
        eye.classList.toggle('is-open', isPwd);
      });
    });
  }

  bindPwdToggle();

  var Auth = window.MacUserAuth;
  if (!Auth) {
    return;
  }

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('#btn_submit') : null;
    if (!btn) {
      return;
    }
    var form = btn.closest('form#fm');
    if (!form || form.getAttribute('action') !== '/api/user/profile') {
      return;
    }
    e.preventDefault();

    var nick = form.querySelector('[name="nick_name"]');
    var qq = form.querySelector('[name="qq"]');
    var profile = {};
    if (nick) {
      profile.nick_name = String(nick.value || '').trim();
    }
    if (qq) {
      profile.qq = String(qq.value || '').trim();
      if (profile.qq && !/^\d{5,15}$/.test(profile.qq)) {
        toast(_L('js_04147cd218', 'QQ号须为5到15位数字'));
        qq.focus();
        return;
      }
    }

    // ：密保问答成对提交；答案留空表示不修改密保（答案不回显）。
    var question = form.querySelector('[name="user_question"]');
    var answer = form.querySelector('[name="user_answer"]');
    if (question && answer && String(answer.value || '').trim()) {
      if (!String(question.value || '').trim()) {
        toast(_L('js_c993fa9579', '请填写密保问题'));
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
    if (!D.lock(btn)) return;

    var chain = Auth.apiJson('/api/user/profile', {
      method: 'PUT',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(profile)
    });

    chain.then(function (r) {
      if (!(r.ok && r.body && r.body.status === 'ok')) {
        D.unlock(btn);
        toast(apiMessage(r, _L('string_mac_save_fail', '保存失败')));
        return null;
      }
      if (!wantPwd) {
        D.unlock(btn);
        toast(_L('saved_successfully', '保存成功'));
        return null;
      }
      if (String(newPwd.value) !== String(newPwd2.value)) {
        D.unlock(btn);
        toast(_L('string_login_mmbyz', '两次输入密码不一致'));
        return null;
      }
      return Auth.apiJson('/api/user/password', {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          old_password: String(oldPwd.value),
          new_password: String(newPwd.value)
        })
      }).then(function (pr) {
        if (pr.ok && pr.body && pr.body.status === 'ok') {
          toast(_L('js_1497b74e46', '资料与密码已更新，请重新登录'));
          Auth.clearToken();
          // ：先提示再延迟跳转（同 #1266 卡密、签到、积分商城），同步跳转会让提示随页面卸载消失。
          window.setTimeout(function () { window.location.href = (window.macPath || String)('/user/login'); }, 900);
          return;
        }
        D.unlock(btn);
        toast(apiMessage(pr, _L('js_e0cd5c2131', '密码修改失败')));
      });
    }).catch(function () {
      D.unlock(btn);
      toast(_L('js_44ed625b19', '网络异常'));
    });
  });
})();

// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  // 防连点（上传 / 提交 / 支付）：公共模块 /static/js/mac-debounce.js，由 base.twig 先于本文件引入
  var D = window.MacDebounce;

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === "function") { MAC.alert(msg); }
  }

  function channelOf(root) {
    var ac = root.querySelector('input[name="ac"]');
    var v = ac ? ac.value : 'email';
    return v === 'phone' ? 'phone' : 'email';
  }

  function bindRoot() {
    return document.getElementById('userBindRoot');
  }

  function unbindRoot() {
    return document.getElementById('userUnbindRoot') || document.querySelector('[data-url-unbind]');
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;

    var sendBtn = t.closest('#btn_bind_send');
    if (sendBtn) {
      e.preventDefault();
      var root = bindRoot();
      if (!root || root.getAttribute('data-readonly') === '1') return;
      var to = (root.querySelector('input[name="to"]') || {}).value || '';
      to = String(to).trim();
      if (!to) { toast(_L('js_b3a92fbc80', '请填写绑定账号')); return; }
      var channel = channelOf(root);
      sendBtn.disabled = true;
      Auth.apiJson('/api/user/bind/send-code', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ channel: channel, target: to })
      }).then(function (r) {
        toast((r.body && r.body.message) || (r.ok ? _L('js_4d7fb50d47', '验证码已发送') : _L('js_9ca6a3440e', '发送失败')));
        if (!r.ok) sendBtn.disabled = false;
        else {
          var left = 60;
          var timer = setInterval(function () {
            left -= 1;
            sendBtn.value = _L('js_resend_n', '重新发送({n})', {n: left});
            if (left <= 0) {
              clearInterval(timer);
              sendBtn.disabled = false;
              sendBtn.value = _L('get_verification_code', '获取验证码');
            }
          }, 1000);
        }
      }).catch(function () { sendBtn.disabled = false; toast(_L('js_44ed625b19', '网络异常')); });
      return;
    }

    var submit = t.closest('#btn_submit');
    if (submit && bindRoot() && bindRoot().contains(submit)) {
      e.preventDefault();
      var br = bindRoot();
      var target = String((br.querySelector('input[name="to"]') || {}).value || '').trim();
      var code = String((br.querySelector('input[name="code"]') || {}).value || '').trim();
      var password = String((br.querySelector('input[name="user_pwd"]') || {}).value || '');
      if (!target || !code || !password) { toast(_L('js_c10a6c00ab', '请填写完整')); return; }
      if (!D.lock(submit)) return;
      Auth.apiJson('/api/user/bind', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          channel: channelOf(br),
          target: target,
          code: code,
          password: password
        })
      }).then(function (r) {
        if (r.ok && r.body && r.body.status === 'ok') {
          toast(_L('js_1974fe5349', '绑定成功'));
          // ：先提示再延迟跳转（同 #1266 卡密、签到、积分商城），同步跳转会让提示随页面卸载消失。
          window.setTimeout(function () { window.location.href = (window.macPath || String)(br.getAttribute('data-url-info') || '/user/info'); }, 900);
          return;
        }
        D.unlock(submit);
        toast((r.body && r.body.message) || _L('js_76be598fd3', '绑定失败'));
      }).catch(function () { D.unlock(submit); toast(_L('js_44ed625b19', '网络异常')); });
      return;
    }

    if (submit && unbindRoot() && unbindRoot().contains(submit)) {
      e.preventDefault();
      var ur = unbindRoot();
      var ch = (ur.querySelector('input[name="ac"]') || {}).value || 'email';
      ch = ch === 'phone' ? 'phone' : 'email';
      var pwd = String((ur.querySelector('input[name="user_pwd"]') || {}).value || '');
      if (!pwd) { toast(_L('user_place_current_pwd', '请输入当前密码')); return; }
      if (!D.lock(submit)) return;
      Auth.apiJson('/api/user/unbind', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ channel: ch, password: pwd })
      }).then(function (r) {
        if (r.ok && r.body && r.body.status === 'ok') {
          toast(_L('js_1c4385b583', '解绑成功'));
          // ：先提示再延迟跳转（同 #1266 卡密、签到、积分商城），同步跳转会让提示随页面卸载消失。
          window.setTimeout(function () { window.location.href = (window.macPath || String)(ur.getAttribute('data-url-info') || '/user/info'); }, 900);
          return;
        }
        D.unlock(submit);
        toast((r.body && r.body.message) || _L('js_913643d07c', '解绑失败'));
      }).catch(function () { D.unlock(submit); toast(_L('js_44ed625b19', '网络异常')); });
    }
  });

  
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a.btn_unbind') : null;
    if (!a) return;
    e.preventDefault();
    var ac = a.getAttribute('ac') || 'email';
    window.location.href = (window.macPath || String)('/user/unbind?ac=') + encodeURIComponent(ac);
  });
})();

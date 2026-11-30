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

  function toast(msg, ok) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(msg, ok ? 'success' : 'error');
      return;
    }
    if (window.MAC && MAC.Pop && typeof MAC.Pop.Msg === 'function') {
      MAC.Pop.Msg(100, 20, msg, 1600);
      return;
    }
  }

  // ：签到 / 领取成功后先用响应里的 balance_after 更新顶部金币（v10 user-checkin.js 同处刷新），再照旧刷新页面
  function setHeroBalance(body) {
    var data = body && body.data;
    if (!data || typeof data.balance_after !== 'number') return;
    var el = document.querySelector('#mac-user-checkin-hero .uc-hero__num');
    if (el) el.textContent = String(data.balance_after);
  }

  // ：游客也能打开本页，要登录的操作点了先引导登录（登录弹窗，没有就跳登录页）
  function promptLogin() {
    if (window.MAC && MAC.User && typeof MAC.User.Login === 'function') {
      MAC.User.Login();
      return;
    }
    window.location.href = (window.macPath || String)('/user/login');
  }

  function toastThenReload(msg) {
    toast(msg, true);
    window.setTimeout(function () {
      window.location.reload();
    }, 900);
  }

  function onCheckin() {
    var btn = document.getElementById('mac-checkin-cta-btn');
    if (!btn || btn.disabled) return;
    btn.disabled = true;
    Auth.apiJson('/api/sign/checkin', { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' })
      .then(function (r) {
        if (r.ok && r.body && r.body.status === 'ok') {
          setHeroBalance(r.body);
          toastThenReload(_L('js_fd44c8c5b3', '签到成功'));
          return;
        }
        btn.disabled = false;
        toast((r.body && r.body.message) || _L('js_6c577e1603', '签到失败'));
      })
      .catch(function () {
        btn.disabled = false;
        toast(_L('js_44ed625b19', '网络异常'));
      });
  }

  function onClaim(id, btn) {
    if (!id) return;
    if (btn && !D.lock(btn)) return;
    Auth.apiJson('/api/sign/milestones/' + encodeURIComponent(id) + '/claim', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: '{}'
    }).then(function (r) {
      if (r.ok && r.body && r.body.status === 'ok') {
        setHeroBalance(r.body);
        toastThenReload(_L('string_coupon_receive_ok', '领取成功'));
        return;
      }
      D.unlock(btn);
      toast((r.body && r.body.message) || _L('string_coupon_receive_fail', '领取失败'));
    }).catch(function () { D.unlock(btn); toast(_L('js_44ed625b19', '网络异常')); });
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || !t.closest) return;
    if (t.closest('#mac-checkin-cta-login')) {
      e.preventDefault();
      promptLogin();
      return;
    }
    if (t.closest('#mac-checkin-cta-btn')) {
      e.preventDefault();
      onCheckin();
      return;
    }
    var claim = t.closest('.uc-mile__claim');
    if (claim) {
      e.preventDefault();
      onClaim(claim.getAttribute('data-milestone-id'), claim);
    }
  });
})();

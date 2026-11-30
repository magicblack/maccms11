// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  function toast(msg) {
    if (window.MAC && typeof MAC.alert === "function") { MAC.alert(msg); }
  }

  // 防连点（上传 / 提交 / 支付）：公共模块 /static/js/mac-debounce.js，由 base.twig 先于本文件引入
  var D = window.MacDebounce;

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('#btn_card_redeem, [data-card-redeem]') : null;
    if (!btn) return;
    e.preventDefault();
    var root = document.querySelector('[data-mac-user-cards]') || document;
    var no = root.querySelector('[name="card_no"], [name="no"]');
    var pwd = root.querySelector('[name="card_pwd"], [name="password"]');
    var n = no ? String(no.value || '').trim() : '';
    var p = pwd ? String(pwd.value || '').trim() : '';
    if (!n || !p) { toast(_L('js_2a251fb106', '请输入卡号和密码')); return; }
    if (!D.lock(btn)) return;

    Auth.apiJson('/api/trade/cards/redeem', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ no: n, password: p })
    }).then(function (r) {
      if (r.ok && r.body && r.body.status === 'ok') {
        // ：提示带上到账积分（v10「充值成功，增加积分【N】」），先显示再刷新（同签到/积分商城），否则提示被刷新吞掉。
        var pts = r.body.data && r.body.data.points != null ? r.body.data.points : 0;
        toast(_L('card_redeem_ok', '充值成功，增加积分【{points}】', { points: pts }));
        window.setTimeout(function () { window.location.reload(); }, 900);
        return;
      }
      D.unlock(btn);
      toast((r.body && r.body.message) || _L('mall_exchange_fail', '兑换失败'));
    }).catch(function () { D.unlock(btn); toast(_L('js_44ed625b19', '网络异常')); });
  });
})();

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
    var btn = e.target && e.target.closest ? e.target.closest('#btn_submit') : null;
    if (!btn) return;
    var form = btn.closest('#fm');
    var root = document.getElementById('mac-user-cash-root');
    if (!form || !root || !root.contains(form)) return;
    e.preventDefault();

    var bankName = String((form.querySelector('[name="cash_bank_name"]') || {}).value || '').trim();
    var bankNo = String((form.querySelector('[name="cash_bank_no"]') || {}).value || '').trim();
    var payee = String((form.querySelector('[name="cash_payee_name"]') || {}).value || '').trim();
    var moneyRaw = String((form.querySelector('[name="cash_money"]') || {}).value || '').trim();
    var money = parseFloat(moneyRaw);
    if (!bankName || !bankNo || !payee || !(money > 0)) {
      toast(_L('js_c9f3045522', '请填写完整提现信息'));
      return;
    }
    if (!D.lock(btn)) return;

    // ：照 v10 按金额申请，积分由服务端按 intval(金额 * cash_ratio) 换算。
    Auth.apiJson('/api/cash/apply', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        money: money,
        bank_name: bankName,
        bank_no: bankNo,
        payee_name: payee
      })
    }).then(function (r) {
      if (r.ok && r.body && r.body.status === 'ok') {
        toast(_L('js_23b62e9cbc', '提交成功'));
        // ：先提示再延迟跳转（同 #1266 卡密、签到、积分商城），同步跳转会让提示随页面卸载消失。
        window.setTimeout(function () { window.location.href = '/user/cash?tab=list'; }, 900);
        return;
      }
      D.unlock(btn);
      toast((r.body && r.body.message) || _L('js_f5d008dea7', '提交失败'));
    }).catch(function () { D.unlock(btn); toast(_L('js_44ed625b19', '网络异常')); });
  });

  
  document.addEventListener('click', function (e) {
    var tab = e.target && e.target.closest ? e.target.closest('.label-item[data-step]') : null;
    if (!tab) return;
    var step = tab.getAttribute('data-step');
    document.querySelectorAll('.label-item').forEach(function (el) {
      el.classList.toggle('active', el === tab);
    });
    var one = document.querySelector('.label-one');
    var two = document.querySelector('.label-two');
    if (one) one.classList.toggle('noshow-content', step === '2');
    if (two) two.classList.toggle('noshow-content', step !== '2');
  });
})();

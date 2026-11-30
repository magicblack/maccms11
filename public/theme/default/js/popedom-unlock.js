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

  // 防重复提交：解锁请求在途时忽略点击（确认框弹出前就判断）；成功后整页刷新，保持锁。
  var unlocking = false;

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('a.js-popedom-buy-btn') : null;
    if (!btn) return;
    e.preventDefault();
    if (unlocking) return;

    var gate = btn.closest('.popedom-upgrade-gate');
    var mid = gate ? gate.getAttribute('data-unlock-mid') : '';
    var dimension = gate ? gate.getAttribute('data-unlock-dimension') : '';
    var id = gate ? parseInt(gate.getAttribute('data-unlock-id'), 10) : 0;
    // ：当前集/页/话（v10 `popedom_upgrade_gate.html` 的 data-sid/data-nid）；按集/页/话计价时服务端靠它定位，整部计价时忽略。
    var sid = gate ? parseInt(gate.getAttribute('data-unlock-sid'), 10) || 0 : 0;
    var nid = gate ? parseInt(gate.getAttribute('data-unlock-nid'), 10) || 0 : 0;
    if (!mid || !dimension || !id) {
      toast(_L('js_b5a3035a55', '缺少解锁参数'));
      return;
    }
    if (!Auth.getToken()) {
      window.location.href = (window.macPath || String)('/user/login');
      return;
    }
    function doUnlock() {
      if (unlocking) return;
      unlocking = true;
      Auth.apiJson('/api/trade/content/unlock', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ mid: mid, dimension: dimension, id: id, sid: sid, nid: nid })
      }).then(function (r) {
        if (r.ok && r.body && r.body.status === 'ok') {
          toast(_L('js_4cea679550', '解锁成功'));
          // ：先提示再延迟跳转（同 #1266 卡密、签到、积分商城），同步跳转会让提示随页面卸载消失。
          window.setTimeout(function () { window.location.reload(); }, 900);
          return;
        }
        unlocking = false;
        toast((r.body && r.body.message) || _L('js_984ac362b5', '解锁失败'));
      }).catch(function () { unlocking = false; toast(_L('js_44ed625b19', '网络异常')); });
    }

    if (window.MAC && typeof MAC.confirm === 'function') {
      MAC.confirm(_L('js_3017cf763a', '确认花费金币解锁？'), doUnlock);
      return;
    }
    doUnlock();
  });

  // ：「升级会员」照 v10 在当前页弹出升级片段（`user/ajax_upgrade`），游客先登录；弹窗不可用时才整页跳转。
  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('a.js-popedom-upgrade-btn') : null;
    if (!btn || !btn.closest('.popedom-upgrade-gate')) return;
    var MAC = window.MAC;
    if (!MAC || !MAC.User || !MAC.Pop || typeof MAC.Pop.Show !== 'function') return;
    e.preventDefault();
    if (!Auth.getToken()) {
      MAC.User.Login();
      return;
    }
    MAC.Pop.Show(720, 620, _L('user_upgrade', '升级会员'), (window.macPath || String)('/user/ajax_upgrade'), function () {
      var bg = document.querySelector('.mac_pop_bg');
      var pop = document.querySelector('.mac_pop');
      if (bg) bg.classList.add('mac_pop_bg--upgrade');
      if (pop) pop.classList.add('mac_pop_upgrade_sheet');
    });
  });
})();

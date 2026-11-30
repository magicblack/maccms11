// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

/**
 * 积分商城：兑换（成功弹窗显示发货内容，）+ 打开兑换记录 + 类型 Tab（跳转到服务端筛选的 `?type=`，）
 */
(function () {
  'use strict';
  var Auth = window.MacUserAuth;
  if (!Auth) return;

  function toast(msg, ok) {
    if (window.MAC && typeof MAC.alert === 'function') {
      MAC.alert(msg, ok ? 'success' : 'error');
      return;
    }
  }

  function mallRoot() {
    return document.querySelector('[data-mac-user-mall]');
  }

  function lang(key, fallback) {
    var v = '';
    try { v = (window.jQuery && jQuery.i18n && jQuery.i18n.map && jQuery.i18n.map[key]) || ''; } catch (e) {}
    return v || fallback;
  }

  function esc(v) {
    return String(v == null ? '' : v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  // ：兑换成功照 v10 弹出发货内容——卡密商品显示卡号与密码（v10 `user-mall.js` showSuccess），关掉再刷新页面。
  function showSuccess(order) {
    var root = mallRoot();
    var modal = root ? root.querySelector('[data-um-modal="success"]') : null;
    var body = modal ? modal.querySelector('[data-um-success-body]') : null;
    if (!modal || !body) {
      toast(lang('mall_exchange_ok', '兑换成功'), true);
      window.setTimeout(function () { window.location.reload(); }, 900);
      return;
    }
    var d = (order && order.delivery) || {};
    var type = (order && order.goods_type) || d.type || '';
    var html;
    if (type === 'card') {
      html = '<p>' + esc(lang('mall_success_card', '卡密已发放，请妥善保存')) + '</p>' +
        '<div class="um-copy-row" data-um-success-card-no><span>' + esc(lang('mall_card_no', '卡号')) + '：' + esc(d.card_no) + '</span></div>' +
        '<div class="um-copy-row" data-um-success-card-pwd><span>' + esc(lang('mall_card_pwd', '密码')) + '：' + esc(d.card_pwd) + '</span></div>';
    } else if (type === 'vip' && d.days) {
      html = '<p>' + esc(lang('mall_success_vip', '已发放 VIP {days} 天').split('{days}').join(String(d.days))) + '</p>';
    } else if (type === 'download_quota' && d.quota) {
      html = '<p>' + esc(lang('mall_success_quota', '已增加下载额度 ×{quota}').split('{quota}').join(String(d.quota))) + '</p>';
    } else {
      html = '<p>' + esc(lang('mall_exchange_ok', '兑换成功')) + '</p>';
    }
    body.innerHTML = html;
    modal.classList.add('is-open');
    document.body.classList.add('um-modal-open');
    var done = function (e) {
      if (!e.target.closest('[data-um-close], [data-um-success-done]')) return;
      e.preventDefault();
      window.location.reload();
    };
    modal.addEventListener('click', done);
  }

  // ：类型页签照 v10 由服务端筛选——点击跳 `/user/mall?type=<类型>`（翻页链接同样带 type）。
  document.addEventListener('click', function (e) {
    var tab = e.target && e.target.closest ? e.target.closest('[data-um-tab]') : null;
    if (!tab) return;
    var tabs = tab.closest('[data-um-tabs]');
    if (!tabs || !mallRoot() || !mallRoot().contains(tabs)) return;
    e.preventDefault();
    var type = tab.getAttribute('data-um-tab') || '';
    window.location.href = (window.macPath || String)('/user/mall' + (type ? '?type=' + encodeURIComponent(type) : ''));
  });

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-um-exchange]') : null;
    if (!btn) return;
    e.preventDefault();
    var id = parseInt(btn.getAttribute('data-id'), 10);
    var name = btn.getAttribute('data-name') || '';
    if (!id) return;
    // 防重复提交：兑换请求在途时忽略点击（确认框弹出前就判断）。后端兑换没有幂等键，重复下单会重复扣积分。
    if (btn.getAttribute('data-um-busy') === '1') return;

    function doExchange() {
      if (btn.getAttribute('data-um-busy') === '1') return;
      btn.setAttribute('data-um-busy', '1');
      function release() { btn.removeAttribute('data-um-busy'); }
      Auth.apiJson('/api/mall/orders', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ goods_id: id, quantity: 1 })
      }).then(function (r) {
        release();
        if (r.ok && r.body && r.body.status === 'ok') {
          showSuccess(r.body.data);
          return;
        }
        toast((r.body && r.body.message) || _L('mall_exchange_fail', '兑换失败'));
      }).catch(function () { release(); toast(_L('js_44ed625b19', '网络异常')); });
    }

    if (window.MAC && typeof MAC.confirm === 'function') {
      MAC.confirm(_L('js_mall_confirm', '确认兑换「{name}」？', {name: name}), doExchange);
      return;
    }
    doExchange();
  });

  document.addEventListener('click', function (e) {
    var open = e.target && e.target.closest ? e.target.closest('[data-um-open-orders]') : null;
    if (!open) return;
    e.preventDefault();
    window.location.href = (window.macPath || String)('/user/mall-orders');
  });

})();

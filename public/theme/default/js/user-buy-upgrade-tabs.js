/**
 * 在线充值页：充值 / 升级VIP Tab 仅切 body class，由 CSS 显隐面板。
 */
(function () {
  'use strict';

  function setTab(which) {
    var w = which === 'upgrade' ? 'upgrade' : 'recharge';
    document.body.classList.remove('body-buy-upgrade-tab-recharge', 'body-buy-upgrade-tab-upgrade');
    document.body.classList.add(
      w === 'upgrade' ? 'body-buy-upgrade-tab-upgrade' : 'body-buy-upgrade-tab-recharge'
    );
    document.querySelectorAll('[data-mac-buy-upgrade-tab]').forEach(function (btn) {
      var on = btn.getAttribute('data-mac-buy-upgrade-tab') === w;
      btn.setAttribute('aria-selected', on ? 'true' : 'false');
      btn.classList.toggle('is-active', on);
    });
  }

  function init() {
    var nav = document.querySelector('.user-buy-upgrade-tabs');
    if (!nav) return;

    // URL 含 /user/upgrade 默认 VIP；含 buy/recharge 默认充值；否则跟 body 现有 class
    var path = (window.location.pathname || '') + (window.location.search || '');
    if (/user\/upgrade|tab=upgrade/i.test(path)) {
      setTab('upgrade');
    } else if (/user\/buy|tab=recharge/i.test(path)) {
      setTab('recharge');
    } else if (document.body.classList.contains('body-buy-upgrade-tab-upgrade')) {
      setTab('upgrade');
    } else {
      setTab('recharge');
    }

    nav.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-mac-buy-upgrade-tab]') : null;
      if (!btn || !nav.contains(btn)) return;
      e.preventDefault();
      var w = btn.getAttribute('data-mac-buy-upgrade-tab');
      if (w === 'recharge' || w === 'upgrade') setTab(w);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

/**
 * kanju 主题 · 阅读解锁
 * 文章阅读页 / 漫画章节页受限时的解锁卡（widget/unlock_gate.twig）：「积分购买」调用
 * POST /api/trade/content/unlock（参数同 default 主题 popedom-unlock.js：mid / dimension / id / sid / nid）。
 * 常驻引入、事件委托：htmx 只换 #app-main，页面级脚本不会重新执行。
 */
(function () {
  'use strict';

  function toast(msg) {
    if (typeof window.kanjuToast === 'function') window.kanjuToast(msg);
  }

  function loginPath() {
    var m = window.location.pathname.match(/^\/(zh-Hant|en|ja|ko|de|es|fr|pt)(?=\/|$)/);
    return (m ? '/' + m[1] : '') + '/user/login';
  }

  document.addEventListener('click', function (e) {
    var btn = e.target && e.target.closest ? e.target.closest('[data-k-unlock]') : null;
    if (!btn) return;
    var gate = btn.closest('[data-k-unlock-gate]');
    if (!gate || btn.getAttribute('aria-busy') === 'true') return;
    e.preventDefault();

    if (!window.__kanjuBearer) {
      window.location.href = loginPath();
      return;
    }

    btn.setAttribute('aria-busy', 'true');
    fetch('/api/trade/content/unlock', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: 'Bearer ' + window.__kanjuBearer
      },
      body: JSON.stringify({
        mid: gate.getAttribute('data-mid'),
        dimension: gate.getAttribute('data-dimension'),
        id: parseInt(gate.getAttribute('data-id'), 10) || 0,
        sid: parseInt(gate.getAttribute('data-sid'), 10) || 0,
        nid: parseInt(gate.getAttribute('data-nid'), 10) || 0
      })
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (body) {
        if (r.ok && body && body.status === 'ok') {
          window.location.reload();
          return;
        }
        if (r.status === 401) {
          window.location.href = loginPath();
          return;
        }
        toast((body && body.message) || gate.getAttribute('data-k-fail') || '');
      });
    }).catch(function () {
      toast(gate.getAttribute('data-k-fail') || '');
    }).then(function () {
      btn.removeAttribute('aria-busy');
    });
  });
})();

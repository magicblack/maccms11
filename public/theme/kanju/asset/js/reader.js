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

  function msg(key, fallback) {
    var t = window.__kanjuT;
    if (typeof t === 'function') {
      var v = t(key);
      if (v && v !== key) return v;
    }
    return fallback;
  }

  function verifyPassword(gate, form, btn) {
    if (!gate || btn.getAttribute('aria-busy') === 'true') return;
    var input = form.querySelector('[data-k-pwd-input]');
    var pwd = input ? input.value.trim() : '';
    if (!pwd) {
      toast(msg('gate_password_required', '请输入访问密码'));
      if (input) input.focus();
      return;
    }
    var id = parseInt(gate.getAttribute('data-id'), 10) || 0;
    var reason = gate.getAttribute('data-k-gate-reason');
    var endpoint = reason === 'detail_password'
      ? '/api/vods/' + id + '/password'
      : '/api/vods/' + id + '/play-password';
    btn.setAttribute('aria-busy', 'true');
    fetch(endpoint, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      body: JSON.stringify({ pwd: pwd })
    }).then(function (r) {
      return r.json().catch(function () { return null; }).then(function (body) {
        if (r.ok && body && body.status === 'ok') {
          window.location.reload();
          return;
        }
        toast((body && body.message) || gate.getAttribute('data-k-pwd-fail') || msg('gate_password_fail', '密码错误，请重试'));
      });
    }).catch(function () {
      toast(gate.getAttribute('data-k-pwd-fail') || msg('gate_password_fail', '密码错误，请重试'));
    }).then(function () {
      btn.removeAttribute('aria-busy');
    });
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

  document.addEventListener('submit', function (e) {
    var form = e.target && e.target.closest ? e.target.closest('[data-k-pwd-form]') : null;
    if (!form) return;
    e.preventDefault();
    var gate = form.closest('[data-k-unlock-gate]');
    var btn = form.querySelector('[data-k-pwd-unlock]');
    verifyPassword(gate, form, btn || form);
  });
})();

/**
 * PB 非首屏资源延后加载
 *
 * 用法：
 *   PbLazyAssets.ensure('auth').then(function () { openAuth(); });
 *   PbLazyAssets.ensureAuthThen(function () { openAuth(); });
 *
 * 清单由 window.__PB_LAZY_MANIFEST 注入（pb.chrome）。
 * 不用 ES import()：现网脚本是经典 IIFE，动态插 <link>/<script src>。
 */
(function (global) {
  'use strict';

  var pending = {};
  var ready = {};

  function manifest() {
    return global.__PB_LAZY_MANIFEST || {};
  }

  function markAttr(el, url) {
    el.setAttribute('data-pb-lazy-src', url);
  }

  function already(url, tag) {
    return !!document.querySelector(tag + '[data-pb-lazy-src="' + cssEscape(url) + '"]');
  }

  function cssEscape(s) {
    if (window.CSS && CSS.escape) return CSS.escape(s);
    return String(s).replace(/["\\]/g, '\\$&');
  }

  function langText(key, fallback) {
    if (global.MacTheme && MacTheme.i18n && MacTheme.i18n.map
        && Object.prototype.hasOwnProperty.call(MacTheme.i18n.map, key)) {
      return MacTheme.i18n.map[key];
    }
    return fallback || '';
  }

  function toastFail(msg) {
    if (typeof global.macToast === 'function') {
      global.macToast(msg);
      return;
    }
    if (global.MacTheme && typeof global.MacTheme.notify === 'function') {
      global.MacTheme.notify(msg);
      return;
    }
    if (typeof console !== 'undefined' && console.warn) {
      console.warn(msg);
    }
  }

  function loadCss(url) {
    if (already(url, 'link')) return Promise.resolve();
    return new Promise(function (resolve, reject) {
      var link = document.createElement('link');
      link.rel = 'stylesheet';
      link.href = url;
      markAttr(link, url);
      link.onload = function () { resolve(); };
      link.onerror = function () { reject(new Error('css ' + url)); };
      document.head.appendChild(link);
    });
  }

  function loadJs(url) {
    if (already(url, 'script')) return Promise.resolve();
    return new Promise(function (resolve, reject) {
      var s = document.createElement('script');
      s.src = url;
      s.async = false;
      markAttr(s, url);
      s.onload = function () { resolve(); };
      s.onerror = function () { reject(new Error('js ' + url)); };
      document.head.appendChild(s);
    });
  }

  function runSerial(urls, loader) {
    var chain = Promise.resolve();
    (urls || []).forEach(function (url) {
      chain = chain.then(function () { return loader(url); });
    });
    return chain;
  }

  function ensure(group) {
    if (ready[group]) return Promise.resolve();
    if (pending[group]) return pending[group];

    var pack = manifest()[group];
    if (!pack) {
      return Promise.reject(new Error('unknown lazy group: ' + group));
    }

    pending[group] = Promise.resolve()
      .then(function () {
        return Promise.all((pack.css || []).map(loadCss));
      })
      .then(function () {
        return runSerial(pack.js || [], loadJs);
      })
      .then(function () {
        ready[group] = true;
        pending[group] = null;
        try {
          document.dispatchEvent(new CustomEvent('pb:lazy-ready', { detail: { group: group } }));
        } catch (e) { /* ignore */ }
      })
      .catch(function (err) {
        pending[group] = null;
        throw err;
      });

    return pending[group];
  }

  /** 打开登录前：把 data-pb-auth-hero-src / srcset 写到 img / source */
  function prepareAuthHero() {
    document.querySelectorAll('source[data-pb-auth-hero-srcset]').forEach(function (source) {
      var url = source.getAttribute('data-pb-auth-hero-srcset');
      if (!url) return;
      if (source.getAttribute('srcset') === url) return;
      source.setAttribute('srcset', url);
    });
    document.querySelectorAll('[data-pb-auth-hero-src]').forEach(function (img) {
      var url = img.getAttribute('data-pb-auth-hero-src');
      if (!url) return;
      if (img.getAttribute('src') === url) return;
      img.setAttribute('src', url);
    });
    document.querySelectorAll('[data-pb-auth-hero-css]').forEach(function (el) {
      var url = el.getAttribute('data-pb-auth-hero-css');
      if (!url) return;
      el.style.setProperty('--auth-hero-img', 'url("' + url + '")');
      el.classList.add('is-auth-hero-ready');
    });
  }

  function ensureAuthThen(fn) {
    return ensure('auth').then(function () {
      prepareAuthHero();
      if (typeof fn === 'function') fn();
    });
  }

  function reclick(el) {
    el.setAttribute('data-pb-lazy-pass', '1');
    try {
      el.click();
    } finally {
      el.removeAttribute('data-pb-lazy-pass');
    }
  }

  /**
   * 捕获阶段拦截：包未就绪时 preventDefault → ensure → 再点一次 / 回调。
   * 包已就绪则放行，交给真实脚本的委托监听。
   */
  function armClick(group, selector, after) {
    if (!manifest()[group]) return;
    document.addEventListener('click', function (e) {
      if (ready[group]) return;
      var el = e.target && e.target.closest ? e.target.closest(selector) : null;
      if (!el) return;
      if (el.getAttribute('data-pb-lazy-pass') === '1') return;
      e.preventDefault();
      e.stopPropagation();
      ensure(group)
        .then(function () {
          if (typeof after === 'function') {
            after(el);
            return;
          }
          reclick(el);
        })
        .catch(function () {
          toastFail(langText('string_pb_lazy_load_failed', '资源加载失败，请重试'));
        });
    }, true);
  }

  function installGates() {
    armClick('pay', '[data-recharge-open]', function () {
      if (typeof global.openRechargeModal === 'function') {
        global.openRechargeModal();
      }
    });
    armClick('share', '[data-mac-share-open], [data-mac-share-quick]');
    armClick(
      'popedom',
      '.js-popedom-buy-btn, .js-popedom-upgrade-btn, .status-block__cta[data-mid], .pb-player-gate__btn[data-id][data-mid], .mac_user[data-id][data-mid]'
    );
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', installGates);
  } else {
    installGates();
  }

  global.PbLazyAssets = {
    ensure: ensure,
    ensureAuthThen: ensureAuthThen,
    prepareAuthHero: prepareAuthHero,
    isReady: function (g) { return !!ready[g]; },
  };
})(typeof window !== 'undefined' ? window : this);

/**
 * -H / #57：注册站点作用域 Service Worker。
 * 仅 https 或 localhost/127.0.0.1；失败只 console.warn。
 * SW 脚本由后端 GET /pwa/sw.js 提供，主题包不放 sw.js。
 * ：子目录部署时 sw 地址与 scope 都是安装目录（InstallDirPrefix 注入的 window.MAC_PATH，同 v10 maccms.path；根目录不注入，为 /）。
 */
(function () {
  if (!('serviceWorker' in navigator)) return;
  var host = '';
  try {
    host = window.location.hostname || '';
  } catch (e0) {}
  var ok =
    window.location.protocol === 'https:' ||
    host === 'localhost' ||
    host === '127.0.0.1';
  if (!ok) return;

  var base = typeof window.MAC_PATH === 'string' && window.MAC_PATH.charAt(0) === '/' ? window.MAC_PATH : '/';

  function register() {
    navigator.serviceWorker.register(base + 'pwa/sw.js', { scope: base }).catch(function (err) {
      if (typeof console !== 'undefined' && console.warn) {
        console.warn('[pwa] service worker register failed', err);
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', register);
  } else {
    register();
  }
})();

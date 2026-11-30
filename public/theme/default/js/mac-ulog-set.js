(function (window, document) {
  'use strict';

  // 照 v10 `MAC.Ulog.Set()`（static/js/home.js:530）：页面加载时取第一个 `.mac_ulog_set`，
  // 缺 `data-mid` 不调用；把 mid/type/id/sid/nid 写成一条会员记录（浏览 type=1、
  // 播放/阅读 type=4）。v10 请求发出后由服务端判登录，这里未登录（无 token）直接不发，
  // 结果相同（不产生记录）。失败静默，v10 同样不处理返回。
  function toInt(v) {
    var n = parseInt(v, 10);
    return isNaN(n) ? 0 : n;
  }

  function run() {
    var el = document.querySelector('.mac_ulog_set');
    if (!el || !el.getAttribute('data-mid')) return;

    var auth = window.MacUserAuth;
    if (!auth || typeof auth.getToken !== 'function' || !auth.getToken()) return;

    var p = auth.apiJson('/api/user/records', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        mid: toInt(el.getAttribute('data-mid')),
        type: toInt(el.getAttribute('data-type')),
        rid: toInt(el.getAttribute('data-id')),
        sid: toInt(el.getAttribute('data-sid')),
        nid: toInt(el.getAttribute('data-nid'))
      })
    });
    if (p && typeof p.catch === 'function') p.catch(function () { /* ignore */ });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', run);
  } else {
    run();
  }
})(window, document);

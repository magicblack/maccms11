/*
 * 下载页迅雷下载、按线路全选、批量下载。
 *
 * - 「迅雷下载」`.thunder_down`：本行 `input.down_url` 的地址按 v10 `ThunderEncode()` 转成 `thunder://` + base64("AA" + 地址 + "ZZ")
 *   （已是 thunder:// 的原样），交给浏览器打开（迅雷注册的协议）。v10 桌面端走的迅雷 NPAPI/ActiveX 插件现代浏览器已不存在，
 *   v10 在没有插件时同样只能提示，所以统一按 v10 移动端的做法直接打开协议地址；没反应时页面上「请手动复制框内地址」的提示照旧。
 * - 「全选」`input[name=checkall]`：勾选 / 取消**本线路**（同一个 `.down_list` 里）的全部 `input.down_url`。
 *   v10 按 `down_url_list_<序号>` 取同线路，v11 模板的序号从 0 起，与 v10 的 `index()+1` 对不上——这里改为按所在 `.down_list` 取，与序号无关。
 * - 本线路有勾选时「迅雷批量下载」`.thunder_down_all` 去掉 `is-disabled`；点击时把勾选的地址逐个以协议地址打开（隐藏 iframe，避免互相覆盖导航）。
 * - base64 用 UTF-8 字节：ASCII 地址与 v10 逐字相同；v10 对非 ASCII 先转 GBK（附带 120KB 码表），这里不搬码表。
 * - 纯函数与 `bind()` 的 document/打开方式由调用方传入，导出到 `module.exports`（node 测试 `tests/js/vod-down-issue1314.test.mjs`）。
 */
(function (root) {
  'use strict';

  function base64Utf8(str) {
    if (typeof root.Buffer === 'function') return root.Buffer.from(str, 'utf8').toString('base64');
    var bytes = new root.TextEncoder().encode(str);
    var bin = '';
    for (var i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
    return root.btoa(bin);
  }

  /** v10 `ThunderEncode()`：已是 thunder:// 原样返回；空地址返回空串。 */
  function thunderEncode(url) {
    var u = String(url === null || url === undefined ? '' : url).trim();
    if (u === '') return '';
    if (u.indexOf('thunder://') === 0) return u;
    return 'thunder://' + base64Utf8('AA' + u + 'ZZ');
  }

  function listOf(el) {
    return el && el.closest ? el.closest('.down_list') : null;
  }

  function syncBatch(list) {
    var btn = list.querySelector('.thunder_down_all');
    if (!btn) return;
    var on = list.querySelectorAll('input.down_url:checked').length > 0;
    btn.classList[on ? 'remove' : 'add']('is-disabled');
    btn.setAttribute('aria-disabled', on ? 'false' : 'true');
  }

  /** 本线路勾选的地址（按页面顺序）。 */
  function checkedUrls(list) {
    var out = [];
    var boxes = list.querySelectorAll('input.down_url:checked');
    for (var i = 0; i < boxes.length; i++) out.push(boxes[i].value);
    return out;
  }

  /**
   * @param doc     document
   * @param open    打开一个协议地址（单条：整页导航）
   * @param openBg  后台打开一个协议地址（批量：每条一个隐藏 iframe）
   */
  function bind(doc, open, openBg) {
    doc.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      var one = t.closest('.thunder_down');
      if (one) {
        e.preventDefault();
        var li = one.closest('li');
        var input = li ? li.querySelector('input.down_url') : null;
        var href = thunderEncode(input ? input.value : '');
        if (href) open(href);
        return;
      }
      var all = t.closest('.thunder_down_all');
      if (all) {
        e.preventDefault();
        var list = listOf(all);
        if (!list || all.classList.contains('is-disabled')) return;
        checkedUrls(list).forEach(function (u) {
          var h = thunderEncode(u);
          if (h) openBg(h);
        });
      }
    });
    doc.addEventListener('change', function (e) {
      var t = e.target;
      if (!t || !t.matches) return;
      var list = listOf(t);
      if (!list) return;
      if (t.matches('input[name="checkall"]')) {
        var boxes = list.querySelectorAll('input.down_url');
        for (var i = 0; i < boxes.length; i++) boxes[i].checked = t.checked;
        syncBatch(list);
      } else if (t.matches('input.down_url')) {
        var total = list.querySelectorAll('input.down_url').length;
        var chk = list.querySelector('input[name="checkall"]');
        if (chk) chk.checked = total > 0 && list.querySelectorAll('input.down_url:checked').length === total;
        syncBatch(list);
      }
    });
  }

  var api = { thunderEncode: thunderEncode, checkedUrls: checkedUrls, bind: bind };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.MacVodDown = api;

  if (typeof document === 'undefined') return;

  function ready(fn) {
    if (document.readyState !== 'loading') fn(); else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    bind(document, function (href) {
      root.location.href = href;
    }, function (href) {
      var f = document.createElement('iframe');
      f.style.display = 'none';
      f.src = href;
      document.body.appendChild(f);
      root.setTimeout(function () { if (f.parentNode) f.parentNode.removeChild(f); }, 10000);
    });
  });
})(typeof window !== 'undefined' ? window : globalThis);

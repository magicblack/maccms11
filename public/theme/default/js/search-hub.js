/*
 * 搜索中心「问AI」开关。
 *
 * - 复选框 `#searchHubAskAi` 的勾选状态记在本地存储 `mac_search_hub_ask_ai`（`"1"`/`"0"`，与 v10 同一个键），进页面时恢复。
 * - 表单 `#searchHubForm` 提交时：勾选、搜索词去空白后非空、表单带 `data-ai-url` → 不提交到搜索页，改跳
 *   `data-ai-url?q=<词>&auto=1`（与 v10 相同；对话页按 `q`/`keyword`/`wd` 顺序取词）。否则照常提交。
 * - `askAiUrl()` 是不碰 DOM 的纯函数，`bind()` 的 document/storage/location 由调用方传入，均导出到 `module.exports`
 *   （node 测试 `tests/js/search-hub.test.mjs`）。
 */
(function (root) {
  'use strict';

  var STORE_KEY = 'mac_search_hub_ask_ai';

  /** `base` 后接 `q=<词>&auto=1`；词去空白后为空或 `base` 为空时返回空串（不跳转）。 */
  function askAiUrl(base, wd) {
    var b = String(base === null || base === undefined ? '' : base);
    var q = String(wd === null || wd === undefined ? '' : wd).trim();
    if (b === '' || q === '') return '';
    return b + (b.indexOf('?') >= 0 ? '&' : '?') + 'q=' + encodeURIComponent(q) + '&auto=1';
  }

  function bind(doc, storage, loc) {
    var form = doc.getElementById('searchHubForm');
    var input = doc.getElementById('searchHubWd');
    var box = doc.getElementById('searchHubAskAi');
    if (!form || !input || !box) return;

    try { box.checked = storage.getItem(STORE_KEY) === '1'; } catch (e) { /* 本地存储不可用时不记忆 */ }
    box.addEventListener('change', function () {
      try { storage.setItem(STORE_KEY, box.checked ? '1' : '0'); } catch (e) { /* 同上 */ }
    });
    form.addEventListener('submit', function (e) {
      if (!box.checked) return;
      var url = askAiUrl(form.getAttribute('data-ai-url'), input.value);
      if (url === '') return;
      e.preventDefault();
      loc.href = url;
    });
  }

  var api = { askAiUrl: askAiUrl, bind: bind };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.MacSearchHub = api;

  if (typeof document === 'undefined') return;

  function ready(fn) {
    if (document.readyState !== 'loading') fn(); else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    var storage = null;
    try { storage = root.localStorage; } catch (e) { storage = null; }
    bind(document, storage || { getItem: function () { return null; }, setItem: function () {} }, root.location);
  });
})(typeof window !== 'undefined' ? window : globalThis);

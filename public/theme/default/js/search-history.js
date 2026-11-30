/*
 * 搜索历史（，v10 `head-defer-public.js` `macPushVodSearchHistory()` + `vod-search-hub.js` 的历史部分）。
 *
 * - 本地存储键 `mac_vod_search_history_v1`（与 v10、页头下拉框 foot-hlstem.js 同一个键）：字符串数组，最新在前，
 *   去首尾空白、去重后置顶，最多 20 条。
 * - 站内搜索表单（GET、带 `wd`、提交到 `/search`，含语言前缀与安装目录；不含 `/plot/search`）提交时先记一条。
 *   捕获阶段监听：搜索中心勾了「问AI」时 search-hub.js 会拦下提交改跳对话页，历史照 v10 先记再跳。
 * - 搜索中心 `/search/hub` 的 `#searchHubHistory` 区块：渲染标签（链接到搜索页）、清空、超过 6 条折叠（展开/收起）。
 * - 纯函数与 `bind()` 的 document/storage 由调用方传入，导出到 `module.exports`（node 测试 `tests/js/search-history.test.mjs`）。
 */
(function (root) {
  'use strict';

  var KEY = 'mac_vod_search_history_v1';
  var MAX = 20;
  var COLLAPSE_AFTER = 6;

  /** 去首尾空白、去空、去重（保留先出现的），最多 `limit` 条。 */
  function dedupe(arr, limit) {
    var seen = {};
    var out = [];
    var lim = limit > 0 ? limit : MAX;
    for (var i = 0; i < arr.length; i++) {
      var w = String(arr[i] === null || arr[i] === undefined ? '' : arr[i]).trim();
      if (!w || seen[w]) continue;
      seen[w] = 1;
      out.push(w);
      if (out.length >= lim) break;
    }
    return out;
  }

  function read(storage) {
    try {
      var raw = storage.getItem(KEY);
      var arr = raw ? JSON.parse(raw) : [];
      return Array.isArray(arr) ? dedupe(arr, MAX) : [];
    } catch (e) {
      return [];
    }
  }

  function write(storage, words) {
    try { storage.setItem(KEY, JSON.stringify(dedupe(words, MAX))); } catch (e) { /* 本地存储不可用时不记 */ }
  }

  /** 记一条：去空白后为空不记；已有则移到最前。返回写入后的列表。 */
  function push(storage, wd) {
    var w = String(wd === null || wd === undefined ? '' : wd).trim();
    if (!w) return read(storage);
    var words = read(storage).filter(function (x) { return x !== w; });
    words.unshift(w);
    write(storage, words);
    return read(storage);
  }

  function clear(storage) {
    write(storage, []);
  }

  /** 站内影片搜索地址（`/search`、`/en/search`、`/cms/search`…）；`/plot/search` 等别的搜索不算。 */
  function isSearchPath(pathname) {
    var p = String(pathname || '');
    return /\/search\/?$/.test(p) && !/\/plot\/search\/?$/.test(p);
  }

  /** `base` 后接 `wd=<词>`。 */
  function wdUrl(base, wd) {
    var b = String(base || '').split('#')[0];
    return b + (b.indexOf('?') >= 0 ? '&' : '?') + 'wd=' + encodeURIComponent(String(wd || '').trim());
  }

  function formAction(form, baseHref) {
    try {
      return new URL(form.getAttribute('action') || '', baseHref).pathname;
    } catch (e) {
      return '';
    }
  }

  function renderHub(doc, storage, searchUrl) {
    var sec = doc.getElementById('searchHubHistory');
    var tags = doc.getElementById('searchHubHistoryTags');
    if (!sec || !tags) return;
    var words = read(storage);
    tags.innerHTML = '';
    if (!words.length) {
      sec.hidden = true;
      return;
    }
    sec.hidden = false;
    words.forEach(function (w) {
      var a = doc.createElement('a');
      a.className = 'search-hub__tag';
      a.href = wdUrl(searchUrl, w);
      a.title = w;
      a.textContent = w;
      tags.appendChild(a);
    });
    var collapsible = words.length > COLLAPSE_AFTER;
    sec.classList.toggle('is-collapsible-false', !collapsible);
    if (!collapsible) sec.classList.remove('is-expanded');
  }

  function bind(doc, storage, baseHref, searchUrl) {
    doc.addEventListener('submit', function (e) {
      var form = e.target;
      if (!form || String(form.tagName || '').toUpperCase() !== 'FORM') return;
      if (String(form.getAttribute('method') || 'get').toLowerCase() !== 'get') return;
      var input = form.querySelector('input[name="wd"]');
      if (!input || !isSearchPath(formAction(form, baseHref))) return;
      push(storage, input.value);
    }, true);

    var clearBtn = doc.getElementById('searchHubHistoryClear');
    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        clear(storage);
        renderHub(doc, storage, searchUrl);
      });
    }
    var toggle = doc.getElementById('searchHubHistoryToggle');
    if (toggle) {
      toggle.addEventListener('click', function () {
        var sec = doc.getElementById('searchHubHistory');
        if (!sec) return;
        sec.classList.toggle('is-expanded');
        toggle.setAttribute('aria-expanded', sec.classList.contains('is-expanded') ? 'true' : 'false');
      });
    }
    renderHub(doc, storage, searchUrl);
  }

  var api = { KEY: KEY, MAX: MAX, dedupe: dedupe, read: read, push: push, clear: clear, isSearchPath: isSearchPath, wdUrl: wdUrl, renderHub: renderHub, bind: bind };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.MacSearchHistory = api;

  if (typeof document === 'undefined') return;

  function ready(fn) {
    if (document.readyState !== 'loading') fn(); else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    var storage = null;
    try { storage = root.localStorage; } catch (e) { storage = null; }
    var base = String((root.maccms && root.maccms.path) || '').replace(/\/+$/, '') + '/search';
    bind(document, storage || { getItem: function () { return null; }, setItem: function () {} }, root.location.href, (root.macLangPath || String)(base));
  });
})(typeof window !== 'undefined' ? window : globalThis);

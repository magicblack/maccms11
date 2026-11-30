/*
 * 游客本机观看记录（，v10 `vod/play.html`、`art/read.html`、`manga/play.html` 的 `saveGuestPlayHistory()` 与
 * `user-ulog-lists.js` 的 `parseGuestHistory()` / `renderGuestPlays()` / `clearGuestPlays()`）。
 *
 * - 记录：页面上的 `.mac_guest_history`（`data-mid`/`data-name`/`data-pic`/`data-part`，播放页、文章阅读页、漫画章节页各一个）
 *   在载入时写 localStorage `guest_play_history`：`{mid,name,link,pic,part}`，`link` 取当前地址（路径 + 查询串），同 `link` 的旧条目
 *   去掉后置顶，最多 60 条——与 v10 相同（v10 不分登录与否都写）。
 * - 展示：`/user/plays` 游客分支（根节点 `data-is-guest="1"`）读出来渲染，按 `mid` 筛选（`data-guest-filter-mid`，标签切换不刷新），
 *   「清空」删掉 `guest_play_history` 与 v10 遗留 Cookie `mac_history`。读不到本地存储时回退读 `mac_history`（v10 兼容）。
 * - 纯函数与渲染由调用方传入 storage/document，导出到 `module.exports`（node 测试 `tests/js/guest-play-history-issue1300.test.mjs`）。
 */
(function (root) {
  'use strict';

  var KEY = 'guest_play_history';
  var MAX = 60;
  var MIDS = [1, 2, 12];

  function L(k, zh) {
    return root.MAC && root.MAC.L ? root.MAC.L(k, zh) : zh;
  }

  function esc(s) {
    return String(s === null || s === undefined ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function parseList(raw) {
    if (!raw) return [];
    try {
      var v = JSON.parse(raw);
      if (Array.isArray(v)) return v;
      return v && Array.isArray(v.log) ? v.log : [];
    } catch (e) {
      return [];
    }
  }

  function cookie(doc, name) {
    var m = String((doc && doc.cookie) || '').match(new RegExp('(?:^|;\\s*)' + name + '=([^;]*)'));
    if (!m) return '';
    try { return decodeURIComponent(m[1]); } catch (e) { return m[1]; }
  }

  /** 读：优先 localStorage，空了再读 v10 遗留 Cookie `mac_history`。只保留带 link 的条目。 */
  function read(storage, doc) {
    var list = [];
    try { list = parseList(storage.getItem(KEY)); } catch (e) { list = []; }
    if (!list.length) list = parseList(cookie(doc, 'mac_history'));
    return list.filter(function (v) { return v && v.link; });
  }

  /** 记一条：去掉同 link 的旧条目后置顶，最多 60 条。返回写入后的列表。 */
  function push(storage, item) {
    if (!item || !item.link) return [];
    var list;
    try { list = parseList(storage.getItem(KEY)); } catch (e) { list = []; }
    list = list.filter(function (v) { return v && v.link && v.link !== item.link; });
    list.unshift(item);
    if (list.length > MAX) list = list.slice(0, MAX);
    try { storage.setItem(KEY, JSON.stringify(list)); } catch (e) { /* 本地存储不可用时不记 */ }
    return list;
  }

  function clear(storage, doc) {
    try { storage.removeItem(KEY); } catch (e) { /* 同上 */ }
    if (doc) doc.cookie = 'mac_history=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
  }

  /** 条目所属模块：v10 条目都带 mid；没有时按链接推断（v10 `detectMidByLink()` 的 v10 地址，外加 v11 地址形状）。 */
  function midOf(item) {
    var m = parseInt(item.mid, 10);
    if (MIDS.indexOf(m) >= 0) return m;
    var link = String(item.link || '');
    if (/\/vod\/play|\/play\/\d/.test(link)) return 1;
    if (/\/art\/read|\/art\/\d+\/\d/.test(link)) return 2;
    if (/\/manga\/play|\/manga\/\d+\/\d+\/\d/.test(link)) return 12;
    return 0;
  }

  /** 按 mid 筛选（0 = 全部）。 */
  function filter(list, mid) {
    return mid > 0 ? list.filter(function (v) { return midOf(v) === mid; }) : list.slice();
  }

  function itemHtml(item, lazy) {
    var mid = midOf(item);
    var name = esc(item.name || L('js_7f0425a8a6', '未命名'));
    var link = esc(item.link);
    var pic = esc(item.pic || lazy || '');
    var sub = mid === 1
      ? '<p><span data-lang="string_online_play">' + esc(L('string_online_play', '在线播放')) + '</span></p>'
      : (item.part ? '<p>' + esc(item.part) + '</p>' : '');
    var read = mid === 2 || mid === 12;
    return '<li class="data__item data__item--guest" data-mid="' + mid + '"><div class="xz-box"></div>' +
      '<div class="data__img"><a class="data__thumb data__thumb--v lazyload" href="' + link + '" title="' + name + '" data-original="' + pic + '"></a></div>' +
      '<div class="data__txt"><h4 class="data__title"><a href="' + link + '" title="' + name + '">' + name + '</a></h4>' + sub + '</div>' +
      '<div class="data__del clearfix"><a class="btn-continue show-pc" href="' + link + '" data-lang="' + (read ? 'string_continue_read' : 'string_jxbofang') + '">' +
      esc(read ? L('string_continue_read', '继续阅读') : L('string_jxbofang', '继续播放')) + '</a></div></li>';
  }

  function emptyHtml() {
    return '<li class="no-data-wrap"><div class="no-data"><div class="nodata-img"></div><p class="nodata-txt" data-lang="string_zwnr">' +
      esc(L('ui_d627754e79', '暂无内容~~')) + '</p></div></li>';
  }

  /** 渲染游客列表到 `ul.data__list`；返回渲染的条数。 */
  function render(el, storage, doc, mid, lazy) {
    var ul = el.querySelector('ul.data__list');
    if (!ul) return 0;
    var list = filter(read(storage, doc), mid);
    ul.innerHTML = list.length ? list.map(function (v) { return itemHtml(v, lazy); }).join('') : emptyHtml();
    var loading = el.querySelector('.mac-ulog-loading');
    if (loading) loading.style.display = 'none';
    return list.length;
  }

  function markTab(el, mid) {
    var tabs = el.querySelectorAll('.filter-tabs a[data-mid]');
    for (var i = 0; i < tabs.length; i++) {
      var on = (parseInt(tabs[i].getAttribute('data-mid'), 10) || 0) === mid;
      if (tabs[i].classList) tabs[i].classList[on ? 'add' : 'remove']('active');
    }
  }

  /** `/user/plays` 游客分支：渲染、标签筛选（不刷新）、清空。 */
  function bindPlays(doc, storage, win) {
    var el = doc.querySelector('[data-mac-user-ulog][data-is-guest="1"]');
    if (!el) return false;
    var mid = parseInt(el.getAttribute('data-guest-filter-mid'), 10) || 0;
    var lazy = (win && win.maccms && win.maccms.lazyImg) || '';
    function refresh() {
      render(el, storage, doc, mid, lazy);
      markTab(el, mid);
      if (win && typeof win.macVanillaLazyUpdate === 'function') {
        try { win.macVanillaLazyUpdate(el); } catch (e) { /* 懒加载可选 */ }
      }
    }
    doc.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || !t.closest) return;
      var tab = t.closest('.filter-tabs a[data-mid]');
      if (tab && el.contains(tab)) {
        e.preventDefault();
        mid = parseInt(tab.getAttribute('data-mid'), 10) || 0;
        el.setAttribute('data-guest-filter-mid', String(mid));
        if (win && win.history && win.history.replaceState) win.history.replaceState(null, '', tab.getAttribute('href'));
        refresh();
        return;
      }
      if (t.closest('#btnClear, #btnClear2')) {
        e.preventDefault();
        clear(storage, doc);
        refresh();
        if (win && win.MAC && typeof win.MAC.alert === 'function') win.MAC.alert(L('js_37e2377dcf', '已清空观看记录'));
      }
    }, true);
    refresh();
    return true;
  }

  /** 播放页 / 阅读页：按页面上的 `.mac_guest_history` 记一条。 */
  function recordFromPage(doc, storage, loc) {
    var m = doc.querySelector('.mac_guest_history');
    if (!m || !loc) return null;
    var item = {
      mid: parseInt(m.getAttribute('data-mid'), 10) || 0,
      name: m.getAttribute('data-name') || '',
      link: String(loc.pathname || '') + String(loc.search || ''),
      pic: m.getAttribute('data-pic') || '',
      part: m.getAttribute('data-part') || '',
    };
    push(storage, item);
    return item;
  }

  var api = { KEY: KEY, MAX: MAX, read: read, push: push, clear: clear, midOf: midOf, filter: filter, render: render, bindPlays: bindPlays, recordFromPage: recordFromPage };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  root.MacGuestPlayHistory = api;

  if (typeof document === 'undefined') return;

  function ready(fn) {
    if (document.readyState !== 'loading') fn(); else document.addEventListener('DOMContentLoaded', fn);
  }

  ready(function () {
    var storage = null;
    try { storage = root.localStorage; } catch (e) { storage = null; }
    storage = storage || { getItem: function () { return null; }, setItem: function () {}, removeItem: function () {} };
    recordFromPage(document, storage, root.location);
    bindPlays(document, storage, root);
  });
})(typeof window !== 'undefined' ? window : globalThis);

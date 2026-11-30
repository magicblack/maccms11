// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';

  var MIN_FONT = 15;
  var MAX_FONT = 24;
  var DEFAULT_FONT = 17;
  var MID_ART = 2;
  var TYPE_PLAY = 4;

  function ready(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn);
    } else {
      fn();
    }
  }

  ready(function () {
    var page = document.getElementById('novel_read_page');
    if (!page) { return; }

    var artId = parseInt(page.getAttribute('data-art-id'), 10) || 0;
    var curPage = parseInt(page.getAttribute('data-cur-page'), 10) || 1;
    var curTitle = page.getAttribute('data-cur-title') || '';
    var pageTotal = parseInt(page.getAttribute('data-page-total'), 10) || 1;
    if (pageTotal < 1) { pageTotal = 1; }

    var content = document.getElementById('novelContent');
    var fontValue = document.getElementById('fontSizeValue');
    var settings = document.getElementById('novelSettingsSheet');
    var catalog = document.getElementById('novelCatalog');
    var progress = document.getElementById('novelCatalogProgress');
    var progressText = document.getElementById('novelProgressText');
    var continueBtn = document.getElementById('novelContinueBtn');
    var catalogList = document.getElementById('novelCatalogList');

    var FONT_KEY = 'novel_reader_font_size';
    var PROGRESS_KEY = 'novel_reader_progress_art_' + String(artId);

    function storage() {
      try {
        var probe = '__mac_probe__';
        window.localStorage.setItem(probe, '1');
        window.localStorage.removeItem(probe);
        return window.localStorage;
      } catch (e) {
        return null;
      }
    }
    var store = storage();

    
    function applyFont(size) {
      size = Math.max(MIN_FONT, Math.min(MAX_FONT, size));
      if (content) { content.style.fontSize = size + 'px'; }
      if (fontValue) { fontValue.textContent = size + 'px'; }
      if (store) {
        try { store.setItem(FONT_KEY, String(size)); } catch (e) {}
      }
      return size;
    }

    var savedFont = parseInt(store ? store.getItem(FONT_KEY) : DEFAULT_FONT, 10);
    var currentFont = applyFont(isNaN(savedFont) ? DEFAULT_FONT : savedFont);

    var increase = document.getElementById('fontIncrease');
    var decrease = document.getElementById('fontDecrease');
    if (increase) {
      increase.addEventListener('click', function () { currentFont = applyFont(currentFont + 1); });
    }
    if (decrease) {
      decrease.addEventListener('click', function () { currentFont = applyFont(currentFont - 1); });
    }

    
    function openCatalog() {
      if (!catalog) { return; }
      catalog.classList.add('open');
      catalog.setAttribute('aria-hidden', 'false');
    }
    function closeCatalog() {
      if (!catalog) { return; }
      catalog.classList.remove('open');
      catalog.setAttribute('aria-hidden', 'true');
    }

    Array.prototype.forEach.call(document.querySelectorAll('.js-novel-catalog-toggle'), function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        if (catalog && catalog.classList.contains('open')) { closeCatalog(); } else { openCatalog(); }
      });
    });
    if (catalog) {
      catalog.addEventListener('click', function (e) {
        var el = e.target;
        while (el && el !== catalog) {
          if (el.hasAttribute && el.hasAttribute('data-close')) { closeCatalog(); return; }
          el = el.parentNode;
        }
      });
    }
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape') { closeCatalog(); }
    });

    
    var settingsBtn = document.getElementById('novelSettingsBarBtn');
    if (settingsBtn) {
      settingsBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        if (settings) { settings.classList.toggle('show'); }
      });
    }
    document.addEventListener('click', function (e) {
      if (!settings || !settings.classList.contains('show')) { return; }
      if (settings.contains(e.target)) { return; }
      settings.classList.remove('show');
    });

    
    function normalizePages(list) {
      var out = [];
      var seen = {};
      if (!list || !list.length) { return out; }
      for (var i = 0; i < list.length; i++) {
        var n = parseInt(list[i], 10);
        if (isNaN(n) || n < 1 || seen[n]) { continue; }
        seen[n] = 1;
        out.push(n);
      }
      out.sort(function (a, b) { return a - b; });
      return out;
    }

    function readProgress() {
      if (!store) { return null; }
      var raw;
      try { raw = store.getItem(PROGRESS_KEY); } catch (e) { return null; }
      if (!raw) { return null; }
      var data;
      try { data = JSON.parse(raw); } catch (e) { return null; }
      if (!data || typeof data !== 'object') { return null; }
      var p = parseInt(data.page, 10);
      if (isNaN(p) || p < 1) { return null; }
      data.page = Math.min(pageTotal, p);
      var pages = normalizePages(data.readPages);
      if (!pages.length) { pages = [data.page]; }
      data.readPages = pages;
      return data;
    }

    function saveProgress() {
      if (!store) { return; }
      var pages = [];
      try {
        var old = JSON.parse(store.getItem(PROGRESS_KEY) || '{}');
        pages = old && old.readPages ? old.readPages : (old && old.page ? [old.page] : []);
      } catch (e) {}
      var data = {
        page: curPage,
        title: curTitle,
        readPages: normalizePages(pages.concat([curPage])),
        ts: Date.now()
      };
      try { store.setItem(PROGRESS_KEY, JSON.stringify(data)); } catch (e) {}
      return data;
    }

    function chapterUrl(targetPage) {
      var link = catalogList ? catalogList.querySelector('.novel-catalog-item[data-page="' + targetPage + '"]') : null;
      return link ? link.getAttribute('href') : (window.macLangPath || String)('/art/' + artId + '/' + targetPage);
    }

    function markCatalogRead(pages) {
      if (!catalogList) { return; }
      var readPages = normalizePages(pages);
      Array.prototype.forEach.call(catalogList.querySelectorAll('.novel-catalog-item'), function (item) {
        var p = parseInt(item.getAttribute('data-page'), 10);
        if (!isNaN(p) && readPages.indexOf(p) !== -1) {
          item.classList.add('read');
        } else {
          item.classList.remove('read');
        }
      });
    }

    function applyProgress(data) {
      if (!data) { return; }
      markCatalogRead(data.readPages);

      var lastPage = parseInt(data.page, 10) || 0;
      if (!progress || !continueBtn) { return; }
      if (lastPage && lastPage !== curPage) {
        // 旧版本把「第N章」当标题存进进度，比较时仍按中文原文（i18n-ignore）
        var legacyTitle = '第' + lastPage + '章'; // i18n-ignore：与旧进度数据比较
        var chapterMark = data.title && data.title !== legacyTitle
          ? _L('js_chapter_titled', '{title}（第{n}章）', {title: data.title, n: lastPage})
          : _L('string_chapter_n', '第{n}章', {n: lastPage});
        if (progressText) { progressText.textContent = chapterMark; }
        continueBtn.setAttribute('href', chapterUrl(lastPage));
        progress.style.display = '';
      } else {
        progress.style.display = 'none';
      }
    }

    // 会员：进度写服务端并读回已读集合（失败静默忽略，不碰本地进度键）。
    function syncMemberProgress() {
      var api = window.MacUserAuth;
      if (!api || typeof api.apiJson !== 'function') { return; }

      api.apiJson('/api/user/records', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ mid: MID_ART, type: TYPE_PLAY, rid: artId, nid: curPage })
      }).then(function () {
        return api.apiJson('/api/user/read-chapters?mid=' + MID_ART + '&rid=' + encodeURIComponent(artId));
      }).then(function (r) {
        var data = r && r.ok && r.body ? r.body.data : null;
        var pages = data && data.read_chapters ? data.read_chapters.concat([curPage]) : [curPage];
        markCatalogRead(pages);
      }).catch(function () {});
    }

    var authApi = window.MacUserAuth;
    if (authApi && typeof authApi.getToken === 'function' && authApi.getToken()) {
      // v10 会员模式下「继续阅读」条以当前章为准（等价于不显示），故先收起。
      if (progress) { progress.style.display = 'none'; }
      syncMemberProgress();
      return;
    }

    applyProgress(saveProgress() || readProgress());
  });
})();

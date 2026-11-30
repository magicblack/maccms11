/**
 * 分类筛选：异步灌入地区/年份/类型 chip（对齐 v10 type-show.js + get_extra_var），
 * 灌完与抽屉展开时 refresh navbarscroll。
 */
(function (win, doc) {
  'use strict';

  var EXTRA_VAR_URL = '/api.php/config/get_extra_var';
  var extraPromise = null;

  function fetchExtra() {
    if (extraPromise) return extraPromise;
    extraPromise = fetch(EXTRA_VAR_URL, { credentials: 'same-origin' })
      .then(function (r) {
        return r.text();
      })
      .then(function (t) {
        var raw = String(t || '').trim();
        if (!raw || raw === 'closed' || /^closed/i.test(raw)) return {};
        var body = JSON.parse(raw);
        if (!body || Number(body.code) !== 1 || !body.data) return {};
        return body.data;
      })
      .catch(function () {
        return {};
      });
    return extraPromise;
  }

  function sortYears(list) {
    var a = (list || []).slice().filter(function (x) {
      return x != null && String(x).trim() !== '';
    });
    var allNum = a.length > 0 && a.every(function (x) {
      return !isNaN(Number(String(x).trim()));
    });
    if (allNum) {
      a.sort(function (x, y) {
        return Number(String(y).trim()) - Number(String(x).trim());
      });
    } else {
      a.sort();
      a.reverse();
    }
    return a;
  }

  function qs() {
    try {
      return new URLSearchParams(win.location.search || '');
    } catch (e) {
      return new URLSearchParams();
    }
  }

  function buildHref(field, value) {
    var u;
    try {
      u = new URL(win.location.href);
    } catch (e) {
      return win.location.pathname || '/';
    }
    u.searchParams.delete('page');
    if (value == null || value === '') u.searchParams.delete(field);
    else u.searchParams.set(field, String(value));
    var q = u.searchParams.toString();
    return u.pathname + (q ? '?' + q : '');
  }

  // ：排序与子分类按钮的 data-href 由服务端写死（`_base?order=…`、子分类地址），不带当前筛选条件，切换后地区/年份等全丢。
  // 照 v10 type-show.js（状态对象只改 by / typeId）：排序只替换 order，子分类换路径，其余筛选参数都保留，统一去掉 page。
  function keepFilters() {
    doc.querySelectorAll('.mac-cat-filter-item[data-mac-f="sort"][data-order]').forEach(function (btn) {
      btn.setAttribute('data-href', buildHref('order', btn.getAttribute('data-order')));
    });
    // 字母行同样是服务端写死的 `_base?letter=X`（「全部」为 `_base`），一并改为只替换 letter
    doc.querySelectorAll('.mac-cat-filter-item[data-mac-f="letter"]').forEach(function (btn) {
      btn.setAttribute('data-href', buildHref('letter', btn.getAttribute('data-v') || ''));
    });
    var cur = qs();
    doc.querySelectorAll('.mac-cat-filter-item[data-mac-f="subtype"][data-href]').forEach(function (btn) {
      var u;
      try {
        u = new URL(btn.getAttribute('data-href'), win.location.href);
      } catch (e) {
        return;
      }
      cur.forEach(function (v, k) {
        u.searchParams.set(k, v);
      });
      u.searchParams.delete('page');
      var q = u.searchParams.toString();
      btn.setAttribute('data-href', u.pathname + (q ? '?' + q : ''));
    });
  }

  function refreshNavbarScrollStaged() {
    function doRefresh() {
      if (win.tplconfig && typeof win.tplconfig.refreshNavbarScroll === 'function') {
        win.tplconfig.refreshNavbarScroll();
      }
    }
    doRefresh();
    if (typeof win.requestAnimationFrame === 'function') {
      win.requestAnimationFrame(function () {
        doRefresh();
        win.requestAnimationFrame(doRefresh);
      });
    }
    win.setTimeout(doRefresh, 140);
  }

  function appendChips(ul, field, values, current) {
    if (!ul || !values || !values.length) return;
    var frag = doc.createDocumentFragment();
    values.forEach(function (raw) {
      if (raw == null) return;
      var v = String(raw).trim();
      if (!v) return;
      var li = doc.createElement('li');
      li.setAttribute('data-mac-dyn', '1');
      if (String(current) === v) li.classList.add('hl');
      var btn = doc.createElement('button');
      btn.type = 'button';
      btn.className = 'mac-cat-filter-item';
      btn.setAttribute('data-mac-f', field);
      btn.setAttribute('data-v', v);
      btn.setAttribute('data-href', buildHref(field, v));
      btn.appendChild(doc.createTextNode(v));
      li.appendChild(btn);
      frag.appendChild(li);
    });
    ul.appendChild(frag);
  }

  function markAllHl(ul, field, current) {
    if (!ul) return;
    var empty = current == null || current === '';
    ul.querySelectorAll('li').forEach(function (li) {
      if (li.getAttribute('data-mac-dyn') === '1') return;
      var btn = li.querySelector('.mac-cat-filter-item[data-mac-f="' + field + '"]');
      if (!btn) return;
      var v = btn.getAttribute('data-v');
      if (v == null) v = '';
      if (empty && v === '') li.classList.add('hl');
      else if (!empty && String(v) === String(current)) li.classList.add('hl');
      else li.classList.remove('hl');
    });
  }

  function syncLetterHl(root, letter) {
    var track = root.querySelector('#hl06');
    if (!track) return;
    track.querySelectorAll('.mac-cat-filter-item[data-mac-f="letter"]').forEach(function (btn) {
      var li = btn.closest('li');
      if (!li) return;
      var v = btn.getAttribute('data-v');
      if (v == null) v = '';
      if (String(v) === String(letter || '')) li.classList.add('hl');
      else li.classList.remove('hl');
    });
  }

  function fillRoot(root, data) {
    var mid = String(root.getAttribute('data-mid') || '');
    var params = qs();
    var primaryField = mid === '2' ? 'class' : 'area';
    var primaryCur = params.get(primaryField) || '';
    var yearCur = params.get('year') || '';
    var letterCur = params.get('letter') || '';

    var ul03 = root.querySelector('.js-mac-catalog-filter-hl03-ul');
    var ul04 = root.querySelector('.js-mac-catalog-filter-hl04-ul');
    if (ul03) {
      ul03.querySelectorAll('li[data-mac-dyn="1"]').forEach(function (li) {
        if (li.parentNode) li.parentNode.removeChild(li);
      });
    }
    if (ul04) {
      ul04.querySelectorAll('li[data-mac-dyn="1"]').forEach(function (li) {
        if (li.parentNode) li.parentNode.removeChild(li);
      });
    }

    var primaryList = [];
    var yearList = [];
    if (mid === '1' || mid === '12' || mid === '6') {
      primaryList = Array.isArray(data.vod_extend_area) ? data.vod_extend_area : [];
      yearList = sortYears(Array.isArray(data.vod_extend_year) ? data.vod_extend_year : []);
    } else if (mid === '2') {
      primaryList = Array.isArray(data.art_extend_class) ? data.art_extend_class : [];
      var yearRow = root.querySelector('#hl04');
      if (yearRow) yearRow.classList.add('mac-hide');
    }

    var allBtn = root.querySelector('.js-mac-filter-primary-all-btn');
    if (allBtn) {
      allBtn.setAttribute('data-mac-f', primaryField);
      allBtn.setAttribute('data-href', buildHref(primaryField, ''));
    }
    var yearAll = root.querySelector('.js-mac-filter-year-all-btn');
    if (yearAll) yearAll.setAttribute('data-href', buildHref('year', ''));

    markAllHl(ul03, primaryField, primaryCur);
    appendChips(ul03, primaryField, primaryList, primaryCur);

    if (mid !== '2') {
      markAllHl(ul04, 'year', yearCur);
      appendChips(ul04, 'year', yearList, yearCur);
    }
    syncLetterHl(root, letterCur);

    root.setAttribute('data-mac-filter-extend-ready', '1');
    refreshNavbarScrollStaged();
  }

  function boot() {
    keepFilters();
    var roots = doc.querySelectorAll('.mac-catalog-show');
    if (!roots.length) return;
    fetchExtra().then(function (data) {
      roots.forEach(function (root) {
        fillRoot(root, data || {});
      });
    });
  }

  win.MacTypeFilterExtend = {
    refreshNavbarScrollStaged: refreshNavbarScrollStaged,
    boot: boot,
  };

  if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', boot);
  else boot();
})(window, document);

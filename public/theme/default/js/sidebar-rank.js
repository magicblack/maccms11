// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var SELECTOR = 'ul.vodlist[data-sidebar-rank]';
  var VODS_API = '/api/vods';
  var TYPES_API = '/api/types';
  var DEFAULT_NUM = 10;
  
  var URL_SENTINEL = '999999999';
  var DONE_ATTR = 'data-sidebar-rank-done';

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function numOf(box) {
    var num = parseInt(box.getAttribute('data-rank-num') || '', 10);
    return num > 0 ? num : DEFAULT_NUM;
  }

  function vodUrlOf(box, id) {
    var tpl = box.getAttribute('data-vod-url-tpl') || '';
    if (tpl) return tpl.split(URL_SENTINEL).join(String(id));
    return (window.macLangPath || String)('/vod/' + id + '.html');
  }

  function listUrlOf(box, perPage) {
    var url = VODS_API + '?order=hits&page=1&per_page=' + perPage;
    var tid = box.getAttribute('data-rank-type-id') || '';
    if (tid && tid !== '0') url += '&type_id=' + encodeURIComponent(tid);
    var lang = box.getAttribute('data-api-lang') || '';
    if (lang) url += '&lang=' + encodeURIComponent(lang);
    return url;
  }

  
  function loadTypeNames() {
    return fetch(TYPES_API, { credentials: 'same-origin' })
      .then(function (res) { return res.ok ? res.json() : null; })
      .then(function (json) {
        var map = {};
        (function walk(items) {
          (items || []).forEach(function (item) {
            if (!item || item.id == null) return;
            map[String(item.id)] = item.name || '';
            walk(item.children);
          });
        })(json && json.data ? json.data.items : null);
        return map;
      })
      .catch(function () { return {}; });
  }

  
  function buildTopItem(box, typeNames, item) {
    var name = item.name || '';
    var pic = item.pic || item.pic_thumb || '';
    var cls = typeNames[String(item.type_id || '')] || '';
    var year = item.year ? String(item.year) : '';
    var area = item.area ? String(item.area) : '';
    var remarks = item.remarks || (item.is_end ? _L('string_vod_close', '已完结') : _L('string_lianzai', '连载中'));

    var li = document.createElement('li');
    li.className = 'ranklist_item';
    li.innerHTML =
      '<a href="' + esc(vodUrlOf(box, item.id)) + '" title="' + esc(name) + '">' +
        '<div class="ranklist_img ranklist_img--v">' +
          '<div class="ranklist_thumb ranklist_thumb--v lazyload" data-original="' + esc(pic) + '">' +
            '<span class="mac_badge_top_right"></span>' +
            '<span class="mac_badge_bottom_right">' +
              (item.is_end
                ? '<span class="mac_badge_serial mac_badge_end"><span>' + _L('string_vod_close', '已完结') + '</span></span>'
                : '<span class="mac_badge_serial mac_badge_ongoing"><span>' + _L('string_lianzai', '连载中') + '</span></span>') +
            '</span>' +
            '<span class="play hidden_xs"></span>' +
            '<span class="part_nums part_num1">1</span>' +
          '</div>' +
        '</div>' +
        '<div class="ranklist_txt">' +
          '<div class="pannel_head clearfix">' +
            (item.score
              ? '<span class="text_muted pull_right">' + esc(item.score) + '<span>' + _L('js_daf783c8cd', '分') + '</span></span>'
              : '') +
            '<h4 class="title">' + esc(name) + '</h4>' +
          '</div>' +
          '<p class="vodlist_sub">' +
            esc(year || _L('string_type_no_data', '暂无')) + '&nbsp;/&nbsp;' + esc(area || _L('string_type_no_data', '暂无')) + '&nbsp;/&nbsp;' + esc(cls || _L('string_type_no_data', '暂无')) +
          '</p>' +
          '<p><span class="vodlist_sub">' + esc(remarks) + '</span></p>' +
        '</div>' +
      '</a>';
    return li;
  }

  
  function buildRowItem(box, item, rank) {
    var li = document.createElement('li');
    li.className = 'part_eone';
    li.innerHTML =
      '<a href="' + esc(vodUrlOf(box, item.id)) + '">' +
        '<span class="part_nums part_num' + rank + '">' + rank + '</span>' +
        '<span class="text_muted pull_right renqi"><i class="iconfont">&#xe631;</i>&nbsp;' +
          esc(item.hits || 0) +
        '</span>' + esc(item.name || '') +
      '</a>';
    return li;
  }

  
  function applyCovers(box) {
    var media = window.MacCatalogMedia;
    if (media && typeof media.triggerLazyload === 'function') {
      media.triggerLazyload(box);
    }
    box.querySelectorAll('.ranklist_thumb[data-original]').forEach(function (node) {
      var src = node.getAttribute('data-original');
      if (src) node.style.backgroundImage = 'url("' + src.replace(/"/g, '%22') + '")';
    });
  }

  function fill(box) {
    if (box.getAttribute(DONE_ATTR)) return;
    if (box.children.length) {
      box.setAttribute(DONE_ATTR, '1');
      return;
    }
    box.setAttribute(DONE_ATTR, '1');

    var num = numOf(box);
    Promise.all([
      fetch(listUrlOf(box, num), { credentials: 'same-origin' })
        .then(function (res) { return res.ok ? res.json() : null; })
        .catch(function () { return null; }),
      loadTypeNames()
    ]).then(function (results) {
      var json = results[0];
      var typeNames = results[1] || {};
      var items = ((json && json.data && json.data.items) || []).slice(0, num);
      if (!items.length) return;

      var frag = document.createDocumentFragment();
      items.forEach(function (item, i) {
        frag.appendChild(i === 0
          ? buildTopItem(box, typeNames, item)
          : buildRowItem(box, item, i + 1));
      });
      box.appendChild(frag);
      applyCovers(box);
    });
  }

  function boot() {
    document.querySelectorAll(SELECTOR).forEach(fill);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();

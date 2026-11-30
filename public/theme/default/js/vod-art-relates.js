// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var SELECTOR = 'ul.art_relates[data-art-relates]';
  var ARTS_API = '/api/arts';
  var TYPES_API = '/api/types';
  var DEFAULT_NUM = 6;
  
  var URL_SENTINEL = '999999999';
  var DONE_ATTR = 'data-art-relates-done';

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function limitOf(box) {
    var num = parseInt(box.getAttribute('data-num') || '', 10);
    return num > 0 ? num : DEFAULT_NUM;
  }

  
  function artUrlOf(box, id) {
    var tpl = box.getAttribute('data-art-url-tpl') || '';
    if (tpl) return tpl.split(URL_SENTINEL).join(String(id));
    return (window.macLangPath || String)('/art/' + id + '.html');
  }

  function listUrlOf(box, num) {
    var url = ARTS_API + '?order=time&page=1&per_page=' + num;
    var lang = box.getAttribute('data-art-lang') || '';
    if (lang) url += '&lang=' + encodeURIComponent(lang);
    return url;
  }

  
  function serialBadge(remarks) {
    if (String(remarks || '').indexOf('完结') !== -1) { // i18n-ignore：按备注匹配完结状态
      return '<span class="mac_badge_serial mac_badge_end"><span data-lang="string_vod_close">' + _L('string_vod_close', '已完结') + '</span></span>';
    }
    return '<span class="mac_badge_serial mac_badge_ongoing"><span data-lang="string_lianzai">' + _L('string_lianzai', '连载中') + '</span></span>';
  }

  function buildItem(box, art, typeNames) {
    var li = document.createElement('li');
    var name = art.name || '';
    var link = '<a href="' + esc(artUrlOf(box, art.id)) + '" title="' + esc(name) + '">';
    var tit = '<div class="artlr_tit"><p class="artlr_b">' + esc(name) +
      '</p><p class="artlr_name">' + esc(typeNames[String(art.type_id)] || '') + '</p></div>';
    var pic = art.pic || art.pic_thumb || '';

    if (!pic) {
      li.className = 'no_artpic';
      li.innerHTML = link + tit + '</a>';
      return li;
    }

    li.innerHTML = link + tit +
      '<div class="artlr_pic lazyload" data-original="' + esc(pic) + '">' +
      '<span class="mac_badge_top_right"></span>' +
      '<span class="mac_badge_bottom_right">' + serialBadge(art.remarks) + '</span>' +
      '<span class="look hidden_xs"></span>' +
      '</div></a>';
    return li;
  }

  

  function applyCovers(box) {
    var media = window.MacCatalogMedia;
    if (media && typeof media.triggerLazyload === 'function') {
      media.triggerLazyload(box);
    }
    box.querySelectorAll('.artlr_pic[data-original]').forEach(function (node) {
      var src = node.getAttribute('data-original');
      if (src) node.style.backgroundImage = 'url("' + src.replace(/"/g, '%22') + '")';
    });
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

  function fill(box) {
    if (box.getAttribute(DONE_ATTR)) return;
    box.setAttribute(DONE_ATTR, '1');

    Promise.all([
      fetch(listUrlOf(box, limitOf(box)), { credentials: 'same-origin' })
        .then(function (res) { return res.ok ? res.json() : null; })
        .catch(function () { return null; }),
      loadTypeNames(),
    ]).then(function (results) {
      var payload = results[0] && results[0].data ? results[0].data : null;
      var items = payload && Array.isArray(payload.items) ? payload.items : [];
      box.innerHTML = '';
      if (!items.length) return; 
      items.forEach(function (art) { box.appendChild(buildItem(box, art, results[1])); });
      applyCovers(box);
    }).catch(function () {
      box.innerHTML = '';
    });
  }

  function start() {
    document.querySelectorAll(SELECTOR).forEach(fill);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();

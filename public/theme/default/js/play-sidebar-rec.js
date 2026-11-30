(function () {
  'use strict';

  var SELECTOR = '.play_infobox[data-play-side-rec]';
  var VODS_API = '/api/vods';
  var TYPES_API = '/api/types';
  var DEFAULT_NUM = 6;
  
  var URL_SENTINEL = '999999999';
  var DONE_ATTR = 'data-play-side-rec-done';
  
  var POOL_FACTOR = 4;

  function esc(value) {
    return String(value == null ? '' : value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function numOf(box) {
    var num = parseInt(box.getAttribute('data-num') || '', 10);
    return num > 0 ? num : DEFAULT_NUM;
  }

  function vodUrlOf(box, id) {
    var tpl = box.getAttribute('data-vod-url-tpl') || '';
    if (tpl) return tpl.split(URL_SENTINEL).join(String(id));
    return (window.macLangPath || String)('/vod/' + id + '.html');
  }

  function listUrlOf(box, perPage) {
    var url = VODS_API + '?order=time&page=1&per_page=' + perPage;
    var tid = box.getAttribute('data-type-id') || '';
    if (tid && tid !== '0') url += '&type_id=' + encodeURIComponent(tid);
    var lang = box.getAttribute('data-api-lang') || '';
    if (lang) url += '&lang=' + encodeURIComponent(lang);
    return url;
  }

  
  function coverDeclaredOf(box) {
    var map = {};
    (box.getAttribute('data-cover-declared') || '').split(',').forEach(function (row) {
      var parts = row.split(':');
      if (!parts[0]) return;
      map[String(parts[0])] = parts[1] === 'h' ? 'h' : 'v';
    });
    return map;
  }

  
  function orientOf(declared, item) {
    var own = declared[String(item.type_id || '')];
    if (own) return own;
    var parent = declared[String(item.type_id_1 || '')];
    if (parent) return parent;
    return 'v';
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

  
  function metaOf(item, typeNames) {
    var cls = typeNames[String(item.type_id || '')] || '';
    var year = item.year ? String(item.year) : '';
    var area = item.area ? String(item.area) : '';
    if (!cls && !year && !area) return '';
    var tail = year || area;
    if (cls && year) return cls + ' · ' + year;
    return cls + tail;
  }

  function buildItem(box, declared, typeNames, item) {
    var orient = orientOf(declared, item);
    var name = item.name || '';
    var pic = item.pic || item.pic_thumb || '';
    var meta = metaOf(item, typeNames);

    var div = document.createElement('div');
    div.className = 'play_vlist cblock play_vlist--recommend';
    div.innerHTML =
      '<a href="' + esc(vodUrlOf(box, item.id)) + '" title="' + esc(name) + '">' +
        '<div class="play_vlist_img' + (orient === 'h' ? ' play_vlist_img--h' : '') + '">' +
          '<div class="play_vlist_thumb play_vlist_thumb--' + orient + ' lazyload" data-original="' + esc(pic) + '"></div>' +
        '</div>' +
        '<div class="play_vlist_text">' +
          '<p class="play_vlist_title">' + esc(name) + '</p>' +
          (meta ? '<p class="play_vlist_meta">' + esc(meta) + '</p>' : '') +
        '</div>' +
      '</a>';
    return div;
  }

  
  function applyCovers(scope) {
    var media = window.MacCatalogMedia;
    if (media && typeof media.triggerLazyload === 'function') {
      media.triggerLazyload(scope);
    }
    scope.querySelectorAll('.play_vlist_thumb[data-original]').forEach(function (node) {
      var src = node.getAttribute('data-original');
      if (src) node.style.backgroundImage = 'url("' + src.replace(/"/g, '%22') + '")';
    });
  }

  function shuffleTake(items, num) {
    var pool = items.slice();
    for (var i = pool.length - 1; i > 0; i--) {
      var j = Math.floor(Math.random() * (i + 1));
      var tmp = pool[i];
      pool[i] = pool[j];
      pool[j] = tmp;
    }
    return pool.slice(0, num);
  }

  function fill(box) {
    if (box.getAttribute(DONE_ATTR)) return;
    box.setAttribute(DONE_ATTR, '1');

    var num = numOf(box);
    var declared = coverDeclaredOf(box);

    Promise.all([
      fetch(listUrlOf(box, num * POOL_FACTOR), { credentials: 'same-origin' })
        .then(function (res) { return res.ok ? res.json() : null; })
        .catch(function () { return null; }),
      loadTypeNames()
    ]).then(function (results) {
      var json = results[0];
      var typeNames = results[1] || {};
      var items = (json && json.data && json.data.items) || [];
      if (!items.length) return;

      var currentId = box.getAttribute('data-vod-id') || '';
      var picked = shuffleTake(items, num + 1).filter(function (item) {
        return String(item.id) !== String(currentId);
      }).slice(0, num);
      if (!picked.length) return;

      var frag = document.createDocumentFragment();
      picked.forEach(function (item) {
        frag.appendChild(buildItem(box, declared, typeNames, item));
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

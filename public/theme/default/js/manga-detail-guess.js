// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var NUM = 9;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function detailUrl(row) {
    if (row.link) return row.link;
    var id = parseInt(row.id, 10) || 0;
    return id > 0 ? (window.macLangPath || String)('/manga/' + id) : '#';
  }

  function card(row) {
    var pic = String(row.pic_thumb || row.pic || '').trim();
    var eps = parseInt(row.ep_count || row.page_count, 10) || 0;
    var html = '<div class="guess-card"><a href="' + esc(detailUrl(row)) + '" title="' + esc(row.name) + '">';
    html += '<div class="guess-thumb"><img class="lazyload" src="' + esc(pic) + '" data-original="' + esc(pic) + '" alt="">';
    if (eps > 0) {
      html += '<span class="guess-ep">' + eps + '<span data-lang="art_read_chapter_unit">' + _L('js_65abb08852', '话') + '</span></span>';
    }
    html += '</div><div class="guess-title">' + esc(row.name) + '</div></a></div>';
    return html;
  }

  function emptyHtml() {
    return (
      '<div class="content-detail-guess-empty" role="status">' +
      '<span class="content-detail-guess-empty__ico" aria-hidden="true"></span>' +
      '<p class="content-detail-guess-empty__title" data-lang="content_guess_empty">' + _L('js_28a58984e3', '暂无更多推荐') + '</p>' +
      '<p class="content-detail-guess-empty__hint" data-lang="content_guess_empty_hint">' + _L('js_176e4c0c7b', '稍后再来看看') + '</p>' +
      '</div>'
    );
  }

  function paint(root, rows, keepHtml) {
    if (!rows.length) {
      if (keepHtml) {
        root.innerHTML = keepHtml;
        return;
      }
      root.innerHTML = emptyHtml();
      return;
    }
    var html = '';
    for (var i = 0; i < rows.length; i++) html += card(rows[i]);
    root.innerHTML = html;
    if (window.MacCatalogMedia && typeof window.MacCatalogMedia.triggerLazyload === 'function') {
      window.MacCatalogMedia.triggerLazyload(root);
    }
  }

  /* ：照 v10 改用 `ajax/guess_manga`（总点击降序、前 5 页随机一页、服务端排除当前 id；v10 详情页传 tid=0），
     返回 v10 行形状 `{manga_id, manga_name, manga_pic, link, ep_count}`。 */
  function normalize(row) {
    return {
      id: row.manga_id,
      name: row.manga_name,
      pic: row.manga_pic,
      link: row.link,
      ep_count: row.ep_count
    };
  }

  function load(host, btn) {
    var scroll = host.querySelector('.content-detail-guess-scroll');
    if (!scroll) return;
    var prevHtml = scroll.innerHTML;
    var self = parseInt(host.getAttribute('data-manga-id'), 10) || 0;
    if (btn) {
      btn.classList.add('loading');
      btn.style.pointerEvents = 'none';
    }
    fetch('/ajax/guess_manga?id=' + self + '&tid=0&num=' + NUM, {credentials: 'same-origin'})
      .then(function (r) { return r.json(); })
      .then(function (res) {
        var rows = (res && res.code === 1 && Array.isArray(res.list) ? res.list : []).map(normalize);
        if (!rows.length) {
          /* 换一换不得清空：有旧内容则保留 */
          paint(scroll, [], prevHtml && prevHtml.indexOf('guess-card') !== -1 ? prevHtml : '');
          return;
        }
        paint(scroll, rows, '');
      })
      .catch(function () {
        if (prevHtml && prevHtml.indexOf('guess-card') !== -1) {
          scroll.innerHTML = prevHtml;
        }
      })
      .then(function () {
        if (btn) {
          btn.classList.remove('loading');
          btn.style.pointerEvents = '';
        }
      });
  }

  function init() {
    var host = document.querySelector('#manga_detail_page .content-detail-guess');
    if (!host) return;
    var btn = host.querySelector('.content-detail-guess-refresh');
    load(host, null);
    if (btn) {
      btn.addEventListener('click', function (ev) {
        if (ev && ev.preventDefault) ev.preventDefault();
        load(host, btn);
      });
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

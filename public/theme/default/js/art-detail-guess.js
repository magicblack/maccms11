// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
  'use strict';
  var NUM = 12;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;').replace(/</g, '&lt;')
      .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  }

  function detailUrl(row) {
    if (row.link) return row.link;
    var id = parseInt(row.id, 10) || 0;
    return id > 0 ? (window.macLangPath || String)('/art/' + id) : '#';
  }

  function textRow(row) {
    var name = String(row.name || '').trim() || _L('js_7f0425a8a6', '未命名');
    var blurb = String(row.blurb || '').trim();
    var hits = parseInt(row.hits, 10) || 0;
    var pages = parseInt(row.page_count, 10) || 0;
    var html = '<a class="art-guess-text-item" role="listitem" href="' + esc(detailUrl(row)) + '" title="' + esc(name) + '">';
    html += '<span class="art-guess-text-item__title">' + esc(name) + '</span>';
    if (blurb) {
      html += '<span class="art-guess-text-item__blurb">' + esc(blurb) + '</span>';
    }
    html += '<span class="art-guess-text-item__meta">';
    if (pages > 0) {
      html += '<span>' + pages + '<span data-lang="art_read_chapter_unit">' + _L('art_read_chapter_unit', '章') + '</span></span>';
    }
    if (row.hits != null) {
      html += '<span>' + _L('js_reads_n', '{n}阅读', {n: hits}) + '</span>';
    }
    html += '</span></a>';
    return html;
  }

  function emptyHtml() {
    return (
      '<div class="art-guess-text-empty" role="status">' +
      '<span class="art-guess-text-empty__ico" aria-hidden="true"></span>' +
      '<p class="art-guess-text-empty__title" data-lang="content_guess_empty">' + _L('js_28a58984e3', '暂无更多推荐') + '</p>' +
      '<p class="art-guess-text-empty__hint" data-lang="content_guess_empty_hint">' + _L('js_176e4c0c7b', '稍后再来看看') + '</p>' +
      '</div>'
    );
  }

  function paint(root, rows, keepHtml) {
    if (!rows.length) {
      if (keepHtml) {
        root.innerHTML = keepHtml;
        return keepHtml;
      }
      root.innerHTML = emptyHtml();
      return '';
    }
    var html = '';
    for (var i = 0; i < rows.length; i++) html += textRow(rows[i]);
    root.innerHTML = html;
    return html;
  }

  /* ：照 v10 改用 `ajax/guess_art`（总点击降序、前 5 页随机一页、服务端排除当前 id；v10 详情页传 tid=0），
     返回 v10 行形状 `{art_id, art_name, art_pic, link, page_total}`。 */
  function normalize(row) {
    return {
      id: row.art_id,
      name: row.art_name,
      pic: row.art_pic,
      link: row.link,
      page_count: row.page_total
    };
  }

  function load(host, btn) {
    var scroll = host.querySelector('.content-detail-guess-scroll');
    if (!scroll) return;
    var prevHtml = scroll.innerHTML;
    var self = parseInt(host.getAttribute('data-art-id'), 10) || 0;
    if (btn) {
      btn.classList.add('loading');
      btn.style.pointerEvents = 'none';
    }
    fetch('/ajax/guess_art?id=' + self + '&tid=0&num=' + NUM, {credentials: 'same-origin'})
      .then(function (r) { return r.json(); })
      .then(function (res) {
        var rows = (res && res.code === 1 && Array.isArray(res.list) ? res.list : []).map(normalize);
        if (!rows.length) {
          /* 换一换不得清空：有旧内容则保留 */
          paint(scroll, [], prevHtml && prevHtml.indexOf('art-guess-text-item') !== -1 ? prevHtml : '');
          return;
        }
        paint(scroll, rows, '');
      })
      .catch(function () {
        if (prevHtml && prevHtml.indexOf('art-guess-text-item') !== -1) {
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
    var host = document.querySelector('.art_sider_row.content-detail-guess');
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

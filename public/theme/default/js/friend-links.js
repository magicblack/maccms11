(function () {
  'use strict';

  var LIST_ID = 'js-home-link-list';

  function esc(text) {
    return String(text == null ? '' : text)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  
  function safeUrl(url) {
    var value = String(url == null ? '' : url).trim();
    return /^(https?:)?\/\//i.test(value) || value.charAt(0) === '/' ? value : '#';
  }

  function render(rows) {
    var html = '';
    for (var i = 0; i < rows.length; i++) {
      var row = rows[i] || {};
      html +=
        '<li><a href="' + esc(safeUrl(row.url)) + '" target="_blank" rel="noopener noreferrer">' +
        esc(row.name || '') +
        '</a></li>';
    }
    return html + '<div class="clear"></div>';
  }

  function start() {
    var list = document.getElementById(LIST_ID);
    if (!list) return;

    var limit = parseInt(list.getAttribute('data-limit'), 10);
    if (isNaN(limit) || limit <= 0) limit = 50;

    fetch('/api/links', {
      headers: { Accept: 'application/json' },
      credentials: 'same-origin'
    })
      .then(function (response) {
        return response.ok ? response.json() : null;
      })
      .then(function (json) {
        var rows = json && json.data && Array.isArray(json.data.items) ? json.data.items : [];
        list.classList.remove('home-skeleton');
        var sliced = rows.slice(0, limit);
        

        if (!sliced.length) {
          var box = document.getElementById('link');
          if (box) {
            box.hidden = true;
            box.style.setProperty('display', 'none', 'important');
            // 包层仍有 margin（如 .user-index-friendlink-wrap），空数据时一并收掉
            var wrap = box.closest(
              '.user-index-friendlink-wrap, .content-detail-friendlink-wrap'
            );
            if (wrap) {
              wrap.classList.add('is-empty');
              wrap.classList.remove('has-links');
              wrap.style.setProperty('display', 'none', 'important');
              wrap.style.setProperty('margin', '0', 'important');
            }
          }
          return;
        }
        list.innerHTML = render(sliced);
        var linkBox = document.getElementById('link');
        if (linkBox) {
          var parentWrap = linkBox.closest(
            '.user-index-friendlink-wrap, .content-detail-friendlink-wrap'
          );
          if (parentWrap) {
            parentWrap.classList.add('has-links');
            parentWrap.classList.remove('is-empty');
          }
        }
      })
      .catch(function () {});
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();

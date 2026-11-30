(function () {
  'use strict';

  var API = '/api/plugins/kanjutheme/playlists';

  function label(page, key, fallback) {
    return page.getAttribute('data-k-pl-' + key) || fallback;
  }

  function toast(message) {
    if (typeof window.kanjuToast === 'function') window.kanjuToast(message);
  }

  function bearer() {
    var token = window.__kanjuBearer || '';
    if (!token && typeof getMacUserToken === 'function') token = getMacUserToken() || '';
    return token;
  }

  function request(url, method) {
    var headers = { Accept: 'application/json' };
    var token = bearer();
    if (token) headers.Authorization = 'Bearer ' + token;
    return fetch(url, { method: method, credentials: 'same-origin', headers: headers }).then(function (res) {
      return res.json().catch(function () { return null; }).then(function (body) {
        if (!res.ok || !body || body.status !== 'ok') {
          var err = new Error((body && body.message) || 'request_failed');
          err.status = res.status;
          err.body = body;
          throw err;
        }
        return body.data;
      });
    });
  }

  function selectedCells(page) {
    // querySelectorAll 返回 NodeList，浏览器里没有 .filter()；先转数组再筛。
    return Array.prototype.slice.call(page.querySelectorAll('[data-k-pl-item-id]')).filter(function (cell) {
      return !cell.removed;
    });
  }

  function selectedItems(page) {
    return selectedCells(page).filter(function (cell) {
      var box = cell.querySelector('[data-k-pl-item-check]');
      return !!box && box.checked;
    });
  }

  function syncSelection(page) {
    var items = selectedItems(page);
    var prefix = label(page, 'selected-prefix', '已选 {n} 项');
    var counter = page.querySelector('[data-k-pl-selected]');
    var remove = page.querySelector('[data-k-pl-remove-selected]');
    if (counter) counter.textContent = prefix.replace('{n}', String(items.length));
    if (remove) remove.disabled = items.length === 0;
  }

  function enterManage(page, on) {
    page.classList.toggle('is-managing', on);
    var manage = page.querySelector('[data-k-pl-manage]');
    var done = page.querySelector('[data-k-pl-done]');
    var toolbar = page.querySelector('[data-k-pl-toolbar]');
    var managebar = page.querySelector('[data-k-pl-managebar]');
    if (manage) manage.hidden = on;
    if (done) done.hidden = !on;
    if (toolbar) toolbar.hidden = !on;
    if (managebar) managebar.hidden = !on;
    if (!on) {
      selectedCells(page).forEach(function (cell) {
        var box = cell.querySelector('[data-k-pl-item-check]');
        if (box) box.checked = false;
      });
    }
    syncSelection(page);
  }

  function removeSelected(page) {
    var items = selectedItems(page);
    if (!items.length) return;
    var message = label(page, 'remove-confirm', '确认移除选中的 {n} 部影片？');
    if (typeof window.confirm === 'function' && !window.confirm(message.replace('{n}', String(items.length)))) return;

    var playlistId = page.getAttribute('data-k-pl-id');
    var cells = items.map(function (cell) {
      return { node: cell, id: cell.getAttribute('data-k-pl-item-id') };
    });
    var success = label(page, 'remove-ok', '已移除 {n} 部影片');
    var failed = page.getAttribute('data-k-pl-act-failed') || '操作失败';
    // 逐条尝试：部分失败时仍移除已成功项，并提示真实失败，避免 DOM 与服务器不一致。
    Promise.all(cells.map(function (item) {
      return request(API + '/' + encodeURIComponent(playlistId) + '/items/' + encodeURIComponent(item.id), 'DELETE')
        .then(function () { return { ok: true, item: item }; }, function (err) { return { ok: false, item: item, err: err }; });
    })).then(function (results) {
      var done = [];
      var firstErr = null;
      results.forEach(function (row) {
        if (row.ok) {
          if (typeof row.item.node.remove === 'function') row.item.node.remove();
          else row.item.node.removed = true;
          done.push(row.item);
        } else if (!firstErr) {
          firstErr = row.err;
        }
      });
      syncSelection(page);
      if (firstErr) toast((firstErr.body && firstErr.body.message) || failed);
      else toast(success.replace('{n}', String(done.length)));
    });
  }

  function deletePlaylist(page) {
    var message = label(page, 'delete-confirm', '确认删除整个片单？此操作不可恢复。');
    if (typeof window.confirm === 'function' && !window.confirm(message)) return;
    var playlistId = page.getAttribute('data-k-pl-id');
    var success = label(page, 'delete-ok', '片单已删除');
    var failed = page.getAttribute('data-k-pl-act-failed') || '操作失败';
    request(API + '/' + encodeURIComponent(playlistId), 'DELETE').then(function () {
      toast(success);
      if (typeof window.location.assign === 'function') window.location.assign('/playlists');
      else window.location.href = '/playlists';
    }).catch(function (err) {
      toast((err && err.body && err.body.message) || failed);
    });
  }

  document.addEventListener('click', function (e) {
    var target = e.target && e.target.closest ? e.target : null;
    if (!target) return;
    var manage = target.closest('[data-k-pl-manage]') || null;
    var done = target.closest('[data-k-pl-done]') || null;
    var selectAll = target.closest('[data-k-pl-select-all]') || null;
    var remove = target.closest('[data-k-pl-remove-selected]') || null;
    var del = target.closest('[data-k-pl-delete-playlist]') || null;
    var page = target.closest('.k-pldet') || null;
    if (!page || !(manage || done || selectAll || remove || del)) return;
    if (!page || !document.body.contains(page)) return;
    e.preventDefault();
    if (manage || done) {
      enterManage(page, !!manage);
      return;
    }
    if (selectAll) {
      var cells = selectedCells(page);
      var allChecked = cells.length > 0 && cells.every(function (cell) {
        var box = cell.querySelector('[data-k-pl-item-check]');
        return !!box && box.checked;
      });
      cells.forEach(function (cell) {
        var box = cell.querySelector('[data-k-pl-item-check]');
        if (box) box.checked = !allChecked;
      });
      syncSelection(page);
      return;
    }
    if (remove) removeSelected(page);
    if (del) deletePlaylist(page);
  });

  document.addEventListener('change', function (e) {
    var box = e.target && e.target.closest ? e.target.closest('[data-k-pl-item-check]') : null;
    if (!box) return;
    var page = box.closest('.k-pldet');
    if (page) syncSelection(page);
  });
}());

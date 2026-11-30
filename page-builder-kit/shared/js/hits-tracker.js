/**
 * 播放/阅读页人气计数上报。
 *
 * v11 使用 `POST /api/{vods|arts|mangas}/{id}/hit`（v10 的 `index.php/ajax/hits` 已移除）。
 * PB 播放器根节点带 `data-mid`（1/12/2）与 `data-id`，页面加载时上报一次。
 */
(function (win, doc) {
  'use strict';

  var MID_SEG = { 1: 'vods', 2: 'arts', 12: 'mangas' };

  function apiBase() {
    var p = (win.maccms && win.maccms.path != null) ? String(win.maccms.path) : '';
    return p.replace(/\/+$/, '');
  }

  function findTarget() {
    var nodes = doc.querySelectorAll(
      '[data-component="vod_player"][data-mid][data-id],' +
      '[data-component="manga_player"][data-mid][data-id],' +
      '[data-component="novel_player"][data-mid][data-id]'
    );
    for (var i = 0; i < nodes.length; i++) {
      var mid = parseInt(nodes[i].getAttribute('data-mid'), 10) || 0;
      var id = parseInt(nodes[i].getAttribute('data-id'), 10) || 0;
      if (mid > 0 && id > 0) {
        return { mid: mid, id: id };
      }
    }
    return null;
  }

  function hitUrl(target) {
    var seg = MID_SEG[target.mid];
    if (!seg) {
      return '';
    }
    return apiBase() + '/api/' + seg + '/' + target.id + '/hit';
  }

  function report(target) {
    var url = hitUrl(target);
    if (!url) {
      return;
    }
    if (typeof win.fetch === 'function') {
      win.fetch(url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
      }).catch(function () {});
      return;
    }
    try {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', url, true);
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.send();
    } catch (e) {}
  }

  function boot() {
    if (win.__macHitsReported) {
      return;
    }
    var target = findTarget();
    if (!target) {
      return;
    }
    win.__macHitsReported = true;
    report(target);
  }

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window, document);

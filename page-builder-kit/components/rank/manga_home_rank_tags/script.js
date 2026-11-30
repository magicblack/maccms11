/**
 * manga_home_rank_tags — tabbed rank boards with tag meta
 */
(function (win, doc) {
  'use strict';

  function activateRankTab(root, key) {
    var tabs = root.querySelectorAll('[data-rank-tab]');
    var boards = root.querySelectorAll('[data-rank-board]');
    Array.prototype.forEach.call(tabs, function (b) {
      var on = b.getAttribute('data-rank-tab') === key;
      b.classList.toggle('is-on', on);
      b.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    Array.prototype.forEach.call(boards, function (board) {
      var on = board.getAttribute('data-rank-board') === key;
      board.classList.toggle('is-on', on);
      board.hidden = !on;
    });
  }

  function initRank(root) {
    if (!root || root._rankInited) return;
    root._rankInited = true;
    root.addEventListener('click', function (e) {
      var btn = e.target && e.target.closest ? e.target.closest('[data-rank-tab]') : null;
      if (!btn || !root.contains(btn)) return;
      e.preventDefault();
      var key = btn.getAttribute('data-rank-tab');
      if (!key) return;
      activateRankTab(root, key);
    });
  }

  function boot() {
    var nodes = doc.querySelectorAll('[data-component="manga_home_rank_tags"][data-rankpage]');
    Array.prototype.forEach.call(nodes, initRank);
  }

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window, document);

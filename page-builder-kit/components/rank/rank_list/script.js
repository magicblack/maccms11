/**
 * rank_list fill：首页 columns 侧栏「排行 + 补位推荐」。
 * 仅当排行所在栏与其它栏并排时显示补位卡片，并按整行裁剪到不超过最高相邻栏，
 * 使排行卡底部与「最新更新」对齐；栏位堆叠（手机）时保持 hidden，榜单只占 5-6 条高度。
 */
(function () {
  'use strict';

  var COLS = 2;

  function isStacked(col) {
    var grid = col.parentElement;
    if (!grid) {
      return true;
    }
    var tpl = window.getComputedStyle(grid).gridTemplateColumns || '';
    return tpl.split(' ').filter(Boolean).length < 2;
  }

  function siblingHeight(col) {
    var max = 0;
    var kids = col.parentElement ? col.parentElement.children : [];
    for (var i = 0; i < kids.length; i++) {
      if (kids[i] !== col) {
        max = Math.max(max, kids[i].getBoundingClientRect().height);
      }
    }
    return max;
  }

  function fit(fill) {
    var col = fill.closest('.bili-columns__col');
    var items = fill.querySelectorAll('.pb-rank-list__fill-item');
    var i;
    if (!col || !items.length || isStacked(col)) {
      fill.hidden = true;
      return;
    }
    var target = siblingHeight(col);
    fill.hidden = false;
    for (i = 0; i < items.length; i++) {
      items[i].hidden = false;
    }
    var shown = items.length;
    // 不足一行就整块隐藏，避免只剩标题
    while (shown > 0 && col.getBoundingClientRect().height > target + 1) {
      var drop = shown % COLS || COLS;
      for (i = 0; i < drop; i++) {
        shown--;
        items[shown].hidden = true;
      }
    }
    if (shown === 0) {
      fill.hidden = true;
    }
  }

  function init() {
    var fills = document.querySelectorAll('[data-rank-fill]');
    if (!fills.length) {
      return;
    }
    var raf = 0;
    function fitAll() {
      raf = 0;
      for (var i = 0; i < fills.length; i++) {
        fit(fills[i]);
      }
    }
    function schedule() {
      if (!raf) {
        raf = window.requestAnimationFrame(fitAll);
      }
    }
    fitAll();
    window.addEventListener('resize', schedule);
    window.addEventListener('load', schedule);
    // 相邻栏图片懒加载 / 封面比例校正会改变高度；只观察相邻栏，避免与自身裁剪互相触发
    if (window.ResizeObserver) {
      var ro = new ResizeObserver(schedule);
      for (var i = 0; i < fills.length; i++) {
        var col = fills[i].closest('.bili-columns__col');
        var kids = col && col.parentElement ? col.parentElement.children : [];
        for (var j = 0; j < kids.length; j++) {
          if (kids[j] !== col) {
            ro.observe(kids[j]);
          }
        }
      }
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

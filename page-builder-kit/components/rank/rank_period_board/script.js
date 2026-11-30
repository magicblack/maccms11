(function () {
  'use strict';

  function periodFromHash() {
    var hash = (window.location.hash || '').replace(/^#/, '').trim().toLowerCase();
    return hash === 'day' || hash === 'week' || hash === 'month' ? hash : '';
  }

  /**
   * 日/月面板默認 hidden：首屏 MacTheme.init 時圖片寬高為 0，cover.orient 會跳過；
   * 切到該周期後須對可見面板再跑一次懶載與封面朝向（與周榜一致，#1781）。
   */
  function refreshVisiblePanelCovers(root, period) {
    var panel = root.querySelector('[data-rank-period-panel="' + period + '"]');
    if (!panel || panel.hasAttribute('hidden')) {
      return;
    }
    var mt = window.MacTheme;
    if (!mt || typeof mt.refresh !== 'function') {
      return;
    }
    requestAnimationFrame(function () {
      mt.refresh(panel);
    });
  }

  function activate(root, period) {
    if (!period) {
      period = root.getAttribute('data-default-period') || 'week';
    }
    if (period !== 'day' && period !== 'week' && period !== 'month') {
      period = 'week';
    }
    root.setAttribute('data-period', period);
    root.querySelectorAll('[data-period]').forEach(function (tab) {
      if (!tab.classList.contains('pb-rank-period__tab')) {
        return;
      }
      var on = tab.getAttribute('data-period') === period;
      tab.classList.toggle('is-on', on);
      tab.setAttribute('aria-selected', on ? 'true' : 'false');
    });
    root.querySelectorAll('[data-rank-period-panel]').forEach(function (panel) {
      var show = panel.getAttribute('data-rank-period-panel') === period;
      panel.hidden = !show;
    });
    refreshVisiblePanelCovers(root, period);
  }

  function init(root) {
    activate(root, periodFromHash());
    window.addEventListener('hashchange', function () {
      activate(root, periodFromHash());
    });
  }

  function boot() {
    document.querySelectorAll('[data-component="rank_period_board"]').forEach(init);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();

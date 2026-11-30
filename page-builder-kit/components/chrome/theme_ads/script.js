/**
 * theme_ads — close handlers for double / bottom slots.
 * Mirrors default ads.twig inline jQuery + foot-hlstem close_ads_btn,
 * without requiring default theme JS.
 */
(function () {
  'use strict';

  function onReady(fn) {
    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', fn);
    } else {
      fn();
    }
  }


  /** When icon1 marquee track (2 copies) is not wider than viewport, center and stop scroll. */
  function layoutIcon1Marquees() {
    document.querySelectorAll('.ads_icon1-marquee').forEach(function (root) {
      var vp = root.querySelector('.ads_icon1-marquee-viewport');
      var track = root.querySelector('.ads_icon1-marquee-track');
      if (!vp || !track) return;
      root.classList.remove('is-centered');
      // Force layout with both groups visible / animation styles applied
      void track.offsetWidth;
      if (track.scrollWidth <= vp.clientWidth + 1) {
        root.classList.add('is-centered');
      }
    });
  }

  function markFootStem() {
    var o = document.getElementById('bottom_ads');
    if (!o || o.offsetHeight <= 0) return;
    document.querySelectorAll('.foot').forEach(function (el) {
      el.classList.add('foot_stem');
    });
  }

  /** 把素材里 position:fixed;bottom:0;z-index:999999 打回文档流，再抬父级 bottom。 */
  function flattenNestedFixedAds(root) {
    var nodes = root.querySelectorAll('*');
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      var styleAttr = el.getAttribute('style') || '';
      var isFixed = /position\s*:\s*fixed/i.test(styleAttr)
        || window.getComputedStyle(el).position === 'fixed';
      if (!isFixed) {
        continue;
      }
      el.style.setProperty('position', 'relative', 'important');
      el.style.setProperty('bottom', 'auto', 'important');
      el.style.setProperty('top', 'auto', 'important');
      el.style.setProperty('left', 'auto', 'important');
      el.style.setProperty('right', 'auto', 'important');
      el.style.setProperty('width', '100%', 'important');
      el.style.setProperty('max-width', '100%', 'important');
      el.style.setProperty('z-index', '1', 'important');
    }
  }

  /** 底栏 chrome：全局 Tab、PB 底栏、小说/漫画阅读器操作条（地飘须抬到其上方）。 */
  var BOTTOM_CHROME_SELECTORS = [
    '.np2-tabbar',
    '.pb-bottom-nav',
    '.novel-player__bar',
    '.manga-player__bar',
  ];

  function measureBottomChromeHeight() {
    var maxH = 0;
    for (var s = 0; s < BOTTOM_CHROME_SELECTORS.length; s++) {
      var nodes = document.querySelectorAll(BOTTOM_CHROME_SELECTORS[s]);
      for (var i = 0; i < nodes.length; i++) {
        var el = nodes[i];
        var cs = window.getComputedStyle(el);
        if (cs.display === 'none' || cs.visibility === 'hidden') {
          continue;
        }
        var rect = el.getBoundingClientRect();
        if (rect.height < 1) {
          continue;
        }
        var h = Math.ceil(window.innerHeight - rect.top);
        if (h < 1) {
          h = Math.ceil(rect.height);
        }
        if (h > maxH) {
          maxH = h;
        }
      }
    }
    return maxH;
  }

  /** 底飘抬到真实底栏上方，避免挡住 pb-bottom-nav / np2-tabbar / 阅读器操作条。 */
  function syncBottomAdChrome() {
    var ad = document.getElementById('bottom_ads');
    if (!ad) {
      document.documentElement.classList.remove('has-hl-bottom-ads');
      document.documentElement.style.removeProperty('--pb-bottom-chrome-h');
      return;
    }
    flattenNestedFixedAds(ad);
    if (ad.offsetHeight <= 0) {
      document.documentElement.classList.remove('has-hl-bottom-ads');
      document.documentElement.style.removeProperty('--pb-bottom-chrome-h');
      ad.style.removeProperty('bottom');
      ad.style.removeProperty('transform');
      return;
    }
    document.documentElement.classList.add('has-hl-bottom-ads');
    var h = measureBottomChromeHeight();
    if (h < 1) {
      // 底栏不可见（桌面宽度 / 横屏切回）：撤掉上一次抬高时写的内联值，交回 CSS 默认 bottom:0。
      document.documentElement.style.removeProperty('--pb-bottom-chrome-h');
      ad.style.removeProperty('bottom');
      ad.style.removeProperty('transform');
      ad.style.removeProperty('z-index');
      return;
    }
    h += 2;
    var px = h + 'px';
    document.documentElement.style.setProperty('--pb-bottom-chrome-h', px);
    ad.style.setProperty('bottom', px, 'important');
    ad.style.setProperty('transform', 'none', 'important');
  }

  function bind() {
    document.addEventListener('click', function (ev) {
      var t = ev.target;
      if (!t || !t.closest) return;
      if (t.closest('.close_ads_lbtn')) {
        var left = document.getElementById('LeftDiv');
        if (left) left.remove();
        ev.preventDefault();
        return;
      }
      if (t.closest('.close_ads_rbtn')) {
        var right = document.getElementById('RightDiv');
        if (right) right.remove();
        ev.preventDefault();
        return;
      }
      if (t.closest('.close_ads_btn')) {
        var bottom = document.getElementById('bottom_ads');
        if (bottom) bottom.remove();
        document.querySelectorAll('.foot').forEach(function (el) {
          el.classList.remove('foot_stem');
        });
        syncBottomAdChrome();
        ev.preventDefault();
      }
    });
    markFootStem();
    syncBottomAdChrome();
    layoutIcon1Marquees();
    window.addEventListener('resize', function () {
      layoutIcon1Marquees();
      syncBottomAdChrome();
    });
  }

  onReady(bind);
  onReady(function () {
    // Icons may load late and change track width
    document.querySelectorAll('.ads_icon1-marquee img').forEach(function (img) {
      if (!img.complete) img.addEventListener('load', layoutIcon1Marquees);
    });
    setTimeout(function () {
      layoutIcon1Marquees();
      syncBottomAdChrome();
    }, 0);
    setTimeout(syncBottomAdChrome, 350);
  });
})();

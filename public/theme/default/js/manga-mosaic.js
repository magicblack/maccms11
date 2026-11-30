/**
 * manga_mosaic_hero — twigspike manga/index mosaic carousel
 *
 * PC（>900px）：卡片尺寸维持出厂值（--mc-h 只跟视口高度走，一组约 858px，宽屏下一组
 * 铺不满一屏）。这里靠**克隆套数**补齐右侧——按视口宽度克隆足够多份原始组，位置由
 * 「套下标 copy + 组下标 i」决定；前进/后退越界时先动画到越界位置，再用一次不带过渡的
 * 静默折回（period 套），因为每一套内容完全相同，视觉位置不变。于是切换永远向前、不会
 * 撞到边界，也不会留白。
 *
 * H5（≤900px）：不克隆，沿用原生横向滚动 + scroll-snap。
 */
(function (win, doc) {
  'use strict';

  var GAP = 8;          /* 与 CSS --mc-gap 一致 */
  var FOCUS_AT = 0.36;  /* 焦点卡片中心落在视口宽度的 36% */
  var SNAP_MS = 620;    /* CSS transition 0.55s，留一点余量 */

  function initMosaic(root) {
    if (!root || root._mosaicInited) return;
    root._mosaicInited = true;
    var vp = root.querySelector('.mc-mosaic__viewport');
    var track = root.querySelector('.mc-mosaic__track');
    var dots = Array.prototype.slice.call(root.querySelectorAll('.mc-mosaic__dot'));
    var btns = Array.prototype.slice.call(root.querySelectorAll('.mc-mosaic__nav'));
    if (!vp || !track) return;
    var base = Array.prototype.slice.call(track.children);
    var n = base.length;
    if (n < 1) return;

    var mobileMQ = win.matchMedia ? win.matchMedia('(max-width: 900px)') : null;
    var copy = 0;         /* 焦点组所在的套下标 */
    var i = 0;            /* 焦点组在套内的下标 */
    var period = 1;       /* 静默折回的套数 */
    var timer = null;
    var pending = null;   /* 待静默折回的目标 */
    var snapTimer = null;
    var resizeTimer = null;

    function isMobile() { return !!(mobileMQ && mobileMQ.matches); }

    function reduceMotion() {
      return !!(win.matchMedia && win.matchMedia('(prefers-reduced-motion: reduce)').matches);
    }

    function groupAt(c, k) { return track.children[c * n + k] || null; }

    function focusCardOf(el) { return el.querySelector('.mc-mosaic__card--tall') || el; }

    /** 一套（n 个组 + 组间距）的宽度，含与下一套之间的间距 */
    function setWidth() {
      var total = 0;
      base.forEach(function (g, k) {
        total += g.getBoundingClientRect().width;
        if (k < n - 1) total += GAP;
      });
      return total + GAP;
    }

    function dropClones() {
      while (track.children.length > n) {
        track.removeChild(track.lastElementChild);
      }
    }

    function addCopies(count) {
      for (var c = 0; c < count; c += 1) {
        base.forEach(function (g) {
          var clone = g.cloneNode(true);
          clone.classList.remove('is-focus');
          clone.setAttribute('aria-hidden', 'true');
          Array.prototype.forEach.call(clone.querySelectorAll('a'), function (a) {
            a.setAttribute('tabindex', '-1');
          });
          track.appendChild(clone);
        });
      }
    }

    function markFocus() {
      Array.prototype.forEach.call(track.children, function (el, k) {
        el.classList.toggle('is-focus', k === copy * n + i);
      });
      dots.forEach(function (d) {
        d.classList.toggle('is-on', Math.floor((parseInt(d.getAttribute('data-i'), 10) || 0) / 6) === i);
      });
    }

    /**
     * 焦点卡片中心落到视口 36% 处所需的位移。
     * 不夹取：左侧有 copy-1 套、右侧有 sets-1-copy 套兜底。
     *
     * 用「与 track 的矩形差」而不是 offsetLeft：未聚焦的组带
     * `filter: brightness(.72)`（见 CSS），而 filter 会让该元素成为后代的
     * offsetParent，于是切换瞬间 offsetLeft 读到的是相对组的 0、过渡结束后才变成
     * 相对 track 的值——同一函数两次调用结果不同。矩形差与 filter 无关。
     */
    function targetLeft() {
      var el = groupAt(copy, i);
      if (!el) return 0;
      var card = focusCardOf(el);
      var trackLeft = track.getBoundingClientRect().left;
      var cardRect = card.getBoundingClientRect();
      return cardRect.left - trackLeft + cardRect.width / 2 - vp.clientWidth * FOCUS_AT;
    }

    function applyTransform() {
      track.style.transform = 'translateX(' + (-targetLeft()) + 'px)';
    }

    /** 不带过渡地跳到另一套的同一视觉位置 */
    function jumpTo(c, k) {
      copy = c;
      i = k;
      track.style.transition = 'none';
      applyTransform();
      void track.offsetWidth;
      track.style.transition = '';
    }

    function paint() {
      markFocus();
      if (isMobile()) {
        var el = groupAt(0, i);
        if (el && typeof vp.scrollTo === 'function') {
          vp.scrollTo({ left: el.offsetLeft, behavior: reduceMotion() ? 'auto' : 'smooth' });
        }
        return;
      }
      applyTransform();
    }

    function doSnap() {
      win.clearTimeout(snapTimer);
      if (!pending) return;
      var to = pending;
      pending = null;
      jumpTo(to.copy, to.i);
      markFocus();
    }

    /** 以「绝对组序号」移动 delta 组（可为负、可跨多步） */
    function go(delta) {
      if (!delta) return;
      if (isMobile()) {
        i = (((i + delta) % n) + n) % n;
        paint();
        return;
      }
      var abs = copy * n + i + delta;
      var c = Math.floor(abs / n);
      var k = ((abs % n) + n) % n;
      var folded = c;
      while (folded > period) folded -= period;
      while (folded < 1) folded += period;
      copy = c;
      i = k;
      pending = folded === c ? null : { copy: folded, i: k };
      paint();
      if (pending) {
        win.clearTimeout(snapTimer);
        snapTimer = win.setTimeout(doSnap, SNAP_MS);
      }
    }

    function build() {
      dropClones();
      pending = null;
      if (isMobile()) {
        copy = 0;
        paint();
        return;
      }
      var w = setWidth();
      var need = Math.max(3, Math.ceil(vp.clientWidth / w) + 2);
      addCopies(need);
      period = Math.max(1, need - 2);
      copy = 1;
      paint();
    }

    function arm() {
      win.clearInterval(timer);
      if (reduceMotion()) return;
      timer = win.setInterval(function () { go(1); }, 5200);
    }

    dots.forEach(function (d) {
      d.addEventListener('click', function () {
        go(Math.floor((parseInt(d.getAttribute('data-i'), 10) || 0) / 6) - i);
        arm();
      });
    });
    btns.forEach(function (b) {
      b.addEventListener('click', function () {
        go(parseInt(b.getAttribute('data-dir'), 10) || 1);
        arm();
      });
    });
    root.addEventListener('mouseenter', function () { win.clearInterval(timer); });
    root.addEventListener('mouseleave', arm);

    track.addEventListener('transitionend', function (e) {
      if (e.target !== track || e.propertyName !== 'transform') return;
      doSnap();
    });

    win.addEventListener('resize', function () {
      win.clearTimeout(resizeTimer);
      resizeTimer = win.setTimeout(build, 150);
    });

    var scrollRAF = null;
    vp.addEventListener('scroll', function () {
      if (!isMobile() || scrollRAF) return;
      scrollRAF = win.requestAnimationFrame(function () {
        scrollRAF = null;
        var closest = 0;
        var minDist = Infinity;
        base.forEach(function (g, k) {
          var d = Math.abs(g.offsetLeft - vp.scrollLeft);
          if (d < minDist) { minDist = d; closest = k; }
        });
        i = closest;
        markFocus();
      });
    }, { passive: true });

    build();
    arm();
  }

  function boot() {
    var nodes = doc.querySelectorAll('[data-component="manga_mosaic_hero"][data-mc-mosaic]');
    Array.prototype.forEach.call(nodes, initMosaic);
  }

  if (doc.readyState === 'loading') {
    doc.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})(window, document);

(function () {
  'use strict';

  var CAROUSEL_MS = 5000;
  var HSCROLL_MS = 4000;
  var SWAP_EVENTS = ['htmx:after:swap', 'htmx:afterSwap', 'htmx:after:settle', 'htmx:afterSettle'];

  function prefersReducedMotion() {
    return typeof window.matchMedia === 'function' &&
      window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  }

  function viewportWidth(root) {
    var vw = root.querySelector('.lulu-ad-carousel__viewport');
    var w = vw ? vw.getBoundingClientRect().width : 0;
    if (w > 0) return w;
    w = root.getBoundingClientRect().width;
    return w > 0 ? w : 0;
  }

  function initCarousel(root) {
    if (root.getAttribute('data-lulu-carousel-ready') === '1') return;
    var track = root.querySelector('.lulu-ad-carousel__track');
    var slides = root.querySelectorAll('.lulu-ad-carousel__slide');
    var dots = root.querySelectorAll('.lulu-ad-carousel__dot');
    if (!track || slides.length < 2) return;
    root.setAttribute('data-lulu-carousel-ready', '1');

    var i = 0;
    var timer = null;
    var paused = false;
    var hover = false;
    var focus = false;

    function go(n, instant) {
      i = ((n % slides.length) + slides.length) % slides.length;
      var w = viewportWidth(root);
      if (w <= 0) {
        setTimeout(function () { go(i, true); }, 50);
        return;
      }
      if (instant) {
        track.style.transition = 'none';
        track.style.transform = 'translateX(' + (-i * w) + 'px)';
        // force reflow then restore
        void track.offsetWidth;
        track.style.transition = '';
      } else {
        track.style.transform = 'translateX(' + (-i * w) + 'px)';
      }
      slides.forEach(function (s, idx) { s.classList.toggle('is-active', idx === i); });
      dots.forEach(function (d, idx) { d.classList.toggle('is-active', idx === i); });
    }

    function armTimer() {
      if (timer) clearInterval(timer);
      timer = null;
      if (paused || hover || focus || prefersReducedMotion()) return;
      timer = setInterval(function () { go(i + 1); }, CAROUSEL_MS);
    }

    function stopTimer() {
      if (timer) clearInterval(timer);
      timer = null;
    }

    // Pause only on real hover (mouse), not sticky touch pointerenter.
    root.addEventListener('mouseenter', function () { hover = true; stopTimer(); });
    root.addEventListener('mouseleave', function () { hover = false; armTimer(); });
    root.addEventListener('focusin', function () { focus = true; stopTimer(); });
    root.addEventListener('focusout', function () {
      focus = root.contains(document.activeElement);
      if (!focus) armTimer();
    });

    dots.forEach(function (d, idx) {
      d.style.pointerEvents = 'auto';
      d.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        go(idx);
        armTimer();
      });
    });

    var startX = 0;
    var dragging = false;
    track.addEventListener('pointerdown', function (ev) {
      dragging = true;
      startX = ev.clientX;
      stopTimer();
      try { track.setPointerCapture(ev.pointerId); } catch (e) {}
    });
    track.addEventListener('pointerup', function (ev) {
      if (!dragging) return;
      dragging = false;
      var dx = ev.clientX - startX;
      if (Math.abs(dx) > 40) go(i + (dx < 0 ? 1 : -1));
      armTimer();
    });
    track.addEventListener('pointercancel', function () { dragging = false; armTimer(); });
    window.addEventListener('resize', function () { go(i, true); });
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) stopTimer();
      else armTimer();
    });

    go(0, true);
    armTimer();
  }

  function initHScroll(root) {
    var scroller = root.querySelector('.lulu-ad-hscroll');
    if (!scroller || scroller.getAttribute('data-lulu-hscroll-ready') === '1') return;
    var cards = scroller.querySelectorAll('.lulu-ad-card');
    if (cards.length < 2) return;
    scroller.setAttribute('data-lulu-hscroll-ready', '1');

    var timer = null;
    var hover = false;
    var focus = false;
    var interacting = false;

    function gapPx() {
      var st = window.getComputedStyle(scroller);
      var g = parseFloat(st.columnGap || st.gap || '0');
      return isFinite(g) ? g : 6;
    }

    function cardStep() {
      var card = cards[0].getBoundingClientRect().width;
      return card + gapPx();
    }

    function pageItems() {
      var step = cardStep();
      if (step <= 0) return 1;
      return Math.max(1, Math.round((scroller.clientWidth + gapPx()) / step));
    }

    function maxLeft() {
      return Math.max(0, scroller.scrollWidth - scroller.clientWidth);
    }

    function tick() {
      if (hover || focus || interacting || document.hidden) return;
      if (scroller.scrollWidth <= scroller.clientWidth + 1) return;
      var step = cardStep() * pageItems();
      if (step <= 0) return;
      var behavior = prefersReducedMotion() ? 'auto' : 'smooth';
      var atEnd = scroller.scrollLeft >= maxLeft() - 2;
      if (atEnd) {
        scroller.scrollTo({ left: 0, behavior: behavior });
      } else {
        var next = Math.min(maxLeft(), scroller.scrollLeft + step);
        scroller.scrollTo({ left: next, behavior: behavior });
      }
    }

    function armTimer() {
      if (timer) clearInterval(timer);
      timer = null;
      if (hover || focus || interacting || prefersReducedMotion()) return;
      if (scroller.scrollWidth <= scroller.clientWidth + 1) return;
      timer = setInterval(tick, HSCROLL_MS);
    }

    function stopTimer() {
      if (timer) clearInterval(timer);
      timer = null;
    }

    scroller.addEventListener('mouseenter', function () { hover = true; stopTimer(); });
    scroller.addEventListener('mouseleave', function () { hover = false; armTimer(); });
    scroller.addEventListener('focusin', function () { focus = true; stopTimer(); });
    scroller.addEventListener('focusout', function () {
      focus = scroller.contains(document.activeElement);
      if (!focus) armTimer();
    });

    var interactTimer = null;
    function onUserScroll() {
      if (interactTimer) clearTimeout(interactTimer);
      interacting = true;
      stopTimer();
      interactTimer = setTimeout(function () {
        interacting = false;
        armTimer();
      }, 800);
    }
    scroller.addEventListener('wheel', onUserScroll, { passive: true });
    scroller.addEventListener('touchstart', onUserScroll, { passive: true });
    scroller.addEventListener('pointerdown', function (ev) {
      if (ev.pointerType === 'touch' || ev.pointerType === 'pen') onUserScroll();
    });

    window.addEventListener('resize', function () { armTimer(); });
    document.addEventListener('visibilitychange', function () {
      if (document.hidden) stopTimer();
      else armTimer();
    });

    // layout may not be ready on first paint
    function startWhenReady(tries) {
      if (scroller.scrollWidth > scroller.clientWidth + 1 || tries <= 0) {
        armTimer();
        return;
      }
      setTimeout(function () { startWhenReady(tries - 1); }, 80);
    }
    startWhenReady(25);
  }

  function initFloating(root) {
    var key = 'lulu.floatingAd.dismissed';
    var dismissed = {};
    try { dismissed = JSON.parse(sessionStorage.getItem(key) || '{}') || {}; } catch (e) {}
    root.querySelectorAll('.floating-ad-pair__item').forEach(function (item) {
      var side = item.classList.contains('is-left') ? 'left' : 'right';
      if (dismissed[side]) item.classList.add('is-dismissed');
    });
    root.querySelectorAll('[data-lulu-float-close]').forEach(function (btn) {
      btn.addEventListener('click', function (ev) {
        ev.preventDefault();
        ev.stopPropagation();
        var side = btn.getAttribute('data-lulu-float-close');
        var item = btn.closest('.floating-ad-pair__item');
        if (item) item.classList.add('is-dismissed');
        dismissed[side] = 1;
        try { sessionStorage.setItem(key, JSON.stringify(dismissed)); } catch (e) {}
      });
    });
  }

  function boot(scope) {
    var root = scope || document;
    if (root.querySelectorAll) {
      root.querySelectorAll('[data-lulu-ad-carousel]').forEach(initCarousel);
      root.querySelectorAll('.lulu-ad-slot--grid-h').forEach(initHScroll);
      root.querySelectorAll('[data-lulu-floating-ad]').forEach(initFloating);
    }
    // afterSwap target may be an ancestor; also scan document if scope is a text node
    if (root !== document && root.querySelectorAll) {
      /* already scanned scope */
    }
  }

  function onSwap(ev) {
    boot((ev && (ev.target || (ev.detail && ev.detail.elt))) || document);
  }

  function start() {
    boot(document);
    SWAP_EVENTS.forEach(function (name) {
      document.addEventListener(name, onSwap);
      if (document.body) document.body.addEventListener(name, onSwap);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
})();

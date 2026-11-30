(function () {
  'use strict';

  // 幂等：同一页面可能既引了本文件、又由充值弹层 widget 再引一次（如升级页）。
  // 重复执行会把 openRechargeModal 多包一层、监听器重复注册。
  if (window.__macRechargeModalWired) return;
  window.__macRechargeModalWired = true;

  var OVERLAY_ID = 'recharge-overlay';
  var _context = { mode: 'recharge' };
  var _isPaying = false;

  function byId(id) {
    return document.getElementById(id);
  }

  function overlay() {
    return byId(OVERLAY_ID);
  }

  
  function rcLang(key, zh, en) {
    try {
      if (window.MAC && typeof window.MAC.GetLang === 'function') {
        var s = window.MAC.GetLang(key);
        if (s) return s;
      }
    } catch (e) {}
    try {
      return String(localStorage.getItem('lang')) === '1' ? en : zh;
    } catch (e) {
      return zh;
    }
  }

  
  function statusErr(msg) {
    var m = String(msg == null ? '' : msg);
    try {
      if (window.MAC && window.MAC.Pop && typeof window.MAC.Pop.StatusSheet === 'function') {
        window.MAC.Pop.StatusSheet({ type: 'error', message: m });
        return;
      }
      if (window.MAC && typeof window.MAC.alert === 'function') {
        window.MAC.alert(m);
      }
    } catch (e) {}
  }

  
  function couponPanel() {
    try {
      if (window.MacUserCoupon && typeof window.MacUserCoupon.getByMount === 'function') {
        return window.MacUserCoupon.getByMount('recharge-modal');
      }
    } catch (e) {}
    return null;
  }

  function notifyCouponRefresh(method) {
    var p = couponPanel();
    if (p && typeof p[method] === 'function') {
      try {
        p[method]();
      } catch (e) {}
    }
  }

  
  function dedupeRechargeDom() {
    var overlays = document.querySelectorAll('#' + OVERLAY_ID);
    for (var i = 1; i < overlays.length; i++) {
      if (overlays[i] && overlays[i].parentNode) overlays[i].parentNode.removeChild(overlays[i]);
    }
    ['widget-recharge_modal.css', 'user-coupon.css', 'mac-pop-sheets.css'].forEach(function (file) {
      var links = document.querySelectorAll('link[href*="' + file + '"]');
      for (var j = 1; j < links.length; j++) {
        if (links[j] && links[j].parentNode) links[j].parentNode.removeChild(links[j]);
      }
    });
  }

  
  function calcTopZIndex() {
    var maxZ = 0;
    var nodes = document.body ? document.body.querySelectorAll('*') : [];
    for (var i = 0; i < nodes.length; i++) {
      var el = nodes[i];
      if (!el || el.id === OVERLAY_ID || (el.closest && el.closest('#' + OVERLAY_ID))) continue;
      var n = parseInt(window.getComputedStyle(el).zIndex, 10);
      if (!isNaN(n)) maxZ = Math.max(maxZ, n);
    }
    return maxZ;
  }

  function show(el) {
    if (el) el.style.display = '';
  }

  function hide(el) {
    if (el) el.style.display = 'none';
  }

  
  function resetPanels() {
    show(byId('rcInitLoading'));
    hide(byId('rcLoginPanel'));
    hide(byId('rcAmountPanel'));
    hide(byId('rcPayPanel'));
    hide(byId('rcLoadingPanel'));
    var payment = byId('rcPayment');
    var paytype = byId('rcPaytype');
    if (payment) payment.value = '';
    if (paytype) paytype.value = '';
    hide(byId('rcPaytypeBox'));
    _isPaying = false;
  }

  function lockScroll(lock) {
    if (!document.body) return;
    document.body.style.overflow = lock ? 'hidden' : '';
  }

  

  window.openRechargeModal = function (ctx) {
    var ov = overlay();
    if (!ov) return;

    if (document.body) {
      document.body.appendChild(ov);
      ov.style.setProperty('z-index', String(calcTopZIndex() + 10), 'important');
    }
    _context = ctx || { mode: 'recharge' };
    if (!_context.mode) _context.mode = 'recharge';

    resetPanels();
    ov.classList.add('show');
    lockScroll(true);
  };

  function closeModal() {
    if (_isPaying) return;
    var ov = overlay();
    if (ov) ov.classList.remove('show');
    lockScroll(false);
    _context = { mode: 'recharge' };
  }

  document.addEventListener('click', function (e) {
    var t = e.target;
    if (!t || typeof t.closest !== 'function') return;
    var ov = overlay();
    if (!ov || !ov.contains(t)) return;

    
    if (t.closest('#rcCloseBtn')) {
      e.preventDefault();
      closeModal();
      return;
    }
    
    if (t.id === OVERLAY_ID) {
      closeModal();
      return;
    }
    
    var amt = t.closest('.rc-amt');
    if (amt) {
      var cards = ov.querySelectorAll('.rc-amt');
      for (var i = 0; i < cards.length; i++) cards[i].classList.remove('active');
      amt.classList.add('active');
      var input = byId('rcPriceInput');
      if (input) input.value = amt.getAttribute('data-amount') || '';
      notifyCouponRefresh('scheduleRefresh');
      return;
    }
    
    if (t.closest('#rcGoLogin')) {
      e.preventDefault();
      var loginUrl = '/user/login';
      var back = encodeURIComponent(window.location.href || '/');
      window.location.href = (window.macPath || String)(loginUrl + (loginUrl.indexOf('?') >= 0 ? '&' : '?') + 'url=' + back);
      return;
    }
    
    if (t.closest('#rcCancelPoll')) {
      _isPaying = false;
      hide(byId('rcLoadingPanel'));
      show(byId('rcPayPanel'));
      return;
    }
    
    var pm = t.closest('.pm-card');
    if (pm) {
      var pms = ov.querySelectorAll('.pm-card');
      for (var k = 0; k < pms.length; k++) pms[k].classList.remove('active');
      pm.classList.add('active');
      var payment = byId('rcPayment');
      var paytype = byId('rcPaytype');
      if (payment) payment.value = pm.getAttribute('data-payment') || '';
      if (paytype) paytype.value = '';
      var pts = ov.querySelectorAll('.pt-card');
      for (var m = 0; m < pts.length; m++) pts[m].classList.remove('active');
      return;
    }
    var pt = t.closest('.pt-card');
    if (pt) {
      var ptCards = ov.querySelectorAll('.pt-card');
      for (var n = 0; n < ptCards.length; n++) ptCards[n].classList.remove('active');
      pt.classList.add('active');
      var ptField = byId('rcPaytype');
      if (ptField) ptField.value = pt.getAttribute('data-type') || '';
    }
  });

  document.addEventListener('input', function (e) {
    if (e.target && e.target.id === 'rcPriceInput') notifyCouponRefresh('scheduleRefresh');
  });

  
  if (/Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent)) {
    document.addEventListener('click', function (e) {
      var t = e.target;
      if (!t || typeof t.closest !== 'function') return;
      var link = t.closest('#mobileRechargeLink');
      if (!link) return;
      var href = String(link.getAttribute('href') || '');
      if (href.indexOf('user/login') !== -1) return;
      e.preventDefault();
      window.openRechargeModal();
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', dedupeRechargeDom);
  } else {
    dedupeRechargeDom();
  }
})();

(function (window, $) {
  'use strict';
  if (!$ || !$.fn) return;

  function neutralizeBrokenSwiperLoader(tpl) {
    if (!tpl || tpl.__v11SwiperBootPatched) return;
    if (typeof tpl.swiper !== 'function') return;
    var orig = tpl.swiper.bind(tpl);
    tpl.swiper = function () {
      
      
      if (typeof window.Swiper !== 'undefined') {
        if (typeof tpl.bannerLoading === 'function') {
          try { tpl.bannerLoading(); } catch (e) {  }
        }
        if (typeof tpl.initBanstemSwipers === 'function') {
          try { tpl.initBanstemSwipers(); } catch (e) {  }
        }
        return;
      }
      return orig();
    };
    tpl.__v11SwiperBootPatched = true;
  }

  function boot() {
    var tpl = window.tplconfig;
    if (!tpl) return false;
    neutralizeBrokenSwiperLoader(tpl);
    if (typeof window.Swiper === 'undefined') return false;
    if (!$('.hot_banner_box, .banstem').length) return true;
    if (typeof tpl.bannerLoading === 'function') {
      try { tpl.bannerLoading(); } catch (e) {  }
    }
    if (typeof tpl.initBanstemSwipers === 'function') {
      try { tpl.initBanstemSwipers(); } catch (e) {  }
    }
    return true;
  }

  function tryBoot(left) {
    if (boot()) return;
    if (left <= 0) return;
    setTimeout(function () { tryBoot(left - 1); }, 50);
  }

  $(function () {
    
    tryBoot(40);
  });
})(window, window.jQuery);

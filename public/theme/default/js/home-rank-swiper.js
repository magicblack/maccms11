/*
 * 首页排行模块的 Swiper 初始化（从 index-home-parts.js 的独立 IIFE 整段抽出）。
 *
 * 背景：index.twig 曾直接引用 index-home-parts.js，但那会与 home-sections.js 重复绑定
 * 「换一换」（两个文件都监听 .home-refresh-btn），点击一次触发两套渲染导致布局错乱。
 * 而 home-sections.js 只依赖本文件导出的 window.initHomeRankSwiper，因此单独抽出。
 */
(function ($) {
    'use strict';
    if (!$) {
        return;
    }

    var inited = false;
    var navSwiper = null;
    var contentSwiper = null;

    function isMobile() {
        return $(window).width() < 820;
    }

    function syncActive(index) {
        var $items = $('.home-unified .hu-rank-nav-item');
        $items.removeClass('is-active');
        $items.eq(index).addClass('is-active');
        if (navSwiper && typeof navSwiper.slideTo === 'function') {
            navSwiper.slideTo(index);
        }
    }

    function bindNavClick() {
        $('.home-unified')
            .off('click.rankSwiper', '.hu-rank-nav-item')
            .on('click.rankSwiper', '.hu-rank-nav-item', function () {
                if (!contentSwiper) {
                    return;
                }
                var index = $(this).closest('.swiper-slide').index();
                if (typeof index !== 'number' || index < 0) {
                    return;
                }
                contentSwiper.slideTo(index);
                syncActive(index);
            });
    }

    function refreshRankContentHeight() {
        if (!contentSwiper) {
            return;
        }
        if (typeof contentSwiper.updateAutoHeight === 'function') {
            contentSwiper.updateAutoHeight(0);
        } else if (typeof contentSwiper.update === 'function') {
            contentSwiper.update();
        }
    }

    function createSwipers() {
        var navEl = $('.home-unified .hu-rank-nav-swiper')[0];
        var contentEl = $('.home-unified .hu-rank-content-swiper')[0];
        if (!navEl || !contentEl) {
            return;
        }

        navSwiper = new Swiper(navEl, {
            slidesPerView: 'auto',
            freeMode: true,
            watchSlidesProgress: true
        });

        
        
        contentSwiper = new Swiper(contentEl, {
            slidesPerView: 1,
            autoHeight: true,
            observer: true,
            observeParents: true,
            onInit: function (sw) {
                syncActive(sw.activeIndex || 0);
                setTimeout(refreshRankContentHeight, 0);
            },
            onSlideChangeEnd: function (sw) {
                syncActive(sw.activeIndex || 0);
                refreshRankContentHeight();
            }
        });
        setTimeout(refreshRankContentHeight, 120);
    }

    function ensureSwiperReady(callback) {
        if (typeof window.Swiper !== 'undefined') {
            callback();
            return;
        }

        var basePath = (window.maccms && (maccms.path_assets || maccms.path)) || '/';
        $.getScript('/theme/default/js/stem-swiper.js', function () {
            callback();
        });
    }

    function initRankSwiper() {
        if (inited || !isMobile()) {
            return;
        }
        var slideCount = $('.home-unified .hu-rank-content-swiper .swiper-slide').length;
        if (slideCount <= 1) {
            return;
        }

        ensureSwiperReady(function () {
            if (inited || !isMobile()) {
                return;
            }
            createSwipers();
            bindNavClick();
            inited = true;
        });
    }

    function destroyRankSwiper() {
        if (contentSwiper && typeof contentSwiper.destroy === 'function') {
            contentSwiper.destroy(true, true);
        }
        if (navSwiper && typeof navSwiper.destroy === 'function') {
            navSwiper.destroy(true, true);
        }
        contentSwiper = null;
        navSwiper = null;
        inited = false;
    }

    function reloadRankSwiper() {
        destroyRankSwiper();
        initRankSwiper();
    }

    $(function () {
        initRankSwiper();
        window.initHomeRankSwiper = reloadRankSwiper;
        $(window).on('resize.rankSwiper', function () {
            if (!inited) {
                initRankSwiper();
            }
        });
        $(document).on('homeRankReload', function () {
            reloadRankSwiper();
        });
    });
})(window.jQuery);

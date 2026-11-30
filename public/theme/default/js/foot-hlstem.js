// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

var tplconfig = {
    browser: {
        url: document.URL,
        domain: document.domain,
        title: document.title,
        urlpath: document.location.pathname,
        language: (navigator.browserLanguage || navigator.language).toLowerCase(),
        canvas: function() {
            return !!document.createElement("canvas").getContext
        }(),
        useragent: function() {
            var a = navigator.userAgent;
            return {
                mobile: !!a.match(/AppleWebKit.*Mobile.*/),
                ios: !!a.match(/\(i[^;]+;( U;)? CPU.+Mac OS X/),
                android: -1 < a.indexOf("Android") || -1 < a.indexOf("Linux"),
                iPhone: -1 < a.indexOf("iPhone") || -1 < a.indexOf("Mac"),
                iPad: -1 < a.indexOf("iPad"),
                trident: -1 < a.indexOf("Trident"),
                presto: -1 < a.indexOf("Presto"),
                webKit: -1 < a.indexOf("AppleWebKit"),
                gecko: -1 < a.indexOf("Gecko") && -1 === a.indexOf("KHTML"),
                weixin: -1 < a.indexOf("MicroMessenger")
            }
        }()
    },
    mobile: {
        share: function() {
            
        }
    },
    
    bannerLoading: function() {
        var tpl = (typeof maccms !== 'undefined' && maccms.path_tpl) ? maccms.path_tpl : '';
        var gif = tpl ? (tpl + '/images/loading.gif') : '';
        $('.hot_banner_box').each(function() {
            var $box = $(this);
            if ($box.find('.banner-loading-overlay').length) return;
            $box.append(
                '<div class="banner-loading-overlay" style="position:absolute;overflow:hidden;left:0;top:0;width:100%;height:100%;z-index:300;">' +
                '<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);z-index:10;">' +
                '<img style="max-width:32px;" src="' + gif + '" alt="">' +
                '</div></div>'
            );
        });
        setTimeout(function() {
            $('.banner-loading-overlay').remove();
            $('.banner-top,.banner-wtop').addClass('opacity-top');
        }, 2000);
    },
    
    isBanstemMultiCardStyle: function(style) {
        return style === '3' || style === '4';
    },
    
    getBanstemStyle: function($root) {
        var isMobile = false;
        try {
            isMobile = (window.matchMedia && window.matchMedia('(max-width: 820px)').matches) || $(window).width() <= 820;
        } catch (e) {
            isMobile = $(window).width() <= 820;
        }
        var style = isMobile ? String($root.attr('data-style-h5') || '1') : String($root.attr('data-style-pc') || '1');
        if (style !== '1' && style !== '2' && style !== '3' && style !== '4') style = '1';
        return style;
    },
    applyBanstemStyleClass: function($root, style) {
        $root.removeClass('banstem-style-active-1 banstem-style-active-2 banstem-style-active-3 banstem-style-active-4')
            .addClass('banstem-style-active-' + style);
    },
    getBanstemSwiperOptions: function($root, style, self) {
        if (style === '2') return null;
        var prevEl = $root.find('.swiper-button-prev')[0];
        var nextEl = $root.find('.swiper-button-next')[0];
        var pagEl = $root.find('.swiper-pagination')[0];
        if (!prevEl || !nextEl) return null;
        var isMobile = false;
        try {
            isMobile = (window.matchMedia && window.matchMedia('(max-width: 820px)').matches) || $(window).width() <= 820;
        } catch (e) {
            isMobile = $(window).width() <= 820;
        }
        var swOpts = {
            effect: 'slide',
            autoplay: false,
            autoplayDisableOnInteraction: false,
            speed: 1000,
            loop: true,
            slidesPerView: 1,
            spaceBetween: 0,
            centeredSlides: false,
            direction: 'horizontal',
            prevButton: prevEl,
            nextButton: nextEl,
            lazyLoading: true,
            lazyLoadingInPrevNext: true,
            runCallbacksOnInit: false,
            onInit: function() {
                setTimeout(function() { self.syncBanstemBg($root); }, 1500);
            },
            onSlideChangeStart: function() {
                self.syncBanstemBg($root);
            }
        };
        if (self.isBanstemMultiCardStyle(style)) {
            swOpts.effect = 'slide';
            swOpts.direction = 'horizontal';
            
            swOpts.slidesPerView = 'auto';
            swOpts.spaceBetween = 10;
            swOpts.centeredSlides = false;
            
            swOpts.loop = false;
            swOpts.speed = 450;
            swOpts.autoplay = false;
            swOpts.autoplayDisableOnInteraction = false;
            
            swOpts.lazyLoading = false;
            swOpts.lazyLoadingInPrevNext = false;
            var s3BgSyncT = 0;
            swOpts.onSlideChangeStart = function() {
                var n = Date.now();
                if (n - s3BgSyncT < 220) return;
                s3BgSyncT = n;
                self.syncBanstemBg($root);
            };
        }
        if (pagEl && !self.isBanstemMultiCardStyle(style)) {
            swOpts.pagination = pagEl;
            swOpts.paginationClickable = true;
        }
        return swOpts;
    },
    

    initBanstemStack3d: function($root) {
        var self = this;
        var $top = $root.find('.banner-top');
        if (!$top.length || $top.data('stack3dInited')) return;
        var $slides = $top.find('> .swiper-wrapper > .swiper-slide');
        if (!$slides.length) return;

        $top.addClass('banstem-stack-3d');
        var $pag = $top.find('.swiper-pagination');
        var $prev = $root.find('.swiper-button-prev');
        var $next = $root.find('.swiper-button-next');
        var n = $slides.length;
        var currentIndex = 0;
        var autoplayTimer = null;
        var autoplayMs = 5000;

        function buildPagination() {
            $pag.empty();
            for (var i = 0; i < n; i++) {
                var $b = $('<span class="swiper-pagination-bullet" role="button" tabindex="0"></span>');
                if (i === 0) $b.addClass('swiper-pagination-bullet-active');
                $b.attr('data-index', i);
                $pag.append($b);
            }
        }

        function hydrateLazy() {
            $slides.find('.balist_thumb.swiper-lazy').each(function() {
                var $t = $(this);
                var bg = $t.attr('data-background');
                if (bg && !$t.hasClass('swiper-lazy-loaded')) {
                    $t.css('background-image', 'url(' + bg + ')').addClass('swiper-lazy-loaded');
                }
            });
        }

        function render() {
            var idxL = n > 1 ? (currentIndex - 1 + n) % n : -1;
            var idxR = n > 1 ? (currentIndex + 1) % n : -1;
            $slides.each(function(i) {
                var $s = $(this);
                $s.removeClass('banstem-slide-layer--center banstem-slide-layer--left banstem-slide-layer--right banstem-slide-layer--hidden');
                if (n === 1) {
                    $s.addClass('banstem-slide-layer--center');
                } else if (i === currentIndex) {
                    $s.addClass('banstem-slide-layer--center');
                } else if (i === idxL) {
                    $s.addClass('banstem-slide-layer--left');
                } else if (i === idxR) {
                    $s.addClass('banstem-slide-layer--right');
                } else {
                    $s.addClass('banstem-slide-layer--hidden');
                }
            });
            $pag.find('.swiper-pagination-bullet').removeClass('swiper-pagination-bullet-active')
                .eq(currentIndex).addClass('swiper-pagination-bullet-active');
            hydrateLazy();
            self.syncBanstemBg($root);
        }

        function goTo(i) {
            if (n < 1) return;
            currentIndex = (i % n + n) % n;
            render();
        }

        function next() { goTo(currentIndex + 1); }
        function prev() { goTo(currentIndex - 1); }

        function startAutoplay() {
            stopAutoplay();
            if (n <= 1) return;
            autoplayTimer = setInterval(next, autoplayMs);
        }

        function stopAutoplay() {
            if (autoplayTimer) {
                clearInterval(autoplayTimer);
                autoplayTimer = null;
            }
        }

        buildPagination();
        hydrateLazy();
        render();

        $prev.on('click.banstemStack3d', function(e) {
            e.preventDefault();
            prev();
            startAutoplay();
        });
        $next.on('click.banstemStack3d', function(e) {
            e.preventDefault();
            next();
            startAutoplay();
        });
        $pag.on('click.banstemStack3d', '.swiper-pagination-bullet', function() {
            var idx = parseInt($(this).attr('data-index'), 10);
            if (!isNaN(idx)) goTo(idx);
            startAutoplay();
        });

        $top.on('click.banstemStack3d', '.banstem-slide-layer--left', function(e) {
            if ($(e.target).closest('a, .banstem_btn, .mac_ulog, button').length) return;
            e.preventDefault();
            goTo((currentIndex - 1 + n) % n);
            startAutoplay();
        });
        $top.on('click.banstemStack3d', '.banstem-slide-layer--right', function(e) {
            if ($(e.target).closest('a, .banstem_btn, .mac_ulog, button').length) return;
            e.preventDefault();
            goTo((currentIndex + 1) % n);
            startAutoplay();
        });

        var touchStartX = 0;
        $top.on('touchstart.banstemStack3d', function(e) {
            if (e.originalEvent && e.originalEvent.touches && e.originalEvent.touches[0]) {
                touchStartX = e.originalEvent.touches[0].clientX;
            }
        });
        $top.on('touchend.banstemStack3d', function(e) {
            var te = e.originalEvent && e.originalEvent.changedTouches && e.originalEvent.changedTouches[0];
            if (!te) return;
            var dx = te.clientX - touchStartX;
            if (Math.abs(dx) > 45) {
                if (dx > 0) prev(); else next();
                startAutoplay();
            }
        });

        var mouseDownX = 0;
        var mouseActive = false;
        $top.on('mousedown.banstemStack3d', function(e) {
            if (e.which !== 1) return;
            mouseActive = true;
            mouseDownX = e.clientX;
        });
        $top.on('mouseup.banstemStack3d', function(e) {
            if (!mouseActive) return;
            mouseActive = false;
            var dx = e.clientX - mouseDownX;
            if (Math.abs(dx) > 55) {
                if (dx > 0) prev(); else next();
                startAutoplay();
            }
        });

        startAutoplay();
        setTimeout(function() { self.syncBanstemBg($root); }, 400);

        var api = {
            destroy: function() {
                stopAutoplay();
                $top.removeClass('banstem-stack-3d');
                $prev.off('.banstemStack3d');
                $next.off('.banstemStack3d');
                $pag.off('.banstemStack3d');
                $top.off('.banstemStack3d');
                $slides.removeClass('banstem-slide-layer--center banstem-slide-layer--left banstem-slide-layer--right banstem-slide-layer--hidden');
                $top.removeData('stack3dInited').removeData('stack3dApi');
            }
        };
        $top.data('stack3dInited', true).data('stack3dApi', api);
    },
    

    eagerLoadBanstemStyle3Thumbs: function($root) {
        if (!$root || !$root.length) return;
        $root.find('.banner-top .balist_thumb[data-background]').each(function() {
            var $t = $(this);
            var bg = ($t.attr('data-background') || '').trim();
            if (bg) {
                $t.css('background-image', 'url(' + bg + ')');
            }
            $t.removeClass('swiper-lazy').addClass('swiper-lazy-loaded');
        });
    },
    
    stripBanstemStyle3MarqueeSlides: function($top) {
        if (!$top || !$top.length) return;
        if (!$top.data('banstemS3MarqueeDup')) return;
        var $w = $top.children('.swiper-wrapper').first();
        if (!$w.length) return;
        var $slides = $w.children('.swiper-slide');
        var n = $slides.length;
        if (n >= 2 && n % 2 === 0) {
            $slides.slice(n / 2).remove();
        }
        $top.removeData('banstemS3MarqueeDup').removeData('banstemS3MarqueeEnabled');
    },
    

    prepareBanstemStyle3MarqueeTrack: function($root) {
        var $top = $root.find('.banner-top');
        if (!$top.length) return false;
        this.stripBanstemStyle3MarqueeSlides($top);
        var $w = $top.children('.swiper-wrapper').first();
        var $slides = $w.children('.swiper-slide');
        var n = $slides.length;
        if (n <= 1) {
            $top.removeData('banstemS3MarqueeEnabled');
            return false;
        }
        $slides.clone(true).appendTo($w);
        $top.data('banstemS3MarqueeDup', true);
        $top.data('banstemS3MarqueeEnabled', true);
        return true;
    },
    
    stopBanstemStyle3MarqueeMotion: function($top) {
        if (!$top || !$top.length) return;
        var id = $top.data('banstemS3MarqueeRafId');
        if (id != null) {
            cancelAnimationFrame(id);
            $top.removeData('banstemS3MarqueeRafId');
        }
        $top.find('.swiper-wrapper').first().off('.banstemS3Marquee');
        $top.removeClass('banstem-s3-marquee');
        $top.removeData('banstemS3MarqueeApi');
    },
    

    startBanstemStyle3Marquee: function($root, sw) {
        var self = this;
        var $top = $root.find('.banner-top');
        if (!$top.length || !$top.data('banstemS3MarqueeEnabled')) return;
        this.stopBanstemStyle3MarqueeMotion($top);
        var $wrap = $top.find('.swiper-wrapper').first();
        if (!$wrap.length) return;
        var paused = false;
        var resumeTimer = null;
        var pxPerSec = 38;
        var lastTs = 0;
        var lastBgSync = 0;
        var gapPx = 10;

        function measureHalfW() {
            var slides = $wrap.children('.swiper-slide');
            var total = slides.length;
            if (total < 2 || total % 2 !== 0) return 0;
            var h = total / 2;
            var el0 = slides[0];
            var elh = slides[h];
            if (!el0 || !elh) return 0;
            var w = elh.offsetLeft - el0.offsetLeft;
            if (!(w > 0)) {
                var sum = 0;
                for (var i = 0; i < h; i++) {
                    sum += $(slides[i]).outerWidth(true);
                }
                sum += gapPx * Math.max(0, h - 1);
                w = sum;
            }
            return w;
        }

        function normalizeTranslate(cur, hw) {
            if (!(hw > 0)) return cur;
            while (cur <= -hw) cur += hw;
            while (cur > 0) cur -= hw;
            return cur;
        }

        var halfW = 0;

        function remeasure() {
            halfW = measureHalfW();
            $top.data('banstemS3MarqueeHalfW', halfW);
            var inst = $top.data('swiperInst');
            if (inst && halfW > 0 && typeof inst.getWrapperTranslate === 'function') {
                var cur = normalizeTranslate(inst.getWrapperTranslate(), halfW);
                inst.setWrapperTranslate(cur, true);
            }
        }

        function pause() {
            paused = true;
            if (resumeTimer) {
                clearTimeout(resumeTimer);
                resumeTimer = null;
            }
        }

        function resumeSoon() {
            if (resumeTimer) clearTimeout(resumeTimer);
            resumeTimer = setTimeout(function() {
                resumeTimer = null;
                paused = false;
            }, 650);
        }

        $wrap.on('touchstart.banstemS3Marquee', function() { pause(); });
        $wrap.on('touchend.banstemS3Marquee touchcancel.banstemS3Marquee', function() { resumeSoon(); });
        $wrap.on('mouseenter.banstemS3Marquee', function() { pause(); });
        $wrap.on('mouseleave.banstemS3Marquee', function() {
            paused = false;
            if (resumeTimer) {
                clearTimeout(resumeTimer);
                resumeTimer = null;
            }
        });

        function tick(ts) {
            var inst = $top.data('swiperInst');
            if (!inst || typeof inst.getWrapperTranslate !== 'function') {
                $top.removeData('banstemS3MarqueeRafId');
                return;
            }
            var rafId = requestAnimationFrame(tick);
            $top.data('banstemS3MarqueeRafId', rafId);
            if (!$root.length || !$root.is(':visible')) return;
            if (paused) {
                lastTs = ts;
                return;
            }
            halfW = $top.data('banstemS3MarqueeHalfW') || 0;
            if (!(halfW > 0)) return;
            if (!lastTs) lastTs = ts;
            var dt = Math.min(0.064, (ts - lastTs) / 1000) || 0;
            lastTs = ts;
            var cur = inst.getWrapperTranslate();
            cur -= pxPerSec * dt;
            cur = normalizeTranslate(cur, halfW);
            inst.setWrapperTranslate(cur, true);
            var now = Date.now();
            if (now - lastBgSync > 200) {
                lastBgSync = now;
                self.syncBanstemBg($root);
            }
        }

        $top.addClass('banstem-s3-marquee');
        requestAnimationFrame(function() {
            remeasure();
            if (sw && typeof sw.update === 'function') sw.update(true);
            remeasure();
            lastTs = 0;
            requestAnimationFrame(tick);
        });

        $top.data('banstemS3MarqueeApi', {
            remeasure: function() {
                if (sw !== $top.data('swiperInst')) return;
                remeasure();
            },
            stop: function() {
                self.stopBanstemStyle3MarqueeMotion($top);
            }
        });
    },
    

    refreshBanstemStyle3PcFill: function($root) {
        if (!$root || !$root.length || !$root[0]) return;
        var self = this;
        var style = self.getBanstemStyle($root);
        $root.removeClass('banstem-s3-pc-fill banstem-s4-pc-fill');
        $root[0].style.removeProperty('--banstem-s3-pc-n');
        $root[0].style.removeProperty('--banstem-s4-pc-n');
        if (!self.isBanstemMultiCardStyle(style)) {
            return;
        }
        var isMobile = false;
        try {
            isMobile = (window.matchMedia && window.matchMedia('(max-width: 820px)').matches) || $(window).width() <= 820;
        } catch (e) {
            isMobile = $(window).width() <= 820;
        }
        if (isMobile) {
            return;
        }
        var $top = $root.find('.banner-top');
        if (!$top.length) return;
        var $w = $top.children('.swiper-wrapper').first();
        var total = $w.children('.swiper-slide').length;
        var n = total;
        if ($top.data('banstemS3MarqueeDup') && total >= 2 && total % 2 === 0) {
            n = total / 2;
        }
        if (n < 1) return;
        var topEl = $top[0];
        var cw = topEl.clientWidth;
        if (!(cw > 0)) {
            return;
        }
        var gap = 10;
        var vw = window.innerWidth || document.documentElement.clientWidth || cw;
        var isS4 = style === '4';
        var fillCls = isS4 ? 'banstem-s4-pc-fill' : 'banstem-s3-pc-fill';
        var cssVar = isS4 ? '--banstem-s4-pc-n' : '--banstem-s3-pc-n';
        
        var slideWNatural = isS4
            ? Math.min(320, Math.max(220, vw * 0.18))
            : Math.min(132, Math.max(108, vw * 0.112));
        var naturalApprox = n * slideWNatural + (n - 1) * gap;
        if (naturalApprox < cw - 24) {
            $root.addClass(fillCls);
            $root[0].style.setProperty(cssVar, String(n));
        }
    },
    
    syncBanstemBg: function($root) {
        if (!$root || !$root.length) return;
        var $bg = $root.find('.banstem-bgimage').first();
        if (!$bg.length) return;
        var $a = $root.find('.banner-top .swiper-slide-active a').first();
        if (!$a.length) $a = $root.find('.banner-top .banstem-slide-layer--center a').first();
        if (!$a.length) return;
        var raw = $a.css('backgroundImage');
        if (!raw || raw === 'none') return;
        var url = raw.replace(/^url\(["']?/, '').replace(/["']?\)$/, '').replace(/"/g, '');
        if (url) $bg.css('background-image', 'url(' + url + ')');
    },
    
    initBanstemSwipers: function() {
        var self = this;
        $('.banstem').each(function() {
            var $root = $(this);
            var $top = $root.find('.banner-top');
            if (!$top.length || $top.data('swiperInited') || $top.data('stack3dInited')) return;
            if (!$root.is(':visible')) return;
            var style = self.getBanstemStyle($root);
            self.applyBanstemStyleClass($root, style);
            

            var $wrapForCount = $top.children('.swiper-wrapper').first();
            if (!$wrapForCount.length || !$wrapForCount.children('.swiper-slide').length) {
                return;
            }
            if (style === '2') {
                self.initBanstemStack3d($root);
                $top.data('banstemStyle', style);
                return;
            }
            if (self.isBanstemMultiCardStyle(style)) {
                self.eagerLoadBanstemStyle3Thumbs($root);
                self.prepareBanstemStyle3MarqueeTrack($root);
            }
            var swOpts = self.getBanstemSwiperOptions($root, style, self);
            if (!swOpts) return;
            var sw = new Swiper($top[0], swOpts);
            $top.data('swiperInited', true).data('swiperInst', sw).data('banstemStyle', style);
            if (self.isBanstemMultiCardStyle(style) && $top.data('banstemS3MarqueeEnabled')) {
                self.startBanstemStyle3Marquee($root, sw);
            }
            if (self.isBanstemMultiCardStyle(style)) {
                requestAnimationFrame(function() {
                    self.refreshBanstemStyle3PcFill($root);
                    var swU = $top.data('swiperInst');
                    if (swU && typeof swU.update === 'function') swU.update(true);
                    var s3api = $top.data('banstemS3MarqueeApi');
                    if (s3api && typeof s3api.remeasure === 'function') s3api.remeasure();
                });
            }
        });
    },
    swiper: function() {
        
        if(!$('.banner-wtop').length && !$('.art_banner').length && !$('.hot_banner_box').length){
            return;
        }
        $.getScript("/theme/default/js/stem-swiper.js", function() {
            tplconfig.bannerLoading();
            tplconfig.initBanstemSwipers();
            $(window).on('resize orientationchange', function() {
                $('.banstem').each(function() {
                    var $root = $(this);
                    var $top = $root.find('.banner-top');
                    if (!$top.length) return;
                    var nextStyle = tplconfig.getBanstemStyle($root);
                    tplconfig.applyBanstemStyleClass($root, nextStyle);
                    var prevStyle = String($top.data('banstemStyle') || '');
                    if (prevStyle && prevStyle !== nextStyle) {
                        if (prevStyle === '3' || prevStyle === '4') {
                            tplconfig.stopBanstemStyle3MarqueeMotion($top);
                        }
                        var oldSw = $top.data('swiperInst');
                        if (oldSw && typeof oldSw.destroy === 'function') {
                            oldSw.destroy(true, true);
                        }
                        if (prevStyle === '3' || prevStyle === '4') {
                            tplconfig.stripBanstemStyle3MarqueeSlides($top);
                            $root.removeClass('banstem-s3-pc-fill banstem-s4-pc-fill');
                            if ($root[0] && $root[0].style) {
                                $root[0].style.removeProperty('--banstem-s3-pc-n');
                                $root[0].style.removeProperty('--banstem-s4-pc-n');
                            }
                        }
                        var stackApi = $top.data('stack3dApi');
                        if (stackApi && typeof stackApi.destroy === 'function') {
                            stackApi.destroy();
                        }
                        $top.removeData('swiperInited').removeData('swiperInst').removeData('banstemStyle').removeData('stack3dInited').removeData('stack3dApi');
                    }
                });
                tplconfig.initBanstemSwipers();
                $('.banstem .banner-top').each(function() {
                    var $t = $(this);
                    var $root = $t.closest('.banstem');
                    tplconfig.refreshBanstemStyle3PcFill($root);
                    var sw = $t.data('swiperInst');
                    if (sw && typeof sw.update === 'function') sw.update(true);
                    var s3api = $t.data('banstemS3MarqueeApi');
                    if (s3api && typeof s3api.remeasure === 'function') s3api.remeasure();
                });
            });

            if ($('.banner-wtop').length) {
                new Swiper($('.banner-wtop')[0], {
                    autoplay: 5000,
                    autoplayDisableOnInteraction: false,
                    loop: true,
                    prevButton: '.swiper-button-prev',
                    nextButton: '.swiper-button-next',
                    pagination: '.swiper-pagination',
                    paginationClickable: true,
                    onInit: function() {
                        setTimeout(function() {
                            if ($.adaptiveBackground && $.adaptiveBackground.run) $.adaptiveBackground.run();
                        }, 1500);
                    }
                });
            }
            if ($('.art_banner').length) {
                new Swiper($('.art_banner')[0], {
                    autoplay: 5000,
                    autoplayDisableOnInteraction: false,
                    spaceBetween: 1,
                    speed: 1000,
                    slidesPerView: 1,
                    loop: true,
                    prevButton: '.swiper-button-prev',
                    nextButton: '.swiper-button-next',
                    pagination: '.swiper-pagination',
                    paginationClickable: true,
                    lazyLoading: true,
                    lazyLoadingInPrevNext: true
                });
            }
        });
    },
    menu: function() {
        function closeAllMenu() {
            $('html,body').removeClass("overhidden");
            $(".all_menu").removeClass("menu_block");
        }
        
        $(document).on("click", ".close_menu", function(e) {
            e.preventDefault();
            closeAllMenu();
        });
        $(document).on("click", ".all_menu_overlay", closeAllMenu);
        var windowWidth = $(window).width();
        if (windowWidth < 820) {
            $(".menu").click(function(e) {
                e.preventDefault();
                $('html,body').addClass("overhidden");
                $(".all_menu").addClass("menu_block");
            });
        } else {
            $(".head_menu_b").each(function(s) {
                $(this).hover(
                    function() {
                        $(".all_menu").eq(s).show();
                    },
                    function() {
                        $(".all_menu").eq(s).hide();
                    })
            })
        }
    },
    fixed: function() {
        if (window.location.hash) {
            var targetScroll = $(window.location.hash).offset().top - 80;
            $("html,body").animate({ scrollTop: targetScroll }, 300);
        };
        
        $(window).scroll(function() {
            var $this = $(this);
            var targetTop = $(this).scrollTop();
            var width = $(window).width();
            if (targetTop >= 1200) {
                $(".ads_rbox").addClass("adfixed");
            } else {
                $(".ads_rbox").removeClass("adfixed");
            }
            if(width<=820){
                if (targetTop >= 200) {
                    $(".submit").addClass("search_btn");
                    $('.rank-i').addClass('fo')
                    $('.head_search .form_control').css('padding','0.15rem 3.5rem 0.15rem 1rem')
                } else {
                    $(".submit").removeClass("search_btn");
                    $('.rank-i').removeClass('fo')
                    $('.head_search .form_control').css('padding','0.15rem 2.125rem 0.15rem 1rem')
                }
            }

        })
    },
    Search: function() {
        var width = $(window).width();
        var _bodyPanel = null;
        var _panelMode = 'floating';
        var _pcHotObserver = null;
        var _lastHeadSearchInner = null;
        var _pcHotCache = { loaded: false, loading: false, rows: null, err: false, pending: [] };
        
        var _searchDropIgnoreScrollUntil = 0;
        var HISTORY_COLLAPSE_AFTER = 6;
        function _isHeadSearchInput($inp) {
            return $inp && $inp.length && $inp.closest('.head_search').length > 0;
        }
        function _isPcRichDrop($inp) {
            return $(window).width() >= 820 && $inp.closest('.show-pc').length > 0;
        }
        
        function _resolvePcSearchDropSrc($inner) {
            if ($inner && $inner.length) {
                var $r = $inner.find('.js-pc-search-drop-root').first();
                if ($r.length) {
                    return $r;
                }
                $r = $inner.find('.mac_search_drop_inner').first();
                if ($r.length) {
                    return $r;
                }
                return $inner.find('.mac_results').first();
            }
            return $('.js-pc-search-drop-root').first();
        }
        function _apiBaseVod() {
            if (typeof maccms !== 'undefined' && maccms.path) {
                return String(maccms.path).replace(/\/+$/, '') + '/api.php';
            }
            return '/api.php';
        }
        function _vodSearchPageUrl() {
            // v11 搜索页 `/search`（app/web/route/route.php，带安装目录与语言前缀，）；v10 的 `index.php/vod/search.html` 在 v11 是 404
            var base = (typeof maccms !== 'undefined' && maccms.path ? String(maccms.path).replace(/\/+$/, '') : '') + '/search';
            return (window.macLangPath || String)(base);
        }
        function _buildWdUrl(base, wd) {
            var u = String(base || '').split('#')[0];
            var sep = u.indexOf('?') >= 0 ? '&' : '?';
            return u + sep + 'wd=' + encodeURIComponent(String(wd || '').trim());
        }
        function _navigateHeadSearchWd(wd) {
            var w = String(wd || '').trim();
            if (!w) return;
            window.location.href = (window.macPath || String)(_buildWdUrl(_vodSearchPageUrl(), w));
        }
        function _dedupeTrimHistoryWords(arr, maxLen) {
            var seen = {};
            var out = [];
            var lim = maxLen > 0 ? maxLen : 20;
            for (var i = 0; i < arr.length; i++) {
                var k = String(arr[i] == null ? '' : arr[i]).trim();
                if (!k || seen[k]) {
                    continue;
                }
                seen[k] = 1;
                out.push(k);
                if (out.length >= lim) {
                    break;
                }
            }
            return out;
        }
        function _readPcHistoryWords() {
            var words = [];
            try {
                var raw = localStorage.getItem('mac_vod_search_history_v1');
                var arr = raw ? JSON.parse(raw) : [];
                if (Array.isArray(arr)) {
                    words = _dedupeTrimHistoryWords(arr, 20);
                    if (words.length !== arr.length) {
                        try {
                            localStorage.setItem('mac_vod_search_history_v1', JSON.stringify(words));
                        } catch (e1b) {}
                    }
                }
            } catch (e1) {}
            if (!words.length) {
                try {
                    var h = JSON.parse(localStorage.getItem('historyList')) || [];
                    if (Array.isArray(h)) {
                        words = _dedupeTrimHistoryWords(h.filter(Boolean), 20);
                    }
                } catch (e2) {}
            }
            return words;
        }
        function _writePcHistory(arr) {
            try {
                localStorage.setItem('mac_vod_search_history_v1', JSON.stringify(arr.slice(0, 20)));
            } catch (e) {}
        }
        function _fillPcDropHistory($root) {
            var $sec = $root.find('.js-pc-search-drop-history').first();
            if (!$sec.length) return;
            var words = _readPcHistoryWords();
            var $tags = $sec.find('.js-pc-search-drop-history-tags').first();
            if (!$tags.length) return;
            $tags.empty();
            if (!words.length) {
                $sec.prop('hidden', true);
                return;
            }
            $sec.prop('hidden', false);
            var base = _vodSearchPageUrl();
            words.forEach(function (w) {
                $('<a class="search-hub__tag"/>')
                    .attr('href', _buildWdUrl(base, w))
                    .attr('title', w)
                    .text(w)
                    .appendTo($tags);
            });
            var needToggle = words.length > HISTORY_COLLAPSE_AFTER;
            $sec.toggleClass('is-collapsible-false', !needToggle);
            if (!needToggle) {
                $sec.removeClass('is-expanded');
            }
            _sanitizePcHistoryTags($root);
            var runHistSan = function () {
                _sanitizePcHistoryTags($root);
            };
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(runHistSan);
            } else {
                setTimeout(runHistSan, 0);
            }
        }
        function _truncDropStr(s, n) {
            s = String(s || '');
            if (s.length <= n) return s;
            return s.slice(0, n) + '\u2026';
        }
        function _firstClassLabel(vodClass) {
            var parts = String(vodClass || '').split(/[\s,，\/|]+/);
            for (var i = 0; i < parts.length; i++) {
                var t = parts[i].trim();
                if (t) return t;
            }
            return '';
        }
        function _setPcHotPhase($root, phase) {
            var $load = $root.find('.js-pc-search-drop-hot-loading');
            var $empty = $root.find('.js-pc-search-drop-hot-empty');
            var $err = $root.find('.js-pc-search-drop-hot-error');
            if (!$load.length) return;
            $load.toggle(phase === 'loading');
            $empty.toggle(phase === 'empty');
            $err.toggle(phase === 'error');
        }
        
        function _sanitizePcHistoryTags($root) {
            if (!$root || !$root.length) return;
            $root.find('.js-pc-search-drop-history-tags').each(function () {
                var el = this;
                var links = el.querySelectorAll(':scope > a');
                var seen = {};
                for (var i = 0; i < links.length; i++) {
                    var a = links[i];
                    if (!a.classList.contains('search-hub__tag')) {
                        if (a.parentNode === el) {
                            el.removeChild(a);
                        }
                        continue;
                    }
                    var key =
                        (a.getAttribute('href') || '').trim() +
                        '\u0001' +
                        (a.textContent || '').trim();
                    if (seen[key]) {
                        if (a.parentNode === el) {
                            el.removeChild(a);
                        }
                        continue;
                    }
                    seen[key] = 1;
                }
            });
        }
        
        function _sanitizePcHotDom($root) {
            if (!$root || !$root.length) return;
            var ul = $root.find('.js-pc-search-drop-hot-list').get(0);
            if (!ul) return;
            var seenHref = {};
            function _dedupeMetaBlocks(meta, sel) {
                while (true) {
                    var nodes = meta.querySelectorAll(sel);
                    if (nodes.length <= 1) {
                        break;
                    }
                    var tail = nodes[nodes.length - 1];
                    if (tail.parentNode) {
                        tail.parentNode.removeChild(tail);
                    }
                }
            }
            var items = ul.querySelectorAll(':scope > li.search-hub__hot-item');
            for (var i = 0; i < items.length; i++) {
                var li = items[i];
                var keep = li.querySelector(':scope > a.search-hub__hot-link');
                if (!keep) {
                    if (li.parentNode) li.parentNode.removeChild(li);
                    continue;
                }
                var hrefKey = (keep.getAttribute('href') || '').trim();
                if (hrefKey && seenHref[hrefKey]) {
                    if (li.parentNode) li.parentNode.removeChild(li);
                    continue;
                }
                if (hrefKey) {
                    seenHref[hrefKey] = 1;
                }
                var kids = li.querySelectorAll(':scope > a');
                for (var j = 0; j < kids.length; j++) {
                    if (kids[j] !== keep) {
                        li.removeChild(kids[j]);
                    }
                }
                var linkDirectKids = keep.children;
                for (var c = linkDirectKids.length - 1; c >= 0; c--) {
                    var node = linkDirectKids[c];
                    if (
                        !node.classList.contains('search-hub__hot-rank') &&
                        !node.classList.contains('search-hub__hot-poster') &&
                        !node.classList.contains('search-hub__hot-meta')
                    ) {
                        keep.removeChild(node);
                    }
                }
                var rankNodes = keep.querySelectorAll(':scope > .search-hub__hot-rank');
                for (var r = 1; r < rankNodes.length; r++) {
                    rankNodes[r].parentNode.removeChild(rankNodes[r]);
                }
                var posterNodes = keep.querySelectorAll(':scope > .search-hub__hot-poster');
                for (var p = 1; p < posterNodes.length; p++) {
                    posterNodes[p].parentNode.removeChild(posterNodes[p]);
                }
                var metaNodes = keep.querySelectorAll(':scope > .search-hub__hot-meta');
                for (var m = 1; m < metaNodes.length; m++) {
                    metaNodes[m].parentNode.removeChild(metaNodes[m]);
                }
                var poster = keep.querySelector(':scope > .search-hub__hot-poster');
                if (poster) {
                    var imgs = poster.querySelectorAll('img');
                    for (var pi = 1; pi < imgs.length; pi++) {
                        imgs[pi].parentNode.removeChild(imgs[pi]);
                    }
                }
                var meta = keep.querySelector('.search-hub__hot-meta');
                if (meta) {
                    _dedupeMetaBlocks(meta, 'p.search-hub__hot-name');
                    _dedupeMetaBlocks(meta, 'p.search-hub__hot-actor');
                    _dedupeMetaBlocks(meta, 'p.search-hub__hot-sub');
                    var orphanPs = meta.querySelectorAll('p:not([class])');
                    for (var k = 0; k < orphanPs.length; k++) {
                        orphanPs[k].parentNode.removeChild(orphanPs[k]);
                    }
                    var emptyDivs = meta.querySelectorAll('div:empty');
                    for (var d = 0; d < emptyDivs.length; d++) {
                        emptyDivs[d].parentNode.removeChild(emptyDivs[d]);
                    }
                }
            }
            var extraLis = ul.querySelectorAll(':scope > li:not(.search-hub__hot-item)');
            for (var x = 0; x < extraLis.length; x++) {
                if (extraLis[x].parentNode) {
                    extraLis[x].parentNode.removeChild(extraLis[x]);
                }
            }
        }
        function _startPcHotObserver($root) {
            if (_pcHotObserver) {
                _pcHotObserver.disconnect();
                _pcHotObserver = null;
            }
            if (!$root || !$root.length) return;
            var ul = $root.find('.js-pc-search-drop-hot-list').get(0);
            var histSec = $root.find('.js-pc-search-drop-history').get(0);
            if ((!ul && !histSec) || typeof MutationObserver === 'undefined') return;
            _pcHotObserver = new MutationObserver(function () {
                _sanitizePcHotDom($root);
                _sanitizePcHistoryTags($root);
            });
            if (ul) {
                _pcHotObserver.observe(ul, { childList: true, subtree: true });
            }
            if (histSec) {
                _pcHotObserver.observe(histSec, { childList: true, subtree: true });
            }
        }
        function _stopPcHotObserver() {
            if (_pcHotObserver) {
                _pcHotObserver.disconnect();
                _pcHotObserver = null;
            }
        }
        function _hotPosterClass(vo) {
            var orient = 'v';
            if (window.MacVodCoverOrient && typeof window.MacVodCoverOrient.resolveFromVod === 'function') {
                orient = window.MacVodCoverOrient.resolveFromVod(vo);
            }
            if (window.MacVodCoverOrient && typeof window.MacVodCoverOrient.posterClass === 'function') {
                return window.MacVodCoverOrient.posterClass(orient);
            }
            return orient === 'h' ? 'mac-poster--h' : 'mac-poster--v';
        }
        function _renderPcHotList($root, rows, err) {
            var $ul = $root.find('.js-pc-search-drop-hot-list');
            if (!$ul.length) return;
            $ul.empty();
            if (err) {
                _setPcHotPhase($root, 'error');
                return;
            }
            if (!rows || !rows.length) {
                _setPcHotPhase($root, 'empty');
                return;
            }
            _setPcHotPhase($root, 'ok');
            rows.forEach(function (vo, idx) {
                var key = idx + 1;
                var $li = $('<li class="search-hub__hot-item"/>');
                var $a = $('<a class="search-hub__hot-link"/>')
                    .attr('href', vo.vod_link || '#')
                    .attr('title', vo.vod_name || '');
                var $rank = $('<span class="search-hub__hot-rank search-hub__hot-rank--' + key + '"/>');
                if (key <= 3) {
                    $rank.attr('role', 'img').attr('aria-label', '\u7b2c' + key + '\u540d');
                } else {
                    $rank.text(String(key));
                }
                $a.append($rank);
                var $poster = $('<div class="search-hub__hot-poster ' + _hotPosterClass(vo) + '"/>');
                
                var $img = $('<img/>')
                    .attr('src', vo.vod_pic || '')
                    .attr('alt', vo.vod_name || '')
                    .attr('decoding', 'async');
                $poster.append($img);
                $a.append($poster);
                var $meta = $('<div class="search-hub__hot-meta"/>');
                $meta.append($('<p class="search-hub__hot-name"/>').text(vo.vod_name || ''));
                $meta.append($('<p class="search-hub__hot-actor"/>').text(_truncDropStr(vo.vod_actor, 24)));
                var $sub = $('<p class="search-hub__hot-sub"/>');
                var typeLabel = _firstClassLabel(vo.vod_class);
                if (typeLabel) {
                    $sub.append($('<span/>').text(typeLabel));
                }
                if (vo.vod_year) {
                    if (typeLabel) {
                        $sub.append($('<span class="search-hub__hot-dot"/>').text(' / '));
                    }
                    $sub.append($('<span/>').text(String(vo.vod_year)));
                }
                $meta.append($sub);
                $a.append($meta);
                $li.append($a);
                $ul.append($li);
            });
            _sanitizePcHotDom($root);
            _sanitizePcHistoryTags($root);
            var runSan = function () {
                _sanitizePcHotDom($root);
                _sanitizePcHistoryTags($root);
            };
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(runSan);
            } else {
                setTimeout(runSan, 0);
            }
        }
        function _flushPcHotPending() {
            var list = _pcHotCache.pending;
            _pcHotCache.pending = [];
            list.forEach(function (fn) {
                try {
                    fn(_pcHotCache.rows, _pcHotCache.err);
                } catch (e) {}
            });
        }
        function _ensurePcHotLoaded(done) {
            if (_pcHotCache.loaded) {
                done(_pcHotCache.rows, _pcHotCache.err);
                return;
            }
            if (_pcHotCache.loading) {
                _pcHotCache.pending.push(done);
                return;
            }
            _pcHotCache.loading = true;
            var url = _apiBaseVod() + '/vod/get_hot?num=10&by=hits';
            var coverPromise =
                window.MacVodCoverOrient && typeof window.MacVodCoverOrient.ensureCtx === 'function'
                    ? window.MacVodCoverOrient.ensureCtx(_apiBaseVod())
                    : $.Deferred().resolve(null).promise();
            $.when($.ajax({ url: url, dataType: 'json' }), coverPromise)
                .done(function (ajaxTuple) {
                    var data = ajaxTuple && ajaxTuple[0];
                    _pcHotCache.loaded = true;
                    _pcHotCache.loading = false;
                    if (data && data.code === 1 && data.info && Array.isArray(data.info.rows)) {
                        _pcHotCache.rows = data.info.rows;
                        _pcHotCache.err = false;
                    } else {
                        _pcHotCache.rows = null;
                        _pcHotCache.err = true;
                    }
                    done(_pcHotCache.rows, _pcHotCache.err);
                    _flushPcHotPending();
                })
                .fail(function () {
                    _pcHotCache.loaded = true;
                    _pcHotCache.loading = false;
                    _pcHotCache.rows = null;
                    _pcHotCache.err = true;
                    done(null, true);
                    _flushPcHotPending();
                });
        }
        function _syncPcRichPanelHotFromSrc($src) {
            if (!_bodyPanel || !_bodyPanel.hasClass('mac_search_drop_rich')) return;
            if ($src && $src.length && _bodyPanel[0] === $src[0]) return;
            if (!_bodyPanel.hasClass('mac_results_visible')) return;
            var $dstList = _bodyPanel.find('.js-pc-search-drop-hot-list');
            var $srcList = $src.find('.js-pc-search-drop-hot-list');
            if ($dstList.length && $srcList.length) {
                $dstList.html($srcList.html());
                _sanitizePcHotDom(_bodyPanel);
                _sanitizePcHistoryTags(_bodyPanel);
            }
            var phase = _pcHotCache.err
                ? 'error'
                : !_pcHotCache.rows || !_pcHotCache.rows.length
                  ? 'empty'
                  : 'ok';
            _setPcHotPhase(_bodyPanel, phase);
            if (phase === 'ok') {
                setTimeout(function () {
                    _sanitizePcHotDom(_bodyPanel);
                    _sanitizePcHistoryTags(_bodyPanel);
                }, 80);
            }
        }
        function _bindPcDropDelegates() {
            if (!_bodyPanel || _bodyPanel.data('pcDropBound')) return;
            _bodyPanel.data('pcDropBound', 1);
            _bodyPanel.on('click.pcDrop', '.js-pc-search-drop-history-clear', function (e) {
                e.preventDefault();
                _writePcHistory([]);
                var $inner = _lastHeadSearchInner && _lastHeadSearchInner.length ? _lastHeadSearchInner : $('#topnav .show-pc .head_search_inner').first();
                var $src = _resolvePcSearchDropSrc($inner);
                _fillPcDropHistory($src);
                _fillPcDropHistory(_bodyPanel);
            });
            _bodyPanel.on('click.pcDrop', '.js-pc-search-drop-history-toggle', function () {
                var $sec = $(this).closest('.js-pc-search-drop-history');
                $sec.toggleClass('is-expanded');
                $(this).attr('aria-expanded', $sec.hasClass('is-expanded') ? 'true' : 'false');
            });
        }
        function _getOrCreateBodyPanel($inp) {
            var $inner = $inp.closest('.head_search_inner');
            _lastHeadSearchInner = $inner;
            var $src = _resolvePcSearchDropSrc($inner.length ? $inner : null);
            if (!$src.length) return $src;
            var isPcRich = _isPcRichDrop($inp) && $src.find('.js-pc-search-drop-hot-list').length > 0;
            if (isPcRich) {
                if (_bodyPanel && _bodyPanel.length && !_bodyPanel.hasClass('js-pc-search-drop-root')) {
                    _bodyPanel.removeClass('mac_results_visible head_hot_open');
                }
                _panelMode = 'inline';
                _bodyPanel = $src;
                _fillPcDropHistory($src);
                if (_pcHotCache.loaded) {
                    _renderPcHotList($src, _pcHotCache.rows, _pcHotCache.err);
                } else {
                    _setPcHotPhase($src, 'loading');
                    $src.find('.js-pc-search-drop-hot-list').empty();
                    _ensurePcHotLoaded(function (rows, err) {
                        _renderPcHotList($src, rows, err);
                        _syncPcRichPanelHotFromSrc($src);
                    });
                }
                _bodyPanel.addClass('mac_search_drop_rich');
                _bindPcDropDelegates();
                _startPcHotObserver(_bodyPanel);
                _sanitizePcHotDom(_bodyPanel);
                _sanitizePcHistoryTags(_bodyPanel);
                return _bodyPanel;
            }
            _panelMode = 'floating';
            _stopPcHotObserver();
            if (_bodyPanel && _bodyPanel.length && _bodyPanel.hasClass('js-pc-search-drop-root')) {
                _bodyPanel.removeClass('mac_results_visible head_hot_open');
                _bodyPanel = null;
            }
            if (!_bodyPanel) {
                _bodyPanel = $src.clone().removeAttr('style').addClass('mac_results_body_panel').appendTo('body');
                _bodyPanel.on('click', '.hot_item', function () {
                    var url = $(this).attr('data-url');
                    var key = $(this).attr('data-key');
                    if (!url || !key) return;
                    location.href = (window.macPath || String)(url.replace('mac_wd', encodeURIComponent(key)));
                });
                _bindPcDropDelegates();
            }
            _bodyPanel.html($src.html());
            if ($src.find('.js-pc-search-drop-history').length) {
                _fillPcDropHistory(_bodyPanel);
            }
            if (isPcRich) {
                _bodyPanel.addClass('mac_search_drop_rich');
                _bindPcDropDelegates();
                _sanitizePcHotDom($src);
                _sanitizePcHotDom(_bodyPanel);
            } else {
                _bodyPanel.removeClass('mac_search_drop_rich');
            }
            return _bodyPanel;
        }
        function _pcSearchDropWidth() {
            try {
                var raw = window.getComputedStyle(document.documentElement).getPropertyValue('--tpl-pc-search-drop-width');
                var n = parseFloat(String(raw || '').trim());
                if (n > 0) return n;
            } catch (eW) {}
            return 420;
        }
        /**
         * 分类页 `.mac-catalog-filter-head__mobile` 把排序栏也包进 `.head_box.show-mobile`，
         * 若仍以整块 head_box 为锚，浮层会落在「最新/人气/评分」下方，只剩「热门搜索」标题条。
         * 优先锚到搜索行 / head_search，使下拉紧贴搜索胶囊。
         */
        function _resolveSearchDropAnchor($inp) {
            if (!$inp || !$inp.length) return null;
            var $queryRow = $inp.closest('.mac-catalog-filter-head__row--query');
            if ($queryRow.length) return $queryRow[0];
            var $search = $inp.closest('.head_search');
            if ($search.length) return $search[0];
            var $mobileHead = $inp.closest('.head_box.show-mobile');
            if ($mobileHead.length) return $mobileHead[0];
            return null;
        }
        function _searchPageUrlTemplate() {
            return (window.macLangPath || String)('/search?wd=mac_wd');
        }
        function _ensureSimpleHotFilled($panel) {
            if (!$panel || !$panel.length) return;
            if ($panel.hasClass('mac_search_drop_rich') || $panel.find('.js-pc-search-drop-hot-list').length) {
                return;
            }
            var $keys = $panel.find('.hot_keys').first();
            if (!$keys.length || $keys.children().length) return;
            if ($panel.data('macHotLoading')) return;
            $panel.data('macHotLoading', 1);
            fetch('/api/search/hot?limit=15', {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' }
            })
                .then(function (r) {
                    return r.json().catch(function () {
                        return null;
                    });
                })
                .then(function (body) {
                    var items = body && body.data && body.data.items;
                    if (!Array.isArray(items) || !items.length) {
                        $keys.html(
                            '<li class="hot_empty" style="list-style:none;padding:10px 16px;color:#888;font-size:13px;">' + _L('string_search_hot_empty', '暂无热门推荐') + '</li>'
                        );
                        return;
                    }
                    var tpl = _searchPageUrlTemplate();
                    var html = '';
                    var i;
                    for (i = 0; i < items.length; i++) {
                        var key = items[i] && items[i].keyword ? String(items[i].keyword) : '';
                        if (!key) continue;
                        html +=
                            '<li class="hot_item ' +
                            (i < 3 ? 'a' : 'b') +
                            '" data-url="' +
                            tpl +
                            '" data-key="">' +
                            '<span class="s1">' +
                            (i + 1) +
                            '</span>' +
                            '<span class="s2 search_key"></span></li>';
                    }
                    $keys.html(html);
                    $keys.find('.hot_item').each(function (idx) {
                        var it = items[idx];
                        var k = it && it.keyword ? String(it.keyword) : '';
                        if (!k) return;
                        this.setAttribute('data-key', k);
                        var s2 = this.querySelector('.search_key');
                        if (s2) s2.textContent = k;
                    });
                    var ae = document.activeElement;
                    if (ae && ae.matches && ae.matches('input.form_control')) {
                        _positionPanel($(ae));
                    }
                })
                .catch(function () {
                    $keys.html(
                        '<li class="hot_empty" style="list-style:none;padding:10px 16px;color:#888;font-size:13px;">' + _L('js_99529061dc', '热门加载失败') + '</li>'
                    );
                })
                .then(function () {
                    $panel.data('macHotLoading', 0);
                });
        }
        function _positionPanel($inp) {
            if (!_bodyPanel) return;
            if (_panelMode === 'inline') return;
            var anchor = _resolveSearchDropAnchor($inp);
            if (!anchor) return;
            var isMobile =
                $(window).width() <= 820 ||
                $inp.closest('.head_box.show-mobile, .mac-catalog-filter-head__mobile, .mobile-head').length > 0;
            var sRect = anchor.getBoundingClientRect();
            if (!sRect.width && !sRect.height) {
                var $fallback = $inp.closest('.head_search_inner');
                if ($fallback.length) {
                    anchor = $fallback[0];
                    sRect = anchor.getBoundingClientRect();
                }
            }
            var isRich = _bodyPanel.hasClass('mac_search_drop_rich');
            var maxH = isRich
                ? Math.min(window.innerHeight * 0.72, 520)
                : Math.min(window.innerHeight * 0.5, 320);
            
            var gapBelowAnchor = 4;
            var anchorBottom = sRect.bottom + gapBelowAnchor;
            var spaceBelow = window.innerHeight - anchorBottom;
            var h = Math.min(maxH, spaceBelow > 60 ? spaceBelow : maxH);
            var top = anchorBottom;
            if (spaceBelow < 60) {
                top = Math.max(sRect.top - h - 2, 4);
            }
            var panelW = isMobile ? Math.max(sRect.width, 200) : _pcSearchDropWidth();
            var left = sRect.left;
            if (!isMobile && left + panelW > window.innerWidth - 12) {
                left = Math.max(12, window.innerWidth - 12 - panelW);
            }
            if (isMobile) {
                panelW = Math.min(panelW, Math.max(window.innerWidth - 16, 200));
                left = Math.max(8, Math.min(left, window.innerWidth - 8 - panelW));
            }
            _bodyPanel.css({
                position: 'fixed',
                top: top + 'px',
                left: left + 'px',
                width: panelW + 'px',
                maxHeight: h + 'px'
            });
            // type-show 等对 `.mac_results` 写了 top!important，需抬过它
            try {
                _bodyPanel[0].style.setProperty('top', top + 'px', 'important');
                _bodyPanel[0].style.setProperty('left', left + 'px', 'important');
                _bodyPanel[0].style.setProperty('width', panelW + 'px', 'important');
            } catch (eTop) {}
        }
        $("input.form_control").focus(function() {
            var $inp = $(this);
            if (_isHeadSearchInput($inp)) {
                _searchDropIgnoreScrollUntil = Date.now() + 750;
            }
            $(".submit").addClass("search_btn");
            if(width<=820){
                $('.head_search .form_control').css('padding','0.15rem 3.5rem 0.15rem 1rem')
            }
            var $panel = _getOrCreateBodyPanel($inp);
            if (!$panel || !$panel.length) {
                return;
            }
            _ensureSimpleHotFilled($panel);
            _positionPanel($inp);
            $panel.addClass('mac_results_visible');
            if (width <= 820 && _isHeadSearchInput($inp)) {
                requestAnimationFrame(function () {
                    requestAnimationFrame(function () {
                        if (!_bodyPanel || !_bodyPanel.hasClass('mac_results_visible')) {
                            return;
                        }
                        var ae = document.activeElement;
                        if (ae && $(ae).is($inp)) {
                            _positionPanel($inp);
                        }
                    });
                });
            }
        });
        $("input.form_control").blur(function() {
            var $inp = $(this);
            $(".submit").removeClass("search_btn");
            if(width<=820){
                $('.head_search .form_control').css('padding','0.15rem 2.125rem 0.15rem 1rem')
            }
            setTimeout(function(){
                if (_bodyPanel) _bodyPanel.removeClass('mac_results_visible head_hot_open');
            },500)
        });
        if(width<=820){
            var _scrollHide = false;
            $(window).on('scroll.macHeadSearchDrop', function(){
                if (Date.now() < _searchDropIgnoreScrollUntil) {
                    return;
                }
                if(_bodyPanel && _bodyPanel.hasClass('mac_results_visible')){
                    _bodyPanel.removeClass('mac_results_visible');
                    _scrollHide = true;
                }
            });
            $(window).on('scrollend.macHeadSearchDrop', function(){
                if(!_scrollHide){
                    return;
                }
                _scrollHide = false;
                var ae = document.activeElement;
                if (ae && ae.matches && ae.matches('input.form_control') && $(ae).closest('.head_search').length) {
                    return;
                }
                if (ae && ae.blur) {
                    ae.blur();
                }
            });
        }
        if (typeof window !== 'undefined' && window.visualViewport) {
            window.visualViewport.addEventListener('resize', function () {
                var ae = document.activeElement;
                if (!ae || !ae.matches || !ae.matches('input.form_control')) {
                    return;
                }
                if (!$(ae).closest('.head_search').length) {
                    return;
                }
                if (!_bodyPanel || !_bodyPanel.hasClass('mac_results_visible')) {
                    return;
                }
                _positionPanel($(ae));
            });
        }
    },
    change: function() {
        if ($('.v_change').length) {
            var divs = [];
            var divCnt = 3;
            for (var i = 0; i < divCnt; i++) {
                divs[i] = $(".cbox" + (i + 1));
            }
            var selectedDiv = 0;
            $('.v_change').on('click', function() {
                selectedDiv++;
                selectedDiv = selectedDiv % divCnt;
                for (var i = 0; i < divCnt; i++) {
                    $(this).closest('.pannel', '.cbox_list').find(divs[i]).removeClass('show fadeIn').addClass('hide fadeOut');
                }
                $(this).closest('.pannel', '.cbox_list').find(divs[selectedDiv]).removeClass('hide fadeOut').addClass('show fadeIn');
                if (typeof window.macVanillaLazyUpdate === 'function') {
                    window.macVanillaLazyUpdate();
                }
            });
        }
    },
    
    _navbarScrollLoadPromise: null,
    _navbarScrollHasTargets: function() {
        return !!($('.wrapper').length || $('#hl01').length || $('#hl02').length || $('#hl03').length || $('#hl04').length || $('#hl05').length || $('#hl06').length || $('#hl_subtypes').length || $('#playButScroll').length);
    },
    

    _ensureNavbarScrollScripts: function(callback) {
        var windowWidth = $(window).width();
        if (windowWidth >= 820) {
            if (callback) {
                callback();
            }
            return;
        }
        if (typeof $.fn.navbarscroll === 'function' && typeof window.IScroll === 'function') {
            if (callback) {
                callback();
            }
            return;
        }
        if (!tplconfig._navbarScrollLoadPromise) {
            var base = '';
            var def = $.Deferred();
            $.getScript('/theme/default/js/stem-scroller.js', function() {
                $.getScript('/theme/default/js/stem-iscroll.js', function() {
                    def.resolve();
                });
            });
            tplconfig._navbarScrollLoadPromise = def.promise();
        }
        tplconfig._navbarScrollLoadPromise.then(function() {
            if (callback) {
                callback();
            }
        });
    },
    
    _applyNavbarScrollInits: function() {
        if ($(window).width() >= 820) {
            return;
        }
        if (typeof $.fn.navbarscroll !== 'function') {
            return;
        }
        $(".wrapper").navbarscroll();
        $('#hl01').navbarscroll({ SelectName: 'li.active' });
        $('#hl02').navbarscroll({ SelectName: 'li.active' });
        if ($('#hl_subtypes').length) {
            $('#hl_subtypes').navbarscroll({ SelectName: 'li.hl' });
        }
        $('#hl03').navbarscroll({ SelectName: 'li.hl' });
        $('#hl04').navbarscroll({ SelectName: 'li.hl' });
        $('#hl05').navbarscroll({ SelectName: 'li.hl' });
        $('#hl06').navbarscroll({ SelectName: 'li.hl' });
        if ($('#playButScroll').length) {
            $('#playButScroll').navbarscroll({ SelectName: 'li.play-but-anchor' });
        }
    },
    
    wrapper: function() {
        if ($(window).width() >= 820) {
            return;
        }
        if (!tplconfig._navbarScrollHasTargets()) {
            return;
        }
        tplconfig._ensureNavbarScrollScripts(function() {
            tplconfig._applyNavbarScrollInits();
        });
    },
    

    refreshNavbarScroll: function() {
        if ($(window).width() >= 820) {
            return;
        }
        tplconfig._ensureNavbarScrollScripts(function() {
            tplconfig._applyNavbarScrollInits();
        });
    },
    flip: function() {
        $(".flip").click(function() {
            $(".panel").slideToggle("slow");
            $(".xs1").toggle();
            $(".xs2").toggle();
        });
    },
    close: function() {
        $(".close_ads_btn").click(function() {
            $("#bottom_ads").remove();
            $(".foot").removeClass("foot_stem");
        });
        $(".close_tips").click(function() {
            $("#fd_tips").remove();
        });
    },
    shorturl: function() {
        var short = $(".shorturl");
        var openapi = $("#openapi").val();
        
        var shareurl = $("#shareurl").val();
        shareurl = (shareurl == null ? "" : String(shareurl)).trim();
        var URL2;
        if (!shareurl) {
            URL2 = encodeURI(tplconfig.browser.url);
        } else {
            var urlpath = tplconfig.browser.urlpath != null ? String(tplconfig.browser.urlpath) : '';
            URL2 = shareurl + encodeURI(urlpath);
        }
        if (openapi == 'sina') {
            var apiurl = $("#apiurl").val();
            if (apiurl == '' || apiurl == '#') {
                return;
            }
            $.ajax({
                url: apiurl + URL2,
                type: "GET",
                dataType: "jsonp",
                cache: false,
                success: function(data, status) {
                    for (x in data.data.urls[0]);
                    short.append(data.data.urls[0].url_short);
                },
                error: function(obj, info, errObj) {
                    short.append(URL2);
                },
            });
        } else {
            var Tok = $("#Tok").val();
            var Term = $("#Term").val();
            
            if (!Tok || !Term) {
                short.append(URL2);
                return;
            }
            var ajax = new XMLHttpRequest();
            var token = Tok;
            var longUrl = URL2;
            var termOfValidity = Term;
            ajax.open('post', 'https://dwz.cn/admin/v2/create', 'true');
            ajax.setRequestHeader("Content-Type", "application/json");
            ajax.setRequestHeader("Token", token);
            ajax.send(JSON.stringify({
                Url: longUrl,
                TermOfValidity: termOfValidity
            }));
            ajax.onreadystatechange = function() {
                if (ajax.readyState === 4 && ajax.status === 200) {
                    var obj = JSON.parse(ajax.responseText)
                    console.log(ajax.responseText);
                    if (obj.Code === 0) { short.append(obj.ShortUrl); } else { short.append(URL2); }
                }
            }
        };
    },
    images: {
        lazyload: function() {
            function runVanillaList() {
                var windowWidth = $(window).width();
                if (windowWidth < 820) {
                    $('.list_scroll .vodlist_thumb').removeClass('lazyload').addClass('boxload');
                }
                if (typeof window.macVanillaLazyUpdate === 'function') {
                    window.macVanillaLazyUpdate();
                }
                if (windowWidth < 820 && typeof window.macRegisterThumbBgScrollContainer === 'function') {
                    $('.vodlist_sm, .vodlist_sh').each(function () {
                        window.macRegisterThumbBgScrollContainer(this);
                    });
                }
            }
            if (typeof LazyLoad !== 'undefined' && typeof window.macVanillaLazyUpdate === 'function') {
                runVanillaList();
                return;
            }
            var base = '/theme/default/js/';
            
            $.getScript('/theme/default/js/lazy-vanilla.js', function () {
                runVanillaList();
            });
        },
        qrcode: function() {
            $.getScript("/theme/default/js/stem-jquery.qrcode.js", function() {
                
                
                
                
                

                
                
                
                
                
                
                
                
            })
        }
    },
    scrolltop: function() {
        var a = $(window);
        $scrollTopLink = $("a.backtop");
        a.scroll(function() {
            500 < $(this).scrollTop() ? $scrollTopLink.css("display", "block") : $scrollTopLink.css("display", "none")
        });
        $scrollTopLink.on("click", function() {
            $("html, body").animate({
                scrollTop: 0
            }, 400);
            return !1
        });
    },
    extraFab: function() {
        var $fab = $(".extra.extra-fab");
        if (!$fab.length) {
            return;
        }
        var $toggle = $fab.find(".extra-toggle");
        var isDragging = false;
        var moved = false;
        var startX = 0;
        var startY = 0;
        var startLeft = 0;
        var startTop = 0;
        function startDrag(e) {
            var ev = e.touches ? e.touches[0] : e;
            if (e.cancelable !== false) {
                e.preventDefault();
            }
            isDragging = true;
            moved = false;
            var rect = $fab[0].getBoundingClientRect();
            startLeft = rect.left;
            startTop = rect.top;
            startX = ev.clientX;
            startY = ev.clientY;
            $fab.css({ right: "auto", bottom: "auto", left: startLeft + "px", top: startTop + "px" });
            $(document).on("mousemove.extraDrag touchmove.extraDrag", onMove);
            $(document).on("mouseup.extraDrag touchend.extraDrag touchcancel.extraDrag", endDrag);
        }
        function onMove(e) {
            if (!isDragging) {
                return;
            }
            var ev = e.touches ? e.touches[0] : e;
            var dx = ev.clientX - startX;
            var dy = ev.clientY - startY;
            if (Math.abs(dx) > 3 || Math.abs(dy) > 3) {
                moved = true;
            }
            var w = window.innerWidth || document.documentElement.clientWidth;
            var h = window.innerHeight || document.documentElement.clientHeight;
            var rect = $fab[0].getBoundingClientRect();
            var newLeft = startLeft + dx;
            var newTop = startTop + dy;
            var maxLeft = w - rect.width - 4;
            var maxTop = h - rect.height - 4;
            newLeft = Math.max(4, Math.min(maxLeft, newLeft));
            newTop = Math.max(60, Math.min(maxTop, newTop));
            $fab.css({ left: newLeft + "px", top: newTop + "px" });
            if (e.cancelable !== false) {
                e.preventDefault();
            }
        }
        function endDrag(e) {
            if (!isDragging) {
                $(document).off(".extraDrag");
                return;
            }
            $(document).off(".extraDrag");
            if (!moved) {
                if (e && e.cancelable !== false) {
                    e.preventDefault();
                }
                $fab.toggleClass("open");
            }
            isDragging = false;
            moved = false;
        }
        $toggle.on("mousedown", function(e) {
            startDrag(e);
        });
        $toggle.on("touchstart", function(e) {
            startDrag(e);
        });
    },
    copy: function() {
        if (!$('#copy_btn').length) {
            return;
        }
        $.getScript("/theme/default/js/stem-clipboard.js", function() {
            var btn = document.getElementsByClassName('copy_btn');
            var clipboard = new Clipboard(btn);
            clipboard.on('success', function(e) {
                $('#show').slideDown().delay(1500).slideUp(300);
            });
            clipboard.on('error', function(e) {
                $('#show').slideDown().delay(1500).slideUp(300);
            });
        })
    },
    sort: function() {
        $(".sort_btn").each(function() {
            $(this).on("click", function(e) {
                e.preventDefault();
                $(this).parent().parent().parent().find(".content_playlist").each(function() {
                    var playlist = $(this).find("li");
                    for (let i = 0, j = playlist.length - 1; i < j;) {
                        var l = playlist.eq(i).clone(true);
                        var r = playlist.eq(j).replaceWith(l);
                        playlist.eq(i).replaceWith(r);
                        ++i;
                        --j;
                    }
                });
            });
        });
    },
    color: {
        style: function() {
            var version = $("#version").val();
            $(".mycolor").off("click.macTheme").on("click.macTheme", function(e) {
                e.preventDefault();
                var style = $(this).attr("id");
                var $sheet = $("#macThemeDarkSheet");
                if ($sheet.length) {
                    $sheet.prop("disabled", style === "white");
                } else if ($("link[name='color']").length) {
                    $("link[name='color']").attr("href", "/theme/default/asset/css/" + style + ".css?v=" + version + "");
                }
                $(this).addClass("hide").siblings(".mycolor").removeClass("hide");
                $.cookie("mystyle", style, { expires: 1, path: '/' });
                if(style==='white'){
                    $('body').removeClass('bstem');
                    $('.black_logo').hide();
                    $('.white_logo').show();
                }else{
                    $('body').addClass('bstem');
                    $('.black_logo').show();
                    $('.white_logo').hide();
                }
                if (typeof window.macSyncThemeUi === "function") {
                    window.macSyncThemeUi();
                }
            });
        },
        themes: function() {
            
        }
    },
    wxqrcode: function() {
        var wx_title = $("#wx_title").val();
        var wx_text = $("#wx_text").val();
        var wx_qrcode = $("#wx_qrcode").val();
        var zans_title = $("#zans_title").val();
        var zans_text = $("#zans_text").val();
        var zans_qrcode = $("#zans_qrcode").val();
        $(".btn_wxgzh").click(function() {
            $("body").append('<div class="hl_wrap"><div class="mac_pop_bg"></div><div class="hl_content"><div class="hl_content_hd"><h4 class="hl_content_title">' + wx_title + '</h4></div><div class="hl_content_bd"><img class="info_img" src="' + wx_qrcode + '" alt="' + _L('js_7a233ac568', '公众号二维码') + '">' + wx_text + '</div><div class="hl_content_ft"><a class="close_box" href="javascript:;">' + _L('js_153942db54', '下次再说') + '</a></div></div></div>');
            $(".close_box,.mac_pop_bg").click(function() {
                $(".hl_wrap").remove();
            });
        });
        $(".btn_zhans").click(function() {
            $("body").append('<div class="hl_wrap"><div class="mac_pop_bg"></div><div class="hl_content"><div class="hl_content_hd"><h4 class="hl_content_title">' + zans_title + '</h4></div><div class="hl_content_bd"><img class="info_img" src="' + zans_qrcode + '" alt="' + _L('js_775b04d14a', '赞赏二维码') + '">' + zans_text + '</div><div class="hl_content_ft"><a class="hl_btn_no" href="javascript:;">' + _L('js_aa3dfd6175', '残忍拒绝') + '</a><a class="close_box" href="javascript:;">' + _L('string_cancel', '取消') + '</a></div></div></div>');
            $(".hl_btn_no").click(function() {
                var lang=localStorage.getItem('lang');
                var refuseMsg = (MAC.GetLang && MAC.GetLang('js_praise_refused')) || (lang==1?'I knew you could order, hum ~, but I also wish you a happy movie ~!':"就知道你会点，哼~，不过还要祝你观影愉快～！");
                MAC.alert(refuseMsg)
                $(".hl_wrap").remove();
            });
            $(".close_box,.mac_pop_bg").click(function() {
                $(".hl_wrap").remove();
            });
        });
    },
    

    commentUi: {
        repliesPreviewMax: 3,
        repliesFoldArrowUrl: function() {
            var base = (typeof maccms !== 'undefined' && maccms.path_tpl) ? String(maccms.path_tpl).replace(/\/+$/, '') : '';
            return base ? base + '/images/cmt-replies-chevron.png' : '';
        },
        bindRepliesFold: function() {
            if (this._repliesFoldBound) return;
            this._repliesFoldBound = true;
            $(document).on('click', '.comm_list .cmt-replies-more', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var $wrap = $btn.closest('.cmt-replies');
                var $folded = $wrap.find('.cmt-reply-item--folded');
                var reduceMotion = typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                var dur = reduceMotion ? 0 : 280;
                $btn.addClass('is-opening');
                $folded.each(function() {
                    this.style.display = 'none';
                });
                $wrap.removeClass('cmt-replies--fold');
                $folded.removeClass('cmt-reply-item--folded');
                var pending = $folded.length;
                if (pending === 0) {
                    $btn.remove();
                    return;
                }
                $folded.each(function() {
                    var $el = $(this);
                    $el.slideDown(dur, function() {
                        $el.css({ display: '', height: '', overflow: '' });
                        pending--;
                        if (pending <= 0) {
                            $btn.remove();
                        }
                    });
                });
            });
        },
        
        applyRepliesFold: function($root) {
            var preview = this.repliesPreviewMax;
            var $scope = ($root && $root.length) ? $root : $('.comm_list');
            if (!$scope.length) return;
            var arrowUrl = this.repliesFoldArrowUrl();
            $scope.find('.cmt-replies').each(function() {
                var $rep = $(this);
                $rep.find('.cmt-replies-more').remove();
                $rep.removeClass('cmt-replies--fold');
                var $items = $rep.children('.cmt-reply-item');
                $items.removeClass('cmt-reply-item--folded').each(function() {
                    this.style.display = '';
                });
                var n = $items.length;
                if (n <= preview) return;
                var extra = n - preview;
                $items.each(function(i) {
                    if (i >= preview) $(this).addClass('cmt-reply-item--folded');
                });
                $rep.addClass('cmt-replies--fold');
                var en = localStorage.getItem('lang') === '1';
                var tpl = ($.i18n && $.i18n.map && $.i18n.map['string_pinglun_expand_replies'])
                    ? $.i18n.map['string_pinglun_expand_replies']
                    : (en ? 'Show {n} replies' : _L('string_pinglun_expand_replies', '展开{n}条回复'));
                var text = tpl.replace(/\{n\}/g, String(extra));
                var $btn = $('<button type="button" class="cmt-replies-more"></button>');
                $btn.append($('<span class="cmt-replies-more__text"></span>').text(text));
                var $ico = $('<span class="cmt-replies-more__ico" aria-hidden="true"></span>');
                if (arrowUrl) {
                    $ico.append($('<img alt="" decoding="async" />').attr('src', arrowUrl));
                }
                $btn.append($ico);
                $rep.append($btn);
            });
        },
        refreshRelativeTimes: function($root) {
            var $blocks = ($root && $root.length) ? $root : $('.comm_list');
            if (!$blocks.length) return;
            var now = Math.floor(Date.now() / 1000);
            var lang = localStorage.getItem('lang');
            var en = String(lang) === '1';
            // ：相对时间走语言包（{n} 占位），语言包缺键时回退旧的中/英二选一。
            var rel = function (key, n, zh, enText) {
                var s = (window.MAC && MAC.GetLang) ? MAC.GetLang(key, {n: n}) : '';
                return s || String(en ? enText : zh).replace(/\{n\}/g, String(n));
            };
            $blocks.each(function() {
                $(this).find('time.cmt-time[data-ts]').each(function() {
                    var $t = $(this);
                    var ts = parseInt($t.attr('data-ts'), 10);
                    if (!ts || isNaN(ts)) return;
                    var diff = now - ts;
                    if (diff < 0) diff = 0;
                    var label;
                    if (diff < 60) {
                        label = rel('js_time_just_now', 0, '刚刚', 'Just now');
                    } else if (diff < 3600) {
                        label = rel('js_time_min_ago', Math.floor(diff / 60), '{n}分钟前', '{n} min ago');
                    } else if (diff < 86400) {
                        label = rel('js_time_hour_ago', Math.floor(diff / 3600), '{n}小时前', '{n} h ago');
                    } else if (diff < 604800) {
                        label = rel('js_time_day_ago', Math.floor(diff / 86400), '{n}天前', '{n} d ago');
                    } else {
                        return;
                    }
                    $t.text(label);
                });
            });
        },
        bindAjaxRefresh: function() {
            $(document).ajaxComplete(function(ev, xhr, settings) {
                try {
                    var u = (settings && settings.url) ? String(settings.url) : '';
                    if (u.indexOf('comment/ajax') !== -1) {
                        tplconfig.commentUi.applyRepliesFold();
                        tplconfig.commentUi.refreshRelativeTimes();
                        if (tplconfig.macAvatarVip) tplconfig.macAvatarVip.refresh($('.mac_comment'));
                    }
                } catch (e) {}
            });
        },
        init: function() {
            this.bindRepliesFold();
            this.bindAjaxRefresh();
            this.applyRepliesFold();
            this.refreshRelativeTimes();
        }
    },
    

    macAvatarVip: {
        _vipBadgeFile: 'User_vip@2x.png',
        _vipBgFile: 'User_bg@2x.png',
        _tplAsset: function(name) {
            var pt = (typeof maccms !== 'undefined' && maccms.path_tpl) ? String(maccms.path_tpl).replace(/\/+$/, '') : '';
            return pt ? pt + '/images/' + name : '';
        },
        _readState: function() {
            var me = (typeof MAC !== 'undefined' && MAC.User && typeof MAC.User.getAuthMe === 'function') ? MAC.User.getAuthMe() : null;
            var uid = 0;
            var gid = 0;
            var vipTs = 0;
            var logged = false;
            if (me && Number(me.is_login) === 1) {
                logged = true;
                uid = parseInt(me.user_id, 10) || 0;
                gid = parseInt(me.group_id, 10) || 0;
                vipTs = Number(me.vip_expire_time) || 0;
            } else if (typeof MAC !== 'undefined' && MAC.User && MAC.User.IsLogin == 1) {
                logged = true;
                uid = parseInt(MAC.User.UserId, 10) || 0;
                gid = parseInt(MAC.User.GroupId, 10) || 0;
                vipTs = Number(MAC.User.VipExpireTime) || 0;
            }
            var now = Date.now() / 1000;
            var activeVip = logged && uid > 0 && gid >= 3 && vipTs > now;
            return {
                logged: logged,
                uid: uid,
                activeVip: activeVip,
                badgeUrl: this._tplAsset(this._vipBadgeFile),
                vipBgUrl: this._tplAsset(this._vipBgFile)
            };
        },
        _isDefaultPortrait: function(src) {
            if (!src || typeof src !== 'string') return true;
            var s = src.toLowerCase();
            if (s.indexOf('user_bg@2x') >= 0 || s.indexOf('user_bg%402x') >= 0) return false;
            if (s.indexOf('touxiang.png') >= 0) return true;
            if (s.indexOf('static_new/images/touxiang') >= 0) return true;
            return false;
        },
        _strip: function($a) {
            $a.removeClass('mac-avatar--has-vip-badge');
            $a.find('.mac-avatar__vip-badge').remove();
        },
        _applyOne: function($a, state) {
            var du = parseInt($a.attr('data-user-id'), 10) || 0;
            var isNav = $a.attr('data-mac-avatar') === '1';
            var targetUid = du;
            if (!targetUid && isNav && state.uid) {
                targetUid = state.uid;
            }
            if (!state.logged || !state.uid || targetUid !== state.uid) {
                this._strip($a);
                return;
            }
            if (!state.activeVip) {
                this._strip($a);
                return;
            }
            if (!state.badgeUrl || !state.vipBgUrl) return;
            $a.addClass('mac-avatar--has-vip-badge');
            if (!$a.find('.mac-avatar__vip-badge').length) {
                $a.append('<span class="mac-avatar__vip-badge" aria-hidden="true"><img src="' + state.badgeUrl + '" width="40" height="40" alt="" decoding="async"/></span>');
            } else {
                $a.find('.mac-avatar__vip-badge img').attr('src', state.badgeUrl);
            }
            var $img = $a.find('img.mac-avatar__img').first();
            if ($img.length && this._isDefaultPortrait($img.attr('src') || '')) {
                $img.attr('src', state.vipBgUrl);
            }
        },
        refresh: function($root) {
            if (typeof jQuery === 'undefined') return;
            var state = this._readState();
            var self = this;
            var $set = ($root && $root.length) ? $root.find('.mac-avatar') : $('.mac-avatar');
            $set.each(function() {
                self._applyOne($(this), state);
            });
        },
        bindEvents: function() {
            var self = this;
            document.addEventListener('mac:auth-me-ready', function() {
                try { self.refresh(); } catch (e) {}
            });
        },
        init: function() {
            this.bindEvents();
            this.refresh();
        }
    }
};
$(document).ready(function() {
    tplconfig.swiper();
    tplconfig.menu();
    tplconfig.fixed();
    tplconfig.Search();
    tplconfig.change();
    tplconfig.wrapper();
    tplconfig.flip();
    tplconfig.close();
    tplconfig.shorturl();
    tplconfig.images.lazyload();
    
    tplconfig.scrolltop();
    tplconfig.extraFab();
    tplconfig.copy();
    tplconfig.sort();
    tplconfig.color.style();
    tplconfig.color.themes();
    tplconfig.wxqrcode();
    if (tplconfig.commentUi) {
        tplconfig.commentUi.init();
    }
    if (tplconfig.macAvatarVip) {
        tplconfig.macAvatarVip.init();
    }
});

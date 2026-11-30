// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function ($) {
    'use strict';
    
    (function syncTopNavActive() {
        var pathname = location.pathname;
        $('.top_nav li').each(function () {
            var $item = $(this);
            var href = $item.find('a').attr('href');
            if (pathname === href) {
                $item.addClass('active');
            } else {
                $item.removeClass('active');
            }
        });
    })();

    
    (function initTopNavOverflow() {
        var wrap = $('.top_nav_wrap');
        var ul = wrap.find('.top_nav');
        var moreBtn = $('#topNavMoreBtn');
        var overlay = $('#topNavOverlay');
        if (!wrap.length || !ul.length) {
            return;
        }
        var isOpen = false;
        function checkTopNavOverflow() {
            var lis = ul.find('li');
            lis.removeClass('nav_hide');
            wrap.removeClass('nav_overflow');
            var wrapW = wrap[0].clientWidth;
            var ulW = ul[0].scrollWidth;
            var moreW = moreBtn.outerWidth(true) || 28;
            if (ulW <= wrapW) {
                return;
            }
            wrap.addClass('nav_overflow');
            var sum = 0;
            var n = lis.length;
            for (var i = 0; i < n; i++) {
                sum += $(lis[i]).outerWidth(true);
                if (sum + moreW > wrapW) {
                    for (var j = i; j < n; j++) {
                        $(lis[j]).addClass('nav_hide');
                    }
                    break;
                }
            }
        }
        function closeOverlay() {
            overlay.removeClass('show');
            isOpen = false;
        }
        function positionOverlay() {
            if (!isOpen) {
                return;
            }
            var rect = moreBtn[0].getBoundingClientRect();
            var ow = overlay.outerWidth();
            var oh = overlay.outerHeight();
            var vw = window.innerWidth;
            var vh = window.innerHeight;
            var gap = 8;
            var top = rect.bottom + gap;
            var left = rect.right - ow;
            if (left < 10) {
                left = 10;
            }
            if (left + ow > vw - 10) {
                left = vw - ow - 10;
            }
            if (top + oh > vh - 10) {
                top = rect.top - oh - gap;
            }
            overlay.css({ top: top + 'px', left: left + 'px', right: 'auto' });
            var arrowX = rect.left + rect.width / 2 - left;
            overlay[0].style.setProperty('--overlay-arrow-left', arrowX + 'px');
        }
        function openOverlay() {
            overlay.addClass('show');
            isOpen = true;
            positionOverlay();
        }
        $(document).ready(function () {
            checkTopNavOverflow();
        });
        $(window).off('.topNavMore');
        $(document).off('.topNavMore');
        moreBtn.off('.topNavMore');

        $(window).on('resize.topNavMore', function () {
            checkTopNavOverflow();
            if (isOpen) {
                positionOverlay();
            }
        });
        moreBtn.on('click.topNavMore', function (e) {
            e.preventDefault();
            if (isOpen) {
                closeOverlay();
                return;
            }
            openOverlay();
        });
        $(window).on('scroll.topNavMore', function () {
            if (isOpen) {
                positionOverlay();
            }
        });
        $(document).on('click.topNavMore', function (e) {
            if (isOpen && !overlay[0].contains(e.target) && !moreBtn[0].contains(e.target)) {
                closeOverlay();
            }
        });
    })();

    
    (function initLangAndHotSearch() {
        var $wrap = $('.change-lang .lang-wrap');
        function closeMemberLangDrawer() {
            var $root = $('#macMemberLangDrawer');
            if (!$root.length) {
                return;
            }
            $root.removeClass('is-open');
            document.body.style.overflow = '';
            $(document).off('keydown.memberLangDrawer');
            setTimeout(function () {
                $root.remove();
            }, 280);
        }

        function openMemberLangDrawer($li) {
            var $srcWrap = $li.find('.lang-wrap');
            if (!$srcWrap.length) {
                return;
            }
            $('#macMemberLangDrawer').remove();
            $('.lang-wrap-body').remove();
            var langHtml = $srcWrap.html();
            var $root = $(
                '<div id="macMemberLangDrawer" class="mac-member-lang-drawer" aria-hidden="true">' +
                    '<div class="mac-member-lang-drawer-backdrop" tabindex="-1"></div>' +
                    '<div class="mac-member-lang-drawer-sheet" role="dialog" aria-modal="true" aria-labelledby="macMemberLangDrawerTitle">' +
                        '<div class="mac-member-lang-drawer-handle" aria-hidden="true"></div>' +
                        '<button type="button" class="mac-member-lang-drawer-close" aria-label="' + _L('string_close', '关闭') + '">&times;</button>' +
                        '<h3 id="macMemberLangDrawerTitle" class="mac-member-lang-drawer-title"><span data-lang="string_lang_change">' + _L('string_lang_change', '语言切换') + '</span></h3>' +
                        '<div class="mac-member-lang-drawer-list">' +
                            langHtml +
                        '</div>' +
                    '</div>' +
                '</div>'
            );
            $('body').append($root);
            try {
                if (typeof language_pack !== 'undefined' && language_pack.loadProperties && $.i18n && $.i18n.map) {
                    $root.find('[data-lang]').each(function () {
                        var k = $(this).attr('data-lang');
                        if (k && $.i18n.map[k]) {
                            $(this).text($.i18n.map[k]);
                        }
                    });
                }
            } catch (errDrawerI18n) {}
            document.body.style.overflow = 'hidden';
            requestAnimationFrame(function () {
                requestAnimationFrame(function () {
                    $root.addClass('is-open').attr('aria-hidden', 'false');
                });
            });
            $root.on('click', '.mac-member-lang-drawer-backdrop', function () {
                closeMemberLangDrawer();
            });
            $root.on('click', '.mac-member-lang-drawer-close', function () {
                closeMemberLangDrawer();
            });
            
            $(document).on('keydown.memberLangDrawer', function (e) {
                if (e.key === 'Escape') {
                    closeMemberLangDrawer();
                }
            });
        }

        function openLangBody(clickedChangeLang) {
            var $trigger = $(clickedChangeLang).find('.top_link');
            if (!$trigger.length) {
                return;
            }
            var clone = $wrap.first().clone().addClass('lang-wrap-body').appendTo('body');
            var rect = $trigger[0].getBoundingClientRect();
            clone.css({ display: 'block' });
            var w = clone.outerWidth();
            var h = clone.outerHeight();
            var vw = document.documentElement.clientWidth || window.innerWidth;
            var vh = document.documentElement.clientHeight || window.innerHeight;
            var pad = 8;
            var top = rect.bottom + 4;
            var left = rect.left + rect.width / 2 - w / 2;
            if (left < pad) {
                left = pad;
            }
            if (left + w > vw - pad) {
                left = vw - w - pad;
            }
            if (top + h > vh - pad) {
                top = Math.max(pad, rect.top - h - 4);
            }
            if (top < pad) {
                top = pad;
            }
            clone.css({ top: top + 'px', left: left + 'px' });
            setTimeout(function () {
                $(document).one('click', function (e) {
                    if (!$(e.target).closest('.lang-wrap-body').length) {
                        clone.remove();
                    }
                });
            }, 0);
            clone.on('click', function (e) {
                if (!$(e.target).closest('.lang').length) {
                    e.stopPropagation();
                }
            });
        }
        function isMobile() {
            return $(window).width() < 820;
        }
        
        $(document)
            .on('mouseenter.macHeadLang', '.change-lang', function () {
                if (!isMobile()) {
                    $(this).find('.lang-wrap').show();
                }
            })
            .on('mouseleave.macHeadLang', '.change-lang', function () {
                if (!isMobile()) {
                    $(this).find('.lang-wrap').hide();
                }
            })
            .on('click.macHeadLang', '.change-lang', function (e) {
                if (!isMobile()) {
                    return;
                }
                e.preventDefault();
                var $li = $(this);
                if ($li.hasClass('member-left-lang-mobile')) {
                    if ($('#macMemberLangDrawer').length) {
                        closeMemberLangDrawer();
                        return;
                    }
                    $('.lang-wrap-body').remove();
                    openMemberLangDrawer($li);
                    return;
                }
                if ($('.lang-wrap-body').length) {
                    $('.lang-wrap-body').remove();
                    return;
                }
                openLangBody(this);
            });

        (function headHotSearchUi() {
            function parseWords($overlay) {
                var raw = ($overlay.attr('data-hot-words') || '').trim();
                return raw
                    .split(/[,，\n]/)
                    .map(function (w) {
                        return $.trim(w);
                    })
                    .filter(Boolean);
            }
            function wordsFromHotKeys($inner) {
                return $inner
                    .find('.hot_keys .search_key')
                    .map(function () {
                        return $(this).text().trim();
                    })
                    .get()
                    .filter(Boolean);
            }
            function fillOverlay($inner) {
                var $overlay = $inner.find('.head_hot_overlay');
                if (!$overlay.length) {
                    return;
                }
                var perm = ($overlay.attr('data-permanent-hot') || '').trim();
                var permHost = ($overlay.attr('data-permanent-host') || '').trim();
                if (perm && permHost) {
                    perm = _L('string_domain_host', '域名: {host}', {host: permHost});
                }
                var words = wordsFromHotKeys($inner);
                if (!words.length) {
                    words = parseWords($overlay);
                }
                if (perm) {
                    words = words.filter(function (w) {
                        return w !== perm;
                    });
                    words.unshift(perm);
                }
                if (!words.length) {
                    var fbKey = ($overlay.attr('data-fallback-hot-lang') || '').trim();
                    if (fbKey && typeof $.i18n !== 'undefined' && $.i18n.map && $.i18n.map[fbKey]) {
                        words = [$.i18n.map[fbKey]];
                    }
                }
                if (!words.length) {
                    return;
                }
                var $track = $overlay.find('.head_hot_overlay_track');
                $track.empty();
                function appendCycle() {
                    words.forEach(function (w, idx) {
                        var $span = $('<span class="head_hot_overlay_item"/>').text(w);
                        if (idx === 0) {
                            $span.addClass('head_hot_overlay_item_primary');
                        }
                        $track.append($span);
                    });
                }
                appendCycle();
                appendCycle();
                var dur = Math.max(10, words.length * 2.2);
                $track.css('animation-duration', dur + 's');
                $overlay.toggleClass('head_hot_overlay_single', words.length <= 1);
            }
            function syncOverlayVisibility($inp) {
                var $form = $inp.closest('form');
                var $overlay = $form.find('.head_hot_overlay');
                if ($inp.val().trim()) {
                    $overlay.addClass('head_hot_overlay_hidden');
                } else {
                    $overlay.removeClass('head_hot_overlay_hidden');
                }
            }

            $('.head_search_inner, .js-head-hot-overlay-host').each(function () {
                fillOverlay($(this));
            });
            setTimeout(function () {
                $('.head_search_inner, .js-head-hot-overlay-host').each(function () {
                    fillOverlay($(this));
                });
            }, 500);
            $(document).ajaxSuccess(function (ev, xhr, settings) {
                try {
                    if (!settings || !settings.url || String(settings.url).indexOf('ajax/suggest') === -1) {
                        return;
                    }
                    $('.head_search_inner, .js-head-hot-overlay-host').each(function () {
                        fillOverlay($(this));
                    });
                } catch (e) {}
            });

            $('input.mac_wd, input.js-head-hot-sync').each(function () {
                syncOverlayVisibility($(this));
            });
            $(document).on('input', 'input.mac_wd, input.js-head-hot-sync', function () {
                syncOverlayVisibility($(this));
            });
        })();
    })();

    
    (function initHomeIndexHeaderSolid() {
        if (!document.body.classList.contains('home-index-body')) {
            return;
        }
        var wrap = document.getElementById('topnav');
        var heads = wrap ? wrap.querySelectorAll('.head_box') : document.querySelectorAll('.site-head-wrap .head_box');
        if (!heads || !heads.length) {
            return;
        }
        var threshold = parseInt(document.body.getAttribute('data-header-scroll-threshold') || '12', 10);
        if (isNaN(threshold) || threshold < 0) {
            threshold = 12;
        }
        var ticking = false;
        function setSolid() {
            var y = window.scrollY || document.documentElement.scrollTop || 0;
            var on = y >= threshold;
            for (var i = 0; i < heads.length; i++) {
                heads[i].classList.toggle('is-header-solid', on);
                heads[i].classList.toggle('is-header-end', !on);

            }
        }
        function onScrollOrResize() {
            if (ticking) {
                return;
            }
            ticking = true;
            requestAnimationFrame(function () {
                setSolid();
                ticking = false;
            });
        }
        $(document).ready(function () {
            setSolid();
            $(window).on('scroll.homeIndexHead', onScrollOrResize);
            $(window).on('resize.homeIndexHead', onScrollOrResize);
        });
    })();

    
    (function preloadLoginPopInit() {
        function preloadLoginPop() {
            try {
                if (typeof MAC === 'undefined' || !MAC.Pop || !MAC.User) {
                    return;
                }
                if (MAC.Pop.Preload) {
                    MAC.Pop.Preload('/user/ajax_login');
                }
            } catch (e) {}
        }
        if ('requestIdleCallback' in window) {
            requestIdleCallback(preloadLoginPop, { timeout: 1500 });
        } else {
            setTimeout(preloadLoginPop, 800);
        }
        $(document).on('mouseenter touchstart', '.mac_user,.user_login', function () {
            preloadLoginPop();
        });
    })();

})(jQuery);

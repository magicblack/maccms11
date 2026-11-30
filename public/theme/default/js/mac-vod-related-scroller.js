// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function (window, document) {
    'use strict';
    function sitePath() {
        var p = (window.maccms && maccms.path) ? String(maccms.path) : '';
        return p.replace(/\/+$/, '');
    }

    function apiUrl(endpoint) {
        var base = sitePath();
        return (base ? base + '/' : '/') + 'api.php/' + endpoint.replace(/^\/+/, '');
    }

    function esc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function coverSubOn() {
        var M = window.MacHomeCardRender;
        if (M && typeof M.coverSubOn === 'function') {
            return M.coverSubOn();
        }
        return !(window.maccms && window.maccms.coverSubTitle === false);
    }

    function mediaPicUrl(path) {
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.normalizePicUrl === 'function') {
            return window.MacCatalogMedia.normalizePicUrl(path);
        }
        if (!path) return '';
        var p = String(path).trim();
        if (/^https?:\/\//i.test(p) || p.substr(0, 2) === '//') return p;
        var b = sitePath();
        if (!b) return p;
        if (p.charAt(0) === '/') return b + p;
        return b + '/' + p;
    }

    function apiPreparedPic(raw) {
        return String(raw == null ? '' : raw).trim();
    }

    function buildDetailUrl(id) {
        id = parseInt(id, 10) || 0;
        if (id <= 0) return '#';
        var b = sitePath();
        return (b ? b + '/' : '/') + 'index.php/vod/detail/id/' + id + '.html';
    }

    function safeHref(url) {
        var href = String(url == null ? '' : url).trim();
        if (!href || href === '#') return '#';
        var scheme = href.toLowerCase().replace(/\s+/g, '');
        if (/^(javascript|data|vbscript):/.test(scheme)) return '#';
        return href;
    }

    function renderVodCardList(el, rows) {
        if (!el) return;
        if (!rows || !rows.length) {
            el.innerHTML = '<li class="home-csr-empty vodlist_item"><span data-lang="string_no_have">' + _L('string_no_have', '暂无') + '</span></li>';
            return;
        }
        var phAttr = '';
        if (window.MacHomeCardRender && typeof window.MacHomeCardRender.lazyBgPlaceholderAttr === 'function') {
            phAttr = window.MacHomeCardRender.lazyBgPlaceholderAttr();
        }
        var html = '';
        for (var i = 0; i < rows.length; i++) {
            var it = rows[i] || {};
            var link = safeHref(it.vod_link || buildDetailUrl(it.vod_id));
            var badges = '';
            if (window.MacHomeCardRender) {
                if (typeof window.MacHomeCardRender.renderTopRightBadge === 'function') {
                    badges += window.MacHomeCardRender.renderTopRightBadge(it, 'vod');
                }
                if (typeof window.MacHomeCardRender.renderBottomRightBadge === 'function') {
                    badges += window.MacHomeCardRender.renderBottomRightBadge(it, 'vod');
                }
            }
            html += ''
                + '<li class="vodlist_item num_' + (i + 1) + '">'
                + '<a class="vodlist_thumb lazyload" href="' + esc(link) + '" data-original="' + esc(apiPreparedPic(it.vod_pic || '')) + '"' + phAttr + '>'
                + badges + '<span class="play hidden_xs"></span></a>'
                + '<div class="vodlist_titbox"><p class="vodlist_title"><a href="' + esc(link) + '">' + esc(it.vod_name || '') + '</a></p>'
                + (coverSubOn() ? '<p class="vodlist_sub">' + esc(it.vod_remarks || '') + '</p>' : '')
                + '</div>'
                + '</li>';
        }
        el.innerHTML = html;
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.requeueLazyElement === 'function') {
            var thumbNodes = el.querySelectorAll('.vodlist_thumb.lazyload');
            for (var ti = 0; ti < thumbNodes.length; ti++) {
                window.MacCatalogMedia.requeueLazyElement(thumbNodes[ti]);
            }
        }
        if (window.MacCatalogMedia && typeof window.MacCatalogMedia.triggerLazyload === 'function') {
            window.MacCatalogMedia.triggerLazyload(el);
        }
    }

    var groupedCoverCtxPromise = null;

    function coverCtxFromDeclared(raw) {
        var coverMap = {};
        String(raw || '').split(',').forEach(function (row) {
            var parts = String(row || '').split(':');
            var id = String(parts[0] || '').trim();
            if (!id) return;
            coverMap[id] = parts[1] === 'h' ? 'h' : 'v';
        });
        return { coverMap: coverMap, typeParentMap: {} };
    }

    /**
     * v11 详情页已 SSR `data-cover-declared`；勿再打 v10 api.php
     * `/config/get_mctheme`、`/type/get_nav_types`（会 404）。
     */
    function loadGroupedCoverContext() {
        if (groupedCoverCtxPromise) return groupedCoverCtxPromise;
        var el = document.querySelector('[data-cover-declared]');
        if (el) {
            groupedCoverCtxPromise = Promise.resolve(
                coverCtxFromDeclared(el.getAttribute('data-cover-declared'))
            );
            return groupedCoverCtxPromise;
        }
        groupedCoverCtxPromise = Promise.resolve({ coverMap: {}, typeParentMap: {} });
        return groupedCoverCtxPromise;
    }

    function resolveVodCover(typeId, ctx) {
        ctx = ctx || {};
        var coverMap = ctx.coverMap || {};
        var typeParentMap = ctx.typeParentMap || {};
        var tid = parseInt(typeId, 10) || 0;
        while (tid > 0) {
            if (coverMap[String(tid)]) return coverMap[String(tid)];
            tid = parseInt(typeParentMap[tid], 10) || 0;
        }
        return 'v';
    }

    function coverKeyForRow(row, ctx) {
        row = row || {};
        var typeId = parseInt(row.type_id, 10) || 0;
        return resolveVodCover(typeId, ctx);
    }

    function groupRowsByCover(rows, ctx) {
        var groups = { h: [], v: [] };
        for (var i = 0; i < rows.length; i++) {
            var row = rows[i] || {};
            var cover = coverKeyForRow(row, ctx);
            groups[cover === 'h' ? 'h' : 'v'].push(row);
        }
        return groups;
    }

    function renderGroupedVodSectionsByCover(container, rows, ctx, perSectionLimit) {
        if (!container) return;
        perSectionLimit = parseInt(perSectionLimit, 10) || 6;
        if (!rows || !rows.length) {
            container.innerHTML = '<div class="mac-vod-grouped-empty"><span data-lang="string_no_have">' + _L('string_no_have', '暂无') + '</span></div>';
            return;
        }
        var groups = groupRowsByCover(rows, ctx);
        var order = ['h', 'v'];
        var html = '';
        var sectionsMeta = [];
        for (var i = 0; i < order.length; i++) {
            var cover = order[i];
            var sectionRows = (groups[cover] || []).slice(0, perSectionLimit);
            if (!sectionRows.length) continue;
            var posterClass = cover === 'h' ? 'mac-poster--h' : 'mac-poster--v';
            html += ''
                + '<section class="mac-vod-type-group box latest-tab-box mac-vod-type-group--cover-only ' + posterClass + '">'
                + '<div class="mac-vod-related-scroller">'
                + '<button type="button" class="mac-vod-related-scroller__btn mac-vod-related-scroller__btn--prev" aria-label="' + _L('js_96f9355a02', '向左') + '">'
                + '<i class="iconfont" aria-hidden="true">&#xe625;</i></button>'
                + '<div class="mac-vod-related-scroller__viewport">'
                + '<ul class="vodlist vodlist_wi mac-vod-type-group__grid"></ul>'
                + '</div>'
                + '<button type="button" class="mac-vod-related-scroller__btn mac-vod-related-scroller__btn--next" aria-label="' + _L('js_6a21cea514', '向右') + '">'
                + '<i class="iconfont" aria-hidden="true">&#xe623;</i></button>'
                + '</div></section>';
            sectionsMeta.push(sectionRows);
        }
        if (!sectionsMeta.length) {
            container.innerHTML = '<div class="mac-vod-grouped-empty"><span data-lang="string_no_have">' + _L('string_no_have', '暂无') + '</span></div>';
            return;
        }
        container.innerHTML = html;
        var sections = container.querySelectorAll('.mac-vod-type-group');
        for (var j = 0; j < sectionsMeta.length; j++) {
            var ul = sections[j] && sections[j].querySelector('.mac-vod-type-group__grid');
            if (ul) renderVodCardList(ul, sectionsMeta[j]);
        }
        initGroupedCoverScrollers(container);
    }

    function isRelatedScrollerPc() {
        try {
            return window.matchMedia && window.matchMedia('(min-width: 820px)').matches;
        } catch (e) {
            return window.innerWidth >= 820;
        }
    }

    function getGroupedCoverScrollStep(viewport) {
        if (!viewport) return 0;
        var ul = viewport.querySelector('.mac-vod-type-group__grid');
        var item = ul && ul.querySelector('.vodlist_item');
        if (!item) return Math.max(120, Math.round(viewport.clientWidth * 0.8));
        var gap = 10;
        if (ul) {
            var cs = window.getComputedStyle(ul);
            gap = parseFloat(cs.columnGap || cs.gap) || 10;
        }
        return Math.max(80, Math.round(item.getBoundingClientRect().width + gap));
    }

    function updateGroupedCoverScrollerButtons(scroller) {
        if (!scroller) return;
        var viewport = scroller.querySelector('.mac-vod-related-scroller__viewport');
        var prev = scroller.querySelector('.mac-vod-related-scroller__btn--prev');
        var next = scroller.querySelector('.mac-vod-related-scroller__btn--next');
        if (!viewport || !prev || !next) return;
        var maxScroll = Math.max(0, viewport.scrollWidth - viewport.clientWidth);
        var sl = viewport.scrollLeft;
        var atStart = sl <= 1;
        var atEnd = sl >= maxScroll - 1;
        prev.disabled = atStart;
        next.disabled = atEnd;
        scroller.classList.toggle('is-at-start', atStart);
        scroller.classList.toggle('is-at-end', atEnd);
        scroller.classList.toggle('is-scrollable', maxScroll > 1);
    }

    function bindGroupedCoverScroller(scroller) {
        if (!scroller) return;
        var viewport = scroller.querySelector('.mac-vod-related-scroller__viewport');
        var prev = scroller.querySelector('.mac-vod-related-scroller__btn--prev');
        var next = scroller.querySelector('.mac-vod-related-scroller__btn--next');
        if (!viewport || !prev || !next) return;

        if (scroller.getAttribute('data-scroller-bound') !== '1') {
            scroller.setAttribute('data-scroller-bound', '1');
            prev.addEventListener('click', function () {
                viewport.scrollBy({ left: -getGroupedCoverScrollStep(viewport), behavior: 'smooth' });
            });
            next.addEventListener('click', function () {
                viewport.scrollBy({ left: getGroupedCoverScrollStep(viewport), behavior: 'smooth' });
            });
            viewport.addEventListener('scroll', function () {
                updateGroupedCoverScrollerButtons(scroller);
            }, { passive: true });
        }
        updateGroupedCoverScrollerButtons(scroller);
    }

    function observeScrollerThumbsInContainer(container) {
        if (!container) return;
        var viewports = container.querySelectorAll('.mac-vod-related-scroller__viewport');
        if (typeof window.macObserveThumbsInScrollRoot === 'function') {
            for (var i = 0; i < viewports.length; i++) {
                window.macObserveThumbsInScrollRoot(viewports[i]);
            }
        }
    }

    function initGroupedCoverScrollers(container) {
        if (!container) return;
        var scrollers = container.querySelectorAll('.mac-vod-related-scroller');
        var isPc = isRelatedScrollerPc();
        for (var i = 0; i < scrollers.length; i++) {
            var scroller = scrollers[i];
            var viewport = scroller.querySelector('.mac-vod-related-scroller__viewport');
            if (isPc) {
                scroller.classList.add('is-pc-ready');
                bindGroupedCoverScroller(scroller);
                if (viewport) {
                    if (viewport.getAttribute('data-thumb-scroll-bound') !== '1') {
                        viewport.setAttribute('data-thumb-scroll-bound', '1');
                        (function (vp) {
                            vp.addEventListener('scroll', function () {
                                if (typeof window.macObserveThumbsInScrollRoot === 'function') {
                                    window.macObserveThumbsInScrollRoot(vp);
                                }
                            }, { passive: true });
                        })(viewport);
                    }
                }
            } else {
                scroller.classList.remove('is-pc-ready', 'is-at-start', 'is-at-end', 'is-scrollable');
                var vp = scroller.querySelector('.mac-vod-related-scroller__viewport');
                if (vp) vp.scrollLeft = 0;
            }
        }
        observeScrollerThumbsInContainer(container);
    }

    var reflowTimer = null;
    var reflowRoots = [];

    function registerReflowRoot(root) {
        if (!root) return;
        var el = typeof root === 'string' ? document.getElementById(root) : root;
        if (!el) return;
        for (var i = 0; i < reflowRoots.length; i++) {
            if (reflowRoots[i] === el) return;
        }
        reflowRoots.push(el);
    }

    function scheduleReflow() {
        if (reflowTimer) clearTimeout(reflowTimer);
        reflowTimer = setTimeout(function () {
            reflowTimer = null;
            for (var i = 0; i < reflowRoots.length; i++) {
                initGroupedCoverScrollers(reflowRoots[i]);
            }
        }, 120);
    }

    window.MacVodRelatedScroller = {
        apiUrl: apiUrl,
        loadGroupedCoverContext: loadGroupedCoverContext,
        renderGroupedVodSectionsByCover: renderGroupedVodSectionsByCover,
        initGroupedCoverScrollers: initGroupedCoverScrollers,
        registerReflowRoot: registerReflowRoot,
        scheduleReflow: scheduleReflow
    };
})(window, document);

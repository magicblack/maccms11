// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
    'use strict';
    var HOT_API = '/api/search/hot?limit=10';
    var SUGGEST_API = '/api/search/suggest';
    var SUGGEST_DEBOUNCE_MS = 220;
    var state = { loaded: false, loading: false, items: null };
    var suggestTimer = null;
    var suggestSeq = 0;

    function $(sel, ctx) {
        return (ctx || document).querySelectorAll(sel);
    }

    function stateNodes(root) {
        return {
            list: root.querySelector('.js-pc-search-drop-hot-list'),
            loading: root.querySelector('.js-pc-search-drop-hot-loading'),
            empty: root.querySelector('.js-pc-search-drop-hot-empty'),
            error: root.querySelector('.js-pc-search-drop-hot-error'),
            hotSection: root.querySelector('.js-pc-search-drop-hot-section'),
            suggestSection: root.querySelector('.js-pc-search-drop-suggest-section'),
            suggestList: root.querySelector('.js-pc-search-drop-suggest-list'),
            suggestEmpty: root.querySelector('.js-pc-search-drop-suggest-empty'),
            suggestLoading: root.querySelector('.js-pc-search-drop-suggest-loading')
        };
    }

    function visible(el) {
        return !!(el && el.offsetParent !== null);
    }

    function toggle(el, on) {
        if (!el) return;
        if (!on) { el.style.display = 'none'; return; }
        el.style.display = '';
        if (getComputedStyle(el).display === 'none') el.style.display = 'block';
    }

    function setState(nodes, which) {
        toggle(nodes.loading, which === 'loading');
        toggle(nodes.empty, which === 'empty');
        toggle(nodes.error, which === 'error');
    }

    function moduleHref(item) {
        var id = encodeURIComponent(String(item.id || ''));
        var mod = String(item.module || 'vod');
        var map = {
            vod: '/vod/',
            art: '/art/',
            manga: '/manga/',
            topic: '/topic/',
            actor: '/actor/',
            role: '/role/',
            website: '/website/'
        };
        return (window.macLangPath || String)((map[mod] || '/vod/') + id);
    }

    function moduleLabel(mod) {
        var map = {
            vod: _L('ui_f3b2dbff60', '影片'),
            art: _L('ui_c75625dccf', '文章'),
            manga: _L('ui_fe14807693', '漫画'),
            topic: _L('string_topic', '专题'),
            actor: _L('ui_696204cd45', '演员'),
            role: _L('string_role', '角色'),
            website: _L('ui_b3b91f7716', '网址')
        };
        return map[String(mod || '')] || '';
    }

    function render(nodes, items) {
        if (!nodes.list) return;
        var frag = document.createDocumentFragment();
        items.forEach(function (item, i) {
            var rank = i + 1;
            var li = document.createElement('li');
            li.className = 'search-hub__hot-item';

            var link = document.createElement('a');
            link.className = 'search-hub__hot-link';
            link.setAttribute('href', (window.macLangPath || String)('/search?wd=' + encodeURIComponent(String(item.keyword || ''))));
            link.setAttribute('title', String(item.keyword || ''));

            var badge = document.createElement('span');
            badge.className = 'search-hub__hot-rank search-hub__hot-rank--' + rank;
            if (rank <= 3) {
                badge.setAttribute('role', 'img');
                badge.setAttribute('aria-label', _L('js_rank_n', '第{n}名', {n: rank}));
            } else {
                badge.textContent = String(rank);
            }
            link.appendChild(badge);

            var meta = document.createElement('div');
            meta.className = 'search-hub__hot-meta';
            var name = document.createElement('p');
            name.className = 'search-hub__hot-name';
            name.textContent = String(item.keyword || '');
            meta.appendChild(name);
            link.appendChild(meta);

            li.appendChild(link);
            frag.appendChild(li);
        });
        nodes.list.innerHTML = '';
        nodes.list.appendChild(frag);
    }

    function renderSuggest(nodes, items) {
        if (!nodes.suggestList) return;
        nodes.suggestList.innerHTML = '';
        if (!items || !items.length) {
            toggle(nodes.suggestEmpty, true);
            toggle(nodes.suggestLoading, false);
            return;
        }
        toggle(nodes.suggestEmpty, false);
        toggle(nodes.suggestLoading, false);
        var frag = document.createDocumentFragment();
        items.forEach(function (item) {
            var li = document.createElement('li');
            li.className = 'search-hub__hot-item search-hub__suggest-item';
            var link = document.createElement('a');
            link.className = 'search-hub__hot-link';
            link.href = moduleHref(item);
            link.title = String(item.name || '');
            var meta = document.createElement('div');
            meta.className = 'search-hub__hot-meta';
            var name = document.createElement('p');
            name.className = 'search-hub__hot-name';
            name.textContent = String(item.name || '');
            meta.appendChild(name);
            var label = moduleLabel(item.module);
            if (label) {
                var sub = document.createElement('p');
                sub.className = 'search-hub__suggest-mod';
                sub.textContent = label;
                meta.appendChild(sub);
            }
            link.appendChild(meta);
            li.appendChild(link);
            frag.appendChild(li);
        });
        nodes.suggestList.appendChild(frag);
    }

    function showSuggestMode(root, on) {
        var nodes = stateNodes(root);
        if (nodes.hotSection) toggle(nodes.hotSection, !on);
        if (nodes.suggestSection) toggle(nodes.suggestSection, on);
    }

    function fetchHot(root, done) {
        if (state.loaded) { done(); return; }
        if (state.loading) return;
        state.loading = true;
        var xhr = new XMLHttpRequest();
        xhr.open('GET', HOT_API, true);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.onload = function () {
            state.loading = false;
            try {
                var res = JSON.parse(xhr.responseText);
                var items = res && res.data && res.data.items;
                state.items = Array.isArray(items) ? items : [];
                state.loaded = true;
            } catch (e) {
                state.items = null;
            }
            done();
        };
        xhr.onerror = function () { state.loading = false; done(); };
        xhr.send();
    }

    function correct(nodes) {
        if (state.items === null) return;
        if (nodes.list && nodes.list.children.length) return;
        if (!visible(nodes.loading) && !visible(nodes.error)) return;
        if (!state.items.length) { setState(nodes, 'empty'); return; }
        render(nodes, state.items);
        setState(nodes, 'ok');
    }

    function watch(root) {
        if (!window.MutationObserver) return;
        new MutationObserver(function () {
            correct(stateNodes(root));
        }).observe(root, { attributes: true, attributeFilter: ['style'], subtree: true });
    }

    function patch() {
        var roots = $('.js-pc-search-drop-root, .mac_results_body_panel');
        Array.prototype.forEach.call(roots, function (root) {
            if (!visible(root)) return;
            var nodes = stateNodes(root);
            if (!visible(nodes.loading) && !visible(nodes.error) && !(nodes.list && nodes.list.children.length === 0)) {
                return;
            }
            fetchHot(root, function () { correct(nodes); });
            watch(root);
        });
    }

    function schedule() {
        setTimeout(patch, 400);
        setTimeout(patch, 1400);
    }

    function activeDropRoot(input) {
        if (!input) return null;
        var host = input.closest('.head_search_inner') || input.closest('.head_search') || document;
        return host.querySelector('.js-pc-search-drop-root');
    }

    function fetchSuggest(root, wd) {
        var nodes = stateNodes(root);
        if (!nodes.suggestSection) return;
        showSuggestMode(root, true);
        toggle(nodes.suggestLoading, true);
        toggle(nodes.suggestEmpty, false);
        if (nodes.suggestList) nodes.suggestList.innerHTML = '';

        var seq = ++suggestSeq;
        var url = SUGGEST_API + '?wd=' + encodeURIComponent(wd);
        fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (res) { return res.json().catch(function () { return null; }); })
            .then(function (body) {
                if (seq !== suggestSeq) return;
                var items = body && body.data && body.data.items;
                renderSuggest(nodes, Array.isArray(items) ? items : []);
            })
            .catch(function () {
                if (seq !== suggestSeq) return;
                renderSuggest(nodes, []);
            });
    }

    function onSearchInput(ev) {
        var input = ev.target;
        if (!input || !input.classList || !input.classList.contains('js-pc-search-input')) return;
        var root = activeDropRoot(input);
        if (!root) return;
        var wd = String(input.value || '').trim();
        if (suggestTimer) clearTimeout(suggestTimer);
        if (!wd) {
            suggestSeq += 1;
            showSuggestMode(root, false);
            schedule();
            return;
        }
        suggestTimer = setTimeout(function () {
            fetchSuggest(root, wd);
        }, SUGGEST_DEBOUNCE_MS);
    }

    function boot() {
        document.addEventListener('focusin', function (ev) {
            var el = ev.target;
            if (!el || !el.classList || !el.classList.contains('form_control')) return;
            schedule();
        }, true);
        document.addEventListener('click', function (ev) {
            var el = ev.target;
            if (el && el.closest && el.closest('.mac_results')) schedule();
        }, true);
        document.addEventListener('input', onSearchInput, true);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();

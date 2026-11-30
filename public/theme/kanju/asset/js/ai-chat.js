/**
 * kanju 主题 · AI 对话驱动（任务 6 / design 决策 6：视觉流式）
 *
 * 呈现层与数据源解耦：`typewriter` / `renderCards` 只负责渲染；
 * `source.send(question)` 返回 `{ text, cards?, demo? }` 或纯字符串。
 *
 * 本机 `ai_search.enabled=false` 时 POST /api/ai/chat → 404。
 * 默认数据源在 404/not_found 时回落「本地假流式演示」（带结果卡片），
 * 气泡下会挂 `.k-msg__demo-note` 标明非真服务。
 */
(function () {
    'use strict';

    var TYPE_INTERVAL_MS = 22;
    var CHUNK = 2;
    var POSTERS = ['poster-1.svg', 'poster-4.svg', 'poster-6.svg', 'poster-8.svg', 'poster-3.svg', 'poster-5.svg'];

    /**
     * 界面文案：九语字典 `window.__kanjuAisI18n` 由 ai-chat-i18n.js 提供，按 `<html lang>` 取，
     * 缺语言回落 zh-Hans；字典里没有的键再问 app.js 的 `__kanjuLabel`。`vars` 替换 `{name}` 占位符。
     */
    /** 会话页：在 .k-ais__chat-scroll 内滚（满宽出血与 banner1 同级，避免负 margin 被 overflow 裁切） */
    function chatScrollArea(fromEl) {
        if (!fromEl) return null;
        var chat = fromEl.closest && fromEl.closest('[data-k-chat]');
        if (chat) {
            var sc = chat.querySelector('[data-k-chat-scroll], .k-ais__chat-scroll');
            if (sc) return sc;
            var pageBody = chat.querySelector('.k-ais__page-body');
            if (pageBody) return pageBody;
        }
        return fromEl.closest ? fromEl.closest('.k-chat__log, .k-ais__thread') : null;
    }

    function aisT(key, vars) {
        var dict = window.__kanjuAisI18n || {};
        var lang = document.documentElement.getAttribute('lang') || 'zh-Hans';
        var row = dict[key];
        var s = row ? (row[lang] || row['zh-Hans'] || key)
            : ((window.__kanjuLabel && window.__kanjuLabel(key, key)) || key);
        if (vars) {
            Object.keys(vars).forEach(function (name) {
                s = s.split('{' + name + '}').join(String(vars[name]));
            });
        }
        return s;
    }

    function typewriter(el, text, opts) {
        var o = opts || {};
        var interval = o.interval || TYPE_INTERVAL_MS;
        var chunk = o.chunk || CHUNK;
        return new Promise(function (resolve) {
            var i = 0;
            el.textContent = '';
            if (!text) { resolve(); return; }
            var timer = setInterval(function () {
                i = Math.min(text.length, i + chunk);
                el.textContent = text.slice(0, i);
                var sc = chatScrollArea(el);
                if (sc) sc.scrollTop = sc.scrollHeight;
                if (i >= text.length) { clearInterval(timer); resolve(); }
            }, interval);
        });
    }

    function extractText(json) {
        if (!json) return '';
        if (typeof json === 'string') return json;
        var d = json.data || json;
        if (typeof d === 'string') return d;
        var parts = [];
        if (d.answer) parts.push(String(d.answer));
        else if (d.summary) parts.push(String(d.summary));
        else if (d.text) parts.push(String(d.text));
        if (Array.isArray(d.notes)) parts.push(d.notes.join('\n'));
        if (parts.length === 0) {
            var n = (d.cards && d.cards.length) || (d.results && d.results.length) || 0;
            if (n) parts.push(aisT('found_n', { n: n }));
        }
        return parts.join('\n\n');
    }

    function extractCards(json) {
        if (!json) return null;
        var d = json.data || json;
        var list = d.cards || d.results || d.items;
        if (!Array.isArray(list) || !list.length) return null;
        return list.map(function (c, i) {
            return {
                title: c.title || c.name || aisT('result_n', { n: i + 1 }),
                meta: c.meta || c.year || ('2024 · ' + aisT('kind_series')),
                tags: c.tags || c.genres || [],
                badge: c.badge || c.remark || '',
                remarks: c.remarks || c.remark || '',
                area: c.area || '',
                year: c.year || 0,
                updated_at: c.updated_at || '',
                hits: c.hits || 0,
                type_id: c.type_id || 0,
                poster: c.pic || c.poster || POSTERS[i % POSTERS.length],
                pic: c.pic || '',
                href: c.href || c.url || '/play/1/1/1',
            };
        });
    }

    function assetBase() {
        var link = document.querySelector('link[href*="theme/kanju/asset"]');
        if (link) {
            var href = link.getAttribute('href') || '';
            var i = href.indexOf('/css/');
            if (i > 0) return href.slice(0, i) + '/images/placeholder/';
        }
        var img = document.querySelector('img[src*="placeholder/"]');
        if (img) {
            var s = img.getAttribute('src') || '';
            return s.replace(/[^/]+$/, '');
        }
        return '/theme/kanju/asset/images/placeholder/';
    }

    /** 小窗播放须拉 /play 页上的 data-k-player-aaaa；API 的 url 多为详情页，不能用作 pip href。 */
    function aisPlayHref(vodId, sid, nid) {
        var id = parseInt(vodId, 10) || 0;
        if (!id) return '#';
        var s = parseInt(sid, 10) || 1;
        var n = parseInt(nid, 10) || 1;
        var path = '/play/' + id + '/' + s + '/' + n + '.html';
        if (typeof window.kanjuContentPath === 'function') path = window.kanjuContentPath(path);
        return path;
    }

    var _aisDrawerFetchGen = 0;

    function stripHtmlToText(html) {
        if (!html) return '';
        var tmp = document.createElement('div');
        tmp.innerHTML = String(html);
        return (tmp.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function vodPersonNames(d, role) {
        var out = [];
        var persons = d && d.persons;
        if (persons && Array.isArray(persons[role])) {
            persons[role].forEach(function (n) {
                var t = String(n || '').trim();
                if (t && t !== '暂无') out.push(t);
            });
        }
        if (!out.length && d && d[role]) {
            String(d[role]).split(/[,，、|]/).forEach(function (part) {
                var t = String(part || '').trim();
                if (t && t !== '暂无') out.push(t);
            });
        }
        return out;
    }

    function setAisDrawerText(el, text, emptyText) {
        if (!el) return;
        var t = String(text || '').trim();
        var empty = !t;
        el.textContent = empty ? (emptyText || aisT('none')) : t;
        el.classList.toggle('k-ais-drawer__empty', empty);
    }

    function renderAisDrawerTags(elTags, tagList, extras) {
        if (!elTags) return;
        elTags.innerHTML = '';
        var list = (tagList || []).slice();
        (extras || []).forEach(function (x) {
            var t = String(x || '').trim();
            if (t && list.indexOf(t) < 0) list.push(t);
        });
        if (!list.length) {
            var empty = document.createElement('span');
            empty.className = 'k-ais-drawer__empty';
            empty.textContent = aisT('no_tags');
            elTags.appendChild(empty);
            return;
        }
        list.forEach(function (tg) {
            var s = document.createElement('span');
            s.textContent = tg;
            elTags.appendChild(s);
        });
    }

    function renderAisDrawerEpisodes(drawer, vodId, playSources, remarks) {
        var elEps = drawer.querySelector('[data-k-ais-d-eps]');
        var elEpsCount = drawer.querySelector('[data-k-ais-d-eps-count]');
        var elPlay = drawer.querySelector('[data-k-ais-d-play]');
        var sources = Array.isArray(playSources) ? playSources : [];
        var firstHref = aisPlayHref(vodId);
        if (!elEps) {
            if (elPlay) elPlay.href = firstHref;
            return firstHref;
        }
        elEps.innerHTML = '';
        var urls = [];
        var sid = 1;
        if (sources.length) {
            sid = parseInt(sources[0].sid, 10) || 1;
            urls = sources[0].urls || [];
        }
        if (!urls.length) {
            var label = String(remarks || '').trim() || aisT('ep_n', { n: 1 });
            var a = document.createElement('a');
            a.href = firstHref;
            a.className = 'is-active';
            a.textContent = label;
            elEps.appendChild(a);
            if (elEpsCount) elEpsCount.textContent = aisT('ep_count', { n: 1 });
            if (elPlay) elPlay.href = firstHref;
            return firstHref;
        }
        urls.forEach(function (u, i) {
            var nid = parseInt(u.nid, 10) || (i + 1);
            var href = aisPlayHref(vodId, sid, nid);
            if (i === 0) firstHref = href;
            var link = document.createElement('a');
            link.href = href;
            link.textContent = String(u.name || '').trim() || aisT('ep_n', { n: nid });
            if (i === 0) link.className = 'is-active';
            elEps.appendChild(link);
        });
        if (elEpsCount) elEpsCount.textContent = aisT('ep_count', { n: urls.length });
        if (elPlay) elPlay.href = firstHref;
        return firstHref;
    }

    function bindAisDrawerSeasons(drawer, vodId, playSources, remarks) {
        var elSeasons = drawer.querySelector('[data-k-ais-d-seasons]');
        var sources = Array.isArray(playSources) ? playSources.filter(function (s) {
            return s && (s.urls || []).length;
        }) : [];
        if (!elSeasons) {
            return renderAisDrawerEpisodes(drawer, vodId, playSources, remarks);
        }
        elSeasons.innerHTML = '';
        if (!sources.length) {
            elSeasons.hidden = true;
            return renderAisDrawerEpisodes(drawer, vodId, playSources, remarks);
        }
        elSeasons.hidden = sources.length < 2;
        var activeSid = parseInt(sources[0].sid, 10) || 1;
        sources.forEach(function (src, si) {
            var btn = document.createElement('button');
            btn.type = 'button';
            var label = String(src.show_name || '').trim();
            if (!label || src.show_name_fallback) label = String(src.note || '').trim() || aisT('line_n', { n: si + 1 });
            btn.textContent = label || aisT('feature');
            if (si === 0) btn.className = 'is-active';
            btn.addEventListener('click', function () {
                elSeasons.querySelectorAll('button').forEach(function (b) { b.classList.remove('is-active'); });
                btn.classList.add('is-active');
                renderAisDrawerEpisodes(drawer, vodId, [src], remarks);
            });
            elSeasons.appendChild(btn);
        });
        return renderAisDrawerEpisodes(drawer, vodId, [sources[0]], remarks);
    }

    function applyAiDrawerVodDetail(drawer, d, row, fallbackPlayHref) {
        var vodId = parseInt(d.id, 10) || aisRowVodId(row, 0, fallbackPlayHref);
        var title = d.name || d.name_fallback || row.getAttribute('data-title') || aisT('detail');
        var year = d.year || row.getAttribute('data-k-year') || row.getAttribute('data-year') || '';
        var area = d.area || row.getAttribute('data-area') || '';
        var typeRoot = row.getAttribute('data-k-type-root') || row.getAttribute('data-type-root') || '';
        var remarks = d.remarks || d.remarks_fallback || row.getAttribute('data-badge') || row.getAttribute('data-remarks') || '';
        var pic = d.pic || d.pic_thumb || d.pic_slide || resolveAisRowPic(row);
        var metaParts = [];
        if (year && String(year) !== '0') metaParts.push(String(year));
        if (area) metaParts.push(area);
        if (d.state) metaParts.push(String(d.state));
        if (d.version) metaParts.push(String(d.version));
        if (typeRoot) metaParts.push(typeRoot);
        if (!metaParts.length && row.getAttribute('data-meta')) metaParts.push(row.getAttribute('data-meta'));

        var elTitle = drawer.querySelector('[data-k-ais-d-title]');
        var elMeta = drawer.querySelector('[data-k-ais-d-meta]');
        var elPic = drawer.querySelector('[data-k-ais-d-pic]');
        var elAtmo = drawer.querySelector('[data-k-ais-d-atmosphere]');
        var elTags = drawer.querySelector('[data-k-ais-d-tags]');
        var elBlurb = drawer.querySelector('[data-k-ais-d-blurb]');
        var elDir = drawer.querySelector('[data-k-ais-d-dir]');
        var elActor = drawer.querySelector('[data-k-ais-d-actor]');
        var elInfo = drawer.querySelector('[data-k-ais-d-info]');
        var elLead = drawer.querySelector('[data-k-ais-d-lead]');

        if (elTitle) elTitle.textContent = String(title).trim();
        if (elMeta) elMeta.textContent = metaParts.join(' · ');

        if (elPic) {
            var wrap = elPic.parentElement;
            if (wrap) {
                wrap.hidden = false;
                wrap.style.display = '';
                wrap.classList.toggle('is-empty', !pic);
            }
            if (pic) {
                elPic.removeAttribute('hidden');
                elPic.loading = 'eager';
                elPic.decoding = 'async';
                elPic.alt = String(title).trim();
                elPic.removeAttribute('src');
                elPic.src = pic;
            } else {
                elPic.removeAttribute('src');
                elPic.alt = '';
            }
        }
        if (elAtmo) {
            if (pic) { elAtmo.src = pic; elAtmo.hidden = false; }
            else { elAtmo.removeAttribute('src'); elAtmo.hidden = true; }
        }

        var tagList = Array.isArray(d.tags) ? d.tags.slice() : [];
        if (!tagList.length && Array.isArray(d.classes)) tagList = d.classes.slice();
        renderAisDrawerTags(elTags, tagList, [typeRoot, remarks]);

        var blurbText = stripHtmlToText(d.content || d.content_fallback || d.blurb || d.sub || '');
        if (!blurbText) blurbText = String(remarks || '').trim();
        if (elLead) {
            elLead.textContent = blurbText;
            elLead.hidden = !blurbText;
        }
        setAisDrawerText(elBlurb, blurbText, aisT('no_blurb'));

        var directors = vodPersonNames(d, 'director');
        var actors = vodPersonNames(d, 'actor');
        setAisDrawerText(elDir, directors.join(aisT('list_sep')), aisT('none'));
        setAisDrawerText(elActor, actors.join(aisT('list_sep')), aisT('none'));

        if (elInfo) {
            var infoBits = metaParts.slice();
            if (d.lang) infoBits.push(String(d.lang));
            if (d.duration) infoBits.push(String(d.duration));
            if (d.serial) infoBits.push(aisT('updated_to', { n: d.serial }));
            if (d.douban_score) infoBits.push(aisT('douban', { n: d.douban_score }));
            if (remarks) infoBits.push(remarks);
            elInfo.textContent = infoBits.length ? infoBits.join(' · ') : '—';
            elInfo.classList.toggle('k-ais-drawer__empty', !infoBits.length);
        }

        bindAisDrawerSeasons(drawer, vodId, d.play_sources, remarks);
    }

    /** 卡片或 DOM 行 → 播放页地址（只认 vod id，禁止用列表下标冒充 id）。 */
    function resolveAisPlayHref(source, idx) {
        var id = 0;
        var href = '';
        if (source && source.getAttribute) {
            id = parseInt(source.getAttribute('data-id') || '0', 10) || 0;
            href = source.getAttribute('data-href') || '';
        } else if (source) {
            id = parseInt(source.id, 10) || 0;
            href = source.href || '';
        }
        if (id > 0) return aisPlayHref(id);
        if (href && /\/play\/(\d+)/.test(href)) return href;
        if (href) {
            var dm = String(href).match(/\/(?:vod|play)\/(\d+)/);
            if (dm) return aisPlayHref(dm[1]);
        }
        return '#';
    }

    function aisRowVodId(source, idx, playHref) {
        var id = 0;
        if (source && source.getAttribute) {
            id = parseInt(source.getAttribute('data-id') || '0', 10) || 0;
        } else if (source) {
            id = parseInt(source.id, 10) || 0;
        }
        if (id > 0) return id;
        var h = playHref || resolveAisPlayHref(source, idx);
        var m = h && String(h).match(/\/play\/(\d+)/);
        return m ? parseInt(m[1], 10) : 0;
    }

    function cardFromVod(v, i) {
        var id = parseInt(v.id, 10) || 0;
        var year = v.year || '';
        var area = v.area || '';
        var meta = (year && area) ? (year + ' · ' + area) : (year || area || (v.remarks || ''));
        var pic = v.pic || v.pic_thumb || '';
        return {
            id: id,
            title: v.name || v.title || aisT('result_n', { n: i + 1 }),
            meta: meta || aisT('kind_title'),
            tags: [],
            badge: v.remarks || '',
            remarks: v.remarks || v.remarks_fallback || '',
            area: area,
            poster: pic || POSTERS[i % POSTERS.length],
            href: id > 0 ? aisPlayHref(id) : '#',
            pic: pic,
            type_id: v.type_id || 0,
            year: year || 0,
            updated_at: v.updated_at || '',
            hits: v.hits || 0,
        };
    }

    function aisScopeModeFromOpts(opts) {
        opts = opts || {};
        var scope = opts.scope || 'all';
        var mode = opts.mode || 'quick';
        var page = document.querySelector('[data-k-ais-page]');
        if (page) {
            if (!opts.scope && page.getAttribute('data-k-ais-scope')) {
                scope = page.getAttribute('data-k-ais-scope') || scope;
            }
            if (!opts.mode && page.getAttribute('data-k-ais-mode')) {
                mode = page.getAttribute('data-k-ais-mode') || mode;
            }
        }
        try {
            if (window.kanjuComposer) {
                if (!opts.scope && window.kanjuComposer.scope) scope = window.kanjuComposer.scope;
                if (!opts.mode && window.kanjuComposer.mode) mode = window.kanjuComposer.mode;
            }
        } catch (e) { /* ignore */ }
        if (scope !== 'all' && scope !== 'title' && scope !== 'cast') scope = 'all';
        if (mode !== 'quick' && mode !== 'smart') mode = 'quick';
        return { scope: scope, mode: mode };
    }

    function aisModeLabel(scope, mode) {
        var sm = aisScopeModeFromOpts({ scope: scope, mode: mode });
        var s = sm.scope === 'title' ? aisT('scope_title') : (sm.scope === 'cast' ? aisT('scope_cast') : aisT('scope_all'));
        var m = sm.mode === 'smart' ? aisT('mode_smart') : aisT('mode_quick');
        return s + ' · ' + m;
    }

    function vodListUrl(question, scope, mode) {
        var q = String(question || '').trim();
        var order = mode === 'smart' ? 'time' : 'hits';
        var url = '/api/vods?per_page=20&order=' + encodeURIComponent(order);
        if (scope === 'cast') {
            if (q) url += '&actor=' + encodeURIComponent(q);
        } else if (scope === 'title') {
            if (q) {
                url += '&wd=' + encodeURIComponent(q);
                url += '&name=' + encodeURIComponent(q);
            }
        } else if (q) {
            url += '&wd=' + encodeURIComponent(q);
        }
        return url;
    }

    function fetchVodList(url) {
        return fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (json) {
                var items = (json && json.data && json.data.items) || (json && json.items) || [];
                if (!Array.isArray(items)) items = [];
                var total = (json && json.data && json.data.pagination && json.data.pagination.total);
                if (total == null) total = items.length;
                return { items: items, total: total };
            })
            .catch(function () { return { items: [], total: 0 }; });
    }

    function fetchVodCards(question, opts) {
        opts = opts || {};
        var q = String(question || '').trim();
        var sm = aisScopeModeFromOpts(opts);
        var label = aisModeLabel(sm.scope, sm.mode);
        var primary = vodListUrl(q, sm.scope, sm.mode);
        return fetchVodList(primary).then(function (res) {
            var items = res.items;
            var total = res.total;
            if (!items.length && q && sm.scope === 'all') {
                return fetchVodList(vodListUrl(q, 'title', sm.mode)).then(function (res2) {
                    items = res2.items;
                    total = res2.total;
                    if (!items.length) {
                        return fetchVodList('/api/vods?per_page=20&order=hits').then(function (hot) {
                            items = hot.items.slice(0, 12);
                            total = items.length;
                            return packVodPayload(q, label, items, total, !items.length);
                        });
                    }
                    return packVodPayload(q, label, items, total, false);
                });
            }
            if (!items.length) {
                return packVodPayload(q, label, [], 0, false);
            }
            return packVodPayload(q, label, items, total, false);
        });
    }

    function packVodPayload(q, label, items, total, empty) {
        if (!items.length) {
            return {
                question: q,
                text: aisT('vod_empty_try', { q: q }),
                cards: [],
                filters: [],
                demo: false,
                total: 0,
                modeLabel: label,
            };
        }
        return {
            question: q,
            text: aisT('vod_found', { label: label, n: items.length, q: q || aisT('recommend') }),
            cards: items.map(cardFromVod),
            filters: [{ label: aisT('recommend'), n: items.length, on: true }],
            demo: false,
            total: total || items.length,
            modeLabel: label,
        };
    }

    /** API 404 时：优先拉真实 /api/vods，再回落本地骨架（仍尽量带真海报字段） */
    function demoCatalog(question) {
        var q = String(question || '').trim() || aisT('recommend');
        return {
            text: aisT('demo_found', { q: q }),
            cards: [],
            filters: [{ label: aisT('recommend'), n: 0, on: true }],
            demo: true,
            total: 0,
            _question: q,
        };
    }

    function escapeHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function aisInlineIcon(name, size) {
        var sz = size || 13;
        var paths = {
            listPlus: '<path d="M16 5H3"/><path d="M16 12H3"/><path d="M11 19H3"/><path d="M18 9v6"/><path d="M21 12h-6"/>',
            play: '<path d="M6 4.4v15.2L19 12z" fill="currentColor" stroke="none"/>',
        };
        var inner = paths[name] || paths.listPlus;
        var fill = name === 'play' ? ' fill="currentColor"' : ' fill="none"';
        return '<svg class="k-ais__ico" xmlns="http://www.w3.org/2000/svg" width="' + sz + '" height="' + sz + '" viewBox="0 0 24 24"' + fill +
            ' stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' + inner + '</svg>';
    }

    function buildAisRowHtml(r, idx, guessRootFn, base, queryWd) {
        var root = guessRootFn(r);
        var tags = (r.tags || []).map(function (t) { return '<span>' + escapeHtml(t) + '</span>'; }).join('');
        var badge = r.badge ? '<span class="k-ais__badge">' + escapeHtml(r.badge) + '</span>' : '';
        var poster = (r.pic || r.poster || POSTERS[0]);
        if (poster.indexOf('http') !== 0 && poster.charAt(0) !== '/') poster = base + poster;
        var href = resolveAisPlayHref(r, idx);
        var rowId = aisRowVodId(r, idx, href);
        var ver = (r.badge && String(r.badge).trim()) ? String(r.badge).trim() : aisT('feature');
        var ver2 = root ? '<span class="k-ais__ver">' + escapeHtml(root) + '</span>' : '';
        var qTag = queryWd ? '<span class="k-ais__tag-query">' + escapeHtml(queryWd) + '</span>' : '';
        return '<article class="k-ais__row"' +
            ' data-k-type-root="' + escapeHtml(root) + '"' +
            ' data-k-year="' + escapeHtml(String(r.year || 0)) + '"' +
            ' data-k-updated="' + escapeHtml(String(r.updated_at || '')) + '"' +
            ' data-k-hits="' + escapeHtml(String(r.hits || 0)) + '"' +
            ' data-k-ord="' + escapeHtml(String(idx)) + '"' +
            ' data-id="' + escapeHtml(String(rowId)) + '"' +
            ' data-k-ais-row data-title="' + escapeHtml(r.title || '') + '"' +
            ' data-meta="' + escapeHtml(r.meta || '') + '"' +
            ' data-badge="' + escapeHtml(r.badge || '') + '"' +
            ' data-remarks="' + escapeHtml(r.remarks || '') + '"' +
            ' data-area="' + escapeHtml(r.area || '') + '"' +
            ' data-tags="' + escapeHtml((r.tags || []).join('|')) + '"' +
            ' data-pic="' + escapeHtml(poster) + '" data-href="' + escapeHtml(href) + '">' +
            '<a class="k-ais__poster" href="' + escapeHtml(href) + '" data-k-ais-pip hx-boost="false">' +
            '<img src="' + escapeHtml(poster) + '" alt="" loading="lazy" decoding="async">' + badge + '</a>' +
            '<div class="k-ais__info">' +
            '<button type="button" class="k-ais__more" data-k-ais-info aria-label="' + escapeHtml(aisT('detail')) + '">i</button>' +
            '<h3><a href="' + escapeHtml(href) + '" data-k-ais-pip hx-boost="false">' + escapeHtml(r.title) + '</a></h3>' +
            '<p class="k-ais__meta">' + escapeHtml(r.meta || '') + '</p>' +
            '<div class="k-ais__vers" aria-label="' + escapeHtml(aisT('versions')) + '">' +
            '<span class="k-ais__ver is-active">' + escapeHtml(ver) + '</span>' + ver2 +
            '</div>' +
            '<p class="k-ais__tags">' + tags + qTag + '</p>' +
            '<div class="k-ais__ops">' +
            '<button type="button" class="k-ais__fav" data-k-toggle="playlist" data-k-open="playlist-picker" data-k-vod-id="' + escapeHtml(String(rowId)) + '" data-k-vod-title="' + escapeHtml(r.title || '') + '" aria-pressed="false" aria-label="' + escapeHtml(aisT('playlist')) + '" title="' + escapeHtml(aisT('playlist')) + '">' +
            aisInlineIcon('listPlus', 13) + escapeHtml(aisT('playlist')) + '</button>' +
            '<a class="k-ais__play" href="' + escapeHtml(href) + '">' + aisInlineIcon('play', 13) + escapeHtml(aisT('play')) + '</a>' +
            '</div></div></article>';
    }

    function tAis(key, fallback) {
        if (window.__kanjuAisI18n && window.__kanjuAisI18n[key]) return aisT(key);
        return (window.__kanjuLabel && window.__kanjuLabel(key, fallback)) || fallback || key;
    }

    /** 快速档空结果：后端只带 empty_reason、不发正文；前端拼「找不到」文案 */
    function emptyAisCopy(emptyReason, question) {
        var q = String(question || '').trim();
        if (emptyReason === 'catalog_unavailable') {
            return {
                state: tAis('ais_empty_state_down', '暂时不可用'),
                sub: tAis('ais_empty_sub_down', '片库暂不可用'),
                title: tAis('ais_empty_title_down', '片库暂时不可用'),
                desc: tAis('ais_empty_desc_down', '请稍后再试，或换个方式查找。'),
                sum: tAis('ais_empty_desc_down', '片库暂时不可用，请稍后再试'),
            };
        }
        var sum = q
            ? tAis('ais_empty_sum', '未找到与「{q}」相关的影片').replace('{q}', q)
            : tAis('ais_empty_sum_plain', '未找到相关影片');
        return {
            state: tAis('ais_empty_state', '未找到'),
            sub: tAis('ais_empty_sub', '没有匹配结果'),
            title: tAis('ais_empty_title', '没有找到相关影片'),
            desc: tAis('ais_empty_desc', '可以换个关键词，或试试智能搜索、按片名/演员查找。'),
            sum: sum,
        };
    }

    function formatAisSumHtml(payload, question) {
        var q = escapeHtml(String(question || '').trim());
        var modeLabel = (payload && payload.modeLabel) || aisModeLabel();
        if (payload && payload.cards && payload.cards.length) {
            return '<span class="k-ais__mode">' + escapeHtml(modeLabel) + '</span>' +
                escapeHtml(aisT('sum_found'))
                    .split('{n}').join('<b>' + escapeHtml(String(payload.total || payload.cards.length)) + '</b>')
                    .split('{q}').join(q);
        }
        var copy = emptyAisCopy(payload && payload.emptyReason, question);
        var text = (payload && payload.text) ? String(payload.text) : copy.sum;
        return escapeHtml(text);
    }

    /** /ai-chat：有片 → 挑好了；无片 → 未找到（勿再落成「已完成」空壳） */
    function decorateChatAisTurn(bubble, payload, question) {
        var msgEl = bubble && bubble.closest('.k-msg');
        var hostChat = bubble && bubble.closest('[data-k-chat]');
        if (!msgEl || !hostChat || !payload) return false;
        var hasCards = !!(payload.cards && payload.cards.length);
        var isEmpty = !hasCards;
        msgEl.classList.add('k-ais__turn');
        if (isEmpty) msgEl.classList.add('k-ais__turn--empty');
        else msgEl.classList.remove('k-ais__turn--empty');
        var body = bubble.parentElement;
        if (!body) return false;
        var copy = emptyAisCopy(payload.emptyReason, question);
        var stateMain = hasCards ? aisT('state_ready') : copy.state;
        var stateSub = hasCards ? aisT('state_ready_sub') : copy.sub;
        if (!body.querySelector('.k-ais__status')) {
            var st = document.createElement('p');
            st.className = 'k-ais__status';
            st.innerHTML = '<span class="k-ais__state-phrase">' +
                '<span class="k-ais__state">' + escapeHtml(stateMain) + '</span>' +
                '<span class="k-ais__state-sub">' + escapeHtml(stateSub) + '</span></span>';
            body.insertBefore(st, bubble);
        } else {
            var state = body.querySelector('.k-ais__state');
            var sub = body.querySelector('.k-ais__state-sub');
            if (state) state.textContent = stateMain;
            if (sub) sub.textContent = stateSub;
        }
        var sum = body.querySelector('.k-ais__sum');
        if (!sum) {
            sum = document.createElement('p');
            sum.className = 'k-ais__sum';
            body.insertBefore(sum, bubble);
        }
        sum.innerHTML = formatAisSumHtml(payload, question);
        bubble.textContent = '';
        bubble.hidden = true;
        return true;
    }

    /** 「换个方式」三张卡：按片名 / 按演员 / AI 智能搜索（空结果与有结果两处共用，只有 AI 卡的说明不同） */
    function aisAltCardsHtml(q, aiDesc) {
        return '<a class="k-ais-alt__card" href="/search?wd=' + encodeURIComponent(q) + '" data-k-ais-alt-card="title"><strong>' +
            escapeHtml(aisT('img_alt_title_card')) + '</strong><span>' + escapeHtml(aisT('img_alt_title_desc')) + '</span></a>' +
            '<a class="k-ais-alt__card" href="/ai-chat?wd=' + encodeURIComponent(q) + '&scope=cast" data-k-ais-alt-card="cast"><strong>' +
            escapeHtml(aisT('img_alt_cast_card')) + '</strong><span>' + escapeHtml(aisT('img_alt_cast_desc')) + '</span></a>' +
            '<button type="button" class="k-ais-alt__card" data-k-ais-alt-card="ai" data-k-ais-alt-ai><strong>' +
            escapeHtml(aisT('cmenu_img_alt_ai')) + '</strong><span>' + escapeHtml(aiDesc) + '</span></button>';
    }

    /** 复用 ads.search_v：对话页每轮结束挂在回合末尾；独立 AI 搜页仍插在结果与「换个方式」之间 */
    function cloneSearchVAd() {
        var tpl = document.getElementById('k-ads-search-v-tpl');
        if (!tpl || !tpl.content) return null;
        var src = tpl.content.querySelector('[data-k-theme-ads="search_v"]');
        if (!src) return null;
        var ad = src.cloneNode(true);
        ad.classList.add('k-ads-search-v--chat');
        return ad;
    }

    /** /ai-chat 会话：每轮 AI 回复结束（含 k-msg__ops）后，在整条 .k-msg 后插 search_v，宽度对齐顶栏 banner1 */
    function appendTurnEndAd(bubble) {
        if (!bubble || !bubble.closest('[data-k-chat]')) return;
        var msg = bubble.closest('.k-msg');
        if (!msg || !msg.parentElement) return;
        var inBody = msg.querySelector('.k-ais-turn-ad');
        if (inBody) inBody.remove();
        var next = msg.nextElementSibling;
        if (next && next.classList.contains('k-ais-turn-ad')) next.remove();
        var ad = cloneSearchVAd();
        if (!ad) return;
        ad.classList.add('k-ais-turn-ad');
        msg.after(ad);
        var sc = chatScrollArea(msg);
        if (sc) sc.scrollTop = sc.scrollHeight;
    }

    function renderEmptyAisPanel(body, payload, question) {
        if (!body) return;
        var old = body.querySelector('.k-ais__empty, .k-msg__cards');
        if (old) old.remove();
        var copy = emptyAisCopy(payload && payload.emptyReason, question);
        var q = String(question || (payload && payload.question) || '').trim();
        var panel = document.createElement('div');
        panel.className = 'k-ais__empty';
        panel.setAttribute('data-k-ais-empty', '');
        panel.innerHTML =
            '<div class="k-ais__empty-ico" aria-hidden="true">' +
            '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/><path d="M8 11h6"/></svg>' +
            '</div>' +
            '<p class="k-ais__empty-title">' + escapeHtml(copy.title) + '</p>' +
            '<p class="k-ais__empty-desc">' + escapeHtml(copy.desc) + '</p>' +
            '<section class="k-ais-alt k-ais-alt--empty" data-k-ais-alt aria-label="' + escapeHtml(aisT('alt_aria')) + '">' +
            '<h3 class="k-ais-alt__title">' + escapeHtml(aisT('alt_title_empty')) + '</h3>' +
            '<div class="k-ais-alt__grid">' +
            aisAltCardsHtml(q, aisT('alt_ai_desc_empty')) +
            '</div></section>';
        body.appendChild(panel);
        if (!body.closest('[data-k-chat]')) {
            var emptyAlt = panel.querySelector('.k-ais-alt');
            var emptyAd = cloneSearchVAd();
            if (emptyAd && emptyAlt) panel.insertBefore(emptyAd, emptyAlt);
            else if (emptyAd) panel.appendChild(emptyAd);
        }
        var aisRoot = body.closest('[data-k-chat], [data-k-ais-page]') || document;
        if (typeof window.kanjuInitAisResults === 'function') {
            try { window.kanjuInitAisResults(panel); } catch (e) {}
        }
        initAiSearchAlt(aisRoot);
    }

    function renderChatAisPayload(bubble, final, question, host, streamPersisted) {
        decorateChatAisTurn(bubble, final, question);
        var hasCards = !!(final && final.cards && final.cards.length);
        if (hasCards) {
            renderCards(bubble, final, question);
        } else {
            renderEmptyAisPanel(bubble && bubble.parentElement, final || {}, question);
        }
        if (!streamPersisted) {
            var sumEl = bubble.parentElement && bubble.parentElement.querySelector('.k-ais__sum');
            var persistText = sumEl ? (sumEl.textContent || '').trim() : ((final && final.text) || '');
            try { persistRound(question, persistText, host); } catch (e) {}
        }
        if (streamPersisted && host && host.closest('[data-k-chat]')) {
            appendTurnEndAd(bubble);
        }
    }

    function renderCards(bubble, payload, question) {
        var body = bubble.parentElement;
        if (!body || !payload) return;
        var old = body.querySelector('.k-msg__cards');
        if (old) old.remove();

        var cards = payload.cards || [];
        if (!cards.length && !payload.demo) return;

        var base = assetBase();
        var filters = payload.filters || [];
        var wrap = document.createElement('div');
        wrap.className = 'k-msg__cards';

        if (payload.demo) {
            var note = document.createElement('p');
            note.className = 'k-msg__demo-note';
            note.textContent = aisT('demo_note');
            wrap.appendChild(note);
        }

        var card = document.createElement('details');
        card.className = 'k-ais__card k-msg__ais-card';
        card.open = true;
        card.setAttribute('data-k-ais-card', '');
        var head = document.createElement('summary');
        head.className = 'k-ais__cardhead';
        head.innerHTML = '<h2>' + escapeHtml(aisT('results_title')) + '<small>' + escapeHtml(aisT('results_about', { n: payload.total || cards.length })) + '</small></h2>' +
            '<span class="k-ais__sync">' +
            '<span class="k-ais__sync-tokens">' + escapeHtml(payload.demo ? aisT('demo_data') : aisT('from_site')) + '</span>' +
            '<span class="k-ais__sync-toggle" data-k-ais-collapse-label data-k-label-collapse="' + escapeHtml(aisT('collapse')) + '" data-k-label-expand="' + escapeHtml(aisT('expand')) + '">' + escapeHtml(aisT('collapse')) + '</span>' +
            '</span>';
        card.appendChild(head);

        // 粗略按 type_id 根类名（若无 type_root）
        var rootNames = { 92: aisT('root_movie'), 93: aisT('root_tv'), 94: aisT('root_variety') };
        function guessRoot(r) {
            if (r.type_root) return r.type_root;
            var tid = parseInt(r.type_id || 0, 10) || 0;
            if (rootNames[tid]) return rootNames[tid];
            return '';
        }
        var bucket = {};
        cards.forEach(function (r) {
            var k = guessRoot(r);
            if (k) bucket[k] = (bucket[k] || 0) + 1;
        });
        var builtFilters = filters && filters.length ? filters.slice() : [{ label: aisT('recommend'), key: 'all', n: cards.length, on: true }];
        if (!filters || !filters.length || filters.length < 2) {
            builtFilters = [
                { label: aisT('recommend'), key: 'all', n: cards.length, on: true },
                { label: aisT('latest'), key: 'new', n: cards.length, on: false },
            ];
            Object.keys(bucket).forEach(function (name) {
                builtFilters.push({ label: name, key: name, n: bucket[name], on: false });
            });
        }

        var nav = document.createElement('nav');
        nav.className = 'k-ais__chips';
        nav.setAttribute('aria-label', aisT('filter_aria'));
        nav.setAttribute('data-k-ais-filters', '');
        builtFilters.forEach(function (f) {
            var a = document.createElement('button');
            a.type = 'button';
            a.className = 'k-ais__chip' + (f.on ? ' is-active' : '');
            a.setAttribute('data-k-ais-filter', f.key || f.label);
            if (f.on) a.setAttribute('aria-current', 'true');
            a.innerHTML = escapeHtml(f.label) + '<i>' + escapeHtml(String(f.n || '')) + '</i>';
            nav.appendChild(a);
        });
        var moreBtn = document.createElement('button');
        moreBtn.type = 'button';
        moreBtn.className = 'k-ais__chip k-ais__chip--more';
        moreBtn.setAttribute('data-k-ais-fmore-open', '');
        moreBtn.textContent = aisT('more');
        nav.appendChild(moreBtn);
        card.appendChild(nav);

        var sub = document.createElement('p');
        sub.className = 'k-ais__sub';
        sub.setAttribute('data-k-ais-sub', '');
        sub.innerHTML = '<span data-k-ais-sub-label>' + escapeHtml(aisT('recommend')) + '</span><em data-k-ais-sub-count>' + escapeHtml(aisT('sub_count', { n: cards.length })) + '</em>';
        card.appendChild(sub);

        var rows = document.createElement('div');
        rows.className = 'k-ais__rows';
        rows.setAttribute('data-k-ais-rows', '');
        var queryWd = String(question || '').trim() || String(payload.question || '').trim() || String(payload._question || '').trim();
        if (!queryWd) {
            var turn = bubble.closest('.k-msg--ai');
            var prev = turn && turn.previousElementSibling;
            var userText = prev && prev.matches('.k-msg--user') && prev.querySelector('[data-k-msg-text]');
            if (userText) queryWd = userText.textContent.trim();
        }
        cards.forEach(function (r, idx) {
            var wrap = document.createElement('div');
            wrap.innerHTML = buildAisRowHtml(r, idx, guessRoot, base, queryWd);
            rows.appendChild(wrap.firstElementChild);
        });
        card.appendChild(rows);

        var alt = document.createElement('section');
        alt.className = 'k-ais-alt';
        alt.setAttribute('data-k-ais-alt', '');
        alt.setAttribute('aria-label', aisT('alt_aria'));
        alt.innerHTML =
            '<h3 class="k-ais-alt__title">' + escapeHtml(aisT('img_alt_title')) + '</h3>' +
            '<div class="k-ais-alt__grid">' +
            aisAltCardsHtml(queryWd, aisT('alt_ai_desc')) +
            '</div>' +
            '<div class="k-ais-rate" data-k-ais-rate><span class="k-ais-rate__q">' + escapeHtml(aisT('rate_q')) + '</span>' +
            '<div class="k-ais-rate__acts">' +
            '<button type="button" class="k-ais-rate__btn" data-k-ais-rate="helpful">' + escapeHtml(aisT('msg_helpful')) + '</button>' +
            '<button type="button" class="k-ais-rate__btn" data-k-ais-rate="feedback" data-k-open="feedback">' + escapeHtml(aisT('rate_feedback')) + '</button>' +
            '<button type="button" class="k-ais-rate__btn" data-k-ais-rate="share" data-k-open="share">' + escapeHtml(aisT('rate_share')) + '</button>' +
            '</div></div>';
        card.appendChild(alt);

        var hostChat = !!(bubble.closest && bubble.closest('[data-k-chat]'));
        var onAisPage = !!(body.closest && body.closest('[data-k-ais-page]'));
        var onAisTurn = !!(body.closest && body.closest('.k-ais__turn'));
        if (!hostChat) {
            var searchVAd = cloneSearchVAd();
            if (searchVAd) card.insertBefore(searchVAd, alt);
        }
        if (onAisPage || onAisTurn) {
            body.appendChild(card);
        } else {
            wrap.appendChild(card);
            body.appendChild(wrap);
        }

        if (typeof window.kanjuInitToggles === 'function') {
            window.kanjuInitToggles(card);
        }
        if (typeof window.kanjuInitAisResults === 'function') {
            window.kanjuInitAisResults((onAisPage || onAisTurn) ? card : wrap);
        }
        var aisRoot = card.closest('[data-k-chat], [data-k-ais-page]') || document;
        initAiSearchDrawer(aisRoot);
        initAiSearchPip(aisRoot);
        initAiSearchFmore(aisRoot);
        initAiSearchAlt(aisRoot);

        var sc = chatScrollArea(body);
        if (sc) sc.scrollTop = sc.scrollHeight;
    }

    function normalizeResult(raw, question) {
        if (raw && raw.__demo) {
            return { __needVods: true, question: question, fallback: demoCatalog(question) };
        }
        if (typeof raw === 'string') return { text: raw, cards: null, demo: false };
        if (raw && (raw.text || raw.cards || raw.demo || raw.emptyReason)) {
            return {
                text: raw.text || extractText(raw),
                cards: raw.cards || extractCards(raw),
                filters: raw.filters,
                demo: !!raw.demo,
                total: raw.total,
                reroute: raw.reroute,
                emptyReason: raw.emptyReason || null,
                __streamPersisted: !!raw.__streamPersisted,
            };
        }
        return {
            text: extractText(raw),
            cards: extractCards(raw),
            demo: false,
            emptyReason: raw && raw.emptyReason ? raw.emptyReason : null,
            __streamPersisted: !!(raw && raw.__streamPersisted),
        };
    }

    function defaultSource(endpoint) {
        return {
            mode: 'whole',
            send: function (question) {
                return fetch(endpoint, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ question: question }),
                    credentials: 'omit',
                }).then(function (r) {
                    if (r.status === 404) {
                        return { __demo: true };
                    }
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json().then(function (json) {
                        // 业务层 not_found（闸门未开）也走演示
                        if (json && (json.error === 'not_found' || json.status === 'error' && /不存在|not.?found/i.test(json.message || ''))) {
                            return { __demo: true };
                        }
                        return json;
                    });
                }).catch(function (err) {
                    // 网络层失败：仍给演示，避免对话页完全死
                    if (err && /Failed to fetch|NetworkError|HTTP 404/i.test(String(err.message || err))) {
                        return { __demo: true };
                    }
                    throw err;
                });
            },
        };
    }


    var THREADS_API = '/api/ai/threads';
    var STREAM_API = '/api/ai/responses';
    var CLIENT_ID_KEY = 'kanju_client_id';

    function syncKanjuClientIdCookie(id) {
        if (!id) return;
        try {
            document.cookie = 'kanju_client_id=' + encodeURIComponent(id) + '; path=/; max-age=31536000; SameSite=Lax';
        } catch (e) { /* ignore */ }
    }

    function ensureClientId() {
        if (typeof window.kanjuClientId === 'function') {
            var cid = window.kanjuClientId();
            syncKanjuClientIdCookie(cid);
            return cid;
        }
        try {
            var v = localStorage.getItem(CLIENT_ID_KEY);
            if (v && /^[A-Za-z0-9_-]{8,36}$/.test(v)) {
                syncKanjuClientIdCookie(v);
                return v;
            }
            v = 'k' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36).slice(-4);
            localStorage.setItem(CLIENT_ID_KEY, v);
            syncKanjuClientIdCookie(v);
            return v;
        } catch (e) {
            return 'kguest' + String(Math.random()).slice(2, 12);
        }
    }

    function sessBearer() {
        var t = window.__kanjuBearer || '';
        if (!t) {
            try {
                if (typeof getMacUserToken === 'function') t = getMacUserToken() || '';
                if (t) window.__kanjuBearer = t;
            } catch (e) {}
        }
        return t || '';
    }

    function sessAuthed() {
        return document.documentElement.getAttribute('data-k-auth') === 'user' && !!sessBearer();
    }

    /** 登录态必须带 Bearer，避免会话落到游客 client_id 导致「会话记录」列表为空 */
    function sessCanPersist() {
        if (document.documentElement.getAttribute('data-k-auth') === 'user') {
            return !!sessBearer();
        }
        return !!ensureClientId();
    }

    function waitForSessBearer(maxMs) {
        if (document.documentElement.getAttribute('data-k-auth') !== 'user') {
            return Promise.resolve(sessBearer());
        }
        var t0 = Date.now();
        var limit = maxMs || 2500;
        return new Promise(function (resolve) {
            (function tick() {
                var t = sessBearer();
                if (t || Date.now() - t0 >= limit) {
                    resolve(t || '');
                    return;
                }
                setTimeout(tick, 80);
            })();
        });
    }

    function sessHeaders(extra) {
        var h = Object.assign({
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-Client-Id': ensureClientId()
        }, extra || {});
        var t = sessBearer();
        if (t) h.Authorization = 'Bearer ' + t;
        return h;
    }

    /** 游客 session 与登录 Bearer 不一致时，流式接口用纯 client_id 重试 */
    function sessHeadersGuestOnly(extra) {
        return Object.assign({
            'Accept': 'application/json',
            'Content-Type': 'application/json',
            'X-Client-Id': ensureClientId()
        }, extra || {});
    }

    function sessJson(res) {
        return res.json().then(function (body) {
            if (!res.ok || !body || body.status !== 'ok') {
                var err = new Error((body && body.error) || ('http_' + res.status));
                err.status = res.status;
                err.body = body;
                throw err;
            }
            return body.data;
        });
    }

    function sessFetch(url, opts) {
        var o = opts || {};
        o.credentials = 'same-origin';
        o.headers = sessHeaders(o.headers || {});
        if (o.body && typeof o.body === 'object') o.body = JSON.stringify(o.body);
        return fetch(url, o).then(sessJson);
    }

    function composerScopeFields() {
        var sm = aisScopeModeFromOpts({});
        var fields = 'all';
        if (sm.scope === 'title') fields = 'title';
        if (sm.scope === 'cast') fields = 'people';
        return {
            search_fields: fields,
            search_mode: sm.mode === 'smart' ? 'thinking' : 'fast'
        };
    }

    function parseSseBuffer(buf) {
        var events = [];
        var parts = buf.split('\n\n');
        for (var i = 0; i < parts.length - 1; i++) {
            var block = parts[i];
            var ev = 'message';
            var dataLines = [];
            block.split('\n').forEach(function (line) {
                if (line.indexOf('event:') === 0) ev = line.slice(6).trim();
                else if (line.indexOf('data:') === 0) dataLines.push(line.slice(5).trim());
            });
            if (!dataLines.length) continue;
            try {
                events.push({ event: ev, data: JSON.parse(dataLines.join('\n')) });
            } catch (e) { /* skip bad frame */ }
        }
        return { events: events, rest: parts[parts.length - 1] || '' };
    }

    function streamResultToCards(payload) {
        if (!payload) return null;
        var items = payload.items;
        if (!Array.isArray(items) || !items.length) return null;
        return items.map(function (v, i) { return cardFromVod(v, i); });
    }

    function coreMoviesToCards(movies) {
        if (!Array.isArray(movies) || !movies.length) return null;
        return movies.map(function (v, i) {
            return cardFromVod({
                id: v.id,
                name: v.name,
                pic: v.img,
                url: v.url,
                actor: v.actor,
                // 「最新」排序依据：服务端 buildCard() 输出的 year / updated_at / hits / type_id
                year: v.year,
                updated_at: v.updated_at,
                hits: v.hits,
                type_id: v.type_id,
                remarks: v.remarks,
                area: v.area
            }, i);
        });
    }

    function resolveThreadId(host) {
        var sid = (host && host.getAttribute('data-k-thread-id')) ||
            (host && host.getAttribute('data-k-session-id')) ||
            window.__kanjuAiThreadId || window.__kanjuAiSessionId || '';
        if (!sid) {
            var m = (location.pathname || '').match(/\/ai-chat\/(thr_[0-9a-f]{24})/i);
            if (m) sid = m[1];
        }
        return String(sid || '');
    }

    function applyThreadId(host, threadId, clientId) {
        var tid = String(threadId || '');
        if (!tid) return;
        window.__kanjuAiThreadId = tid;
        window.__kanjuAiSessionId = tid;
        if (host) {
            host.setAttribute('data-k-thread-id', tid);
            host.setAttribute('data-k-session-id', tid);
        }
        if (clientId) {
            try { localStorage.setItem(CLIENT_ID_KEY, clientId); } catch (e) { /* ignore */ }
            syncKanjuClientIdCookie(clientId);
        }
        syncSessionUrl(tid);
        if (window.kanjuRefreshRail) try { window.kanjuRefreshRail(); } catch (e) {}
    }

    function syncSessionUrl(sessionId) {
        var sid = String(sessionId || '');
        if (!sid) return;
        var path = (location.pathname || '').replace(/\/+$/, '');
        if (path === '/ai-chat' || path === '/ai-chat/' || /\/ai-chat$/i.test(path)) {
            var cid = ensureClientId();
            var url = '/ai-chat/' + encodeURIComponent(sid) + '?client_id=' + encodeURIComponent(cid);
            if (typeof window.kanjuContentPath === 'function') url = window.kanjuContentPath(url);
            try { history.replaceState({ aiSession: sid }, '', url); } catch (e) {}
        }
    }

    function parseCoreStreamEvents(events) {
        var text = '';
        var cards = null;
        var threadId = null;
        var clientId = null;
        var failed = null;
        var emptyReason = null;
        events.forEach(function (ev) {
            var d = ev.data || {};
            var type = d.type || ev.event || '';
            if (type === 'response.created') {
                var resp = d.response || {};
                if (resp.thread_id) threadId = resp.thread_id;
                if (resp.client_id) clientId = resp.client_id;
            }
            if (type === 'response.output_text.delta' && d.delta) text += d.delta;
            if (type === 'response.movie_preview.created' && d.movies) {
                cards = coreMoviesToCards(d.movies);
            }
            if (type === 'response.completed') {
                var resp2 = d.response || d;
                if (d.output_text) text = d.output_text;
                else if (resp2.output_text) text = resp2.output_text;
                var movies = d.movies || resp2.movies;
                if (movies && movies.length) cards = coreMoviesToCards(movies);
                if (resp2.thread_id) threadId = resp2.thread_id;
                if (resp2.empty_reason) emptyReason = String(resp2.empty_reason);
                else if (d.empty_reason) emptyReason = String(d.empty_reason);
            }
            if (type === 'response.failed') failed = d.error || true;
        });
        return { text: text, cards: cards, threadId: threadId, clientId: clientId, failed: failed, emptyReason: emptyReason };
    }

    function readPluginStream(res) {
        if (!res.body || !res.body.getReader) {
            return res.text().then(function (t) {
                var parsed = parseSseBuffer(t + '\n\n');
                return parsed.events;
            });
        }
        var reader = res.body.getReader();
        var dec = new TextDecoder();
        var buf = '';
        var all = [];
        function pump() {
            return reader.read().then(function (chunk) {
                if (chunk.done) return all;
                buf += dec.decode(chunk.value, { stream: true });
                var parsed = parseSseBuffer(buf);
                buf = parsed.rest;
                all = all.concat(parsed.events);
                return pump();
            });
        }
        return pump();
    }

    function coreStreamSource(host) {
        return {
            mode: 'stream',
            send: function (question, sendOpts) {
                sendOpts = sendOpts || {};
                var q = String(question || '').trim();
                var meta = composerScopeFields();
                return waitForSessBearer(4000).then(function (token) {
                    if (document.documentElement.getAttribute('data-k-auth') === 'user' && !token) {
                        throw new Error('auth_required');
                    }
                    var threadId = resolveThreadId(host);
                    var body = {
                        input: q,
                        metadata: { search_mode: meta.search_mode }
                    };
                    if (threadId) body.metadata.thread_id = threadId;
                    if (meta.search_fields && meta.search_fields !== 'all') {
                        body.movie = { search_fields: meta.search_fields };
                    }
                    function postStream(guestOnly) {
                        var streamHeaders = guestOnly ? sessHeadersGuestOnly() : sessHeaders();
                        streamHeaders.Accept = 'text/event-stream';
                        return fetch(STREAM_API, {
                            method: 'POST',
                            headers: streamHeaders,
                            credentials: 'same-origin',
                            body: JSON.stringify(body)
                        }).then(function (res) {
                            if (res.status === 404 && !guestOnly && sessBearer()) {
                                return postStream(true);
                            }
                            if (!res.ok) {
                                // 失败信封 `{status:'error', error:<code>}`：带出 code，401 unauthenticated 要走登录门
                                return res.text().then(function (raw) {
                                    var err = new Error('HTTP ' + res.status);
                                    err.httpStatus = res.status;
                                    try { err.code = String((JSON.parse(raw) || {}).error || ''); } catch (e) { err.code = ''; }
                                    throw err;
                                });
                            }
                            return readPluginStream(res);
                        });
                    }
                    return postStream(false).then(function (events) {
                        var parsed = parseCoreStreamEvents(events);
                        if (parsed.threadId || parsed.clientId) {
                            applyThreadId(host, parsed.threadId, parsed.clientId);
                        }
                        if (parsed.failed) {
                            throw new Error((parsed.failed && parsed.failed.message) || 'stream_failed');
                        }
                        var hasCards = !!(parsed.cards && parsed.cards.length);
                        var emptyReason = parsed.emptyReason || (!hasCards ? 'no_match' : null);
                        var text = parsed.text || (hasCards ? '' : emptyAisCopy(emptyReason, q).sum);
                        return {
                            text: text,
                            cards: hasCards ? parsed.cards : [],
                            demo: false,
                            emptyReason: emptyReason,
                            total: hasCards ? parsed.cards.length : 0,
                            __streamPersisted: true
                        };
                    });
                });
            }
        };
    }

    /** 一轮成功后落库：无 id 先 POST sessions（带首条用户问）；有 id 则追加 user+assistant。不改假流式。 */
    function persistRound(question, answerText, host) {
        return waitForSessBearer().then(function () {
            if (!sessCanPersist()) return null;
            return persistRoundBody(question, answerText, host);
        });
    }

    function persistRoundBody(question, answerText, host) {
        /* 核心 `POST /api/ai/responses` 在 completed 时落库；此处仅同步 thread id。 */
        var tid = resolveThreadId(host);
        if (tid) applyThreadId(host, tid, null);
        return Promise.resolve(tid || null);
    }

    function chatLogHasAiReply(log) {
        if (!log) return false;
        return !!log.querySelector('.k-msg--ai');
    }

    function pickLastUserQuestion(log) {
        if (!log) return '';
        var nodes = log.querySelectorAll('.k-msg--user');
        if (!nodes.length) return '';
        var last = nodes[nodes.length - 1];
        var el = last.querySelector('[data-k-msg-text]') || last.querySelector('.k-msg__bubble');
        return el ? String(el.textContent || '').trim() : '';
    }

    /** 首页 POST session 后落地：仅有 user 首条时自动跑 ai/responses（不再重复插 user 气泡）。 */
    function maybeBootChatSearch(chatApi, host) {
        if (!chatApi || typeof chatApi.ask !== 'function' || !host) return;
        if (host.getAttribute('data-k-chat-boot') === '1') return;
        if (host.getAttribute('data-k-session-hydrated') === '1') return;
        var sid = host.getAttribute('data-k-session-id') || '';
        if (sid && host.getAttribute('data-k-chat-autoboot') !== '1') return;
        var log = host.querySelector('[data-k-chat-log]');
        if (!log || chatLogHasAiReply(log)) return;
        var q = pickLastUserQuestion(log);
        if (!q) q = String(host.getAttribute('data-k-chat-seed-question') || '').trim();
        if (!q) return;
        host.setAttribute('data-k-chat-boot', '1');
        chatApi.ask(q, { skipUserAppend: true });
    }

    var KANJU_AI_BOOT_KEY = 'kanju_ai_pending_boot';
    var KANJU_AI_BOOT_TTL_MS = 120000;
    var IMG_POLL_MS = 1800;
    var IMG_POLL_MAX = 90;

    function imgT(key, fallback) {
        if (window.__kanjuAisI18n && window.__kanjuAisI18n[key]) return aisT(key);
        return (typeof window.__kanjuT === 'function' && window.__kanjuT(key)) || fallback || key;
    }

    function imgStatusLabel(status) {
        if (status === 'queued') return imgT('img_st_queued', '排队中');
        if (status === 'running') return imgT('img_st_running', '生成中');
        if (status === 'succeeded') return imgT('img_st_ok', '图片已生成');
        return imgT('img_st_fail', '生成失败');
    }

    function imgStatusDesc(status) {
        if (status === 'queued') return imgT('img_desc_queued', '任务已进入队列');
        if (status === 'running') return imgT('img_desc_running', '图片服务正在生成');
        if (status === 'succeeded') return imgT('img_desc_ok', '图片已生成');
        return imgT('img_desc_fail', '生成失败，请稍后重试');
    }

    function imgAuthHeaders() {
        var h = { Accept: 'application/json', 'Content-Type': 'application/json' };
        var t = sessBearer();
        if (t) h.Authorization = 'Bearer ' + t;
        return h;
    }

    function requireImgLogin() {
        var t = sessBearer();
        if (t) return true;
        if (window.kanjuToast) window.kanjuToast(imgT('toast_img', '请先登录后再用 AI 生图'));
        try {
            if (typeof window.openLoginOverlay === 'function') window.openLoginOverlay('login');
        } catch (e) { /* ignore */ }
        return false;
    }

    function imgCardHtml(task) {
        var status = (task && task.status) || 'queued';
        var pct = status === 'succeeded' ? 100 : (status === 'running' ? '' : 0);
        var pctText = pct === '' ? '' : (String(pct) + '%');
        var barClass = pct === '' ? ' is-indeterminate' : '';
        var barStyle = pct === '' ? '' : (' style="width:' + pct + '%"');
        var eta = (status === 'queued' || status === 'running')
            ? ('<p class="k-img-card__eta" data-k-img-eta>' + escapeHtml(imgT('img_eta', '预计约 2 分钟')) + '</p>')
            : '';
        return (
            '<section class="k-img-card" data-k-img-card data-status="' + escapeHtml(status) + '" data-id="' + escapeHtml(String((task && task.id) || '')) + '">' +
            '<div class="k-img-card__frame">' +
            '<div class="k-img-card__wait" aria-hidden="true"><div class="k-img-card__wait-texture"></div><div class="k-img-card__wait-sweep"></div><div class="k-img-card__wait-vignette"></div></div>' +
            '<div class="k-img-card__badge">' +
            '<span class="k-img-card__spin" data-k-img-spin aria-hidden="true">' +
            '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 2v4"/><path d="m16.2 7.8 2.8-2.8"/><path d="M18 12h4"/><path d="m16.2 16.2 2.8 2.8"/><path d="M12 18v4"/><path d="m4.9 19.1 2.8-2.8"/><path d="M2 12h4"/><path d="m4.9 4.9 2.8 2.8"/></svg>' +
            '</span>' +
            '<span data-k-img-status>' + escapeHtml(imgStatusLabel(status)) + '</span>' +
            '</div>' +
            '<div class="k-img-card__ph" data-k-img-ph aria-hidden="true">' +
            '<svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect width="18" height="18" x="3" y="3" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-3.086-3.086a2 2 0 0 0-2.828 0L6 21"/></svg>' +
            '</div>' +
            '</div>' +
            '<div class="k-img-card__meta">' +
            '<div class="k-img-card__track" role="progressbar" aria-valuemin="0" aria-valuemax="100"' +
            (pct === '' ? '' : (' aria-valuenow="' + pct + '"')) + '>' +
            '<i class="k-img-card__bar' + barClass + '"' + barStyle + ' data-k-img-bar></i></div>' +
            '<div class="k-img-card__row">' +
            '<span data-k-img-desc>' + escapeHtml(imgStatusDesc(status)) + '</span>' +
            '<span data-k-img-pct>' + escapeHtml(pctText) + '</span>' +
            '</div>' + eta +
            '</div></section>'
        );
    }

    function paintImgCard(card, task) {
        if (!card || !task) return;
        var status = task.status || 'queued';
        card.setAttribute('data-status', status);
        if (task.id) card.setAttribute('data-id', String(task.id));
        var frame = card.querySelector('.k-img-card__frame');
        var st = card.querySelector('[data-k-img-status]');
        var desc = card.querySelector('[data-k-img-desc]');
        var pctEl = card.querySelector('[data-k-img-pct]');
        var bar = card.querySelector('[data-k-img-bar]');
        var spin = card.querySelector('[data-k-img-spin]');
        var ph = card.querySelector('[data-k-img-ph]');
        var img = card.querySelector('[data-k-img-src]');
        var eta = card.querySelector('[data-k-img-eta]');
        if (st) st.textContent = imgStatusLabel(status);
        if (desc) desc.textContent = task.error || imgStatusDesc(status);
        if (status === 'succeeded' && task.url) {
            if (bar) {
                bar.classList.remove('is-indeterminate');
                bar.style.width = '100%';
            }
            if (pctEl) pctEl.textContent = '100%';
            if (spin) spin.hidden = true;
            if (ph) ph.hidden = true;
            if (!img && frame) {
                img = document.createElement('img');
                img.className = 'k-img-card__img';
                img.setAttribute('data-k-img-src', '');
                img.decoding = 'async';
                frame.appendChild(img);
            }
            if (img) {
                img.alt = imgT('img_st_ok', '图片已生成');
                img.src = task.url;
            }
            if (eta) eta.remove();
            card.classList.add('is-done');
        } else if (status === 'failed') {
            if (bar) {
                bar.classList.remove('is-indeterminate');
                bar.style.width = '100%';
            }
            if (pctEl) pctEl.textContent = '';
            if (spin) spin.hidden = true;
            if (eta) eta.remove();
            card.classList.add('is-fail');
        } else if (status === 'running') {
            if (bar) {
                bar.classList.add('is-indeterminate');
                bar.style.width = '';
            }
            if (pctEl) pctEl.textContent = '';
        } else if (bar) {
            bar.classList.remove('is-indeterminate');
            bar.style.width = '0%';
            if (pctEl) pctEl.textContent = '0%';
        }
    }

    function imgAltHtml(q) {
        var enc = encodeURIComponent(q || '');
        return (
            '<section class="k-ais-alt k-ais-alt--img" data-k-ais-alt aria-label="' + escapeHtml(imgT('img_alt_title', '结果不满意？试试换个方式。')) + '">' +
            '<h3 class="k-ais-alt__title">' + escapeHtml(imgT('img_alt_title', '结果不满意？试试换个方式。')) + '</h3>' +
            '<div class="k-ais-alt__grid">' +
            '<a class="k-ais-alt__card" href="/search?wd=' + enc + '" data-k-ais-alt-card="title"><strong>' + escapeHtml(imgT('img_alt_title_card', '按片名/别名查找')) + '</strong><span>' + escapeHtml(imgT('img_alt_title_desc', '适合输入准确片名或别名')) + '</span></a>' +
            '<a class="k-ais-alt__card" href="/ai-chat?wd=' + enc + '&scope=cast" data-k-ais-alt-card="cast"><strong>' + escapeHtml(imgT('img_alt_cast_card', '按演员/导演查找')) + '</strong><span>' + escapeHtml(imgT('img_alt_cast_desc', '适合人名和拼音首字母')) + '</span></a>' +
            '<button type="button" class="k-ais-alt__card" data-k-ais-alt-card="ai" data-k-ais-alt-ai><strong>' + escapeHtml(imgT('cmenu_img_alt_ai', 'AI 智能搜索')) + '</strong><span>' + escapeHtml(imgT('cmenu_img_alt_ai_desc', '沿用当前范围，连续理解上下文并扩大召回')) + '</span></button>' +
            '</div></section>'
        );
    }

    function pollImgTask(card, taskId, tries) {
        if (!card || !taskId) return;
        if (tries > IMG_POLL_MAX) {
            paintImgCard(card, { id: taskId, status: 'failed', error: imgT('img_timeout', '等待超时，请稍后在会话中重试') });
            return;
        }
        fetch('/api/ai/images/' + encodeURIComponent(String(taskId)), {
            credentials: 'same-origin',
            headers: imgAuthHeaders()
        }).then(function (r) {
            return r.json().then(function (body) {
                return { ok: r.ok, status: r.status, body: body };
            });
        }).then(function (res) {
            var task = res.body && res.body.data;
            if (!res.ok || !task) {
                if (res.status === 401 || res.status === 403) {
                    paintImgCard(card, { id: taskId, status: 'failed', error: imgT('toast_img', '请先登录后再用 AI 生图') });
                    return;
                }
                setTimeout(function () { pollImgTask(card, taskId, tries + 1); }, IMG_POLL_MS);
                return;
            }
            paintImgCard(card, task);
            if (task.status === 'succeeded' || task.status === 'failed') return;
            setTimeout(function () { pollImgTask(card, taskId, tries + 1); }, IMG_POLL_MS);
        }).catch(function () {
            setTimeout(function () { pollImgTask(card, taskId, tries + 1); }, IMG_POLL_MS);
        });
    }

    function appendImgTurn(host, prompt, task) {
        var log = host.querySelector('[data-k-chat-log]');
        if (!log) return null;
        var scrollArea = host.querySelector('[data-k-chat-scroll], .k-ais__chat-scroll')
            || host.querySelector('.k-ais__page-body') || log;
        var empty = host.querySelector('[data-k-chat-empty]');
        if (empty) empty.remove();
        var hint = host.querySelector('[data-k-chat-hydrate-hint]');
        if (hint) hint.remove();

        var user = document.createElement('div');
        user.className = 'k-msg k-msg--user';
        user.innerHTML = '<div class="k-msg__bubble" data-k-msg-text></div>';
        user.querySelector('[data-k-msg-text]').textContent = prompt;
        log.appendChild(user);

        var ai = document.createElement('div');
        ai.className = 'k-msg k-msg--ai k-ais__turn k-msg--img';
        ai.innerHTML =
            '<span class="k-msg__avatar k-msg__avatar--tv" aria-hidden="true">' +
            '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m17 2-5 5-5-5"/><rect width="20" height="15" x="2" y="7" rx="2"/></svg>' +
            '</span>' +
            '<div class="k-msg__body">' +
            '<p class="k-ais__status"><span class="k-ais__state-phrase">' +
            '<span class="k-ais__state">' + escapeHtml(imgT('img_ready_main', '挑好了')) + '</span>' +
            '<span class="k-ais__state-sub">' + escapeHtml(imgT('img_ready_sub', '生成入口已准备')) + '</span></span></p>' +
            '<div class="k-msg__bubble" hidden></div>' +
            imgCardHtml(task || { status: 'queued' }) +
            imgAltHtml(prompt) +
            '</div>';
        log.appendChild(ai);
        scrollArea.scrollTop = scrollArea.scrollHeight;
        if (typeof window.kanjuInitAisResults === 'function') {
            try { window.kanjuInitAisResults(ai); } catch (e) {}
        }
        initAiSearchAlt(host);
        return ai.querySelector('[data-k-img-card]');
    }

    function createImgTask(prompt, threadId) {
        var body = { prompt: prompt };
        if (threadId && /^[A-Za-z0-9_-]{1,64}$/.test(threadId)) body.thread_id = threadId;
        return fetch('/api/ai/images', {
            method: 'POST',
            credentials: 'same-origin',
            headers: imgAuthHeaders(),
            body: JSON.stringify(body)
        }).then(function (r) {
            return r.json().then(function (j) { return { ok: r.ok, status: r.status, j: j }; });
        }).then(function (res) {
            if (res.ok && res.j && res.j.status === 'ok' && res.j.data) return res.j.data;
            var err = (res.j && (res.j.error || res.j.message)) || ('http_' + res.status);
            var e = new Error(err);
            e.status = res.status;
            e.code = res.j && res.j.error;
            throw e;
        });
    }

    function bindImgTaskToSession(host, threadId) {
        if (!host || !threadId || !/^thr_[0-9a-f]{24}$/i.test(threadId)) return;
        host.setAttribute('data-k-session-id', threadId);
        window.__kanjuAiSessionId = threadId;
        var path = (location.pathname || '').replace(/\/+$/, '');
        if (/\/ai-chat$/i.test(path)) {
            var next = (typeof window.kanjuContentPath === 'function'
                ? window.kanjuContentPath('/ai-chat/' + threadId)
                : ('/ai-chat/' + threadId));
            try { history.replaceState({}, '', next); } catch (e) { /* ignore */ }
        }
    }

    function runImageGeneration(host, prompt) {
        if (!host || !prompt) return Promise.resolve();
        if (!requireImgLogin()) return Promise.reject(new Error('auth'));
        var form = host.querySelector('[data-k-chat-form]');
        if (form) form.setAttribute('aria-busy', 'true');
        var threadId = host.getAttribute('data-k-session-id') || '';
        var card = appendImgTurn(host, prompt, { status: 'queued' });
        return createImgTask(prompt, threadId).then(function (task) {
            if (task && task.thread_id) bindImgTaskToSession(host, task.thread_id);
            if (card) paintImgCard(card, task);
            if (task && task.id) pollImgTask(card, task.id, 0);
        }).catch(function (err) {
            var msg = imgT('img_desc_fail', '生成失败，请稍后重试');
            if (err && (err.status === 401 || err.code === 'unauthorized' || err.message === 'auth')) {
                msg = imgT('toast_img', '请先登录后再用 AI 生图');
            } else if (err && (err.code === 'ai_member_image_disabled' || err.code === 'theme_ai_image_disabled')) {
                msg = imgT('toast_img_off', 'AI 生图未开启');
            } else if (err && err.code === 'ai_member_quota_exceeded') {
                msg = imgT('img_quota', '今日生图额度已用完');
            } else if (err && err.code === 'ai_member_image_busy') {
                msg = imgT('img_busy', '已有生图任务进行中，请稍后再试');
            } else if (err && err.message) {
                msg = String(err.message);
            }
            if (card) paintImgCard(card, { status: 'failed', error: msg });
            else if (window.kanjuToast) window.kanjuToast(msg);
        }).then(function () {
            if (form) form.removeAttribute('aria-busy');
        });
    }

    function stashAiBootPayload(q, opts) {
        opts = opts || {};
        try {
            sessionStorage.setItem(KANJU_AI_BOOT_KEY, JSON.stringify({
                q: String(q || '').trim(),
                scope: opts.scope || 'all',
                mode: opts.mode || 'quick',
                skill: opts.skill === 'image' ? 'image' : null,
                t: Date.now()
            }));
        } catch (e) { /* 隐私模式 */ }
    }

    function takeAiBootPayload() {
        try {
            var raw = sessionStorage.getItem(KANJU_AI_BOOT_KEY);
            if (!raw) return null;
            sessionStorage.removeItem(KANJU_AI_BOOT_KEY);
            var o = JSON.parse(raw);
            if (!o || !o.q) return null;
            if (o.t && Date.now() - o.t > KANJU_AI_BOOT_TTL_MS) return null;
            return o;
        } catch (e) {
            return null;
        }
    }

    function aiChatLandingPath() {
        var path = '/ai-chat';
        return typeof window.kanjuContentPath === 'function' ? window.kanjuContentPath(path) : path;
    }

    /** 兼容旧模板链 /ai-chat?wd=（书签、片库「问 AI」）；composer 应走 sessionStorage + 纯 /ai-chat。 */
    function buildAiChatWdUrl(q, opts) {
        opts = opts || {};
        var url = '/ai-chat?wd=' + encodeURIComponent(q);
        var scope = opts.scope || 'all';
        var mode = opts.mode || 'quick';
        if (scope !== 'all') url += '&scope=' + encodeURIComponent(scope);
        if (mode !== 'quick') url += '&mode=' + encodeURIComponent(mode);
        return url;
    }

    function applyComposerOptsToStorage(opts) {
        opts = opts || {};
        try {
            if (opts.scope === 'all' || opts.scope === 'title' || opts.scope === 'cast') {
                localStorage.setItem('k_scope', opts.scope);
            }
            if (opts.mode === 'quick' || opts.mode === 'smart') {
                localStorage.setItem('k_mode', opts.mode);
            }
        } catch (e) { /* 隐私模式 */ }
    }

    function stripAiChatLandingQuery() {
        var path = (location.pathname || '').replace(/\/+$/, '');
        if (!/\/ai-chat$/.test(path)) return;
        var url = typeof window.kanjuContentPath === 'function' ? window.kanjuContentPath(path) : path;
        try { history.replaceState({}, '', url); } catch (e) { /* ignore */ }
    }

    /** /ai-chat 落地：sessionStorage 首问（composer）或兼容 ?wd=；成功后 URL 变为 /ai-chat/:thr_… */
    function bootAiChatLandingFromQuery() {
        var path = (location.pathname || '').replace(/\/+$/, '');
        if (!/\/ai-chat$/.test(path)) return;
        var pending = takeAiBootPayload();
        var wd = '';
        var opts = { scope: 'all', mode: 'quick', skill: null };
        if (pending && pending.q) {
            wd = pending.q;
            opts.scope = pending.scope || 'all';
            opts.mode = pending.mode || 'quick';
            opts.skill = pending.skill === 'image' ? 'image' : null;
        } else {
            var params = new URLSearchParams(location.search);
            wd = (params.get('wd') || '').trim();
            if (!wd) return;
            opts.scope = params.get('scope') || 'all';
            opts.mode = params.get('mode') || 'quick';
            opts.skill = params.get('skill') === 'image' ? 'image' : null;
            stripAiChatLandingQuery();
        }
        var bootKey = wd + '\0' + opts.scope + '\0' + opts.mode + '\0' + (opts.skill || '');
        if (bootAiChatLandingFromQuery._key === bootKey) return;
        bootAiChatLandingFromQuery._key = bootKey;
        if (wd === '午夜剧场') {
            window.location.href = '/midnight-theater';
            return;
        }
        if (opts.scope !== 'all' && opts.scope !== 'title' && opts.scope !== 'cast') opts.scope = 'all';
        if (opts.mode !== 'quick' && opts.mode !== 'smart') opts.mode = 'quick';
        applyComposerOptsToStorage(opts);
        var chatHost = document.querySelector('[data-k-chat]');
        if (!chatHost) return;
        chatHost.setAttribute('data-k-chat-seed-question', wd);
        if (opts.skill === 'image') {
            chatHost.setAttribute('data-k-chat-skill', 'image');
            if (typeof window.kanjuEnterImageSkill === 'function') window.kanjuEnterImageSkill();
            else {
                try { localStorage.setItem('k_skill', 'image'); } catch (e) {}
                if (window.kanjuComposer) window.kanjuComposer.skill = 'image';
                if (typeof window.kanjuSyncComposerChips === 'function') window.kanjuSyncComposerChips();
            }
        }
        var chatApi = window.kanjuAiChat;
        if ((!chatApi || typeof chatApi.ask !== 'function') && chatApi && typeof chatApi._init === 'function') {
            chatApi = chatApi._init(document) || chatApi;
        }
        if (!chatApi) return;
        if (opts.skill === 'image' && typeof chatApi.askImage === 'function') {
            chatApi.askImage(wd);
            return;
        }
        if (typeof chatApi.ask !== 'function') return;
        chatApi.ask(wd, {});
    }

    function init(root) {
        var host = (root || document).querySelector('[data-k-chat]:not([data-k-chat-ready])');
        if (!host) return null;
        host.setAttribute('data-k-chat-ready', '1');

        var endpoint = host.getAttribute('data-k-chat-endpoint') || '/api/ai/chat';
        var log = host.querySelector('[data-k-chat-log]');
        var scrollArea = host.querySelector('[data-k-chat-scroll], .k-ais__chat-scroll')
            || host.querySelector('.k-ais__page-body') || log;
        var form = host.querySelector('[data-k-chat-form]');
        var input = host.querySelector('.k-chat__input, .k-composer__input');
        var useStream = host.getAttribute('data-k-chat-stream') !== '0';
        var source = useStream ? coreStreamSource(host) : defaultSource(endpoint);
        var lastQuestion = '';
        var seedSid = host.getAttribute('data-k-session-id') || '';
        if (seedSid) window.__kanjuAiSessionId = seedSid;

        function clearEmpty() {
            var e = host.querySelector('[data-k-chat-empty]');
            if (e) e.remove();
        }

        function addMessage(role, text, extraClass) {
            var wrap = document.createElement('div');
            wrap.className = 'k-msg k-msg--' + role + (extraClass ? ' ' + extraClass : '');
            var bubble = document.createElement('div');
            bubble.className = 'k-msg__bubble';
            if (text) bubble.textContent = text;
            // 用户气泡：不套 .k-msg__body（限宽）、不加头像（对照 mirror）；纯横排文本容器
            if (role === 'user') {
                bubble.setAttribute('data-k-msg-text', '');
                wrap.appendChild(bubble);
            } else {
                var avatar = document.createElement('span');
                                avatar.className = 'k-msg__avatar k-msg__avatar--tv';
                avatar.setAttribute('aria-hidden', 'true');
                avatar.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m17 2-5 5-5-5"/><rect width="20" height="15" x="2" y="7" rx="2"/></svg>';
var body = document.createElement('div');
                body.className = 'k-msg__body';
                body.appendChild(bubble);
                wrap.appendChild(avatar);
                wrap.appendChild(body);
            }
            log.appendChild(wrap);
            scrollArea.scrollTop = scrollArea.scrollHeight;
            return bubble;
        }

        function ask(question, askOpts) {
            askOpts = askOpts || {};
            if (!question) return Promise.resolve();
            if (!askOpts.skipUserAppend) {
                clearEmpty();
                lastQuestion = question;
                addMessage('user', question);
            } else {
                lastQuestion = question;
                clearEmpty();
            }

            var bubble = addMessage('ai', '', 'k-msg--typing');
            if (form) form.setAttribute('aria-busy', 'true');

            function fail(msg) {
                wrap_fail(bubble, msg);
            }

            function done() {
                if (form) form.removeAttribute('aria-busy');
            }

            return Promise.resolve()
                .then(function () { return source.send(question, askOpts); })
                .then(function (raw) {
                    var _msg = bubble.closest('.k-msg');
                    if (_msg) _msg.classList.remove('k-msg--typing');
                    var result = normalizeResult(raw, question);
                    var ready = (result && result.__needVods)
                        ? fetchVodCards(question).then(function (real) { return real || result.fallback; })
                        : Promise.resolve(result);
                    return ready.then(function (final) {
                        var text = (final && final.text) || aisT('no_content');
                        if (host.closest('[data-k-chat]')) {
                            if ((!final.cards || !final.cards.length) && !final.emptyReason) {
                                final.emptyReason = 'no_match';
                            }
                            if ((!final.text || final.text === '已完成') && (!final.cards || !final.cards.length)) {
                                final.text = emptyAisCopy(final.emptyReason, question).sum;
                            }
                            renderChatAisPayload(bubble, final, question, host, !!(final && final.__streamPersisted));
                            addOps(bubble);
                            return;
                        }
                        return typewriter(bubble, text).then(function () {
                            renderCards(bubble, final, question);
                            addOps(bubble);
                            if (!(final && final.__streamPersisted)) {
                                try { persistRound(question, text, host); } catch (e) {}
                            }
                        });
                    });
                })
                .catch(function (err) {
                    var _msg = bubble.closest('.k-msg');
                    if (_msg) _msg.classList.remove('k-msg--typing');
                    // ：登录门（require_login）挡下的游客——弹登录框，不拿片库兜底冒充 AI 结果
                    if (err && (err.httpStatus === 401 || err.code === 'unauthenticated')) {
                        showLoginGate(bubble);
                        return;
                    }
                    if (err && (err.httpStatus === 404 || String(err.message || '').indexOf('HTTP 404') >= 0)) {
                        // 写给站长的原因只进控制台；访客看到中性提示
                        try { console.info('[kanju ai-chat] /api/ai/responses 404: ai_search.responses_enabled is off, falling back to /api/vods'); } catch (e) {}
                        if (window.kanjuToast) {
                            window.kanjuToast(aisT('toast_ai_unavailable'));
                        }
                    } else if (err && err.message === 'auth_required' && window.kanjuToast) {
                        window.kanjuToast(aisT('toast_login_history'));
                    }
                    return fetchVodCards(question).then(function (payload) {
                        if (!payload || !payload.cards || !payload.cards.length) {
                            fail(String((err && err.message) || err));
                            return;
                        }
                        if (host.closest('[data-k-chat]')) {
                            renderChatAisPayload(bubble, payload, question, host, false);
                            return;
                        }
                        var text = payload.text || aisT('found_n', { n: payload.cards.length });
                        return typewriter(bubble, text).then(function () {
                            renderCards(bubble, payload, question);
                            addOps(bubble);
                        });
                    }).catch(function () {
                        fail(String((err && err.message) || err));
                    });
                })
                .then(done, done);
        }

        /** 需要登录：气泡只写一句提示 + 「登录」按钮，并直接打开登录框 */
        function showLoginGate(bubble) {
            var msgEl = bubble.closest('.k-msg');
            if (msgEl) msgEl.classList.add('k-msg--login');
            bubble.hidden = false;
            bubble.textContent = aisT('login_gate');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'k-msg__retry';
            btn.setAttribute('data-k-ais-login', '');
            btn.textContent = aisT('login_go');
            btn.addEventListener('click', function () {
                if (typeof window.openLoginOverlay === 'function') window.openLoginOverlay('login');
            });
            bubble.appendChild(document.createElement('br'));
            bubble.appendChild(btn);
            try {
                if (typeof window.openLoginOverlay === 'function') window.openLoginOverlay('login');
            } catch (e) { /* ignore */ }
        }

        function wrap_fail(bubble, msg) {
            var _err = bubble.closest('.k-msg');
            if (_err) _err.classList.add('k-msg--error');
            bubble.textContent = aisT('reply_failed', { msg: msg });
            var retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'k-msg__retry';
            retry.textContent = aisT('retry');
            retry.addEventListener('click', function () {
                var msgEl = bubble.closest('.k-msg');
                if (msgEl) msgEl.remove();
                ask(lastQuestion);
            });
            bubble.appendChild(document.createTextNode('\n'));
            bubble.appendChild(retry);
        }

        function addOps(bubble) {
            var body = bubble.parentElement;
            if (!body || body.querySelector('.k-msg__ops')) return;
            var ops = document.createElement('div');
            ops.className = 'k-msg__ops';
            function mkOp(label, onClick) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'k-msg__op';
                b.textContent = label;
                b.addEventListener('click', onClick);
                return b;
            }
            var T = aisT;
            ops.appendChild(mkOp(T('msg_retry'), function () {
                ops.remove();
                var cards = body.querySelector('.k-msg__cards');
                if (cards) cards.remove();
                ask(lastQuestion);
            }));
            var help = mkOp(T('msg_helpful'), function () {
                var on = help.getAttribute('aria-pressed') === 'true';
                help.setAttribute('aria-pressed', on ? 'false' : 'true');
            });
            help.setAttribute('aria-pressed', 'false');
            ops.appendChild(help);
            ops.appendChild(mkOp(T('watch_feedback'), function () {
                if (window.kanjuOverlay) window.kanjuOverlay.open('feedback');
            }));
            ops.appendChild(mkOp(T('rail_share'), function () {
                if (window.kanjuOverlay) window.kanjuOverlay.open('share');
            }));
            body.appendChild(ops);
            appendTurnEndAd(bubble);
            scrollArea.scrollTop = scrollArea.scrollHeight;
        }

        if (form) {
            form.addEventListener('submit', function (e) {
                e.preventDefault();
                var raw = (input && input.value || '');
                var q = raw.trim();
                if (!q) return;
                if (q === '午夜剧场' || /^@午夜剧场\s*/u.test(raw.trimStart())) {
                    window.location.href = '/midnight-theater';
                    return;
                }
                var imgTrig = raw.trimStart().match(/^@(文生图|AI生图|ai生图|生图)\s*/u);
                var skillImg = false;
                if (imgTrig) {
                    skillImg = true;
                    q = raw.trimStart().slice(imgTrig[0].length).trim();
                    if (typeof window.kanjuEnterImageSkill === 'function') window.kanjuEnterImageSkill();
                    else {
                        if (window.kanjuComposer) window.kanjuComposer.skill = 'image';
                        try { localStorage.setItem('k_skill', 'image'); } catch (err) {}
                        host.setAttribute('data-k-chat-skill', 'image');
                    }
                } else if (window.kanjuComposer && window.kanjuComposer.skill === 'image') {
                    /* 只认 composer.skill；勿单独信 data-k-chat-skill（切回综合·智能后残留会误走生图） */
                    skillImg = true;
                }
                if (skillImg && !q) return;
                if (input) {
                    input.value = '';
                    if (typeof window.kanjuAutosizeComposerInput === 'function') {
                        window.kanjuAutosizeComposerInput(input);
                    }
                }
                if (skillImg) {
                    runImageGeneration(host, q);
                    return;
                }
                ask(q);
            });
            /* Enter 发送；Shift+Enter 换行 */
            if (input) {
                input.addEventListener('keydown', function (e) {
                    if (e.key !== 'Enter' || e.shiftKey) return;
                    e.preventDefault();
                    if (typeof form.requestSubmit === 'function') form.requestSubmit();
                    else form.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
                });
                if (typeof window.kanjuAutosizeComposerInput === 'function') {
                    input.addEventListener('input', function () {
                        window.kanjuAutosizeComposerInput(input);
                    });
                    window.kanjuAutosizeComposerInput(input);
                }
            }
        }

        host.querySelectorAll('[data-k-chat-suggest]').forEach(function (el) {
            el.addEventListener('click', function (e) {
                e.preventDefault();
                var q = el.textContent.trim();
                if (input) input.value = '';
                ask(q);
            });
        });

        var newBtn = host.querySelector('[data-k-chat-new]');
        if (newBtn) {
            newBtn.addEventListener('click', function () {
                if (host.getAttribute('data-k-session-id')) {
                    window.location.href = '/ai-chat';
                    return;
                }
                var title = input ? (input.getAttribute('placeholder') || '') : '';
                var chips = Array.prototype.map.call(
                    host.querySelectorAll('[data-k-chat-suggest]'),
                    function (a) { return a.textContent.trim(); }
                );
                if (!chips.length && host._kSuggestCache) chips = host._kSuggestCache.slice();
                if (!chips.length) chips = ['兰香如故', '无可替代', '沧元图'];
                host._kSuggestCache = chips.slice();
                var chipHtml = chips.map(function (t) {
                    return '<a href="#" data-k-chat-suggest>' + t + '</a>';
                }).join('');
                log.innerHTML = '<div class="k-chat__empty" data-k-chat-empty>' +
                    '<p class="k-chat__empty-title">' + title + '</p>' +
                    '<div class="k-chips k-chips--center">' + chipHtml + '</div></div>';
                log.querySelectorAll('[data-k-chat-suggest]').forEach(function (el) {
                    el.addEventListener('click', function (e) {
                        e.preventDefault();
                        var q = el.textContent.trim();
                        if (input) input.value = '';
                        ask(q);
                    });
                });
            });
            host._kSuggestCache = Array.prototype.map.call(
                host.querySelectorAll('[data-k-chat-suggest]'),
                function (a) { return a.textContent.trim(); }
            );
        }

        var chatApi = {
            ask: ask,
            askImage: function (prompt) {
                return runImageGeneration(host, String(prompt || '').trim());
            },
            setSource: function (s) { source = s; return chatApi; },
            renderReply: function (text) {
                clearEmpty();
                var b = addMessage('ai', '');
                return typewriter(b, text);
            },
            host: host,
            demoCatalog: demoCatalog,
            fetchVodCards: fetchVodCards,
        };
        maybeBootChatSearch(chatApi, host);
        return chatApi;
    }


    /** AI 搜 ⓘ 详情侧栏（字段缺则空态；立即播放 → /play） */
    function resolveAisRowPic(row) {
        if (!row) return '';
        var pic = String(row.getAttribute('data-pic') || '').trim();
        if (pic) return pic;
        var img = row.querySelector('.k-ais__poster img');
        if (img) {
            var s = String(img.getAttribute('src') || img.currentSrc || img.src || '').trim();
            if (s && s.indexOf('data:') !== 0) return s;
        }
        // 动态卡偶发 data-pic 未写：从背景/懒加载属性兜底
        var poster = row.querySelector('.k-ais__poster');
        if (poster) {
            var ds = String(poster.getAttribute('data-src') || poster.getAttribute('href') || '').trim();
            if (ds && /\.(jpg|jpeg|png|webp|gif|svg)(\?|$)/i.test(ds)) return ds;
        }
        return '';
    }

    function resolveAisUiRoot(scope) {
        var s = scope && scope.nodeType === 1 ? scope : document;
        var selectors = [
            '[data-k-ais-page]',
            '.k-ais--chat[data-k-chat]',
            '[data-k-chat][data-k-session-id]',
            '[data-k-chat]'
        ];
        function hasAisChrome(el) {
            return !!(el && el.querySelector && el.querySelector(
                '[data-k-ais-drawer], [data-k-ais-pip-root], [data-k-ais-fmore-root]'
            ));
        }
        function matchesSel(el, sel) {
            try { return !!(el && el.matches && el.matches(sel)); } catch (e) { return false; }
        }
        /* querySelector 不含自身；hydrate / renderCards 常传入 [data-k-chat] 根节点 */
        if (s !== document) {
            for (var si = 0; si < selectors.length; si++) {
                if (matchesSel(s, selectors[si]) && hasAisChrome(s)) return s;
            }
            var up = s.closest && s.closest('[data-k-ais-page], .k-ais--chat[data-k-chat], [data-k-chat]');
            if (up && hasAisChrome(up)) return up;
        }
        var doc = document;
        for (var i = 0; i < selectors.length; i++) {
            var hit = (s === document ? doc : s).querySelector(selectors[i]);
            if (hit && hasAisChrome(hit)) return hit;
        }
        for (var j = 0; j < selectors.length; j++) {
            var hit2 = (s === document ? doc : s).querySelector(selectors[j]);
            if (hit2) return hit2;
        }
        return null;
    }

    function initAiSearchDrawer(root) {
        var scope = root || document;
        var page = resolveAisUiRoot(scope);
        if (!page) return;
        var drawer = page.querySelector('[data-k-ais-drawer]');
        if (!drawer) return;

        if (drawer.getAttribute('data-k-ais-d-bound') !== '1') {
            drawer.setAttribute('data-k-ais-d-bound', '1');
            drawer.querySelectorAll('[data-k-ais-drawer-close]').forEach(function (el) {
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    closeAiDrawer(drawer);
                });
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !drawer.hidden) closeAiDrawer(drawer);
            });
            page.addEventListener('click', function (e) {
                var btn = e.target && e.target.closest && e.target.closest('[data-k-ais-info]');
                if (!btn || !page.contains(btn)) return;
                e.preventDefault();
                e.stopPropagation();
                var row = btn.closest('[data-k-ais-row]') || btn.closest('.k-ais__row');
                if (row) openAiDrawer(drawer, row);
            }, true);
        }

        page.querySelectorAll('[data-k-ais-info]:not([data-k-ais-i-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-ais-i-bound', '1');
        });
    }

    function closeAiDrawer(drawer) {
        if (!drawer) return;
        drawer.hidden = true;
        drawer.classList.remove('is-open');
        document.documentElement.removeAttribute('data-k-ais-drawer-open');
    }

    function openAiDrawer(drawer, row) {
        var playHref = resolveAisPlayHref(row);
        var vodId = aisRowVodId(row, 0, playHref);
        applyAiDrawerVodDetail(drawer, {
            id: vodId,
            name: row.getAttribute('data-title') || ((row.querySelector('h3 a') || {}).textContent || aisT('detail')),
            area: row.getAttribute('data-area') || '',
            year: row.getAttribute('data-k-year') || row.getAttribute('data-year') || '',
            remarks: row.getAttribute('data-remarks') || row.getAttribute('data-badge') || '',
            pic: resolveAisRowPic(row),
            tags: (row.getAttribute('data-tags') || '').split('|').filter(Boolean),
        }, row, playHref);

        drawer.hidden = false;
        drawer.classList.add('is-open');
        document.documentElement.setAttribute('data-k-ais-drawer-open', '1');

        if (vodId > 0) {
            var gen = ++_aisDrawerFetchGen;
            fetch('/api/vods/' + encodeURIComponent(vodId), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (json) {
                    if (gen !== _aisDrawerFetchGen) return;
                    if (!drawer.classList.contains('is-open')) return;
                    var d = json && json.data;
                    if (!d) return;
                    applyAiDrawerVodDetail(drawer, d, row, playHref);
                })
                .catch(function () { /* 保留行内占位数据 */ });
        }
    }


    /** AI 搜小窗播放：点海报/片名打开浮层；播放详情进 /play；控件为本地 mock 壳 */
    /* ── AI 搜「换个方式」三卡 + 本地评价 ── */
    function initAiSearchAlt(root) {
        var scope = root || document;
        var page = resolveAisUiRoot(scope) || scope;
        page.querySelectorAll('[data-k-ais-alt-ai]:not([data-k-ais-alt-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-ais-alt-bound', '1');
            btn.addEventListener('click', function (e) {
                e.preventDefault();
                var input = document.querySelector('.k-ais__composer .k-composer__input, [data-k-composer] .k-composer__input');
                if (input) {
                    try { input.focus(); input.select(); } catch (err) {}
                    try { input.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); } catch (err2) {}
                }
            });
        });
        page.querySelectorAll('[data-k-ais-rate="helpful"]:not([data-k-ais-rate-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-ais-rate-bound', '1');
            btn.addEventListener('click', function () {
                btn.classList.add('is-on');
                if (window.kanjuToast) window.kanjuToast(aisT('msg_helpful'));
            });
        });
        // 问题反馈 / 分享走 data-k-open（overlay.js 既有），此处仅补无 open 时的本地 toast
        page.querySelectorAll('[data-k-ais-rate="feedback"]:not([data-k-ais-rate-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-ais-rate-bound', '1');
            btn.addEventListener('click', function () {
                if (!window.kanjuOverlay && window.kanjuToast) {
                    window.kanjuToast(aisT('toast_feedback_ok'));
                }
            });
        });
        page.querySelectorAll('[data-k-ais-rate="share"]:not([data-k-ais-rate-bound])').forEach(function (btn) {
            btn.setAttribute('data-k-ais-rate-bound', '1');
            btn.addEventListener('click', function () {
                if (window.kanjuOverlay) return; // overlay 会开分享
                var url = location.href;
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    navigator.clipboard.writeText(url).then(function () {
                        if (window.kanjuToast) window.kanjuToast(aisT('share_link_ok'));
                    }).catch(function () {
                        if (window.kanjuToast) window.kanjuToast(url);
                    });
                } else if (window.kanjuToast) {
                    window.kanjuToast(url);
                }
            });
        });
    }

    /* ── AI 搜「查看更多」两层 chips（维度 → 值） ── */
    function initAiSearchFmore(root) {
        var scope = root || document;
        var page = resolveAisUiRoot(scope);
        if (!page) return;
        var pop = page.querySelector('[data-k-ais-fmore-root]');
        if (!pop) return;

        if (pop.getAttribute('data-k-ais-fmore-bound') !== '1') {
            pop.setAttribute('data-k-ais-fmore-bound', '1');
            pop.querySelectorAll('[data-k-ais-fmore-close]').forEach(function (el) {
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    closeAisFmore(pop);
                });
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !pop.hidden) closeAisFmore(pop);
            });
            var dims = pop.querySelector('[data-k-ais-fmore-dims]');
            if (dims) {
                dims.addEventListener('click', function (e) {
                    var btn = e.target.closest && e.target.closest('[data-k-ais-fmore-dim]');
                    if (!btn || !dims.contains(btn)) return;
                    e.preventDefault();
                    var dim = btn.getAttribute('data-k-ais-fmore-dim') || 'all';
                    dims.querySelectorAll('[data-k-ais-fmore-dim]').forEach(function (b) {
                        var on = b === btn;
                        b.classList.toggle('is-active', on);
                        b.setAttribute('aria-selected', on ? 'true' : 'false');
                    });
                    renderAisFmoreVals(page, pop, dim);
                });
            }
            var vals = pop.querySelector('[data-k-ais-fmore-vals]');
            if (vals) {
                vals.addEventListener('click', function (e) {
                    var btn = e.target.closest && e.target.closest('[data-k-ais-fmore-val]');
                    if (!btn || !vals.contains(btn)) return;
                    e.preventDefault();
                    var dim = btn.getAttribute('data-dim') || 'all';
                    var val = btn.getAttribute('data-k-ais-fmore-val') || '';
                    applyAisFmoreFilter(page, dim, val, btn.textContent);
                    vals.querySelectorAll('[data-k-ais-fmore-val]').forEach(function (b) {
                        b.classList.toggle('is-active', b === btn);
                    });
                    closeAisFmore(pop);
                });
            }
        }

        page.querySelectorAll('[data-k-ais-fmore-open]:not([data-k-ais-fmore-open-bound])').forEach(function (el) {
            el.setAttribute('data-k-ais-fmore-open-bound', '1');
            el.addEventListener('click', function (e) {
                e.preventDefault();
                e.stopPropagation();
                openAisFmore(page, pop);
            });
        });
    }

    function openAisFmore(page, pop) {
        pop.hidden = false;
        document.documentElement.setAttribute('data-k-ais-fmore-open', '1');
        var dims = pop.querySelector('[data-k-ais-fmore-dims]');
        var active = (dims && dims.querySelector('[data-k-ais-fmore-dim].is-active')) || (dims && dims.querySelector('[data-k-ais-fmore-dim]'));
        var dim = active ? (active.getAttribute('data-k-ais-fmore-dim') || 'all') : 'all';
        renderAisFmoreVals(page, pop, dim);
    }

    function closeAisFmore(pop) {
        if (!pop) return;
        pop.hidden = true;
        document.documentElement.removeAttribute('data-k-ais-fmore-open');
    }

    function aisCollectFacet(page, kind) {
        var rows = page.querySelectorAll('[data-k-ais-rows] .k-ais__row');
        var map = {};
        rows.forEach(function (row) {
            var raw = '';
            if (kind === 'type') raw = row.getAttribute('data-k-type-root') || '';
            else if (kind === 'year') raw = row.getAttribute('data-k-year') || '';
            else if (kind === 'area') raw = row.getAttribute('data-area') || '';
            String(raw).split(/[,/|，、\s]+/).forEach(function (p) {
                p = String(p || '').trim();
                if (!p || p === '0') return;
                map[p] = (map[p] || 0) + 1;
            });
        });
        return Object.keys(map).sort(function (a, b) {
            if (kind === 'year') return (parseInt(b, 10) || 0) - (parseInt(a, 10) || 0);
            return map[b] - map[a] || a.localeCompare(b, 'zh');
        }).map(function (k) { return { label: k, n: map[k], value: k }; });
    }

    function renderAisFmoreVals(page, pop, dim) {
        var host = pop.querySelector('[data-k-ais-fmore-vals]');
        if (!host) return;
        host.innerHTML = '';
        var items = [];
        if (dim === 'all' || dim === 'recommend') {
            items = [{ label: dim === 'recommend' ? aisT('recommend') : aisT('all'), n: page.querySelectorAll('[data-k-ais-rows] .k-ais__row').length, value: dim === 'recommend' ? 'all' : 'all' }];
        } else if (dim === 'type') {
            items = aisCollectFacet(page, 'type');
        } else if (dim === 'year') {
            items = aisCollectFacet(page, 'year');
        } else if (dim === 'area') {
            items = aisCollectFacet(page, 'area');
        }
        if (!items.length) {
            var empty = document.createElement('span');
            empty.className = 'k-ais-fmore__chip';
            empty.textContent = aisT('no_options');
            empty.disabled = true;
            host.appendChild(empty);
            return;
        }
        items.forEach(function (it, idx) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'k-ais-fmore__chip' + (idx === 0 && (dim === 'all' || dim === 'recommend') ? ' is-active' : '');
            b.setAttribute('data-k-ais-fmore-val', it.value);
            b.setAttribute('data-dim', dim);
            b.innerHTML = escapeHtml(it.label) + (it.n ? ('<i>' + escapeHtml(String(it.n)) + '</i>') : '');
            host.appendChild(b);
        });
    }

    function applyAisFmoreFilter(page, dim, val, labelText) {
        var card = page.querySelector('[data-k-ais-card]');
        var rowsHost = page.querySelector('[data-k-ais-rows]');
        if (!rowsHost) return;
        var rows = Array.prototype.slice.call(rowsHost.querySelectorAll('.k-ais__row'));
        var visible = [];
        rows.forEach(function (row) {
            var show = true;
            if (dim === 'type') {
                show = (row.getAttribute('data-k-type-root') || '') === val;
            } else if (dim === 'year') {
                show = String(row.getAttribute('data-k-year') || '') === String(val);
            } else if (dim === 'area') {
                var area = row.getAttribute('data-area') || '';
                show = area.indexOf(val) >= 0;
            } else {
                show = true; // all / recommend
            }
            row.hidden = !show;
            if (show) visible.push(row);
        });
        if (dim === 'recommend' || dim === 'all') {
            visible.sort(function (a, b) {
                return (parseInt(a.getAttribute('data-k-ord') || '0', 10) || 0)
                    - (parseInt(b.getAttribute('data-k-ord') || '0', 10) || 0);
            });
        }
        visible.forEach(function (row) { rowsHost.appendChild(row); });

        var subLabel = page.querySelector('[data-k-ais-sub-label]');
        var subCount = page.querySelector('[data-k-ais-sub-count]');
        var nice = (labelText || val || aisT('recommend')).replace(/\d+$/, '').trim() || val;
        if (subLabel) subLabel.textContent = nice;
        if (subCount) subCount.textContent = aisT('sub_count', { n: visible.length });

        // 同步顶栏 chips 高亮（能对上的）
        var nav = page.querySelector('[data-k-ais-filters]');
        if (nav) {
            var key = (dim === 'type') ? val : (dim === 'all' || dim === 'recommend' ? 'all' : '');
            nav.querySelectorAll('[data-k-ais-filter]').forEach(function (b) {
                var on = key && (b.getAttribute('data-k-ais-filter') === key);
                b.classList.toggle('is-active', !!on);
                if (on) b.setAttribute('aria-current', 'true');
                else b.removeAttribute('aria-current');
            });
        }
        void card;
    }

    /* ── AI 搜小窗：同源 ArtPlayer（拉 play 页 player_aaaa） ── */
    var PIP_ASSET = '/theme/kanju/asset';
    var _pipLibsPromise = null;

    function pipEnsureCss(href) {
        if (document.querySelector('link[data-k-ais-pip-css="' + href + '"]')) return;
        var link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        link.setAttribute('data-k-ais-pip-css', href);
        document.head.appendChild(link);
    }

    function pipLoadScript(src) {
        return new Promise(function (resolve, reject) {
            var existed = document.querySelector('script[data-k-ais-pip-src="' + src + '"]');
            if (existed) {
                if (existed.getAttribute('data-loaded') === '1') return resolve();
                existed.addEventListener('load', function () { resolve(); });
                existed.addEventListener('error', function () { reject(new Error('load fail ' + src)); });
                return;
            }
            var s = document.createElement('script');
            s.src = src;
            s.async = true;
            s.setAttribute('data-k-ais-pip-src', src);
            s.onload = function () { s.setAttribute('data-loaded', '1'); resolve(); };
            s.onerror = function () { reject(new Error('load fail ' + src)); };
            document.head.appendChild(s);
        });
    }

    function pipEnsureLibs() {
        if (window.Artplayer && window.Hls) return Promise.resolve();
        if (_pipLibsPromise) return _pipLibsPromise;
        pipEnsureCss(PIP_ASSET + '/css/player-art.css');
        _pipLibsPromise = pipLoadScript(PIP_ASSET + '/js/vendor/hls.min.js')
            .then(function () { return pipLoadScript(PIP_ASSET + '/js/vendor/artplayer.js'); })
            .catch(function (e) {
                _pipLibsPromise = null;
                throw e;
            });
        return _pipLibsPromise;
    }

    function pipMacUnescape(s) {
        return String(s)
            .replace(/%u([0-9A-Fa-f]{4})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); })
            .replace(/%([0-9A-Fa-f]{2})/g, function (_, h) { return String.fromCharCode(parseInt(h, 16)); });
    }

    function pipDecodePlayUrl(url, mode) {
        if (!url) return '';
        var m = Number(mode) || 0;
        try {
            if (m === 1) return pipMacUnescape(url);
            if (m === 2) return pipMacUnescape(atob(url));
        } catch (e) {}
        return url;
    }

    function pipParseBaseFor(aaaa, config) {
        var list = (config && config.player_list) || {};
        var row = list[aaaa.from] || {};
        if (String(row.ps || '0') === '1' && row.parse) return String(row.parse);
        return null;
    }

    function pipResolveViaParse(parseBase, url) {
        if (!parseBase) return Promise.resolve(url);
        var target = parseBase + encodeURIComponent(url);
        return fetch(target, { credentials: 'omit' })
            .then(function (r) { return r.json(); })
            .then(function (j) { return (j && (j.url || j.data)) || url; })
            .catch(function () { return url; });
    }

    function pipAttrFromHtml(html, name) {
        var re1 = new RegExp(name + "='([^']*)'");
        var re2 = new RegExp(name + '="([^"]*)"');
        var m = html.match(re1) || html.match(re2);
        if (m) {
            var raw = m[1]
                .replace(/&quot;/g, '"')
                .replace(/&#039;/g, "'")
                .replace(/&amp;/g, '&')
                .replace(/&#x2F;/gi, '/')
                .replace(/&#(\d+);/g, function (_, n) { return String.fromCharCode(parseInt(n, 10)); });
            try { return JSON.parse(raw); } catch (e) { /* fall through */ }
        }
        try {
            var doc = new DOMParser().parseFromString(html, 'text/html');
            var el = doc.querySelector('[' + name + ']');
            if (!el) return null;
            var attr = el.getAttribute(name);
            if (!attr) return null;
            return JSON.parse(attr);
        } catch (e2) {
            return null;
        }
    }

    function pipHtmxUrl(href) {
        if (typeof window !== 'undefined' && typeof window.__kanjuHtmxUrl === 'function') {
            return window.__kanjuHtmxUrl(href);
        }
        try {
            var u = new URL(href, location.href);
            if (u.origin !== location.origin) return href;
            u.searchParams.set('_khtmx', '1');
            return u.pathname + u.search;
        } catch (e) {
            return href + (href.indexOf('?') >= 0 ? '&' : '?') + '_khtmx=1';
        }
    }

    function pipFetchPlayPayload(href) {
        if (!href || href === '#') return Promise.reject(new Error('no href'));
        return fetch(pipHtmxUrl(href), {
            credentials: 'same-origin',
            headers: {
                'HX-Request': 'true',
                'HX-Target': 'app-main',
                'Accept': 'text/html',
            },
        }).then(function (r) {
            if (!r.ok) throw new Error('play fetch ' + r.status);
            return r.text();
        }).then(function (html) {
            var aaaa = pipAttrFromHtml(html, 'data-k-player-aaaa');
            var config = pipAttrFromHtml(html, 'data-k-parse-config') || {};
            if (!aaaa || !aaaa.url) throw new Error('no player_aaaa');
            return { aaaa: aaaa, config: config };
        });
    }

    function pipBuildMeta(row) {
        var meta = String(row.getAttribute('data-meta') || '').trim();
        var remarks = String(row.getAttribute('data-remarks') || '').trim();
        var badge = String(row.getAttribute('data-badge') || '').trim();
        var ep = remarks || badge;
        var parts = [];
        function push(p) {
            if (!p) return;
            for (var i = 0; i < parts.length; i++) {
                if (parts[i] === p || parts[i].indexOf(p) >= 0 || p.indexOf(parts[i]) >= 0) return;
            }
            parts.push(p);
        }
        push(meta);
        push(ep);
        return parts.join(' · ') || aisT('feature');
    }

    function pipSetLoading(pip, text, show) {
        var el = pip.querySelector('[data-k-ais-pip-loading]');
        if (!el) return;
        if (text != null) el.textContent = text;
        el.hidden = !show;
    }

    function destroyAiPipPlayer(pip) {
        if (!pip) return;
        var art = pip.__kArt;
        if (art && art.destroy) {
            try { art.destroy(false); } catch (e) {}
        }
        pip.__kArt = null;
        var mount = pip.querySelector('[data-k-ais-pip-mount]');
        if (mount) mount.innerHTML = '';
        var apt = pip.querySelector('[data-k-ais-pip-apt]');
        if (apt) apt.hidden = true;
    }

    function createAiPipArt(pip, url) {
        var mount = pip.querySelector('[data-k-ais-pip-mount]');
        var apt = pip.querySelector('[data-k-ais-pip-apt]');
        if (!mount || !window.Artplayer) throw new Error('Artplayer missing');
        destroyAiPipPlayer(pip);
        mount.innerHTML = '';
        if (apt) apt.hidden = false;
        pipSetLoading(pip, '', false);

        // 与 player.js 同源：ArtPlayer + 全局 Hls 自动吃 m3u8
        var options = {
            container: mount,
            url: url,
            autoplay: true,
            theme: '#16e09d',
            volume: 0.8,
            /* 与小窗播放器同口径：没有 settings 项，空设置面板不如隐藏（见 player.js） */
            setting: false,
            // 小窗内禁用网页全屏，避免 H5 把播放器撑成整屏
            fullscreen: true,
            fullscreenWeb: false,
            pip: false,
            moreVideoAttr: { crossOrigin: 'anonymous' },
        };
        var inst = new window.Artplayer(options);
        pip.__kArt = inst;
        return inst;
    }

    function startAiPipPlayback(pip, href) {
        pipSetLoading(pip, aisT('pip_loading'), true);
        var apt = pip.querySelector('[data-k-ais-pip-apt]');
        if (apt) apt.hidden = true;
        var token = (pip.__kPipToken = (pip.__kPipToken || 0) + 1);

        return pipEnsureLibs()
            .then(function () {
                if (token !== pip.__kPipToken) return null;
                pipSetLoading(pip, aisT('pip_fetching'), true);
                return pipFetchPlayPayload(href);
            })
            .then(function (payload) {
                if (!payload || token !== pip.__kPipToken) return null;
                var aaaa = payload.aaaa;
                var config = payload.config;
                var raw = pipDecodePlayUrl(aaaa.url, aaaa.encrypt);
                var parseBase = pipParseBaseFor(aaaa, config);
                var next = parseBase ? pipResolveViaParse(parseBase, raw) : Promise.resolve(raw);
                return next.then(function (real) {
                    if (token !== pip.__kPipToken) return null;
                    if (!real) throw new Error('empty url');
                    createAiPipArt(pip, real);
                    return real;
                });
            })
            .catch(function (err) {
                if (token !== pip.__kPipToken) return;
                console.warn('[ais-pip]', err);
                pipSetLoading(pip, aisT('pip_unavailable'), true);
                var apt0 = pip.querySelector('[data-k-ais-pip-apt]');
                if (apt0) apt0.hidden = true;
            });
    }

    function initAiSearchPip(root) {
        var scope = root || document;
        var page = resolveAisUiRoot(scope);
        if (!page) return;
        var pip = page.querySelector('[data-k-ais-pip-root]');
        if (!pip) return;

        if (pip.getAttribute('data-k-ais-pip-bound') !== '1') {
            pip.setAttribute('data-k-ais-pip-bound', '1');

            pip.querySelectorAll('[data-k-ais-pip-close]').forEach(function (el) {
                el.addEventListener('click', function (e) {
                    e.preventDefault();
                    closeAiPip(pip);
                });
            });
            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape' && !pip.hidden) closeAiPip(pip);
            });

            // capture：抢在 hx-boost 之前拦截海报/片名
            page.addEventListener('click', function (e) {
                var el = e.target && e.target.closest && e.target.closest('[data-k-ais-pip]');
                if (!el || !page.contains(el)) return;
                e.preventDefault();
                e.stopPropagation();
                if (typeof e.stopImmediatePropagation === 'function') e.stopImmediatePropagation();
                var row = el.closest('[data-k-ais-row]') || el.closest('.k-ais__row');
                if (!row) return;
                openAiPip(pip, row);
            }, true);
        }

        page.querySelectorAll('[data-k-ais-pip]').forEach(function (el) {
            el.setAttribute('data-k-ais-pip-click', '1');
            el.setAttribute('hx-boost', 'false');
        });
    }

    function closeAiPip(pip) {
        if (!pip) return;
        pip.__kPipToken = (pip.__kPipToken || 0) + 1;
        destroyAiPipPlayer(pip);
        pip.hidden = true;
        pip.classList.remove('is-open');
        document.documentElement.removeAttribute('data-k-ais-pip-open');
        pipSetLoading(pip, aisT('pip_loading'), true);
    }

    function openAiPip(pip, row) {
        var title = row.getAttribute('data-title') || ((row.querySelector('h3 a') || {}).textContent || aisT('play'));
        var href = resolveAisPlayHref(row);
        if (href && href !== '#') row.setAttribute('data-href', href);
        var elTitle = pip.querySelector('[data-k-ais-pip-title]');
        var elMeta = pip.querySelector('[data-k-ais-pip-meta]');
        var elDetail = pip.querySelector('[data-k-ais-pip-detail]');
        var elSkip = pip.querySelector('[data-k-ais-pip-skip]');

        if (elTitle) elTitle.textContent = String(title).trim();
        if (elMeta) elMeta.textContent = pipBuildMeta(row);
        if (elDetail) elDetail.href = href;
        if (elSkip) elSkip.hidden = false;

        destroyAiPipPlayer(pip);
        pip.hidden = false;
        pip.classList.add('is-open');
        document.documentElement.setAttribute('data-k-ais-pip-open', '1');
        if (!href || href === '#') {
            pipSetLoading(pip, aisT('pip_unavailable'), true);
            return;
        }
        startAiPipPlayback(pip, href);
    }


    /** 兼容旧入口：统一建会话进 /ai-chat/:id */
    function runAisSearch(question, opts) {
        var q = String(question || '').trim();
        if (!q) return false;
        if (typeof window.kanjuStartAiSession === 'function') {
            window.kanjuStartAiSession(q, opts || {});
            return true;
        }
        window.location.href = buildAiChatWdUrl(q, opts);
        return true;
    }

    function aisPayloadFromStoredMessage(msg, question) {
        var p = msg && msg.payload;
        if (p && Array.isArray(p.movies) && p.movies.length) {
            var coreCards = coreMoviesToCards(p.movies);
            if (coreCards && coreCards.length) {
                return {
                    text: msg.content || '',
                    cards: coreCards,
                    filters: [{ label: aisT('recommend'), n: coreCards.length, on: true }],
                    demo: false,
                    total: coreCards.length,
                    question: question || ''
                };
            }
        }
        if (p && p.type === 'ai_search_results' && p.result) {
            var items = p.result.items || [];
            var cards = streamResultToCards({ items: items });
            if (cards && cards.length) {
                return {
                    text: msg.content || p.result.summary || '',
                    cards: cards,
                    filters: [{ label: aisT('recommend'), n: cards.length, on: true }],
                    demo: false,
                    total: cards.length,
                    question: question || ''
                };
            }
        }
        var content = String((msg && msg.content) || '').trim();
        var emptyReason = (p && p.empty_reason) ? String(p.empty_reason) : null;
        var looksEmpty = !!(emptyReason || !content || content === '已完成' ||
            (p && (p.result_count === 0 || (Array.isArray(p.movies) && !p.movies.length && p.empty_reason))));
        if (looksEmpty) {
            var reason = emptyReason || 'no_match';
            var copy = emptyAisCopy(reason, question);
            return {
                text: (!content || content === '已完成') ? copy.sum : content,
                cards: [],
                emptyReason: reason,
                demo: false,
                total: 0,
                question: question || '',
                __emptyUi: true
            };
        }
        return { text: content, cards: null };
    }

    function appendHydratedMessage(logEl, msg, question, host) {
        var role = (msg.role === 'user') ? 'user' : 'ai';
        if (role === 'user') {
            var wrapU = document.createElement('div');
            wrapU.className = 'k-msg k-msg--user';
            var b = document.createElement('div');
            b.className = 'k-msg__bubble';
            b.setAttribute('data-k-msg-text', '');
            b.textContent = msg.content || '';
            wrapU.appendChild(b);
            logEl.appendChild(wrapU);
            return msg.content || '';
        }
        var images = (msg.payload && Array.isArray(msg.payload.images)) ? msg.payload.images : [];
        if (images.length) {
            var wrapImg = document.createElement('div');
            wrapImg.className = 'k-msg k-msg--ai k-ais__turn k-msg--img';
            wrapImg.innerHTML =
                '<span class="k-msg__avatar k-msg__avatar--tv" aria-hidden="true">' +
                '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="m17 2-5 5-5-5"/><rect width="20" height="15" x="2" y="7" rx="2"/></svg>' +
                '</span><div class="k-msg__body">' +
                '<p class="k-ais__status"><span class="k-ais__state-phrase">' +
                '<span class="k-ais__state">' + escapeHtml(imgT('img_ready_main', '挑好了')) + '</span>' +
                '<span class="k-ais__state-sub">' + escapeHtml(imgT('img_ready_sub', '生成入口已准备')) + '</span></span></p>' +
                '<div class="k-msg__bubble" hidden></div></div>';
            var bodyImg = wrapImg.querySelector('.k-msg__body');
            logEl.appendChild(wrapImg);
            images.forEach(function (task) {
                if (!task || typeof task !== 'object') return;
                bodyImg.insertAdjacentHTML('beforeend', imgCardHtml(task));
                var card = bodyImg.querySelector('[data-k-img-card]:last-of-type');
                if (!card) return;
                paintImgCard(card, task);
                if (task.id && (task.status === 'queued' || task.status === 'running')) {
                    pollImgTask(card, task.id, 0);
                }
            });
            if (question) bodyImg.insertAdjacentHTML('beforeend', imgAltHtml(question));
            initAiSearchAlt(host);
            return question;
        }
        var payload = aisPayloadFromStoredMessage(msg, question);
        var wrap = document.createElement('div');
        wrap.className = 'k-msg k-msg--ai';
        var av = document.createElement('span');
        av.className = 'k-msg__avatar k-msg__avatar--tv';
        av.setAttribute('aria-hidden', 'true');
        av.innerHTML = '<svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m17 2-5 5-5-5"/><rect width="20" height="15" x="2" y="7" rx="2"/></svg>';
        var body = document.createElement('div');
        body.className = 'k-msg__body';
        var bb = document.createElement('div');
        bb.className = 'k-msg__bubble';
        body.appendChild(bb);
        wrap.appendChild(av);
        wrap.appendChild(body);
        logEl.appendChild(wrap);
        var useAis = host && ((payload.cards && payload.cards.length) || payload.__emptyUi);
        if (useAis) {
            renderChatAisPayload(bb, payload, question, host, true);
        } else {
            bb.textContent = payload.text || '';
        }
        return question;
    }

    function logNeedsSessionHydrate(log) {
        if (!log) return true;
        if (log.querySelector('.k-msg--typing')) return false;
        if (log.getAttribute('data-k-session-hydrated') === '1') return false;
        var msgNodes = log.querySelectorAll('.k-msg');
        if (!msgNodes.length) return true;
        if (!log.querySelector('.k-msg__cards, .k-ais__rows, [data-k-img-card]')) {
            return true;
        }
        return false;
    }

    function lastMsgByRole(list, roles) {
        for (var j = list.length - 1; j >= 0; j--) {
            if (roles.indexOf(list[j].role) !== -1) return list[j];
        }
        return null;
    }

    function hasSearchPayload(msg) {
        return !!(msg && msg.payload && msg.payload.type === 'ai_search_results');
    }

    /** 修 normalizeResult 丢 __streamPersisted 前已落库的重复 user/assistant（展示层折叠，不改库）。 */
    function dedupeSessionMessages(msgs) {
        if (!Array.isArray(msgs) || !msgs.length) return [];
        var out = [];
        var i = 0;
        while (i < msgs.length) {
            var m = msgs[i];
            if (!m) { i++; continue; }
            var role = m.role;
            if (role === 'user') {
                var lastU = lastMsgByRole(out, ['user']);
                if (lastU && String(lastU.content || '') === String(m.content || '')) {
                    i++;
                    if (i < msgs.length && (msgs[i].role === 'assistant' || msgs[i].role === 'ai')) {
                        var nxt = msgs[i];
                        var lastA = lastMsgByRole(out, ['assistant', 'ai']);
                        if (lastA && hasSearchPayload(lastA) && !hasSearchPayload(nxt)) {
                            i++;
                            continue;
                        }
                    }
                    continue;
                }
                out.push(m);
                i++;
                continue;
            }
            if ((role === 'assistant' || role === 'ai') && out.length) {
                var prev = out[out.length - 1];
                if ((prev.role === 'assistant' || prev.role === 'ai') && hasSearchPayload(prev) && !hasSearchPayload(m)) {
                    i++;
                    continue;
                }
            }
            out.push(m);
            i++;
        }
        return out;
    }

    /** 会话页：SSR 缺 client_id / 仅纯文本时，用 API 拉全量消息并还原片单卡。 */
    function hydrateSessionFromApi(root) {
        var scope = root || document;
        var path = (location.pathname || '').replace(/\/+$/, '');
        var m = path.match(/\/ai-chat\/(thr_[0-9a-f]{24}|\d+)$/i);
        if (!m) return;
        var sid = m[1];
        var ended = scope.querySelector('.k-ses');
        var chat = scope.querySelector('[data-k-chat][data-k-session-id="' + sid + '"]') ||
            scope.querySelector('[data-k-chat]');
        var log = chat && chat.querySelector('[data-k-chat-log]');
        if (chat && chat.getAttribute('data-k-session-hydrated') === '1') return;
        /* 首屏 autoboot 流式进行中：勿用 API 重绘打断；刷新后 autoboot=0 仍须 hydrate 片单 */
        if (chat && chat.getAttribute('data-k-chat-autoboot') === '1' &&
            chat.getAttribute('data-k-chat-boot') === '1') return;
        if (!ended && chat && chatLogHasAiReply(log) && !logNeedsSessionHydrate(log)) return;
        waitForSessBearer().then(function () {
            if (!sessCanPersist()) return;
            if (hydrateSessionFromApi._busy) return;
            var chatNow = scope.querySelector('[data-k-chat][data-k-session-id="' + sid + '"]') ||
                scope.querySelector('[data-k-chat]');
            if (chatNow && chatNow.getAttribute('data-k-session-hydrated') === '1') return;
            hydrateSessionFromApi._busy = true;
            var runId = (hydrateSessionFromApi._runId || 0) + 1;
            hydrateSessionFromApi._runId = runId;
            return sessFetch(THREADS_API + '/' + encodeURIComponent(sid)).then(function (data) {
                return { runId: runId, data: data };
            });
        }).then(function (pack) {
            if (!pack || pack.runId !== hydrateSessionFromApi._runId) return;
            var data = pack.data;
            if (!data || !data.id) return;
            var msgs = dedupeSessionMessages(Array.isArray(data.messages) ? data.messages : []);
            var title = data.title || ('#' + sid);
            var host = document.querySelector('#app-main');
            if (!host) return;
            var existing = host.querySelector('[data-k-chat]');
            if (!existing && ended) {
                location.reload();
                return;
            }
            if (!existing) return;
            if (existing.getAttribute('data-k-session-hydrated') === '1') return;
            var brand = existing.querySelector('.k-chat__brand, .k-page__bar-title');
            if (brand) brand.textContent = title;
            existing.setAttribute('data-k-session-id', String(data.id));
            window.__kanjuAiSessionId = String(data.id);
            var logEl = existing.querySelector('[data-k-chat-log]');
            if (!logEl) return;
            logEl.innerHTML = '';
            if (!msgs.length) {
                logEl.innerHTML = '<div class="k-chat__empty" data-k-chat-empty><p class="k-chat__empty-title">' + escapeHtml(aisT('chat_empty')) + '</p></div>';
            } else {
                var lastQ = '';
                msgs.forEach(function (msg) {
                    if (msg.role === 'user') {
                        lastQ = appendHydratedMessage(logEl, msg, lastQ, existing) || lastQ;
                    } else {
                        appendHydratedMessage(logEl, msg, lastQ, existing);
                    }
                });
            }
            existing.setAttribute('data-k-session-hydrated', '1');
            existing.setAttribute('data-k-chat-boot', '1');
            existing.setAttribute('data-k-chat-autoboot', '0');
            initAiSearchDrawer(existing);
        }).catch(function () { /* 保留 SSR，稍后重试 */ })
            .then(function () {
                hydrateSessionFromApi._busy = false;
            });
    }

    var api = null;
    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }
    onReady(function () {
        api = init(document);
        window.kanjuAiChat = api || {
            ask: function () {}, setSource: function () {}, renderReply: function () {},
            _init: function (r) { api = init(r); if (api) window.kanjuAiChat = Object.assign(window.kanjuAiChat, api); return api; },
        };
        if (!window.kanjuAiChat._init) {
            window.kanjuAiChat._init = function (r) {
                api = init(r);
                if (api) window.kanjuAiChat = Object.assign(window.kanjuAiChat, api);
                return api;
            };
        }
        try { bootAiChatLandingFromQuery(); } catch (e) {}
        try { hydrateSessionFromApi(document); } catch (e) {}
        // Bearer 可能稍晚由 app.js bootstrapAuth 写入，短重试
        [200, 600, 1200].forEach(function (ms) {
            setTimeout(function () { try { hydrateSessionFromApi(document); } catch (e) {} }, ms);
        });
        window.kanjuAiChat.runAisSearch = runAisSearch;
        window.kanjuAiChat.fetchVodCards = fetchVodCards;
        initAiSearchDrawer(document);
        initAiSearchPip(document);
        initAiSearchFmore(document);
        initAiSearchAlt(document);
        if (window.htmx) {
            ['htmx:after:swap', 'htmx:afterSwap'].forEach(function (n) {
                document.body.addEventListener(n, function (e) {
                    var target = e.detail && e.detail.target || document;
                    var a = init(target);
                    if (a) window.kanjuAiChat = a;
                    try { bootAiChatLandingFromQuery(); } catch (e) {}
                    try { hydrateSessionFromApi(target); } catch (e) {}
                    initAiSearchDrawer(target);
                    initAiSearchPip(target);
                    initAiSearchFmore(target);
                    initAiSearchAlt(target);
                });
            });
        }
    });

    /** 首页 / composer：sessionStorage 带首问 → /ai-chat（无 ?wd=），首条 `POST /api/ai/responses` 建 thr_。 */
    window.kanjuStartAiSession = function (question, opts) {
        opts = opts || {};
        var q = String(question || '').trim();
        if (!q) return Promise.resolve();
        if (q === '午夜剧场') {
            window.location.href = '/midnight-theater';
            return Promise.resolve();
        }
        if (opts.skill === 'image') {
            return window.kanjuStartAiImage(q, opts);
        }
        if (opts.scope !== 'all' && opts.scope !== 'title' && opts.scope !== 'cast') opts.scope = 'all';
        if (opts.mode !== 'quick' && opts.mode !== 'smart') opts.mode = 'quick';
        applyComposerOptsToStorage(opts);
        stashAiBootPayload(q, opts);
        window.location.href = aiChatLandingPath();
        return Promise.resolve();
    };

    /** AI 生图：登录后落地 /ai-chat，POST /api/ai/images 并轮询（对照源站 image_generation）。 */
    window.kanjuStartAiImage = function (question, opts) {
        opts = opts || {};
        var q = String(question || '').trim();
        if (!q) return Promise.resolve();
        if (!sessBearer()) {
            if (window.kanjuToast) window.kanjuToast(imgT('toast_img', '请先登录后再用 AI 生图'));
            try {
                if (typeof window.openLoginOverlay === 'function') window.openLoginOverlay('login');
            } catch (e) { /* ignore */ }
            return Promise.reject(new Error('auth'));
        }
        opts.skill = 'image';
        if (opts.scope !== 'all' && opts.scope !== 'title' && opts.scope !== 'cast') opts.scope = 'all';
        if (opts.mode !== 'quick' && opts.mode !== 'smart') opts.mode = 'quick';
        applyComposerOptsToStorage(opts);
        if (typeof window.kanjuEnterImageSkill === 'function') window.kanjuEnterImageSkill();
        else {
            try { localStorage.setItem('k_skill', 'image'); } catch (e) {}
            if (window.kanjuComposer) window.kanjuComposer.skill = 'image';
            if (typeof window.kanjuSyncComposerChips === 'function') window.kanjuSyncComposerChips();
        }

        var host = document.querySelector('[data-k-chat]');
        if (host && /\/ai-chat/.test((location.pathname || ''))) {
            host.setAttribute('data-k-chat-skill', 'image');
            var api = window.kanjuAiChat;
            if ((!api || typeof api.askImage !== 'function') && api && typeof api._init === 'function') {
                api = api._init(document) || api;
            }
            if (api && typeof api.askImage === 'function') {
                return api.askImage(q);
            }
            return runImageGeneration(host, q);
        }
        stashAiBootPayload(q, opts);
        window.location.href = aiChatLandingPath();
        return Promise.resolve();
    };
})();

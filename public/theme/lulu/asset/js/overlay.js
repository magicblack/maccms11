/**
 * kanju 主题 · 弹层驱动（任务 4b，9 个弹层共用）
 *
 * 对齐参照站 `use-modal-history-dismiss`：**浏览器后退关闭弹层而不是退页**。
 * 实现：打开时 pushState 一个标记，popstate 时若当前有打开的弹层则关闭（不再后退）。
 * 关闭方式：遮罩点击 / ✕ / Esc / 后退。
 * 打开方式：任意元素加 `data-k-open="<name>"`。
 */
(function () {
    'use strict';

    var OPEN_ATTR = 'data-k-ov-open';
    var STATE_KEY = '__kanjuOverlay';
    var current = null;

    function panelOf(name) { return document.querySelector('[data-k-ov="' + name + '"]'); }
    function portal() { return document.getElementById('k-overlay-portal'); }

    function authExternalUrl() {
        var raw = String(document.documentElement.getAttribute('data-k-auth-external') || '').trim();
        return /^https?:\/\//i.test(raw) ? raw : '';
    }

    function divertAuthExternal(name) {
        if (name !== 'login') return false;
        var url = authExternalUrl();
        if (!url) return false;
        window.location.assign(url);
        return true;
    }

    function open(name, viaHistory, triggerEl) {
        if (name === 'playlist-share') name = 'share';
        if (divertAuthExternal(name)) return;
        var el = panelOf(name);
        if (!el || current === name) return;
        if (current) hide(current);

        el.hidden = false;
        current = name;
        document.body.setAttribute(OPEN_ATTR, name);
        setTriggerExpanded(name, true);

        if (name === 'share' && window.kanjuShare) window.kanjuShare.open(el, triggerEl);
        if (name === 'playlist-picker') {
            syncPlaylistPicker(el, triggerEl || null);
        }
        if (name === 'see-more') {
            syncSeeMore(el, true, triggerEl || null);
        }
        if (name === 'comment') {
            syncCommentOverlay(el, triggerEl || null);
        }
        // ：短剧换源列表按真实 play_sources 填充（占位三条已移除）
        if (name === 'source' && window.kanjuShortFeed && typeof window.kanjuShortFeed.syncSourceOverlay === 'function') {
            window.kanjuShortFeed.syncSourceOverlay();
        }
        if (name === 'invite' && window.kanjuInvite && typeof window.kanjuInvite.hydrate === 'function') {
            window.kanjuInvite.hydrate();
        }

        // 焦点管理：把焦点移进面板，Esc 才有效
        var focusable = el.querySelector('input,textarea,button,[href]');
        if (focusable) focusable.focus({ preventScroll: true });

        // 页面声明 data-k-no-modal-history（如 AI 会话页）时跳过 history 接管：
        // hx-boost 页面里 history.back() 会触发 htmx 的 popstate 快照恢复，把
        // 内存中的会话状态整页冲掉（E2E 实测）。这类页面 Esc/✕/遮罩仍可关。
        if (viaHistory !== false && !document.body.hasAttribute('data-k-no-modal-history') &&
            window.history && window.history.pushState) {
            var st = {};
            st[STATE_KEY] = name;
            window.history.pushState(st, '', window.location.href);
        }
    }

    function hide(name) {
        var n = name || current;
        var el = panelOf(n);
        if (!el) return;
        el.hidden = true;
        if (n) setTriggerExpanded(n, false);
        if (current === n) current = null;
        if (!current) document.body.removeAttribute(OPEN_ATTR);
    }


    /* ── 片单 JSON API（探测；404/失败则保留 UI 壳空态，不毁掉 picker） ── */
    var PL_API = '/api/plugins/kanjutheme/playlists';
    var plApiReady = null; // null=未知, true/false

    function plJson(res) {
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

    function plFetch(url, opts) {
        var o = opts || {};
        o.credentials = 'same-origin';
        var headers = { 'Accept': 'application/json' };
        var bearer = plBearer();
        if (bearer) headers['Authorization'] = 'Bearer ' + bearer;
        o.headers = Object.assign(headers, o.headers || {});
        if (o.body && typeof o.body === 'object' && !(o.body instanceof FormData)) {
            o.headers['Content-Type'] = 'application/json';
            o.body = JSON.stringify(o.body);
        }
        return fetch(url, o).then(plJson);
    }

    function plIsAuthed() {
        return document.documentElement.getAttribute('data-k-auth') === 'user';
    }

    function plBearer() {
        var t = window.__kanjuBearer || '';
        if (!t) {
            try {
                if (typeof getMacUserToken === 'function') t = getMacUserToken() || '';
                if (t) window.__kanjuBearer = t;
            } catch (e) {}
        }
        return t || '';
    }

    function plNormalizeList(data) {
        // API: { list: [...] }；兼容 created/system / items / 数组
        var created = [];
        var system = [];
        if (!data) return { created: created, system: system };
        var arr = null;
        if (Array.isArray(data)) arr = data;
        else if (Array.isArray(data.list)) arr = data.list;
        else if (Array.isArray(data.items)) arr = data.items;
        if (arr) {
            arr.forEach(function (it) {
                if (it && (it.is_system === true || it.is_system === 1 || it.system_key === 'fav')) system.push(it);
                else created.push(it);
            });
            return { created: created, system: system };
        }
        if (Array.isArray(data.created)) created = data.created;
        if (Array.isArray(data.system)) system = data.system;
        return { created: created, system: system };
    }

    function renderPlaylistList(panel, lists) {
        var ul = panel.querySelector('[data-k-pp-list]');
        var empty = panel.querySelector('[data-k-pp-empty]');
        if (!ul) return;
        var created = (lists && lists.created) || [];
        ul.innerHTML = '';
        if (!created.length) {
            ul.hidden = true;
            if (empty) empty.hidden = false;
            return;
        }
        ul.hidden = false;
        if (empty) empty.hidden = true;
        created.forEach(function (pl) {
            var id = pl.id || pl.playlist_id;
            var title = pl.title || pl.name || '未命名片单';
            var count = pl.item_count != null ? pl.item_count : (pl.count != null ? pl.count : '');
            var li = document.createElement('li');
            li.className = 'k-pp__item';
            li.setAttribute('data-k-pp-id', String(id));
            li.setAttribute('data-k-pp-title', title);
            var meta = count !== '' ? (' · ' + count + ' 部') : '';
            li.innerHTML = '<button type="button" class="k-pp__row" data-k-pp-pick="' + String(id) + '">' +
                '<span class="k-pp__row-title"></span>' +
                '<span class="k-pp__row-meta"></span>' +
                '</button>';
            li.querySelector('.k-pp__row-title').textContent = title;
            li.querySelector('.k-pp__row-meta').textContent = meta;
            ul.appendChild(li);
        });
    }

    function loadPlaylistPickerLists(panel) {
        var ul = panel.querySelector('[data-k-pp-list]');
        var empty = panel.querySelector('[data-k-pp-empty]');
        if (!plIsAuthed() || !plBearer()) {
            if (ul) { ul.hidden = true; ul.innerHTML = ''; }
            if (empty) empty.hidden = false;
            // 未登录：引导登录（关闭 picker 再开登录）
            try {
                if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close({ skipHistory: true });
                if (window.kanjuOverlay && window.kanjuOverlay.open) window.kanjuOverlay.open('login');
            } catch (e) {}
            return Promise.resolve(null);
        }
        return plFetch(PL_API).then(function (data) {
            plApiReady = true;
            panel.setAttribute('data-k-pp-api', '1');
            var lists = plNormalizeList(data);
            var sys = lists.system && lists.system[0];
            if (sys && (sys.id || sys.playlist_id)) {
                panel.setAttribute('data-k-pp-sys-id', String(sys.id || sys.playlist_id));
            } else {
                panel.removeAttribute('data-k-pp-sys-id');
            }
            renderPlaylistList(panel, lists);
            return lists;
        }).catch(function (err) {
            plApiReady = false;
            panel.removeAttribute('data-k-pp-api');
            if (ul) { ul.hidden = true; ul.innerHTML = ''; }
            if (empty) empty.hidden = false;
            if (err && (err.status === 401 || (err.body && err.body.error === 'unauthenticated'))) {
                try {
                    if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close({ skipHistory: true });
                    if (window.kanjuOverlay && window.kanjuOverlay.open) window.kanjuOverlay.open('login');
                } catch (e) {}
            }
            return null;
        });
    }

    function addVodToPlaylist(playlistId, vodId) {
        return plFetch(PL_API + '/' + encodeURIComponent(playlistId) + '/items', {
            method: 'POST',
            body: { vod_id: Number(vodId) }
        });
    }

    function createPlaylist(payload) {
        return plFetch(PL_API, { method: 'POST', body: payload });
    }

    // 暴露给 app.js 创建确认用
    window.kanjuPlaylistApi = {
        ready: function () { return plApiReady; },
        list: function () { return plFetch(PL_API); },
        create: createPlaylist,
        addItem: addVodToPlaylist,
        loadInto: loadPlaylistPickerLists
    };

    /** 加入片单弹层：填片名副标；同步「我的收藏」行与 /api/user/records type=2。 */
    function syncPlaylistPicker(panel, triggerEl) {
        var sub = panel.querySelector('[data-k-pp-sub]');
        var title = '';
        if (triggerEl) {
            title = triggerEl.getAttribute('data-k-vod-title')
                || triggerEl.getAttribute('data-title')
                || '';
            if (!title) {
                var card = triggerEl.closest('[data-k-vod-title], .k-card, .k-ais__card, .k-mini, .k-watch, article, li');
                if (card) {
                    title = card.getAttribute('data-k-vod-title') || '';
                    if (!title) {
                        var tEl = card.querySelector('.k-watch__title, .k-card__title, .k-ais__title, .k-mini__title, [data-k-title], h1, h3, h4');
                        if (tEl) title = (tEl.textContent || '').trim();
                    }
                }
            }
        }
        // 播放页等：触发器旁没有卡容器时，读页面片名 / player aaaa
        if (!title) {
            var pageTitle = document.querySelector('.k-watch__title, .k-detail__title, h1.k-watch__title');
            if (pageTitle) title = (pageTitle.textContent || '').trim();
        }
        if (!title) {
            var aaaa = document.querySelector('[data-k-player-aaaa]');
            if (aaaa) {
                try {
                    var meta = JSON.parse(aaaa.getAttribute('data-k-player-aaaa') || '{}');
                    if (meta && meta.vod_data && meta.vod_data.vod_name) title = String(meta.vod_data.vod_name);
                } catch (ex) {}
            }
        }
        if (sub) sub.textContent = title || '选择要加入的片单';

        // 记下当前影片 rid，供「我的收藏」行写入
        var rid = 0;
        if (window.kanjuFavApi && typeof window.kanjuFavApi.resolveRid === 'function') {
            rid = window.kanjuFavApi.resolveRid(triggerEl) || 0;
        }
        panel.setAttribute('data-k-pp-rid', rid ? String(rid) : '');

        var favBtn = panel.querySelector('[data-k-pp-fav]');
        if (!favBtn) return;
        function paint(on) {
            favBtn.classList.toggle('is-selected', !!on);
            favBtn.setAttribute('aria-pressed', on ? 'true' : 'false');
            var st = favBtn.querySelector('[data-k-pp-fav-state]');
            if (st) st.textContent = on ? '已收藏' : '收藏';
            var ico = favBtn.querySelector('.k-pp__fav-icon svg');
            if (ico) {
                if (on) ico.classList.add('is-filled');
                else ico.classList.remove('is-filled');
            }
        }
        // 默认未选；有 rid + 登录则查 API
        paint(false);
        if (rid && window.kanjuFavApi && window.kanjuFavApi.isSaved) {
            window.kanjuFavApi.isSaved(rid).then(paint);
        }

        // 探测片单 API：可用则填自定义列表；404 保持空态壳
        loadPlaylistPickerLists(panel);
    }

    /** 短剧浮标等触发器：打开时 aria-expanded=true，供 CSS 抬亮 */
    function setTriggerExpanded(name, on) {
        if (!name) return;
        var nodes = document.querySelectorAll('[data-k-open="' + name + '"]');
        for (var i = 0; i < nodes.length; i++) {
            if (on) nodes[i].setAttribute('aria-expanded', 'true');
            else nodes[i].removeAttribute('aria-expanded');
        }
    }

    /** 关闭弹层。
     *  默认：若打开时 pushState 过，则 history.back() 摘掉标记（Esc / ✕ / 遮罩）。
     *  opts.skipHistory：登录成功等程序化关闭时用 —— 只 hide + replaceState 清标记，
     *  绝不 history.back()。否则 htmx 会按 popstate 拉共享缓存的游客首页，冲掉刚
     *  applyAuthShell 的登录态与 toast（复现：testttt 登录后弹层没了、无提示、仍游客）。
     */
    function close(opts) {
        if (!current) return;
        var name = current;
        var st = window.history.state;
        var skipHistory = opts && opts.skipHistory;
        hide(name);
        if (!(st && st[STATE_KEY])) return;
        if (skipHistory) {
            if (window.history && window.history.replaceState) {
                var next = {};
                try {
                    for (var k in st) {
                        if (Object.prototype.hasOwnProperty.call(st, k) && k !== STATE_KEY) next[k] = st[k];
                    }
                } catch (ex) { next = {}; }
                window.history.replaceState(next, '', window.location.href);
            }
            return;
        }
        window.history.back();
    }


    /** 评论弹层：写入当前短剧 vod rid，拉真评论，角标=讨论(N) */
    function syncCommentOverlay(el, triggerEl) {
        if (!el) return;
        var rid = 0;
        if (window.kanjuTalk && typeof window.kanjuTalk.syncRid === 'function') {
            rid = window.kanjuTalk.syncRid(el, triggerEl) || 0;
        } else {
            var slide = document.querySelector('[data-k-short-slide].is-active');
            if (slide) rid = parseInt(slide.getAttribute('data-vod-id'), 10) || 0;
            if (!rid && triggerEl) {
                rid = parseInt(triggerEl.getAttribute('data-vod-id') || triggerEl.getAttribute('data-k-cm-rid'), 10) || 0;
            }
            if (!rid) {
                var sd = document.querySelector('[data-k-sd][data-short-id]');
                if (sd) rid = parseInt(sd.getAttribute('data-short-id'), 10) || 0;
            }
            if (rid > 0) el.setAttribute('data-k-cm-rid', String(rid));
            if (!el.getAttribute('data-k-cm-mid')) el.setAttribute('data-k-cm-mid', '1');
        }
        if (window.kanjuTalk && typeof window.kanjuTalk.bind === 'function') {
            window.kanjuTalk.bind(el);
        }
        if (window.kanjuTalk && typeof window.kanjuTalk.load === 'function') {
            window.kanjuTalk.load(el);
        } else if (el._kLoadComments) {
            el._kLoadComments();
        }
    }

    function onReady(fn) {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', fn);
        else fn();
    }

    onReady(function () {
        // 打开
        document.addEventListener('click', function (e) {
            // 分享弹层「发现片单」等站内链接：htmx 只换 #app-main，弹层在壳外会残留，须先关再放行导航
            var shareNav = e.target.closest && e.target.closest('[data-k-ov="share"] .k-share__nav a[href], #k-ov-share .k-share__nav a[href]');
            if (shareNav && current === 'share') {
                close({ skipHistory: true });
                // 不 preventDefault：继续走 htmx boost / 原生跳转
                return;
            }
            var op = e.target.closest && e.target.closest('[data-k-open]');
            if (op) {
                e.preventDefault();
                open(op.getAttribute('data-k-open'), undefined, op);
                return;
            }
            var cl = e.target.closest && e.target.closest('[data-k-ov-close]');
            if (cl) {
                e.preventDefault();
                // skipHistory：避免 history.back → htmx popstate 快照恢复造成整页闪刷
                close({ skipHistory: true });
                return;
            }
            var cp = e.target.closest && e.target.closest('[data-k-copy]');
            if (cp) {
                e.preventDefault();
                var code = cp.parentElement && cp.parentElement.querySelector('code');
                var text = code ? code.textContent.trim() : '';
                if (navigator.clipboard && text) {
                    navigator.clipboard.writeText(text).then(function () {
                        var label = cp.getAttribute('data-k-copy-label') || '复制';
                        cp.textContent = '已复制';
                        setTimeout(function () { cp.textContent = label; }, 1500);
                    }).catch(function () {});
                }
                // 片单分享码：已弃用 localStorage 映射；真分享走 API share_code
                return;
            }
            var pasteBtn = e.target.closest && e.target.closest('[data-k-paste-share]');
            if (pasteBtn) {
                e.preventDefault();
                var panel = pasteBtn.closest('.k-ov__panel') || document;
                var input = panel.querySelector('[data-k-share-code-input]');
                var err = panel.querySelector('[data-k-share-code-err]');
                if (err) err.hidden = true;
                if (!input) return;
                if (navigator.clipboard && navigator.clipboard.readText) {
                    navigator.clipboard.readText().then(function (txt) {
                        input.value = (txt || '').trim();
                        input.focus();
                    }).catch(function () {
                        if (window.kanjuToast) window.kanjuToast((window.__kanjuT && window.__kanjuT('sc_paste_fail')) || '无法读取剪贴板，请手动粘贴');
                        else input.focus();
                    });
                } else {
                    input.focus();
                    if (window.kanjuToast) window.kanjuToast((window.__kanjuT && window.__kanjuT('sc_paste_fail')) || '无法读取剪贴板，请手动粘贴');
                }
                return;
            }
            var go = e.target.closest && e.target.closest('[data-k-share-code-go]');
            if (go) {
                e.preventDefault();
                var panel2 = go.closest('.k-ov__panel') || document;
                var input2 = panel2.querySelector('[data-k-share-code-input]');
                var err2 = panel2.querySelector('[data-k-share-code-err]');
                var codeVal = input2 ? (input2.value || '').trim() : '';
                if (!codeVal) {
                    if (err2) {
                        err2.textContent = (window.__kanjuT && window.__kanjuT('sc_need')) || '请先输入分享码';
                        err2.hidden = false;
                    }
                    if (input2) input2.focus();
                    return;
                }
                if (err2) err2.hidden = true;
                // 真 API：GET /playlists/by-code/:code（弃用 localStorage 映射）
                var rawCode = codeVal.replace(/^KJ-/i, '').replace(/[^A-Za-z0-9]/g, '');
                plFetch(PL_API + '/by-code/' + encodeURIComponent(rawCode || codeVal)).then(function (data) {
                    var id = data && (data.id || (data.playlist && data.playlist.id));
                    if (!id) throw new Error('notfound');
                    if (window.kanjuOverlay) window.kanjuOverlay.close({ skipHistory: true });
                    window.location.href = '/playlists/' + id;
                }).catch(function () {
                    var miss = (window.__kanjuT && window.__kanjuT('sc_notfound')) || '未找到该分享码';
                    if (err2) {
                        err2.textContent = miss;
                        err2.hidden = false;
                    } else if (window.kanjuToast) {
                        window.kanjuToast(miss);
                    }
                });
                return;
            }
        });

        // Esc 关闭
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && current) { e.preventDefault(); close({ skipHistory: true }); }
        });

        // 浏览器后退 → 关弹层（对齐 use-modal-history-dismiss）
        window.addEventListener('popstate', function () {
            if (current) hide(current);
        });
    });


        // 加入片单：「我的收藏」行 → POST/DELETE /api/user/records type=2
        document.addEventListener('click', function (e) {
            var fav = e.target.closest && e.target.closest('[data-k-pp-fav]');
            if (!fav) return;
            e.preventDefault();
            if (fav.getAttribute('data-k-fav-busy') === '1') return;
            var panel = fav.closest('[data-k-ov="playlist-picker"]') || fav.closest('.k-ov');
            var rid = panel ? parseInt(panel.getAttribute('data-k-pp-rid') || '', 10) : 0;
            if (!rid && window.kanjuFavApi) rid = window.kanjuFavApi.resolveRid(fav) || 0;
            var on = !fav.classList.contains('is-selected');
            function paint(state) {
                fav.classList.toggle('is-selected', !!state);
                fav.setAttribute('aria-pressed', state ? 'true' : 'false');
                var st = fav.querySelector('[data-k-pp-fav-state]');
                if (st) st.textContent = state ? '已收藏' : '收藏';
                var ico = fav.querySelector('.k-pp__fav-icon svg');
                if (ico) {
                    if (state) ico.classList.add('is-filled');
                    else ico.classList.remove('is-filled');
                }
            }
            if (!rid) {
                paint(on);
                return;
            }
            fav.setAttribute('data-k-fav-busy', '1');
            paint(on);
            if (!window.kanjuFavApi) {
                fav.removeAttribute('data-k-fav-busy');
                return;
            }
            var sysId = panel ? panel.getAttribute('data-k-pp-sys-id') : '';
            var op = on ? window.kanjuFavApi.add(rid) : window.kanjuFavApi.remove(rid);
            op = op.then(function () {
                if (sysId && on && panel && panel.getAttribute('data-k-pp-api') === '1') {
                    return addVodToPlaylist(sysId, rid).catch(function () {});
                }
            });
            op.then(function () {
                if (window.kanjuToast) {
                    window.kanjuToast(window.__kanjuT
                        ? window.__kanjuT(on ? 'toast_faved' : 'toast_unfaved')
                        : (on ? '已收藏' : '已取消收藏'));
                }
                if (window.kanjuRefreshRail) window.kanjuRefreshRail();
            }).catch(function (err) {
                paint(!on);
                if (err && (err.message === 'auth' || err.status === 401)) {
                    if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                } else if (window.kanjuToast) {
                    window.kanjuToast((err && err.body && err.body.message) || (window.__kanjuT ? window.__kanjuT('act_failed') : '操作失败'));
                }
            }).then(function () {
                fav.removeAttribute('data-k-fav-busy');
            });
        });

    // 供主题其它脚本调用

        // 自定义片单行：POST .../items（API 就绪时）；否则不动作
        document.addEventListener('click', function (e) {
            var pick = e.target.closest && e.target.closest('[data-k-pp-pick]');
            if (!pick) return;
            e.preventDefault();
            var panel = pick.closest('[data-k-ov="playlist-picker"]') || pick.closest('.k-ov');
            if (!panel || panel.getAttribute('data-k-pp-api') !== '1') return;
            var plId = pick.getAttribute('data-k-pp-pick');
            var rid = panel ? parseInt(panel.getAttribute('data-k-pp-rid') || '', 10) : 0;
            if (!plId || !rid) {
                if (window.kanjuToast) window.kanjuToast('无法识别影片');
                return;
            }
            if (pick.getAttribute('data-k-busy') === '1') return;
            pick.setAttribute('data-k-busy', '1');
            addVodToPlaylist(plId, rid).then(function () {
                if (window.kanjuToast) window.kanjuToast('已加入片单');
                var last = window.__kanjuLastPlToggle;
                if (last && typeof window.kanjuApplyToggleVisual === 'function') {
                    window.kanjuApplyToggleVisual(last, true);
                } else if (last) {
                    last.classList.add('is-on');
                    last.setAttribute('aria-pressed', 'true');
                }
                if (window.kanjuOverlay && window.kanjuOverlay.close) window.kanjuOverlay.close({ skipHistory: true });
            }).catch(function (err) {
                if (err && (err.status === 401 || (err.body && err.body.error === 'unauthenticated'))) {
                    if (window.kanjuOverlay) window.kanjuOverlay.open('login');
                } else if (window.kanjuToast) {
                    window.kanjuToast((err && err.body && err.body.message) || '加入失败');
                }
            }).then(function () {
                pick.removeAttribute('data-k-busy');
            });
        });

        // 片单搜索：本地过滤列表行
        document.addEventListener('input', function (e) {
            var input = e.target;
            if (!input || !input.closest || !input.closest('[data-k-pp-search]')) return;
            var panel = input.closest('[data-k-ov="playlist-picker"]');
            if (!panel) return;
            var q = String(input.value || '').trim().toLowerCase();
            var rows = panel.querySelectorAll('[data-k-pp-list] .k-pp__item');
            for (var i = 0; i < rows.length; i++) {
                var t = (rows[i].getAttribute('data-k-pp-title') || '').toLowerCase();
                rows[i].hidden = q !== '' && t.indexOf(q) === -1;
            }
        });


    /* ── 大家都在看 / 查看更多：榜单+内容筛选 + /api/vods 下滑加载 ── */
    var smState = {
        order: 'hits_day',
        typeKey: '',
        forcedTid: 0,
        page: 1,
        total: 0,
        loading: false,
        done: false,
        tidMap: null,
        obs: null
    };

    function smT(key, fallback) {
        try {
            if (window.__kanjuT) {
                var v = window.__kanjuT(key);
                if (v && v !== key) return v;
            }
        } catch (e) {}
        return fallback || key;
    }

    function smFmtHeat(n) {
        n = parseInt(n, 10) || 0;
        if (n >= 10000) return (Math.round(n / 1000) / 10) + '万';
        if (n > 0) return String(n);
        return '';
    }

    function smEsc(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function smSubTpl(tpl, n) {
        return String(tpl || '').replace(/\{n\}/g, String(n));
    }

    function resolveTypeMap(cb) {
        if (smState.tidMap) { cb(smState.tidMap); return; }
        var map = { movie: 0, tv: 0, short: 0, anime: 0, variety: 0 };
        function applyFromList(items) {
            function walk(list) {
                (list || []).forEach(function (it) {
                    if (!it) return;
                    var nm = String(it.name || '');
                    var mid = it.mid;
                    var isVod = mid === undefined || mid === null || mid === '' || Number(mid) === 1;
                    if (isVod) {
                        if (!map.movie && nm === '电影') map.movie = it.id;
                        if (!map.tv && (nm === '电视剧' || nm === '剧集')) map.tv = it.id;
                        if (!map.variety && nm === '综艺') map.variety = it.id;
                        if (!map.anime && (nm === '动漫' || nm === '动画' || nm.indexOf('动漫') !== -1)) map.anime = it.id;
                        if (!map.short && (nm === '短剧' || nm.indexOf('短剧') !== -1)) map.short = it.id;
                    }
                    if (it.children && it.children.length) walk(it.children);
                });
            }
            walk(items);
            // fallback: 动画电影 child under 电影 when no 动漫 root
            if (!map.anime) {
                (items || []).forEach(function (it) {
                    if (!it || String(it.name || '') !== '电影') return;
                    (it.children || []).forEach(function (ch) {
                        var cn = String(ch.name || '');
                        if (!map.anime && (cn.indexOf('动画') !== -1 || cn.indexOf('动漫') !== -1)) map.anime = ch.id;
                    });
                });
            }
        }
        // Prefer homepage-injected category tree
        try {
            var host = document.querySelector('[data-k-chans]');
            if (host) {
                var cats = JSON.parse(host.getAttribute('data-k-chans') || '[]') || [];
                if (cats.length) applyFromList(cats);
            }
        } catch (e) {}
        if (map.movie || map.tv || map.variety) {
            smState.tidMap = map;
            cb(map);
            return;
        }
        fetch('/api/types', { credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (j) {
                try { applyFromList(j && j.data && j.data.items); } catch (e) {}
                smState.tidMap = map;
                cb(map);
            })
            .catch(function () { smState.tidMap = map; cb(map); });
    }

    function updateSeeMoreSub(panel) {
        var sub = panel.querySelector('[data-k-sm-sub]');
        if (!sub) return;
        var n = smState.total || 0;
        if (smState.loading && n === 0) {
            sub.textContent = smT('sm_sub_loading', '加载中…');
            return;
        }
        var tpl = smState.done
            ? smT('sm_sub_end', '已加载 {n} 部')
            : smT('sm_sub', '已加载 {n} 部 · 可继续下滑');
        sub.textContent = smSubTpl(tpl, n);
    }

    function cardHtml(it, order) {
        var id = it.id || 0;
        var name = it.name || '';
        var pic = it.pic || it.pic_thumb || '';
        if (!pic) {
            var ph = (window.__kanjuAssetBase || '/theme/kanju/asset') + '/images/placeholder/poster-1.svg';
            pic = ph;
        }
        var badge = it.remarks || '';
        var heatKey = order || 'hits';
        var heatRaw = it[heatKey] != null ? it[heatKey] : it.hits;
        var heat = smFmtHeat(heatRaw);
        var year = it.year || '';
        var typeBit = it.classes || it.class || it.area || '';
        var metaParts = [];
        if (year && year !== 0 && year !== '0') metaParts.push(String(year));
        if (typeBit) metaParts.push(String(typeBit));
        var meta = metaParts.join(' · ');
        var tag = '';
        if (it.area) tag = String(it.area);
        else if (it.classes) tag = String(it.classes).split(',')[0].trim();
        var href = id ? ('/play/' + id + '/1/1') : '#';
        return '<a class="k-sm__card" href="' + smEsc(href) + '" title="' + smEsc(name) + '">'
            + '<img src="' + smEsc(pic) + '" alt="' + smEsc(name) + '" loading="lazy" decoding="async">'
            + (badge ? '<span class="k-sm__badge">' + smEsc(badge) + '</span>' : '')
            + (heat ? '<span class="k-sm__heat">' + smEsc(smT('trend_heat', '热度') + ' ' + heat) + '</span>' : '')
            + '<span class="k-sm__shade">'
            + '<strong class="k-sm__name">' + smEsc(name) + '</strong>'
            + (meta ? '<em class="k-sm__meta">' + smEsc(meta) + '</em>' : '')
            + (tag ? '<span class="k-sm__tag">' + smEsc(tag) + '</span>' : '')
            + '</span></a>';
    }

    function loadSeeMorePage(panel, reset) {
        if (!panel) return;
        if (smState.loading) return;
        if (!reset && smState.done) return;

        var grid = panel.querySelector('[data-k-sm-grid]');
        var empty = panel.querySelector('[data-k-sm-empty]');
        var more = panel.querySelector('[data-k-sm-more]');
        if (!grid) return;

        if (reset) {
            smState.page = 1;
            smState.total = 0;
            smState.done = false;
            grid.innerHTML = '';
            if (empty) empty.hidden = true;
        }

        smState.loading = true;
        if (more) more.hidden = false;
        updateSeeMoreSub(panel);

        resolveTypeMap(function (tidMap) {
            var tid = 0;
            if (smState.typeKey && tidMap) tid = tidMap[smState.typeKey] || 0;
            else if (smState.forcedTid) tid = smState.forcedTid;
            // Honest empty when a content filter has no matching category in this library
            if (smState.typeKey && !tid) {
                smState.loading = false;
                smState.done = true;
                smState.total = 0;
                grid.innerHTML = '';
                if (empty) empty.hidden = false;
                if (more) more.hidden = true;
                updateSeeMoreSub(panel);
                return;
            }

            var url = '/api/vods?order=' + encodeURIComponent(smState.order)
                + '&per_page=20&page=' + encodeURIComponent(smState.page);
            if (tid) url += '&tid=' + encodeURIComponent(tid);

            fetch(url, { credentials: 'same-origin' })
                .then(function (r) {
                    if (!r.ok) throw new Error('HTTP ' + r.status);
                    return r.json();
                })
                .then(function (j) {
                    var data = (j && j.data) || {};
                    var items = data.items || [];
                    var pag = data.pagination || {};
                    var html = '';
                    for (var i = 0; i < items.length; i++) html += cardHtml(items[i], smState.order);
                    if (html) grid.insertAdjacentHTML('beforeend', html);
                    smState.total += items.length;
                    var page = parseInt(pag.page, 10) || smState.page;
                    var totalPages = parseInt(pag.total_pages, 10) || 0;
                    if (!items.length || (totalPages && page >= totalPages)) smState.done = true;
                    else smState.page = page + 1;
                    if (empty) empty.hidden = smState.total > 0;
                })
                .catch(function () {
                    if (smState.total === 0 && empty) empty.hidden = false;
                    smState.done = true;
                })
                .then(function () {
                    smState.loading = false;
                    if (more) more.hidden = true;
                    updateSeeMoreSub(panel);
                });
        });
    }

    function bindSeeMoreScroll(panel) {
        var body = panel.querySelector('[data-k-sm-scroll]');
        var sentinel = panel.querySelector('[data-k-sm-sentinel]');
        if (!body || !sentinel) return;
        if (smState.obs) {
            try { smState.obs.disconnect(); } catch (e) {}
            smState.obs = null;
        }
        if (typeof IntersectionObserver === 'undefined') {
            body.addEventListener('scroll', function () {
                if (smState.loading || smState.done) return;
                if (body.scrollTop + body.clientHeight >= body.scrollHeight - 240) {
                    loadSeeMorePage(panel, false);
                }
            });
            return;
        }
        smState.obs = new IntersectionObserver(function (entries) {
            if (!entries || !entries[0] || !entries[0].isIntersecting) return;
            if (panel.hidden) return;
            loadSeeMorePage(panel, false);
        }, { root: body, rootMargin: '240px 0px' });
        smState.obs.observe(sentinel);
    }

    function applySeeMoreTrigger(panel, triggerEl) {
        var titleEl = panel.querySelector('.k-sm__title');
        var defaultTitle = smT('trend_title', '大家都在看');
        var title = defaultTitle;
        var typeKey = '';
        var forcedTid = 0;
        if (triggerEl) {
            title = triggerEl.getAttribute('data-k-sm-title')
                || triggerEl.getAttribute('data-title')
                || '';
            if (!title) {
                var sec = triggerEl.closest('.k-sec');
                var h = sec && sec.querySelector('.k-sec__title');
                if (h) title = (h.textContent || '').trim();
            }
            typeKey = triggerEl.getAttribute('data-k-sm-type') || '';
            forcedTid = parseInt(triggerEl.getAttribute('data-k-sm-tid') || '0', 10) || 0;
        }
        if (!title) title = defaultTitle;
        if (titleEl) titleEl.textContent = title;
        smState.typeKey = typeKey;
        smState.forcedTid = typeKey ? 0 : forcedTid;
        smState.order = 'hits_day';

        var orderChips = panel.querySelectorAll('[data-k-sm-order]');
        for (var i = 0; i < orderChips.length; i++) {
            var on = (orderChips[i].getAttribute('data-k-sm-order') || '') === smState.order;
            orderChips[i].classList.toggle('is-active', on);
            orderChips[i].setAttribute('aria-selected', on ? 'true' : 'false');
        }
        var typeChips = panel.querySelectorAll('button[data-k-sm-type]');
        for (var j = 0; j < typeChips.length; j++) {
            var key = typeChips[j].getAttribute('data-k-sm-type') || '';
            var on2 = key === smState.typeKey;
            typeChips[j].classList.toggle('is-active', on2);
            typeChips[j].setAttribute('aria-selected', on2 ? 'true' : 'false');
        }
    }

    function syncSeeMore(panel, reset, triggerEl) {
        if (!panel) return;
        if (reset) applySeeMoreTrigger(panel, triggerEl || null);
        bindSeeMoreScroll(panel);
        loadSeeMorePage(panel, !!reset);
    }

    function initSeeMoreOverlay() {
        var portalEl = portal();
        if (!portalEl || portalEl.getAttribute('data-k-sm-bound')) return;
        portalEl.setAttribute('data-k-sm-bound', '1');

        portalEl.addEventListener('click', function (e) {
            var orderBtn = e.target.closest && e.target.closest('[data-k-sm-order]');
            if (orderBtn && portalEl.contains(orderBtn)) {
                e.preventDefault();
                var panel = panelOf('see-more');
                if (!panel || panel.hidden) return;
                var order = orderBtn.getAttribute('data-k-sm-order') || 'hits_day';
                if (order === smState.order) return;
                smState.order = order;
                var row = orderBtn.parentElement;
                if (row) {
                    var chips = row.querySelectorAll('[data-k-sm-order]');
                    for (var i = 0; i < chips.length; i++) {
                        var on = chips[i] === orderBtn;
                        chips[i].classList.toggle('is-active', on);
                        chips[i].setAttribute('aria-selected', on ? 'true' : 'false');
                    }
                }
                loadSeeMorePage(panel, true);
                return;
            }
            var typeBtn = e.target.closest && e.target.closest('[data-k-sm-type]');
            if (typeBtn && portalEl.contains(typeBtn) && typeBtn.hasAttribute('data-k-sm-type')) {
                // avoid matching the row container [data-k-sm-type] without value attr on chips only
                if (!typeBtn.matches('button[data-k-sm-type]')) return;
                e.preventDefault();
                var panel2 = panelOf('see-more');
                if (!panel2 || panel2.hidden) return;
                var key = typeBtn.getAttribute('data-k-sm-type') || '';
                if (key === smState.typeKey && !smState.forcedTid) return;
                smState.typeKey = key;
                smState.forcedTid = 0;
                var row2 = typeBtn.parentElement;
                if (row2) {
                    var chips2 = row2.querySelectorAll('button[data-k-sm-type]');
                    for (var j = 0; j < chips2.length; j++) {
                        var on2 = chips2[j] === typeBtn;
                        chips2[j].classList.toggle('is-active', on2);
                        chips2[j].setAttribute('aria-selected', on2 ? 'true' : 'false');
                    }
                }
                loadSeeMorePage(panel2, true);
            }
        });
    }

    onReady(function () { initSeeMoreOverlay(); });


    window.kanjuOverlay = { open: open, close: close, isOpen: function () { return current; } };
})();

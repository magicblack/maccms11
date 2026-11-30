/* Unified sharing: persisted codes belong to public playlists, never private favourites. */
(function () {
    'use strict';
    var api = '/api/plugins/kanjutheme/playlists';
    var sequence = 0;
    var panel, lists = [], selected = null, url = '', code = '';
    var pickMenuOpen = false;

    function q(selector) { return panel.querySelector(selector); }
    function label(key) { return panel.getAttribute('data-share-' + key) || ''; }
    function status(text) {
        q('[data-k-share-status]').textContent = text;
        q('[data-k-share-status]').hidden = !text;
    }
    function request(path, method) {
        var headers = { Accept: 'application/json' };
        var token = window.__kanjuBearer || (typeof getMacUserToken === 'function' ? getMacUserToken() : '');
        if (token) headers.Authorization = 'Bearer ' + token;
        return fetch(path, { method: method || 'GET', credentials: 'same-origin', headers: headers }).then(function (res) {
            return res.json().then(function (body) {
                if (!res.ok || body.status !== 'ok') {
                    var err = new Error(body.message || label('error'));
                    err.status = res.status;
                    throw err;
                }
                return body.data;
            });
        });
    }
    function paint() {
        q('[data-k-share-url]').textContent = url;
        q('[data-k-share-code]').textContent = code || '—';
        q('[data-k-share-copy="code"]').disabled = !code;
        var qrBox = q('[data-k-share-qr]');
        qrBox.replaceChildren();
        try {
            var qr = window.qrcode(0, 'M');
            qr.addData(url);
            qr.make();
            qrBox.innerHTML = qr.createSvgTag({ cellSize: 3, margin: 12, scalable: true });
        } catch (e) { status(label('error')); }
    }
    function setPickLabel(text) {
        var el = q('[data-k-share-select-label]');
        if (el) el.textContent = text || label('pick');
    }
    function closePickMenu() {
        var menu = q('[data-k-share-select-menu]');
        var btn = q('[data-k-share-select-btn]');
        if (!menu || !btn) return;
        menu.hidden = true;
        btn.setAttribute('aria-expanded', 'false');
        pickMenuOpen = false;
    }
    function openPickMenu() {
        var menu = q('[data-k-share-select-menu]');
        var btn = q('[data-k-share-select-btn]');
        if (!menu || !btn || !menu.children.length) return;
        menu.hidden = false;
        btn.setAttribute('aria-expanded', 'true');
        pickMenuOpen = true;
    }
    function renderPickLists(items) {
        var menu = q('[data-k-share-select-menu]');
        if (!menu) return;
        menu.innerHTML = '';
        items.forEach(function (item) {
            var li = document.createElement('li');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'k-share__pick-opt';
            btn.setAttribute('role', 'option');
            btn.setAttribute('data-k-share-pick-id', String(item.id));
            btn.textContent = item.title || ('#' + item.id);
            if (selected && String(selected.id) === String(item.id)) {
                btn.setAttribute('aria-selected', 'true');
            }
            li.appendChild(btn);
            menu.appendChild(li);
        });
    }
    function choose(id) {
        sequence++;
        selected = lists.find(function (item) { return String(item.id) === String(id); }) || null;
        code = selected ? String(selected.share_code || '') : '';
        url = selected ? new URL('/playlists/' + selected.id, location.origin).href : location.href;
        var generate = q('[data-k-share-generate]');
        generate.hidden = !selected || !!code;
        generate.disabled = false;
        setPickLabel(selected ? (selected.title || label('pick')) : label('pick'));
        renderPickLists(lists);
        closePickMenu();
        status('');
        paint();
        // 公开片单还没生成过码时不要求用户再点一次「生成分享码」：打开分享就该看到码。
        if (selected && !code) ensureCode(selected);
    }
    /** POST /playlists/:id/share（服务端幂等：已有码原样返回），成功后回填并重绘。 */
    function ensureCode(item) {
        var generate = q('[data-k-share-generate]');
        var run = sequence;
        if (generate) {
            generate.hidden = true;
            generate.disabled = true;
        }
        request(api + '/' + item.id + '/share', 'POST').then(function (data) {
            if (run !== sequence || !selected || String(selected.id) !== String(item.id)) return;
            if (!data || !data.share_code) throw new Error('missing_code');
            item.share_code = String(data.share_code);
            code = item.share_code;
            if (generate) {
                generate.disabled = false;
                generate.hidden = true;
            }
            paint();
        }).catch(function () {
            if (run !== sequence) return;
            if (generate) {
                generate.disabled = false;
                generate.hidden = false;
            }
            status(label('error'));
        });
    }
    window.kanjuShare = {
        open: function (overlay, trigger) {
            panel = overlay.querySelector('.k-share');
            lists = [];
            selected = null;
            code = '';
            url = location.href;
            var run = ++sequence;
            q('[data-k-share-select-wrap]').hidden = true;
            q('[data-k-share-generate]').hidden = true;
            q('[data-k-share-create]').hidden = true;
            q('[data-k-share-login]').hidden = true;
            closePickMenu();
            setPickLabel(label('pick'));
            status('');
            paint();
            var detail = trigger && trigger.closest('[data-k-pl-id]');
            var targetId = detail && detail.getAttribute('data-k-pl-id');
            request(api).then(function (data) {
                if (run !== sequence) return;
                var all = Array.isArray(data) ? data : (data.list || data.items || data.created || []);
                lists = all.filter(function (item) { return Number(item.visibility) === 1 && !item.is_system; });
                if (!lists.length) {
                    status(label('empty'));
                    q('[data-k-share-create]').hidden = false;
                    return;
                }
                renderPickLists(lists);
                q('[data-k-share-select-wrap]').hidden = false;
                var initialId = '';
                if (targetId && lists.some(function (item) { return String(item.id) === targetId; })) {
                    initialId = targetId;
                } else if (lists.length === 1) {
                    initialId = String(lists[0].id);
                } else if (lists.length > 1) {
                    initialId = String(lists[0].id);
                }
                if (initialId) choose(initialId);
                else setPickLabel(label('pick'));
            }).catch(function (err) {
                if (run !== sequence) return;
                if (err.status === 401) {
                    q('[data-k-share-login]').hidden = false;
                } else { status(label('error')); }
            });
        }
    };
    async function copy(text) {
        try {
            if (navigator.clipboard && navigator.clipboard.writeText) await navigator.clipboard.writeText(text);
            else {
                var input = document.createElement('textarea');
                input.value = text;
                input.style.cssText = 'position:fixed;left:-9999px';
                document.body.appendChild(input);
                input.select();
                var ok = document.execCommand('copy');
                input.remove();
                if (!ok) throw new Error('copy');
            }
            status(label('copied'));
        } catch (err) { status(label('error')); }
    }
    document.addEventListener('click', function (event) {
        if (!panel) return;
        var inShare = event.target.closest('.k-share');
        if (inShare) {
            var pickBtn = event.target.closest('[data-k-share-select-btn]');
            if (pickBtn) {
                event.preventDefault();
                if (pickMenuOpen) closePickMenu();
                else openPickMenu();
                return;
            }
            var pickOpt = event.target.closest('[data-k-share-pick-id]');
            if (pickOpt) {
                event.preventDefault();
                choose(pickOpt.getAttribute('data-k-share-pick-id'));
                return;
            }
        } else if (pickMenuOpen) {
            closePickMenu();
        }
        if (!inShare) return;
        var copyButton = event.target.closest('[data-k-share-copy]');
        if (copyButton) { copy(copyButton.getAttribute('data-k-share-copy') === 'code' ? code : url); return; }
        if (event.target.closest('[data-k-share-native]')) {
            if (!navigator.share) { copy(url); return; }
            navigator.share({ title: selected ? selected.title : document.title, url: url }).catch(function (err) {
                if (err.name !== 'AbortError') status(label('error'));
            });
            return;
        }
        var generate = event.target.closest('[data-k-share-generate]');
        if (!generate || !selected || generate.disabled) return;
        ensureCode(selected);
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && pickMenuOpen) closePickMenu();
    });
}());

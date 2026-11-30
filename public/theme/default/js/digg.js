// ：界面文案走主题语言包（lang-switch.js 的 MAC.L），语言包未加载时用中文原文
function _L(k, zh, vars) {
  return window.MAC && MAC.L ? MAC.L(k, zh, vars) : String(zh).replace(/\{(\w+)\}/g, function (m, n) { return vars && n in vars ? String(vars[n]) : m; });
}

(function () {
    'use strict';

    var MID_TO_TYPE = {
        1: 'vods', 2: 'arts', 3: 'topics', 8: 'actors', 9: 'roles', 11: 'websites', 12: 'mangas'
    };

    function currentNum(link) {
        var box = link.querySelector('.digg_num');
        if (!box) return null;
        var n = parseInt(box.textContent, 10);
        return isNaN(n) ? 0 : n;
    }

    function applyCount(link, n) {
        var box = link.querySelector('.digg_num');
        if (box && typeof n === 'number' && !isNaN(n)) {
            box.textContent = String(n);
        }
    }

    function hydrateLink(link) {
        var mid = parseInt(link.getAttribute('data-mid'), 10) || 0;
        var id = link.getAttribute('data-id');
        var type = MID_TO_TYPE[mid];
        if (!type || !id || mid === 4) return;
        fetch('/api/' + type + '/' + encodeURIComponent(id), {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (res) {
            if (!res.ok) return null;
            return res.json();
        }).then(function (body) {
            if (link.classList.contains('disabled')) return;
            var data = body && body.data;
            if (!data) return;
            var dir = link.getAttribute('data-type') === 'down' ? 'down' : 'up';
            applyCount(link, data[dir]);
        }).catch(function () {});
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('.digg_link[data-id]').forEach(hydrateLink);
        });
    } else {
        document.querySelectorAll('.digg_link[data-id]').forEach(hydrateLink);
    }

    document.addEventListener('click', function (e) {
        var link = e.target && e.target.closest ? e.target.closest('.digg_link') : null;
        if (!link) return;

        var mid = parseInt(link.getAttribute('data-mid'), 10) || 0;
        var id = link.getAttribute('data-id');
        var direction = link.getAttribute('data-type') === 'down' ? 'down' : 'up';
        if (!id || link.classList.contains('disabled')) return;

        
        if (mid === 4) {
            e.preventDefault();
            e.stopImmediatePropagation();
            link.classList.add('disabled');
            var beforeC = currentNum(link);
            fetch('/api/comments/' + encodeURIComponent(id) + '/vote', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ direction: direction }),
                credentials: 'same-origin'
            }).then(function (res) {
                if (!res.ok) {
                    // ：只展示服务端 message，网关错误页、断网用语言包通用文案（不把 `http 500`/`Failed to fetch` 写进提示）。
                    return res.json().catch(function () { return null; }).then(function (body) {
                        var err = new Error('api');
                        err.userMessage = body && typeof body.message === 'string' ? body.message : '';
                        throw err;
                    });
                }
                var box = link.querySelector('.digg_num');
                if (box && beforeC !== null) box.textContent = String(beforeC + 1);
            }).catch(function (err) {
                link.classList.remove('disabled');
                link.setAttribute('title', _L('js_digg_fail', '投票失败：{msg}', {msg: (err && err.userMessage) || _L('string_mac_status_fail_generic', '操作失败')}));
            });
            return;
        }

        var type = MID_TO_TYPE[mid];
        if (!type) return;

        e.preventDefault();
        e.stopImmediatePropagation();

        link.classList.add('disabled');

        var before = currentNum(link);
        fetch('/api/' + type + '/' + encodeURIComponent(id) + '/digg', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest' },
            body: 'direction=' + direction,
            credentials: 'same-origin'
        }).then(function (res) {
            if (!res.ok) {
                    // ：只展示服务端 message，网关错误页、断网用语言包通用文案（不把 `http 500`/`Failed to fetch` 写进提示）。
                    return res.json().catch(function () { return null; }).then(function (body) {
                        var err = new Error('api');
                        err.userMessage = body && typeof body.message === 'string' ? body.message : '';
                        throw err;
                    });
                }
            var box = link.querySelector('.digg_num');
            if (box && before !== null) box.textContent = String(before + 1);
        }).catch(function (err) {
            link.classList.remove('disabled');
            link.setAttribute('title', _L('js_digg_fail', '投票失败：{msg}', {msg: (err && err.userMessage) || _L('string_mac_status_fail_generic', '操作失败')}));
        });
    }, true);
})();

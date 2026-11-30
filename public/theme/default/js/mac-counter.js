/**
 * 前台点击数与网址导航来路。
 *
 * - 点击：页面有 `.mac_hits` 时取第一个的 `data-mid`/`data-id`，`POST /api/<模块>/<id>/hit`（每次页面加载计一次，同 v10），
 *   用返回的四个计数回填 `.mac_hits[data-type]` 与 `[data-mac-hits=<类型>]`。
 * - 来路：页面有 `.mac_referer` 且 `document.referrer` 是外站时，`GET /index.php/ajax/referer?domain=&url=&type=update`。
 */
(function () {
    'use strict';

    var MID_TO_TYPE = {
        1: 'vods', 2: 'arts', 3: 'topics', 8: 'actors', 9: 'roles', 11: 'websites', 12: 'mangas'
    };
    var FIELDS = ['hits', 'hits_day', 'hits_week', 'hits_month'];

    function fill(data) {
        FIELDS.forEach(function (field) {
            if (typeof data[field] !== 'number') return;
            var text = String(data[field]);
            document.querySelectorAll('.mac_hits[data-type="' + field + '"], [data-mac-hits="' + field + '"]').forEach(function (el) {
                el.textContent = text;
            });
        });
    }

    function hits() {
        var el = document.querySelector('.mac_hits[data-mid][data-id]');
        if (!el) return;
        var type = MID_TO_TYPE[parseInt(el.getAttribute('data-mid'), 10) || 0];
        var id = el.getAttribute('data-id');
        if (!type || !id) return;
        fetch('/api/' + type + '/' + encodeURIComponent(id) + '/hit', {
            method: 'POST',
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).then(function (res) {
            return res.ok ? res.json() : null;
        }).then(function (body) {
            if (body && body.data) fill(body.data);
        }).catch(function () {});
    }

    function referer() {
        if (!document.querySelector('.mac_referer')) return;
        var url = document.referrer || '';
        var mc = url.match(/^http(s)?:\/\/(.*?)\//i);
        if (url === '' || url.indexOf(window.location.host) !== -1 || !mc) return;
        fetch('/index.php/ajax/referer?domain=' + encodeURIComponent(mc[2]) + '&url=' + encodeURIComponent(url) + '&type=update', {
            headers: { 'Accept': 'application/json' },
            credentials: 'same-origin'
        }).catch(function () {});
    }

    function init() {
        hits();
        referer();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

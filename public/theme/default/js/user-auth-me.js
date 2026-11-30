(function () {
    function formatVipExpire(v) {
        if (!v) return '';
        var n = Number(v);
        if (!n || isNaN(n)) return String(v);
        try {
            return new Date(n * 1000).toLocaleString();
        } catch (e) {
            return String(v);
        }
    }
    function fill(info) {
        if (!info) return;
        var list = document.querySelectorAll('[data-mac-auth-field]');
        for (var i = 0; i < list.length; i++) {
            var el = list[i];
            var k = el.getAttribute('data-mac-auth-field');
            if (!k) continue;
            var v = info[k];
            if (v == null) v = '';
            if (k === 'vip_expire_time') {
                el.textContent = formatVipExpire(v);
            } else {
                el.textContent = String(v);
            }
        }
    }
    function run() {
        try {
            if (typeof MAC !== 'undefined' && MAC.User && typeof MAC.User.getAuthMe === 'function') {
                fill(MAC.User.getAuthMe());
            }
        } catch (e) { }
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', run);
    } else {
        run();
    }
    document.addEventListener('mac:auth-me-ready', run);
})();

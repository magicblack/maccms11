/**
 * 账号解绑 — v11：`POST /api/user/unbind`（Bearer + 当前密码）。
 */
(function (win, doc) {
    'use strict';

    var MT = win.MacTheme;

    function lang(key, zh, en) {
        try {
            if (win.MAC && win.MAC.GetLang) {
                var t = win.MAC.GetLang(key);
                if (t) { return t; }
            }
        } catch (e) { /* ignore */ }
        return String(win.localStorage.getItem('lang')) === '1' ? en : zh;
    }

    function notify(msg) {
        if (MT && MT.notify) { MT.notify(msg); return; }
        if (win.MAC && win.MAC.alert) { win.MAC.alert(msg); return; }
        win.alert(msg);
    }

    function getAuth() {
        return win.MacUserAuth || null;
    }

    function apiMsg(r, fallback) {
        if (r && r.body) {
            if (r.body.message) { return String(r.body.message); }
            if (r.body.error) { return String(r.body.error); }
        }
        return fallback;
    }

    function pageLoggedIn() {
        try {
            return parseInt(win.maccms && win.maccms.userId, 10) > 0;
        } catch (e) { return false; }
    }

    function missingBearerMsg() {
        if (pageLoggedIn()) {
            return lang(
                'user_api_relogin_refresh',
                '登录状态已过期，请刷新页面后重试',
                'Session expired; refresh the page and try again'
            );
        }
        return lang('string_login', '请先登录', 'Please log in');
    }

    function postUnbind(channel, password) {
        var Auth = getAuth();
        if (Auth && typeof Auth.bootstrapPageBearer === 'function') {
            Auth.bootstrapPageBearer();
        }
        if (!Auth || typeof Auth.apiJson !== 'function' || !Auth.getToken()) {
            return Promise.resolve({
                code: 0,
                msg: missingBearerMsg()
            });
        }
        return Auth.apiJson('/api/user/unbind', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ channel: channel, password: password })
        }).then(function (r) {
            if (r.ok && r.body && r.body.status === 'ok') {
                return { code: 1, msg: lang('model/user/update_unbind_ok', '解绑成功', 'Unbound') };
            }
            return { code: 0, msg: apiMsg(r, lang('string_load_err', '解绑失败', 'Unbind failed')) };
        }).catch(function () {
            return { code: 0, msg: lang('string_load_err', '网络错误', 'Network error') };
        });
    }

    function boot() {
        var root = doc.querySelector('[data-component="user_unbind_panel"]');
        if (!root) { return; }

        root.querySelectorAll('.js-unbind').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var ac = btn.getAttribute('data-ac');
                if (ac !== 'email' && ac !== 'phone') {
                    notify(lang('string_login_cscw', '参数错误', 'Parameter error'));
                    return;
                }
                if (!win.confirm(lang('string_user_unbind_confirm', '确认解除绑定吗？此操作不可恢复。', 'Unbind? This cannot be undone.'))) {
                    return;
                }
                var pwd = win.prompt(lang('user_place_current_pwd', '请输入当前密码', 'Please enter current password'), '');
                if (pwd == null) { return; }
                pwd = String(pwd).trim();
                if (!pwd) {
                    notify(lang('user_place_current_pwd', '请输入当前密码', 'Please enter current password'));
                    return;
                }
                btn.disabled = true;
                postUnbind(ac, pwd).then(function (res) {
                    notify((res && res.msg) || '');
                    if (res && Number(res.code) === 1) {
                        win.setTimeout(function () { win.location.reload(); }, 1600);
                    }
                }).finally(function () {
                    btn.disabled = false;
                });
            });
        });
    }

    if (doc.readyState === 'loading') {
        doc.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})(window, document);
